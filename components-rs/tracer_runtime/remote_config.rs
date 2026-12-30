use crate::bytes::{dangling_zend_string, OwnedZendString, ZendString};
use crate::ffe::FfeCdnConfig;
use crate::sidecar::MaybeShmLimiter;
use datadog_ffe::rules_based::{Configuration, UniversalFlagConfig};
use datadog_sidecar::service::blocking::{self, SidecarTransport};
use datadog_sidecar::service::InstanceId;
use datadog_sidecar::shm_remote_config::{
    CdnRegistration, RemoteConfigInvariants, RemoteConfigManager, RemoteConfigUpdate,
};
use datadog_sidecar_ffi::ddog_sidecar_send_debugger_diagnostics;
use itertools::Itertools;
use libdd_live_debugger::debugger_defs::{DebuggerData, DebuggerPayload};
use libdd_live_debugger::{FilterList, LiveDebuggingData, ServiceConfiguration};
use libdd_live_debugger_ffi::data::{InvalidProbe, Probe};
use libdd_live_debugger_ffi::evaluator::{ddog_register_expr_evaluator, Evaluator};
use libdd_live_debugger_ffi::send_data::{
    ddog_debugger_diagnostics_create_unboxed, ddog_invalid_probe_diagnostics_create_unboxed,
    ddog_snapshot_redacted_type,
};
use libdd_remote_config::config::dynamic::{
    Configs, DynamicConfigFile, TracingSamplingRuleProvenance,
};
use libdd_remote_config::fetch::ConfigInvariants;
use libdd_remote_config::{
    default_registry, RemoteConfigCapabilities, RemoteConfigParsed, RemoteConfigProduct, Target,
};
use libdd_types::tag::Tag;
use libdd_types::Endpoint;
use libdd_types_ffi::slice::AsBytes;
use libdd_types_ffi::{CharSlice, MaybeError};
use regex_automata::dfa::regex::Regex;
use serde::Serialize;
use std::borrow::Cow;
use std::collections::hash_map::Entry;
use std::collections::{HashMap, HashSet};
use std::ffi::c_char;
use std::mem;
use std::ptr::NonNull;
use std::sync::Arc;
use std::time::{Duration, Instant};
use tracing::{debug, warn};

#[allow(clippy::manual_dangling_ptr)] // cbindgen needs the literal sentinel address.
pub const DYANMIC_CONFIG_UPDATE_UNMODIFIED: *mut ZendString = 1isize as *mut ZendString;

#[repr(C)]
pub enum DynamicConfigUpdateMode {
    Read,
    ReadWrite,
    Write,
    Restore,
}

pub type DynamicConfigUpdate = for<'a> extern "C" fn(
    config: CharSlice,
    value: OwnedZendString,
    mode: DynamicConfigUpdateMode,
) -> *mut ZendString;

static mut LIVE_DEBUGGER_CALLBACKS: Option<LiveDebuggerCallbacks> = None;
static mut DYNAMIC_CONFIG_UPDATE: Option<DynamicConfigUpdate> = None;

type VecRemoteConfigProduct = libdd_types_ffi::Vec<RemoteConfigProduct>;
#[no_mangle]
pub static mut DATADOG_REMOTE_CONFIG_PRODUCTS: VecRemoteConfigProduct = libdd_types_ffi::Vec::new();

type VecRemoteConfigCapabilities = libdd_types_ffi::Vec<RemoteConfigCapabilities>;
#[no_mangle]
pub static mut DATADOG_REMOTE_CONFIG_CAPABILITIES: VecRemoteConfigCapabilities =
    libdd_types_ffi::Vec::new();

struct ActiveDynamicConfig {
    priority: u8,
    configs: Vec<Configs>,
}

#[derive(Default)]
struct DynamicConfig {
    active_configs: HashMap<String, ActiveDynamicConfig>,
    merged_configs: Vec<Configs>,
    old_config_values: HashMap<String, Option<OwnedZendString>>,
}

fn compute_merged_configs(active_configs: &HashMap<String, ActiveDynamicConfig>) -> Vec<Configs> {
    let mut sorted: Vec<_> = active_configs.values().collect();
    sorted.sort_by_key(|c| c.priority);
    let mut seen = HashSet::new();
    let mut merged = vec![];
    for entry in sorted {
        for config in &entry.configs {
            if seen.insert(mem::discriminant(config)) {
                merged.push(config.clone());
            }
        }
    }
    merged
}

pub struct RemoteConfigState {
    pub(crate) manager: RemoteConfigManager,
    /// The agentless feature flags source, registered for the current target.
    cdn: Option<CdnRegistration>,
    live_debugger: LiveDebuggerState,
    dynamic_config: DynamicConfig,
}

#[repr(C)]
pub struct LiveDebuggerSetup<'a> {
    pub evaluator: &'a Evaluator,
    pub callbacks: LiveDebuggerCallbacks,
}

#[repr(C)]
#[derive(Clone)]
pub struct LiveDebuggerCallbacks {
    pub set_probe: extern "C" fn(probe: Probe, limiter: &MaybeShmLimiter) -> i64,
    pub remove_probe: extern "C" fn(id: i64),
    /// Reports that a probe definition was rejected because it is invalid.
    pub report_invalid_probe: extern "C" fn(probe: &InvalidProbe),
}

#[derive(Default)]
pub struct LiveDebuggerState {
    pub spans_map: HashMap<String, i64>,
    pub active: HashMap<String, Box<(RemoteConfigParsed, MaybeShmLimiter)>>, // Box<> for stable heap address!
    pub config_id: String,
    pub allow_dfa: Option<Regex>,
    pub deny_dfa: Option<Regex>,
    pub di_enabled: bool,
}

/// Flags selecting which Remote Config products/capabilities to subscribe to.
///
/// Passed as a single C-ABI struct so call sites can use designated initializers
/// and name the flags, instead of a positional sequence of bool args.
#[repr(C)]
pub struct RemoteConfigFlags {
    pub live_debugging_enabled: bool,
    pub appsec_activation: bool,
    pub appsec_config: bool,
    pub ffe_enabled: bool,
}

#[no_mangle]
#[allow(static_mut_refs)]
pub unsafe extern "C" fn ddog_init_remote_config(flags: RemoteConfigFlags) {
    let RemoteConfigFlags {
        live_debugging_enabled,
        appsec_activation,
        appsec_config,
        ffe_enabled,
    } = flags;

    mem::take(&mut DATADOG_REMOTE_CONFIG_PRODUCTS);
    mem::take(&mut DATADOG_REMOTE_CONFIG_CAPABILITIES);

    DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::ApmTracing);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingCustomTags);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingEnabled);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingHttpHeaderTags);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingLogsInjection);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingSampleRate);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingSampleRules);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingMulticonfig);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::ApmTracingDataStreamsEnabled);

    DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::AsmFeatures);
    DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::AsmAutoUserInstrumMode);

    if appsec_activation {
        DATADOG_REMOTE_CONFIG_CAPABILITIES.push(RemoteConfigCapabilities::AsmActivation);
    }

    if ffe_enabled {
        DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::FfeFlags);
        DATADOG_REMOTE_CONFIG_CAPABILITIES
            .push(RemoteConfigCapabilities::FfeFlagConfigurationRules);
        DATADOG_REMOTE_CONFIG_CAPABILITIES
            .push(RemoteConfigCapabilities::FfeFlagDependentFlagVariantKeyV1);
    }

    if live_debugging_enabled {
        DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::LiveDebugging)
    }

    if appsec_config {
        DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::AsmData);
        DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::AsmDd);
        DATADOG_REMOTE_CONFIG_PRODUCTS.push(RemoteConfigProduct::Asm);
        [
            RemoteConfigCapabilities::AsmIpBlocking,
            RemoteConfigCapabilities::AsmDdRules,
            RemoteConfigCapabilities::AsmExclusions,
            RemoteConfigCapabilities::AsmRequestBlocking,
            RemoteConfigCapabilities::AsmResponseBlocking,
            RemoteConfigCapabilities::AsmUserBlocking,
            RemoteConfigCapabilities::AsmCustomRules,
            RemoteConfigCapabilities::AsmCustomBlockingResponse,
            RemoteConfigCapabilities::AsmTrustedIps,
            RemoteConfigCapabilities::AsmRaspLfi,
            RemoteConfigCapabilities::AsmRaspSsrf,
            RemoteConfigCapabilities::AsmRaspSqli,
            RemoteConfigCapabilities::AsmTraceTaggingRules,
            RemoteConfigCapabilities::AsmDdMulticonfig,
            RemoteConfigCapabilities::AsmEndpointFingerprint,
            RemoteConfigCapabilities::AsmSessionFingerprint,
            RemoteConfigCapabilities::AsmNetworkFingerprint,
            RemoteConfigCapabilities::AsmHeaderFingerprint,
            RemoteConfigCapabilities::AsmProcessorOverrides,
            RemoteConfigCapabilities::AsmCustomDataScanners,
        ]
        .iter()
        .for_each(|c| DATADOG_REMOTE_CONFIG_CAPABILITIES.push(*c));
    }
}

// Per-thread state
#[no_mangle]
pub unsafe extern "C" fn ddog_init_remote_config_state(
    endpoint: &Endpoint,
    cdn_config: Option<&FfeCdnConfig>,
    di_enabled: bool,
) -> Box<RemoteConfigState> {
    #[allow(clippy::expect_used)]
    let registry = Arc::new(
        default_registry()
            .with::<LiveDebuggingData>()
            .expect("LiveDebugger is distinct from default products")
            .with::<UniversalFlagConfig>()
            .expect("FFE is distinct from default products"),
    );
    let agent_invariants = ConfigInvariants {
        language: "php".to_string(),
        tracer_version: include_str!("../../VERSION").trim().into(),
        endpoint: endpoint.clone(),
        agentless: None,
    };
    // The agentless source is published in a directory of its own, next to the
    // other products of the Agent. Its identity does not depend on the target.
    let mut cdn = cdn_config.map(|cdn| CdnRegistration {
        config: cdn.0.clone(),
        agent_endpoint: endpoint.clone(),
        target: Arc::new(Target::new(
            String::new(),
            String::new(),
            String::new(),
            vec![],
            vec![],
        )),
    });
    let invariants: RemoteConfigInvariants = match cdn.as_ref().map(CdnRegistration::invariants) {
        Some(Ok(invariants)) => invariants,
        Some(Err(e)) => {
            warn!("Feature Flags: agentless configuration unavailable: {e}");
            cdn = None;
            agent_invariants.into()
        }
        None => agent_invariants.into(),
    };
    Box::new(RemoteConfigState {
        manager: RemoteConfigManager::new_with_registry(invariants, registry),
        cdn,
        live_debugger: LiveDebuggerState {
            di_enabled,
            ..Default::default()
        },
        dynamic_config: Default::default(),
    })
}

#[derive(Serialize)]
struct SampleRule<'a> {
    #[serde(skip_serializing_if = "Option::is_none")]
    name: Option<&'a str>,
    service: &'a str,
    resource: &'a str,
    #[serde(skip_serializing_if = "HashMap::is_empty")]
    tags: HashMap<&'a str, &'a str>,
    #[serde(rename = "_provenance")]
    provenance: TracingSamplingRuleProvenance,
    sample_rate: f64,
}

fn bool_config(value: &bool) -> Cow<'static, str> {
    Cow::Borrowed(if *value { "1" } else { "0" })
}

fn map_config_name(config: &Configs) -> &'static str {
    match config {
        Configs::TracingHeaderTags(_) => "datadog.trace.header_tags",
        Configs::TracingSamplingRate(_) => "datadog.trace.sample_rate",
        Configs::LogInjectionEnabled(_) => "datadog.logs_injection",
        Configs::TracingTags(_) => "datadog.tags",
        Configs::TracingEnabled(_) => "datadog.trace.enabled",
        Configs::TracingSamplingRules(_) => "datadog.trace.sampling_rules",
        Configs::DynamicInstrumentationEnabled(_) => "datadog.dynamic_instrumentation.enabled",
        Configs::ExceptionReplayEnabled(_) => "datadog.exception_replay_enabled",
        Configs::CodeOriginEnabled(_) => "datadog.code_origin_for_spans_enabled",
        Configs::DataStreamsEnabled(_) => "datadog.data_streams_enabled",
    }
}

fn map_config_value(config: &Configs) -> Cow<'_, str> {
    match config {
        Configs::TracingHeaderTags(tags) => tags.keys().join(",").into(),
        Configs::TracingSamplingRate(rate) => rate.to_string().into(),
        Configs::LogInjectionEnabled(enabled) => bool_config(enabled),
        Configs::TracingTags(tags) => tags.join(",").into(),
        Configs::TracingEnabled(enabled) => bool_config(enabled),
        Configs::TracingSamplingRules(rules) => {
            let map: Vec<_> = rules
                .iter()
                .map(|r| SampleRule {
                    name: r.name.as_deref(),
                    service: r.service.as_str(),
                    resource: r.resource.as_str(),
                    tags: r
                        .tags
                        .iter()
                        .map(|t| (t.key.as_str(), t.value_glob.as_str()))
                        .collect(),
                    provenance: r.provenance,
                    sample_rate: r.sample_rate,
                })
                .collect();
            serde_json::to_string(&map).unwrap().into()
        }
        Configs::DynamicInstrumentationEnabled(enabled) => bool_config(enabled),
        Configs::ExceptionReplayEnabled(enabled) => bool_config(enabled),
        Configs::CodeOriginEnabled(enabled) => bool_config(enabled),
        Configs::DataStreamsEnabled(enabled) => bool_config(enabled),
    }
}

fn use_rc_config<'a>(config: &Configs, user_value: &'a [u8], _rc_value: &'a str) -> bool {
    match config {
        Configs::DynamicInstrumentationEnabled(_)
        | Configs::ExceptionReplayEnabled(_)
        | Configs::CodeOriginEnabled(_) => {
            let user_str = String::from_utf8_lossy(user_value);
            user_str.parse::<i32>().unwrap_or(0) != 0
                || user_str.eq_ignore_ascii_case("true")
                || user_str.eq_ignore_ascii_case("yes")
                || user_str.eq_ignore_ascii_case("on")
        }
        _ => true,
    }
}

fn reset_old_config(name: &str, val: Option<OwnedZendString>) {
    unsafe {
        if let Some(val) = val {
            DYNAMIC_CONFIG_UPDATE.unwrap()(name.into(), val, DynamicConfigUpdateMode::Write);
        } else {
            DYNAMIC_CONFIG_UPDATE.unwrap()(
                name.into(),
                dangling_zend_string(),
                DynamicConfigUpdateMode::Restore,
            );
        }
    }
}

fn remove_old_configs(remote_config: &mut RemoteConfigState) {
    for (name, val) in remote_config.dynamic_config.old_config_values.drain() {
        reset_old_config(name.as_str(), val);
    }
    remote_config.dynamic_config.active_configs.clear();
    remote_config.dynamic_config.merged_configs.clear();
}

fn insert_new_configs(
    old_config_values: &mut HashMap<String, Option<OwnedZendString>>,
    old_configs: &mut Vec<Configs>,
    new_configs: Vec<Configs>,
) {
    let mut found_configs = HashSet::new();
    for config in new_configs.iter() {
        let (name, val) = (map_config_name(config), map_config_value(config));
        let (is_update, merged) = {
            let old_value = old_config_values.get(name);
            let user_value = if let Some(old_zstr) = old_value {
                old_zstr.as_ref().map(|v| v.0)
            } else {
                let val = unsafe {
                    DYNAMIC_CONFIG_UPDATE.unwrap()(
                        name.into(),
                        dangling_zend_string(),
                        DynamicConfigUpdateMode::Read,
                    )
                };
                if val == DYANMIC_CONFIG_UPDATE_UNMODIFIED {
                    None
                } else {
                    Some(NonNull::new(val).unwrap())
                }
            };
            (
                old_value.is_some(),
                user_value
                    .map(|v| {
                        if use_rc_config(config, unsafe { v.as_ref() }.as_ref(), val.as_ref()) {
                            val.as_ref().into()
                        } else {
                            OwnedZendString::from_copy(v)
                        }
                    })
                    .unwrap_or_else(|| val.as_ref().into()),
            )
        };

        let original = unsafe { DYNAMIC_CONFIG_UPDATE }.unwrap()(
            name.into(),
            merged,
            if is_update {
                DynamicConfigUpdateMode::Write
            } else {
                DynamicConfigUpdateMode::ReadWrite
            },
        );
        if let Some(original) = NonNull::new(original) {
            old_config_values.insert(
                name.into(),
                if original.as_ptr() == DYANMIC_CONFIG_UPDATE_UNMODIFIED {
                    None
                } else {
                    Some(OwnedZendString(original))
                },
            );
        }
        found_configs.insert(mem::discriminant(config));
    }
    for config in old_configs.iter() {
        if !found_configs.contains(&mem::discriminant(config)) {
            let name = map_config_name(config);
            if let Some(val) = old_config_values.remove(name) {
                reset_old_config(name, val);
            }
        }
    }
    *old_configs = new_configs;
}

#[no_mangle]
pub extern "C" fn ddog_remote_config_current_generation(remote_config: &RemoteConfigState) -> u64 {
    remote_config.manager.current_remote_config_generation()
}

#[no_mangle]
pub extern "C" fn ddog_remote_config_get_path(remote_config: &RemoteConfigState) -> *const c_char {
    remote_config
        .manager
        .get_path()
        .map(|path| path.as_ptr())
        .unwrap_or(std::ptr::null())
}

#[no_mangle]
pub extern "C" fn ddog_process_remote_configs(remote_config: &mut RemoteConfigState) -> bool {
    let mut has_updates = false;
    loop {
        match remote_config.manager.fetch_update() {
            RemoteConfigUpdate::None => break,
            RemoteConfigUpdate::Add {
                value,
                limiter_index,
            } => {
                if let Some(data) = value.data {
                    match value.path.product() {
                        RemoteConfigProduct::LiveDebugging => {
                            let val = Box::new((data, MaybeShmLimiter::open(limiter_index)));
                            let rc_ref: &mut RemoteConfigState =
                                unsafe { mem::transmute(remote_config as *mut _) }; // sigh, borrow checker
                            let config_id = value.path.config_id();
                            let entry = remote_config
                                .live_debugger
                                .active
                                .entry(config_id.to_string());
                            let (parsed, limiter) = match entry {
                                Entry::Occupied(mut e) => {
                                    e.insert(val);
                                    let r = e.into_mut();
                                    (&r.0, &r.1)
                                }
                                Entry::Vacant(e) => {
                                    let r = e.insert(val);
                                    (&r.0, &r.1)
                                }
                            };
                            if let Some(debugger) = parsed.downcast::<LiveDebuggingData>() {
                                apply_config(rc_ref, config_id, debugger, limiter);
                            }
                        }
                        RemoteConfigProduct::ApmTracing => {
                            if let Some(config_data) = data.downcast::<DynamicConfigFile>() {
                                let priority = config_data.priority();
                                let configs: Vec<Configs> = config_data.lib_config.clone().into();
                                if !configs.is_empty() {
                                    remote_config.dynamic_config.active_configs.insert(
                                        value.path.config_id().to_string(),
                                        ActiveDynamicConfig { priority, configs },
                                    );
                                    let merged = compute_merged_configs(
                                        &remote_config.dynamic_config.active_configs,
                                    );
                                    insert_new_configs(
                                        &mut remote_config.dynamic_config.old_config_values,
                                        &mut remote_config.dynamic_config.merged_configs,
                                        merged,
                                    );
                                }
                            }
                        }
                        RemoteConfigProduct::FfeFlags => {
                            debug!(
                                "Feature Flags: {} configuration received (config_id={})",
                                if remote_config.cdn.is_some() {
                                    "agentless"
                                } else {
                                    "remote_config"
                                },
                                value.path.config_id()
                            );
                            if let Some(ufc) = data.downcast::<UniversalFlagConfig>() {
                                match UniversalFlagConfig::from_json(ufc.to_json().to_vec()) {
                                    Ok(ufc_owned) => {
                                        let requested_env = remote_config
                                            .manager
                                            .get_target()
                                            .map(|target| target.env());
                                        crate::ffe::store_config(
                                            Configuration::from_server_response(ufc_owned),
                                            requested_env,
                                        );
                                    }
                                    Err(error) => {
                                        debug!(
                                            "Feature Flags: remote_config configuration rejected: {error}; {}",
                                            crate::ffe::retained_config_description()
                                        );
                                    }
                                }
                            } else {
                                debug!(
                                    "Feature Flags: remote_config configuration rejected: unexpected configuration type; {}",
                                    crate::ffe::retained_config_description()
                                );
                            }
                        }
                        _ => {}
                    }
                }
            }
            RemoteConfigUpdate::Remove(path) => match path.product() {
                RemoteConfigProduct::LiveDebugging => {
                    if let Some(boxed) = remote_config.live_debugger.active.remove(path.config_id())
                    {
                        if let Some(debugger) = boxed.0.downcast::<LiveDebuggingData>() {
                            remove_config(remote_config, path.config_id(), debugger);
                        }
                    }
                }
                RemoteConfigProduct::ApmTracing => {
                    if remote_config
                        .dynamic_config
                        .active_configs
                        .remove(path.config_id())
                        .is_some()
                    {
                        if remote_config.dynamic_config.active_configs.is_empty() {
                            remove_old_configs(remote_config);
                        } else {
                            let merged = compute_merged_configs(
                                &remote_config.dynamic_config.active_configs,
                            );
                            insert_new_configs(
                                &mut remote_config.dynamic_config.old_config_values,
                                &mut remote_config.dynamic_config.merged_configs,
                                merged,
                            );
                        }
                    }
                }
                // The agentless directory lacks its flags file until the first poll of a
                // restarted sidecar or a new target. A valid empty configuration is an Add.
                RemoteConfigProduct::FfeFlags if remote_config.cdn.is_some() => {}
                RemoteConfigProduct::FfeFlags => {
                    crate::ffe::clear_config();
                    debug!(
                        "Feature Flags: remote_config configuration removed (config_id={}, version={}); no configuration is loaded until another is applied",
                        path.config_id(),
                        crate::ffe::ddog_ffe_config_version()
                    );
                }
                _ => (),
            },
        }
        has_updates = true
    }
    has_updates
}

fn apply_config(
    remote_config: &mut RemoteConfigState,
    config_id: &str,
    debugger: &LiveDebuggingData,
    limiter: &MaybeShmLimiter,
) {
    if let Some(callbacks) = unsafe { &LIVE_DEBUGGER_CALLBACKS } {
        match debugger {
            LiveDebuggingData::Probe(probe) => {
                debug!("Applying live debugger probe {probe:?}");
                if remote_config.live_debugger.di_enabled {
                    remove_replaced_hook(remote_config, callbacks, config_id);
                    let hook_id = (callbacks.set_probe)(probe.into(), limiter);
                    if hook_id != 0 {
                        // Key by config_id, not probe.id: distinct configs can share a
                        // probe id, so a probe.id key would orphan a hook on removal (UAF).
                        remote_config
                            .live_debugger
                            .spans_map
                            .insert(config_id.to_string(), hook_id);
                    }
                }
                // If di_enabled is false, probe is stored in `active` but hook is not installed.
                // It will be installed when di_enabled transitions to true.
            }
            LiveDebuggingData::InvalidProbe(probe) => {
                debug!("Rejecting invalid live debugger probe {probe:?}");
                if remote_config.live_debugger.di_enabled {
                    remove_replaced_hook(remote_config, callbacks, config_id);
                    (callbacks.report_invalid_probe)(&probe.into());
                }
            }
            LiveDebuggingData::ServiceConfiguration(config) => {
                debug!("Applying live debugger service config {config:?}");
                fn build_regex(list: &FilterList) -> Option<Regex> {
                    if list.classes.is_empty() && list.package_prefixes.is_empty() {
                        None
                    } else {
                        let mut regex = "".to_string();
                        for s in list.classes.iter() {
                            if !regex.is_empty() {
                                regex.push('|');
                            }
                            regex.push_str(&regex::escape(s.as_str()));
                        }
                        for s in list.package_prefixes.iter() {
                            if !regex.is_empty() {
                                regex.push('|');
                            }
                            regex.push_str(&regex::escape(s.as_str()));
                            regex.push_str(".*");
                        }
                        Some(Regex::new(regex.as_str()).unwrap())
                    }
                }
                remote_config.live_debugger.config_id = config.id.clone();
                remote_config.live_debugger.allow_dfa = build_regex(&config.allow);
                remote_config.live_debugger.deny_dfa = build_regex(&config.deny);
            }
        }
    }
}

/// Removes the hook installed for a config whose content is being replaced, so that the hook is not
/// left referencing the dropped content.
fn remove_replaced_hook(
    remote_config: &mut RemoteConfigState,
    callbacks: &LiveDebuggerCallbacks,
    config_id: &str,
) {
    if let Some(old_hook_id) = remote_config.live_debugger.spans_map.remove(config_id) {
        (callbacks.remove_probe)(old_hook_id);
    }
}

fn remove_config(
    remote_config: &mut RemoteConfigState,
    config_id: &str,
    debugger: &LiveDebuggingData,
) {
    if let Some(callbacks) = unsafe { &LIVE_DEBUGGER_CALLBACKS } {
        match debugger {
            LiveDebuggingData::Probe(probe) => {
                if let Some(id) = remote_config.live_debugger.spans_map.remove(config_id) {
                    debug!(
                        "Removing live debugger probe {} (config {})",
                        probe.id, config_id
                    );
                    (callbacks.remove_probe)(id);
                }
            }
            LiveDebuggingData::InvalidProbe(_) => {}
            LiveDebuggingData::ServiceConfiguration(ServiceConfiguration { id, .. }) => {
                // There can only be one active service configuration, but I don't want to rely on the order of adding and removing service configurations
                if id == &remote_config.live_debugger.config_id {
                    debug!("Resetting live-debugger service config");
                    remote_config.live_debugger.allow_dfa = None;
                    remote_config.live_debugger.deny_dfa = None;
                }
            }
        }
    }
}

/// Returns all loaded remote config entries as a JSON object, which maps each config id to a
/// summary of its content. Live debugger entries are summarized as
/// `{"type": "probe", "id": <probe id>}`, `{"type": "invalid_probe", "id": <probe id>}` and
/// `{"type": "service_config", "id": <config id>}`, dynamic config entries as
/// `{"type": "apm_tracing"}`.
/// The returned pointer must be freed with `ddog_remote_config_loaded_configs_free`.
#[no_mangle]
pub extern "C" fn ddog_remote_config_get_loaded_configs(
    remote_config: &RemoteConfigState,
) -> *mut c_char {
    let mut entries = serde_json::Map::new();

    for (config_id, boxed) in &remote_config.live_debugger.active {
        if let Some(debugger) = boxed.0.downcast::<LiveDebuggingData>() {
            let value = match debugger {
                LiveDebuggingData::Probe(p) => serde_json::json!({"type": "probe", "id": p.id}),
                LiveDebuggingData::InvalidProbe(p) => {
                    serde_json::json!({"type": "invalid_probe", "id": p.id})
                }
                LiveDebuggingData::ServiceConfiguration(sc) => {
                    serde_json::json!({"type": "service_config", "id": sc.id})
                }
            };
            entries.insert(config_id.clone(), value);
        }
    }

    for config_id in remote_config.dynamic_config.active_configs.keys() {
        entries.insert(
            config_id.clone(),
            serde_json::json!({"type": "apm_tracing"}),
        );
    }

    let json = serde_json::Value::Object(entries).to_string();

    std::ffi::CString::new(json).unwrap_or_default().into_raw()
}

#[no_mangle]
pub extern "C" fn ddog_remote_config_loaded_configs_free(ptr: *mut c_char) {
    if !ptr.is_null() {
        drop(unsafe { std::ffi::CString::from_raw(ptr) });
    }
}

#[no_mangle]
pub extern "C" fn ddog_type_can_be_instrumented(
    remote_config: &RemoteConfigState,
    typename: CharSlice,
) -> bool {
    if ddog_snapshot_redacted_type(typename) {
        return false;
    }

    if let Some(regex) = &remote_config.live_debugger.allow_dfa {
        if !regex.is_match(typename.as_bytes()) {
            return false;
        }
    }

    if let Some(regex) = &remote_config.live_debugger.deny_dfa {
        if regex.is_match(typename.as_bytes()) {
            return false;
        }
    }

    true
}

#[no_mangle]
pub extern "C" fn ddog_global_log_probe_limiter_inc(remote_config: &RemoteConfigState) -> bool {
    if let Some(boxed) = remote_config
        .live_debugger
        .active
        .get(&remote_config.live_debugger.config_id)
    {
        if let Some(LiveDebuggingData::ServiceConfiguration(config)) =
            boxed.0.downcast::<LiveDebuggingData>()
        {
            boxed.1.inc(config.sampling_snapshots_per_second)
        } else {
            true
        }
    } else {
        true
    }
}

#[no_mangle]
pub unsafe extern "C" fn ddog_CharSlice_to_owned(str: CharSlice) -> *mut Vec<c_char> {
    Box::into_raw(Box::new(str.as_slice().into()))
}

#[no_mangle]
pub extern "C" fn ddog_remote_configs_service_env_change(
    remote_config: &mut RemoteConfigState,
    service: CharSlice,
    env: CharSlice,
    version: CharSlice,
    tags: &libdd_types_ffi::Vec<Tag>,
    process_tags: &libdd_types_ffi::Vec<Tag>,
) -> bool {
    let new_target = Target::new(
        service.to_utf8_lossy().to_string(),
        env.to_utf8_lossy().to_string(),
        version.to_utf8_lossy().to_string(),
        tags.as_slice().iter().map(|t| t.to_string()).collect(),
        process_tags
            .as_slice()
            .iter()
            .map(|t| t.to_string())
            .collect(),
    );

    if let Some(target) = remote_config.manager.get_target() {
        if **target == new_target {
            return false;
        }
    }

    remote_config.manager.track_target(&Arc::new(new_target));
    // Caller must call ddog_process_remote_configs if true.
    // We don't call it here to allow the caller delaying the call as necessary.

    true
}

/// Subscribes the sidecar to the agentless feature flags source of the current target.
/// The transport replays it after reconnects and forks, and skips unchanged registrations.
///
/// # Safety
/// `remote_config` must be valid. It is not borrowed while sending: reconnecting rebinds it.
#[no_mangle]
pub unsafe extern "C" fn ddog_remote_config_register_cdn(
    remote_config: *const RemoteConfigState,
    transport: &mut Box<SidecarTransport>,
) -> MaybeError {
    let registration = {
        let remote_config = unsafe { &*remote_config };
        let (Some(cdn), Some(target)) = (&remote_config.cdn, remote_config.manager.get_target())
        else {
            return MaybeError::None;
        };
        CdnRegistration {
            target: target.clone(),
            ..cdn.clone()
        }
    };
    match blocking::set_cdn_configuration(transport, Some(registration)) {
        Ok(()) => MaybeError::None,
        Err(e) => MaybeError::Some(libdd_types_ffi::Error::from(e.to_string())),
    }
}

/// Processes updates, then waits for feature flags until they are loaded or `timeout_ms` elapses.
#[no_mangle]
pub extern "C" fn ddog_remote_config_await_ffe(
    remote_config: &mut RemoteConfigState,
    timeout_ms: u32,
) {
    let deadline = Instant::now() + Duration::from_millis(timeout_ms.into());
    loop {
        ddog_process_remote_configs(remote_config);
        let remaining = deadline.saturating_duration_since(Instant::now());
        if crate::ffe::ddog_ffe_has_config() || remaining.is_zero() {
            return;
        }
        // Waiting sleeps the full timeout while the directory does not exist yet, and on
        // platforms without futexes: keep polling.
        remote_config
            .manager
            .wait_for_change(remaining.min(Duration::from_millis(10)));
    }
}

#[no_mangle]
pub unsafe extern "C" fn ddog_remote_config_alter_dynamic_config(
    remote_config: &mut RemoteConfigState,
    config: CharSlice,
    new_value: OwnedZendString,
) -> bool {
    if let Some(entry) = remote_config
        .dynamic_config
        .old_config_values
        .get_mut(config.try_to_utf8().unwrap())
    {
        let mut ret = false;
        let config_name = config.to_utf8_lossy();
        for config in remote_config.dynamic_config.merged_configs.iter() {
            let name = map_config_name(config);
            if name == config_name.as_ref() {
                let val = map_config_value(config);
                if !use_rc_config(config, new_value.as_ref().as_ref(), val.as_ref()) {
                    ret = true;
                }
                break;
            }
        }
        *entry = Some(new_value);
        return ret;
    }
    true
}

/// Initializes the PHP bridge used by remote configuration.
///
/// `update_config` is always installed so remote configuration can read and
/// update PHP INI values. `setup` is optional: tracer builds provide a live
/// debugger setup, while common-only builds pass null because they do not link
/// the tracer's evaluator and debugger callbacks.
///
/// # Safety
///
/// If non-null, `setup` must point to a valid [`LiveDebuggerSetup`] for the
/// duration of this call. This function must be called during module startup,
/// before remote configuration can be processed.
#[no_mangle]
pub unsafe extern "C" fn ddog_setup_remote_config(
    update_config: DynamicConfigUpdate,
    setup: *const LiveDebuggerSetup,
) {
    DYNAMIC_CONFIG_UPDATE = Some(update_config);
    // SAFETY: the caller either provides a valid setup or null when the tracer is absent.
    if let Some(setup) = unsafe { setup.as_ref() } {
        ddog_register_expr_evaluator(setup.evaluator);
        LIVE_DEBUGGER_CALLBACKS = Some(setup.callbacks.clone());
    }
}

/// Enable or disable dynamic instrumentation.
/// When disabling: all installed probe hooks are removed (but kept in `active` for reinstallation).
/// When enabling: all probes in `active` that have no installed hook are (re-)installed.
#[no_mangle]
pub extern "C" fn ddog_set_dynamic_instrumentation_enabled(
    remote_config: &mut RemoteConfigState,
    enabled: bool,
) {
    if remote_config.live_debugger.di_enabled == enabled {
        return;
    }
    remote_config.live_debugger.di_enabled = enabled;

    if let Some(callbacks) = unsafe { &LIVE_DEBUGGER_CALLBACKS } {
        if !enabled {
            // Remove all installed probe hooks; keep `active` intact for reinstallation.
            for (_, hook_id) in remote_config.live_debugger.spans_map.drain() {
                (callbacks.remove_probe)(hook_id);
            }
        } else {
            // Reinstall all probes in `active`, keyed by config_id (like apply/remove), and
            // report the rejection of the invalid ones.
            for (config_id, boxed) in remote_config.live_debugger.active.iter() {
                match boxed.0.downcast::<LiveDebuggingData>() {
                    Some(LiveDebuggingData::Probe(probe)) => {
                        let hook_id = (callbacks.set_probe)(probe.into(), &boxed.1);
                        if hook_id != 0 {
                            remote_config
                                .live_debugger
                                .spans_map
                                .insert(config_id.clone(), hook_id);
                        }
                    }
                    Some(LiveDebuggingData::InvalidProbe(probe)) => {
                        (callbacks.report_invalid_probe)(&probe.into());
                    }
                    _ => {}
                }
            }
        }
    }
}

#[no_mangle]
pub extern "C" fn ddog_rshutdown_remote_config(remote_config: &mut RemoteConfigState) {
    remote_config.live_debugger.spans_map.clear();
    remote_config.dynamic_config.old_config_values.clear();
    remote_config.dynamic_config.active_configs.clear();
    remote_config.dynamic_config.merged_configs.clear();
    remote_config.manager.unload_configs(&[
        RemoteConfigProduct::ApmTracing,
        RemoteConfigProduct::LiveDebugging,
    ]);
}

#[no_mangle]
pub extern "C" fn ddog_shutdown_remote_config(_state: Box<RemoteConfigState>) {}

/// Free the FFI-owned allocations in a `Probe` (the `tags` vec and the nested
/// span-decoration / log allocations) by consuming it; borrowed `CharSlice`s are
/// left untouched. Called from `dd_probe_dtor` when a probe is uninstalled.
#[no_mangle]
pub extern "C" fn ddog_drop_probe(_: Probe) {}

#[no_mangle]
pub extern "C" fn ddog_log_debugger_data(payloads: &Vec<DebuggerPayload>) {
    if !payloads.is_empty() {
        debug!(
            "Submitting debugger data: {}",
            serde_json::to_string(payloads).unwrap()
        );
    }
}

#[no_mangle]
pub extern "C" fn ddog_log_debugger_datum(payload: &DebuggerPayload) {
    debug!(
        "Submitting debugger data: {}",
        serde_json::to_string(payload).unwrap()
    );
}

#[no_mangle]
pub unsafe extern "C" fn ddog_send_debugger_diagnostics<'a>(
    remote_config_state: &RemoteConfigState,
    transport: &mut Box<SidecarTransport>,
    instance_id: &InstanceId,
    probe: &'a Probe,
    timestamp: u64,
) -> MaybeError {
    let payload = ddog_debugger_diagnostics_create_unboxed(
        probe,
        diagnostics_service(remote_config_state),
        Cow::Borrowed(&instance_id.runtime_id),
        timestamp,
    );
    send_diagnostics(remote_config_state, transport, payload)
}

/// Sends the ERROR diagnostics of a probe whose definition is invalid.
#[no_mangle]
pub unsafe extern "C" fn ddog_send_invalid_probe_diagnostics<'a>(
    remote_config_state: &RemoteConfigState,
    transport: &mut Box<SidecarTransport>,
    instance_id: &InstanceId,
    probe: &'a InvalidProbe,
    timestamp: u64,
) -> MaybeError {
    let payload = ddog_invalid_probe_diagnostics_create_unboxed(
        probe,
        diagnostics_service(remote_config_state),
        Cow::Borrowed(&instance_id.runtime_id),
        timestamp,
    );
    send_diagnostics(remote_config_state, transport, payload)
}

/// Returns the service which diagnostics are reported for.
fn diagnostics_service(remote_config_state: &RemoteConfigState) -> Cow<'_, str> {
    Cow::Borrowed(
        remote_config_state
            .manager
            .get_target()
            .map_or("", |t| t.service()),
    )
}

/// Attributes diagnostics to the remote config client and sends them to the sidecar.
unsafe fn send_diagnostics<'a>(
    remote_config_state: &'a RemoteConfigState,
    transport: &mut Box<SidecarTransport>,
    mut payload: DebuggerPayload<'a>,
) -> MaybeError {
    let DebuggerData::Diagnostics(ref mut diagnostics) = payload.debugger else {
        unreachable!();
    };
    diagnostics.parent_id = Some(Cow::Borrowed(
        remote_config_state.manager.current_runtime_id.as_str(),
    ));
    debug!(
        "Submitting debugger diagnostics data: {:?}",
        serde_json::to_string(&payload).unwrap()
    );

    ddog_sidecar_send_debugger_diagnostics(transport, payload)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dependent_flag_capability_follows_ffe_subscription() {
        const DEPENDENT_FLAGS_CAPABILITY_BIT: u32 = 50;
        // This is the only unit test mutating the process-wide RC subscription.
        // Assert the configured capabilities, rather than a support helper.
        for enabled in [false, true, false] {
            unsafe {
                ddog_init_remote_config(RemoteConfigFlags {
                    live_debugging_enabled: false,
                    appsec_activation: false,
                    appsec_config: false,
                    ffe_enabled: enabled,
                });
                assert_eq!(
                    DATADOG_REMOTE_CONFIG_PRODUCTS.contains(&RemoteConfigProduct::FfeFlags),
                    enabled
                );
                assert_eq!(
                    DATADOG_REMOTE_CONFIG_CAPABILITIES
                        .iter()
                        .any(|capability| { *capability as u32 == DEPENDENT_FLAGS_CAPABILITY_BIT }),
                    enabled
                );
            }
        }
    }
}
