use crate::log::Log;
use datadog_sidecar::service::telemetry::{path_for_telemetry, TelemetryCachedClientShmData};

use hashbrown::HashTable;
use std::path::PathBuf;
use std::time::Duration;

use datadog_sidecar::service::{
    blocking::{self, SidecarTransport},
    SidecarAction,
};
use libdd_ipc::one_way_shared_memory::{open_named_shm, OneWayShmReader};
use libdd_ipc::platform::NamedShmHandle;
use libdd_telemetry::data;
use libdd_telemetry::data::metrics::{MetricNamespace, MetricType};
use libdd_telemetry::data::{Dependency, Integration, LogLevel};
use libdd_telemetry::metrics::MetricContext;
use libdd_telemetry::worker::{LogIdentifier, TelemetryActions};
use libdd_telemetry_ffi::try_c;
use libdd_types::tag::parse_tags;
use libdd_types_ffi::slice::AsBytes;
use libdd_types_ffi::{self as ffi, CharSlice, MaybeError};
use std::error::Error;
use std::hash::{Hash, Hasher};
use std::str::FromStr;
use zwohash::ZwoHasher;

#[cfg(windows)]
macro_rules! windowsify_path {
    ($lit:literal) => {
        const_str::replace!($lit, "/", "\\")
    };
}
#[cfg(unix)]
macro_rules! windowsify_path {
    ($lit:literal) => {
        $lit
    };
}

#[must_use]
#[no_mangle]
pub extern "C" fn ddtrace_detect_composer_installed_json(
    transport: &mut Box<SidecarTransport>,
    path: CharSlice,
) -> bool {
    let pathstr = path.to_utf8_lossy();
    if let Some(index) = pathstr.rfind(windowsify_path!("/vendor/autoload.php")) {
        let path = format!(
            "{}{}",
            &pathstr[..index],
            windowsify_path!("/vendor/composer/installed.json")
        );
        if parse_composer_installed_json(transport, path).is_ok() {
            return true;
        }
    }
    false
}

fn parse_composer_installed_json(
    transport: &mut Box<SidecarTransport>,
    path: String,
) -> Result<(), Box<dyn Error>> {
    let action = vec![SidecarAction::PhpComposerTelemetryFile(PathBuf::from_str(
        path.as_str(),
    )?)];
    blocking::enqueue_actions(transport, action)?;

    Ok(())
}

#[derive(Default)]
pub struct SidecarActionsBuffer {
    buffer: Vec<SidecarAction>,
}

#[no_mangle]
pub extern "C" fn ddog_sidecar_telemetry_buffer_alloc() -> Box<SidecarActionsBuffer> {
    SidecarActionsBuffer::default().into()
}

#[no_mangle]
pub extern "C" fn ddog_sidecar_telemetry_buffer_drop(_: Box<SidecarActionsBuffer>) {}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_addIntegration_buffer(
    buffer: &mut SidecarActionsBuffer,
    integration_name: CharSlice,
    integration_version: CharSlice,
    integration_enabled: bool,
) {
    let version = integration_version
        .is_empty()
        .then(|| integration_version.to_utf8_lossy().into_owned());

    let action = TelemetryActions::AddIntegration(Integration {
        name: integration_name.to_utf8_lossy().into_owned(),
        enabled: integration_enabled,
        version,
        compatible: None,
        auto_enabled: None,
        error: None,
    });
    buffer.buffer.push(SidecarAction::Telemetry(action));
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_addDependency_buffer(
    buffer: &mut SidecarActionsBuffer,
    dependency_name: CharSlice,
    dependency_version: CharSlice,
) {
    let version =
        (!dependency_version.is_empty()).then(|| dependency_version.to_utf8_lossy().into_owned());

    let action = TelemetryActions::AddDependency(Dependency {
        name: dependency_name.to_utf8_lossy().into_owned(),
        version,
        hash: None,
        metadata: None,
    });
    buffer.buffer.push(SidecarAction::Telemetry(action));
}

/// Enqueues an endpoint into a telemetry actions buffer (to be sent via ddog_sidecar_telemetry_buffer_flush).
#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_addEndpoint_buffer(
    buffer: &mut SidecarActionsBuffer,
    method: data::Method,
    path: CharSlice,
    operation_name: CharSlice,
    resource_name: CharSlice,
) {
    let action = TelemetryActions::AddEndpoint(data::Endpoint {
        // PHP only reports HTTP routes; a null type fails the app-endpoints schema.
        r#type: Some("REST".to_owned()),
        method: Some(method),
        path: Some(path.to_utf8_lossy().into_owned()),
        operation_name: operation_name.to_utf8_lossy().into_owned(),
        resource_name: resource_name.to_utf8_lossy().into_owned(),
        response_code: None,
        request_body_type: None,
        response_body_type: None,
    });
    buffer.buffer.push(SidecarAction::Telemetry(action));
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_enqueueConfig_buffer(
    buffer: &mut SidecarActionsBuffer,
    config_key: CharSlice,
    config_value: CharSlice,
    origin: data::ConfigurationOrigin,
    config_id: CharSlice,
) {
    let config_id = if config_id.is_empty() {
        None
    } else {
        Some(config_id.to_utf8_lossy().into_owned())
    };
    let action = TelemetryActions::AddConfig(data::Configuration {
        name: config_key.to_utf8_lossy().into_owned(),
        value: Some(config_value.to_utf8_lossy().into_owned()),
        origin,
        config_id,
        seq_id: None,
    });
    buffer.buffer.push(SidecarAction::Telemetry(action));
}

#[no_mangle]
// C-unwind to make a panic *here* fall through (as pthread_cancel is implemented as exception, which rust otherwise catches!
pub extern "C-unwind" fn ddog_sidecar_telemetry_buffer_flush(
    transport: &mut Box<SidecarTransport>,
    buffer: Box<SidecarActionsBuffer>,
) -> MaybeError {
    try_c!(blocking::enqueue_actions(transport, buffer.buffer));

    MaybeError::None
}

/// Flushes the buffer for the given service and env instead of the current application.
#[no_mangle]
pub extern "C-unwind" fn ddog_sidecar_telemetry_buffer_flush_for_service(
    transport: &mut Box<SidecarTransport>,
    service: CharSlice,
    env: CharSlice,
    buffer: Box<SidecarActionsBuffer>,
) -> MaybeError {
    try_c!(blocking::enqueue_actions_for_service(
        transport,
        service.to_utf8_lossy().into_owned(),
        env.to_utf8_lossy().into_owned(),
        buffer.buffer,
    ));

    MaybeError::None
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_register_metric(
    transport: &mut Box<SidecarTransport>,
    metric_name: CharSlice,
    metric_type: MetricType,
    namespace: MetricNamespace,
) -> MaybeError {
    try_c!(blocking::register_telemetry_metric(
        transport,
        MetricContext {
            name: metric_name.to_utf8_lossy().into_owned(),
            namespace,
            metric_type,
            tags: Vec::default(),
            common: true,
        },
    ));
    MaybeError::None
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_add_span_metric_point_buffer(
    buffer: &mut SidecarActionsBuffer,
    metric_name: CharSlice,
    metric_value: f64,
    tags: CharSlice,
) {
    let (tags, _) = parse_tags(&tags.to_utf8_lossy());

    buffer.buffer.push(SidecarAction::AddTelemetryMetricPoint((
        metric_name.to_utf8_lossy().into_owned(),
        metric_value,
        tags,
    )));
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_add_integration_log_buffer(
    category: Log,
    buffer: &mut SidecarActionsBuffer,
    log: CharSlice,
) {
    let mut hasher = ZwoHasher::default();
    log.hash(&mut hasher);

    // Convert from our log category to telemetry log level
    let level = match category {
        Log::Error => LogLevel::Error,
        Log::Warn => LogLevel::Warn,
        _ => LogLevel::Debug,
    };

    let action = TelemetryActions::AddLog((
        LogIdentifier {
            identifier: hasher.finish(),
        },
        data::Log {
            message: log.to_utf8_lossy().into_owned(),
            level,
            stack_trace: None,
            count: 1,
            tags: String::new(),
            is_sensitive: false,
            is_crash: false,
        },
    ));
    buffer.buffer.push(SidecarAction::Telemetry(action));
}

pub struct ShmCache {
    pub shared: TelemetryCachedClientShmData,
    pub reader: OneWayShmReader<NamedShmHandle, ShmCacheKey>,
}

pub struct ShmCacheKey(String, String);

impl ShmCacheKey {
    fn matches(&self, service: &str, env: &str) -> bool {
        self.0 == service && self.1 == env
    }
}

fn shm_cache_hash(service: &str, env: &str) -> u64 {
    let mut hasher = ZwoHasher::default();
    service.hash(&mut hasher);
    env.hash(&mut hasher);
    hasher.finish()
}

// Careful: entries are hashed by `reader.extra`, so never modify it after insertion.
#[derive(Default)]
pub struct ShmCacheMap {
    entries: HashTable<ShmCache>,
}

impl ShmCacheMap {
    pub(crate) fn reconnect(&self) {
        for cache in &self.entries {
            let key = &cache.reader.extra;
            cache.reader.reconnect(&path_for_telemetry(&key.0, &key.1));
        }
    }
}

#[no_mangle]
pub extern "C" fn ddog_sidecar_telemetry_cache_new() -> Box<ShmCacheMap> {
    ShmCacheMap::default().into()
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_cache_drop(_: Box<ShmCacheMap>) {}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_config_sent(
    cache: &mut ShmCacheMap,
    service: CharSlice,
    env: CharSlice,
) -> bool {
    ddog_sidecar_telemetry_cache_get_or_update(cache, service, env)
        .shared
        .config_sent
}

unsafe fn ddog_sidecar_telemetry_cache_get_or_update<'a>(
    cache: &'a mut ShmCacheMap,
    service: CharSlice,
    env: CharSlice,
) -> &'a ShmCache {
    fn refresh_cache(cache: &mut ShmCache) {
        let (changed, buf) = cache.reader.read();
        if changed {
            cache.shared = bincode::deserialize(buf).unwrap_or_default();
        }
    }

    let service_str = service.to_utf8_lossy();
    let env_str = env.to_utf8_lossy();
    let (service, env) = (service_str.as_ref(), env_str.as_ref());

    // Look up by borrowed strings; allocate the owned key only on insertion.
    let cached_entry = cache
        .entries
        .entry(
            shm_cache_hash(service, env),
            |cache| cache.reader.extra.matches(service, env),
            |cache| shm_cache_hash(&cache.reader.extra.0, &cache.reader.extra.1),
        )
        .or_insert_with(|| ShmCache {
            reader: OneWayShmReader::new_with_opener(
                None,
                ShmCacheKey(service.to_owned(), env.to_owned()),
                |key| open_named_shm(&path_for_telemetry(&key.0, &key.1)).ok(),
            ),
            shared: TelemetryCachedClientShmData::default(),
        })
        .into_mut();

    refresh_cache(cached_entry);
    cached_entry
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_filter_flush(
    transport: &mut Box<SidecarTransport>,
    buffer: &mut SidecarActionsBuffer,
    cache: &mut ShmCacheMap,
    service: CharSlice,
    env: CharSlice,
) -> MaybeError {
    let cache_entry = ddog_sidecar_telemetry_cache_get_or_update(cache, service, env);

    let mut filtered: Vec<SidecarAction> = std::mem::take(&mut buffer.buffer);

    filtered = filtered
        .into_iter()
        .filter(|action| match action {
            SidecarAction::Telemetry(TelemetryActions::AddIntegration(integration)) => {
                !cache_entry.shared.integrations.contains(integration)
            }
            SidecarAction::PhpComposerTelemetryFile(path) => {
                !cache_entry.shared.composer_paths.contains(path)
            }
            _ => true,
        })
        .collect();

    // Proceed with sending whatever remains, whether filtered or not
    try_c!(blocking::enqueue_actions(transport, filtered));

    MaybeError::None
}

#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_telemetry_are_endpoints_collected(
    cache: &mut ShmCacheMap,
    service: CharSlice,
    env: CharSlice,
) -> bool {
    let cache_entry = ddog_sidecar_telemetry_cache_get_or_update(cache, service, env);
    cache_entry
        .shared
        .last_endpoints_push
        .elapsed()
        .map_or(false, |d| d < Duration::from_secs(1800)) // 30 minutes
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn telemetry_cache_reuses_entries_per_service_and_env() {
        let mut cache = ShmCacheMap::default();
        let lookup = |cache: &mut ShmCacheMap, service: &str, env: &str| unsafe {
            ddog_sidecar_telemetry_cache_get_or_update(cache, service.into(), env.into())
                as *const ShmCache
        };

        let first = lookup(&mut cache, "service", "prod");
        assert_eq!(lookup(&mut cache, "service", "prod"), first);
        assert_eq!(cache.entries.len(), 1);

        lookup(&mut cache, "service", "staging");
        lookup(&mut cache, "other", "prod");
        assert_eq!(cache.entries.len(), 3);
        for (service, env) in [
            ("service", "prod"),
            ("service", "staging"),
            ("other", "prod"),
        ] {
            let found = cache.entries.find(shm_cache_hash(service, env), |cache| {
                cache.reader.extra.matches(service, env)
            });
            assert!(found.is_some(), "{service}/{env} missing");
        }
    }
}
