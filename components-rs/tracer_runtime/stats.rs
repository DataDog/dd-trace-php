// Copyright 2024-Present Datadog, Inc. https://www.datadoghq.com/
// SPDX-License-Identifier: Apache-2.0

//! FFI wrapper for the local SpanConcentrator used to compute span stats on the PHP tracer side.
//!
//! The C extraction side fills a `PhpSpanStats` struct (one call per span), then passes it to
//! `ddog_span_concentrator_add_php_span`. All string slices borrow from PHP memory and are only
//! valid for the duration of that call.

use crate::trace_filter;
use datadog_sidecar::service::blocking::{add_span_to_concentrator, SidecarTransport};
use libdd_common_ffi::slice::{AsBytes, CharSlice};
use libdd_ipc::shm_stats::{
    OwnedShmSpanInput, ShmSpanConcentrator, ShmSpanInput, MAX_ADDITIONAL_TAGS, MAX_PEER_TAGS,
};
use libdd_trace_protobuf::pb::Trilean;
use libdd_trace_stats::span_concentrator::FixedAggregationKey;
use std::cell::Cell;
use std::collections::HashMap;
use std::ffi::{c_char, c_void};
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, LazyLock, OnceLock, RwLock};
use tracing::trace;

/// Number of gRPC status-code keys checked by the stats aggregation (must match
/// `GRPC_STATUS_CODE_FIELD` in libdd-trace-stats/src/span_concentrator/aggregation.rs).
pub const PHP_GRPC_KEY_COUNT: usize = 4;

/// Maximum number of additional metric tag keys, excess keys are dropped (must match
/// `MAX_ADDITIONAL_TAGS` in libdd-ipc/src/shm_stats.rs).
pub const PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS: usize = 4;

/// A (key, value) tag pair, borrowed from PHP/concentrator memory.
#[repr(C)]
#[derive(Copy, Clone)]
pub struct PhpPeerTag<'a> {
    /// Key string — borrows from the concentrator's `peer_tag_keys` Vec<String> for peer tags,
    /// and from the PHP configuration for additional metric tags.
    pub key: CharSlice<'a>,
    /// Value string — borrows from PHP span meta memory.
    pub value: CharSlice<'a>,
}

/// Flat representation of a PHP span's stats-relevant fields, filled by C code in one call.
///
/// All `CharSlice` fields borrow from PHP memory (or from the concentrator for peer-tag keys) and
/// must remain valid for the duration of `ddog_span_concentrator_add_php_span`.
///
/// For absent optional strings pass an empty slice (ptr may be non-null with len == 0).
/// For absent optional `f64` values pass `f64::NAN`.
#[repr(C)]
pub struct PhpSpanStats<'a> {
    pub service: CharSlice<'a>,
    pub resource: CharSlice<'a>,
    pub name: CharSlice<'a>,
    pub r#type: CharSlice<'a>,

    pub start: i64,
    pub duration: i64,

    pub is_error: bool,
    pub is_trace_root: bool,
    pub is_measured: bool,
    pub has_top_level: bool,
    pub is_partial_snapshot: bool,

    pub span_kind: CharSlice<'a>,
    pub http_status_code: CharSlice<'a>,
    pub http_method: CharSlice<'a>,
    pub http_endpoint: CharSlice<'a>,
    pub http_route: CharSlice<'a>,
    pub origin: CharSlice<'a>,
    /// Value of the `_dd.svc_src` meta tag; empty slice when absent.
    pub service_source: CharSlice<'a>,

    /// gRPC meta values in order: rpc.grpc.status_code, grpc.code, rpc.grpc.status.code,
    /// grpc.status.code.  Empty slice = absent.
    pub grpc_meta: [CharSlice<'a>; PHP_GRPC_KEY_COUNT],
    /// Same gRPC keys but from metrics (NaN = absent).
    pub grpc_metrics: [f64; PHP_GRPC_KEY_COUNT],

    /// Number of (key,value) pairs in `peer_tags`.
    pub peer_tags_count: usize,
    /// Pointer to an array of `peer_tags_count` `PhpPeerTag` pairs.
    /// May be null when `peer_tags_count == 0`.
    pub peer_tags: *const PhpPeerTag<'a>,

    /// Number of (key,value) pairs in `additional_tags`, at most
    /// `PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS`.
    pub additional_tags_count: usize,
    /// Pointer to an array of `additional_tags_count` `PhpPeerTag` pairs, sorted by key.
    /// May be null when `additional_tags_count == 0`.
    pub additional_tags: *const PhpPeerTag<'a>,
    /// Maximum number of entries with unmasked additional metric tags per stats bucket.
    pub additional_tags_cardinality_limit: u32,
}

#[inline]
fn char_slice_str(s: CharSlice<'_>) -> &str {
    s.try_to_utf8().unwrap_or("")
}

/// Prefer string meta, fall back to metrics f64, default 0.
#[inline]
fn extract_http_status_code(span: &PhpSpanStats<'_>) -> u32 {
    let s = char_slice_str(span.http_status_code);
    if !s.is_empty() {
        s.parse::<u32>().unwrap_or(0)
    } else {
        0
    }
}

/// First non-absent value across gRPC meta keys then gRPC metric keys.
#[inline]
fn extract_grpc_status_code(span: &PhpSpanStats<'_>) -> Option<u8> {
    span.grpc_meta
        .iter()
        .find_map(|m| {
            let s = char_slice_str(*m);
            if s.is_empty() {
                None
            } else {
                s.parse::<u8>().ok()
            }
        })
        .or_else(|| {
            span.grpc_metrics
                .iter()
                .find_map(|&v| if v.is_nan() { None } else { Some(v as u8) })
        })
}

/// Prefer http.endpoint, fall back to http.route.
#[inline]
fn extract_http_endpoint<'a>(span: &'a PhpSpanStats<'a>) -> &'a str {
    let ep = char_slice_str(span.http_endpoint);
    if !ep.is_empty() {
        ep
    } else {
        char_slice_str(span.http_route)
    }
}

/// Decode a raw tags pointer into a slice.
///
/// # Safety
/// `tags` must be valid for `count` elements when non-null.
#[inline]
unsafe fn tags_slice<'a>(tags: *const PhpPeerTag<'a>, count: usize) -> &'a [PhpPeerTag<'a>] {
    if count > 0 && !tags.is_null() {
        std::slice::from_raw_parts(tags, count)
    } else {
        &[]
    }
}

#[inline]
fn is_synthetics_request(span: &PhpSpanStats<'_>) -> bool {
    char_slice_str(span.origin).starts_with("synthetics")
}

/// Build the `FixedAggregationKey` from borrowed `PhpSpanStats` fields.
#[inline]
fn build_fixed_key<'a>(span: &'a PhpSpanStats<'a>) -> FixedAggregationKey<&'a str> {
    FixedAggregationKey {
        service_name: char_slice_str(span.service),
        resource_name: char_slice_str(span.resource),
        operation_name: char_slice_str(span.name),
        span_type: char_slice_str(span.r#type),
        span_kind: char_slice_str(span.span_kind),
        http_method: char_slice_str(span.http_method),
        http_endpoint: extract_http_endpoint(span),
        http_status_code: extract_http_status_code(span),
        is_synthetics_request: is_synthetics_request(span),
        is_trace_root: if span.is_trace_root {
            Trilean::True
        } else {
            Trilean::False
        },
        grpc_status_code: extract_grpc_status_code(span),
        service_source: char_slice_str(span.service_source),
    }
}

/// Extract a `ShmSpanInput` from a `PhpSpanStats`.
///
/// `tag_buf` is filled in-place with the additional metric tags followed by as many peer tags
/// as still fit, so that `ShmSpanInput::additional_tags` and `peer_tags` can borrow from it.
#[inline]
fn php_span_to_shm_input<'a>(
    span: &'a PhpSpanStats<'a>,
    tag_buf: &'a mut [(&'a str, &'a str); MAX_PEER_TAGS],
) -> ShmSpanInput<'a> {
    const { assert!(PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS == MAX_ADDITIONAL_TAGS) };
    // Safety: caller guarantees PhpSpanStats validity (see ddog_span_concentrator_add_php_span).
    let additional_tags = unsafe { tags_slice(span.additional_tags, span.additional_tags_count) };
    let additional_tags = &additional_tags[..additional_tags.len().min(MAX_ADDITIONAL_TAGS)];
    let peer_tags = unsafe { tags_slice(span.peer_tags, span.peer_tags_count) };
    let mut tag_count = 0usize;
    for (slot, tag) in tag_buf
        .iter_mut()
        .zip(additional_tags.iter().chain(peer_tags))
    {
        *slot = (char_slice_str(tag.key), char_slice_str(tag.value));
        tag_count += 1;
    }
    let tag_buf: &'a [(&'a str, &'a str)] = &tag_buf[..tag_count];
    let (additional_tags, peer_tags) = tag_buf.split_at(additional_tags.len());

    ShmSpanInput {
        fixed: build_fixed_key(span),
        peer_tags,
        additional_tags,
        additional_tags_cardinality_limit: span.additional_tags_cardinality_limit,
        duration_ns: span.duration,
        is_error: span.is_error,
        is_top_level: span.has_top_level,
    }
}

/// Cached stats reader and metadata borrowed by C during `ddog_span_concentrator_with`.
pub struct SpanConcentrator {
    /// Opened after the first IPC span. In-flight fallbacks can outlive a cache clear.
    inner: Arc<OnceLock<ShmSpanConcentrator>>,
    peer_tag_keys: Vec<String>,
    /// Views into `peer_tag_keys` for the C callback.
    peer_tag_key_slices: Vec<CharSlice<'static>>,
    span_kinds: Vec<String>,
}

// SAFETY: `peer_tag_key_slices` borrows from the owned `peer_tag_keys` Vec<String> that lives
// alongside it in the same immutable `Arc<SpanConcentrator>`. `peer_tag_keys` is never mutated
// after construction.
unsafe impl Send for SpanConcentrator {}
unsafe impl Sync for SpanConcentrator {}

impl SpanConcentrator {
    fn new(
        inner: Arc<OnceLock<ShmSpanConcentrator>>,
        peer_tag_keys: Vec<String>,
        span_kinds: Vec<String>,
    ) -> Arc<Self> {
        let mut c = Self {
            inner,
            peer_tag_keys,
            peer_tag_key_slices: vec![],
            span_kinds,
        };
        c.rebuild_key_slices();
        Arc::new(c)
    }

    fn rebuild_key_slices(&mut self) {
        self.peer_tag_key_slices = self
            .peer_tag_keys
            .iter()
            .map(|s| unsafe { CharSlice::from_raw_parts(s.as_ptr() as *const c_char, s.len()) })
            .collect();
    }
}

static SPAN_CONCENTRATORS: LazyLock<RwLock<HashMap<String, Arc<SpanConcentrator>>>> =
    LazyLock::new(|| RwLock::default());

/// Bumped under `SPAN_CONCENTRATORS.write()` on clear or config updates to invalidate
/// thread-local cache entries across all threads.
static CONCENTRATOR_EPOCH: AtomicU64 = AtomicU64::new(0);

struct CachedConcentrator {
    epoch: u64,
    env: String,
    version: String,
    service: String,
    concentrator: Arc<SpanConcentrator>,
}

thread_local! {
    static THREAD_CONCENTRATOR: Cell<Option<Box<CachedConcentrator>>> = const { Cell::new(None) };
}

/// Drop cached concentrators so the next span for each key goes through IPC.
#[no_mangle]
pub extern "C" fn ddog_span_concentrators_clear() {
    {
        let mut wg = SPAN_CONCENTRATORS.write().unwrap();
        wg.clear();
        CONCENTRATOR_EPOCH.fetch_add(1, Ordering::Release);
    }
    THREAD_CONCENTRATOR.with(|cell| cell.set(None));
}

/// Set to true once `apply_concentrator_config` has been called at least once,
/// i.e. the sidecar has received and applied the agent's /info response.
static AGENT_INFO_RECEIVED: AtomicBool = AtomicBool::new(false);

/// Set to true once agent info confirms `client_drop_p0s` is true and the
/// reported agent version is >= 7.65.0.  Cached so the per-span hot-path is a
/// single atomic load.
static STATS_COMPUTATION_READY: AtomicBool = AtomicBool::new(false);

fn agent_version_ge(version: Option<&str>, req_major: u32, req_minor: u32, req_patch: u32) -> bool {
    let Some(v) = version else {
        return false;
    };
    let v = v.split('-').next().unwrap_or(v); // strip agent version suffixes
    let mut parts = v.split('.').filter_map(|p| p.parse::<u32>().ok());
    let (Some(major), Some(minor), Some(patch)) = (parts.next(), parts.next(), parts.next()) else {
        return false;
    };
    (major, minor, patch) >= (req_major, req_minor, req_patch)
}

/// Returns true once the agent /info has been received and applied.
/// Used by the PHP extension to skip stats computation until the concentrator
/// has been properly initialised with peer-tag keys and span kinds.
#[no_mangle]
pub extern "C" fn ddog_is_agent_info_ready() -> bool {
    AGENT_INFO_RECEIVED.load(Ordering::Acquire)
}

/// Returns true when the agent supports client-side stats computation:
/// agent info has been received, `client_drop_p0s` is true, and the reported
/// agent version is >= 7.65.0.
#[no_mangle]
pub extern "C" fn ddog_agent_has_stats_computation() -> bool {
    STATS_COMPUTATION_READY.load(Ordering::Acquire)
}

/// Desired concentrator configuration sourced from the agent's /info endpoint.
/// Populated via `ddog_apply_agent_info`; applied to every concentrator
/// at creation time and when the config changes.
#[derive(Default)]
struct DesiredConfig {
    peer_tag_keys: Vec<String>,
    span_kinds: Vec<String>,
}

static DESIRED_CONFIG: LazyLock<RwLock<DesiredConfig>> = LazyLock::new(|| RwLock::default());

/// Apply updated concentrator config (peer-tag keys, span kinds, trace filters) to
/// `DESIRED_CONFIG` and propagate peer-tag / span-kind changes to all open concentrators.
/// Also updates the `STATS_COMPUTATION_READY` flag based on `client_drop_p0s` and `version`.
pub(crate) fn apply_concentrator_config(
    peer_tag_keys: Vec<String>,
    span_kinds: Vec<String>,
    tags_require: Vec<String>,
    tags_reject: Vec<String>,
    regex_require: Vec<String>,
    regex_reject: Vec<String>,
    ignore_resources: Vec<String>,
    client_drop_p0s: bool,
    version: Option<&str>,
) {
    let compiled = trace_filter::compile_trace_filter(
        &tags_require,
        &tags_reject,
        &regex_require,
        &regex_reject,
        &ignore_resources,
    );
    trace_filter::set_trace_filter(compiled);
    AGENT_INFO_RECEIVED.store(true, Ordering::Release);
    let ready = client_drop_p0s && agent_version_ge(version, 7, 65, 0);
    STATS_COMPUTATION_READY.store(ready, Ordering::Release);
    {
        let mut dc = DESIRED_CONFIG.write().unwrap();
        dc.peer_tag_keys = peer_tag_keys.clone();
        dc.span_kinds = span_kinds.clone();
    }
    {
        let mut wg = SPAN_CONCENTRATORS.write().unwrap();
        for c in wg.values_mut() {
            *c = SpanConcentrator::new(
                Arc::clone(&c.inner),
                peer_tag_keys.clone(),
                span_kinds.clone(),
            );
        }
        CONCENTRATOR_EPOCH.fetch_add(1, Ordering::Release);
    }
    THREAD_CONCENTRATOR.with(|cell| cell.set(None));
}

#[cold]
#[inline(never)]
fn load_or_create_concentrator(
    env: &str,
    version: &str,
    service: &str,
) -> (Arc<SpanConcentrator>, u64) {
    let map_key = format!("{env}\0{version}\0{service}");
    let map = &SPAN_CONCENTRATORS;
    {
        let guard = map.read().unwrap();
        if let Some(c) = guard.get(&map_key) {
            let epoch = CONCENTRATOR_EPOCH.load(Ordering::Acquire);
            return (Arc::clone(c), epoch);
        }
    }

    let mut guard = map.write().unwrap();
    let c = guard.entry(map_key).or_insert_with(|| {
        let dc = DESIRED_CONFIG.read().unwrap();
        SpanConcentrator::new(
            Default::default(),
            dc.peer_tag_keys.clone(),
            dc.span_kinds.clone(),
        )
    });
    let epoch = CONCENTRATOR_EPOCH.load(Ordering::Acquire);
    (Arc::clone(c), epoch)
}

/// Invoke `callback` with the cached reader and send any returned span through IPC.
/// SHM is opened after sending, so the first span also creates the sidecar's concentrator.
///
/// # Safety
/// `transport` must be null or point to an exclusively borrowed `SidecarTransport`.
/// The slices and callback must be valid. The callback transfers ownership of its result.
#[no_mangle]
pub unsafe extern "C" fn ddog_span_concentrator_with(
    transport: *mut SidecarTransport,
    env: CharSlice<'_>,
    version: CharSlice<'_>,
    service: CharSlice<'_>,
    callback: unsafe extern "C" fn(
        *const SpanConcentrator,
        *mut c_void,
    ) -> Option<Box<OwnedShmSpanInput>>,
    userdata: *mut c_void,
) -> bool {
    let env = char_slice_str(env);
    let version = char_slice_str(version);
    let service = char_slice_str(service);

    let epoch = CONCENTRATOR_EPOCH.load(Ordering::Acquire);
    let cached = match THREAD_CONCENTRATOR.with(Cell::take) {
        Some(entry)
            if entry.epoch == epoch
                && entry.env == env
                && entry.version == version
                && entry.service == service =>
        {
            entry
        }
        _ => {
            let (concentrator, loaded_epoch) = load_or_create_concentrator(env, version, service);
            Box::new(CachedConcentrator {
                epoch: loaded_epoch,
                env: env.to_owned(),
                version: version.to_owned(),
                service: service.to_owned(),
                concentrator,
            })
        }
    };

    let span = callback(Arc::as_ptr(&cached.concentrator), userdata);
    let reader = span
        .as_ref()
        .map(|_| Arc::clone(&cached.concentrator.inner));

    if CONCENTRATOR_EPOCH.load(Ordering::Acquire) == cached.epoch {
        THREAD_CONCENTRATOR.with(|cell| cell.set(Some(cached)));
    }

    let Some(span) = span else {
        return true;
    };
    let reader = reader.unwrap();

    // Sending can reconnect and clear the cache; no cache lock or borrowed tags remain here.
    if let Some(transport) = transport.as_mut() {
        match add_span_to_concentrator(transport, env.to_owned(), version.to_owned(), *span) {
            Ok(true) if reader.get().is_none() => {
                let path = datadog_sidecar::service::stats_flusher::env_stats_shm_path(
                    env, version, service,
                );
                if let Ok(shm) = ShmSpanConcentrator::open(&path) {
                    let _ = reader.set(shm);
                }
            }
            Ok(_) => {}
            Err(e) => trace!("Failed to send span to concentrator via IPC: {e}"),
        }
    }
    true
}

/// Return a pointer to the concentrator's peer-tag-key array and write the count to `*out_count`.
///
/// The returned pointer is valid for the lifetime of the guard passed to this call.
/// May return null when there are no peer tag keys.
#[no_mangle]
pub extern "C" fn ddog_span_concentrator_peer_tag_keys<'a>(
    c: &'a SpanConcentrator,
    out_count: &mut usize,
) -> *const CharSlice<'a> {
    let slices = &c.peer_tag_key_slices;
    *out_count = slices.len();
    if slices.is_empty() {
        std::ptr::null()
    } else {
        slices.as_ptr()
    }
}

/// Add a PHP span to the concentrator for stats computation.
///
/// Fast eligibility pre-check: returns true if a span with these attributes would be accepted
/// by `ddog_span_concentrator_add_php_span`.
///
/// Call this before constructing the full `PhpSpanStats`.  If it returns false, skip the span
/// entirely.  If it returns true, fill the remaining fields and call `add_php_span`.
#[no_mangle]
pub extern "C" fn ddog_span_concentrator_is_eligible(
    c: &SpanConcentrator,
    has_top_level: bool,
    is_measured: bool,
    span_kind: CharSlice<'_>,
    is_partial_snapshot: bool,
) -> bool {
    if is_partial_snapshot {
        return false;
    }
    if has_top_level || is_measured {
        return true;
    }
    let kind = span_kind.try_to_utf8().unwrap_or("");
    if kind.is_empty() {
        return false;
    }
    c.span_kinds.iter().any(|k| k == kind)
}

/// Write to SHM, or return an owned span for the callback to pass back for IPC.
///
/// # Safety
/// All slices and peer-tag pointers in `span` must remain valid for this call.
#[no_mangle]
pub unsafe extern "C" fn ddog_span_concentrator_add_php_span(
    c: &SpanConcentrator,
    span: &PhpSpanStats<'_>,
) -> Option<Box<OwnedShmSpanInput>> {
    if let Some(shm) = c.inner.get() {
        let mut tag_buf = [("", ""); MAX_PEER_TAGS];
        if shm.add_span(&php_span_to_shm_input(span, &mut tag_buf)) {
            return None;
        }
    }
    Some(Box::new(php_span_to_owned_input(span)))
}

/// Convert a `PhpSpanStats` to `OwnedShmSpanInput` for IPC transport.
unsafe fn php_span_to_owned_input(span: &PhpSpanStats<'_>) -> OwnedShmSpanInput {
    let to_owned = |tags: &[PhpPeerTag<'_>], max: usize| -> Vec<(String, String)> {
        tags.iter()
            .take(max)
            .map(|t| {
                (
                    char_slice_str(t.key).to_owned(),
                    char_slice_str(t.value).to_owned(),
                )
            })
            .collect()
    };
    let additional_tags = to_owned(
        tags_slice(span.additional_tags, span.additional_tags_count),
        MAX_ADDITIONAL_TAGS,
    );
    let peer_tags = to_owned(
        tags_slice(span.peer_tags, span.peer_tags_count),
        MAX_PEER_TAGS - additional_tags.len(),
    );
    let fixed = build_fixed_key(span);

    OwnedShmSpanInput {
        fixed: FixedAggregationKey {
            service_name: fixed.service_name.to_owned(),
            resource_name: fixed.resource_name.to_owned(),
            operation_name: fixed.operation_name.to_owned(),
            span_type: fixed.span_type.to_owned(),
            span_kind: fixed.span_kind.to_owned(),
            http_method: fixed.http_method.to_owned(),
            http_endpoint: fixed.http_endpoint.to_owned(),
            http_status_code: fixed.http_status_code,
            grpc_status_code: fixed.grpc_status_code,
            is_synthetics_request: fixed.is_synthetics_request,
            is_trace_root: fixed.is_trace_root,
            service_source: fixed.service_source.to_owned(),
        },
        peer_tags,
        additional_tags,
        additional_tags_cardinality_limit: span.additional_tags_cardinality_limit,
        duration_ns: span.duration,
        is_error: span.is_error,
        is_top_level: span.has_top_level,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::Mutex;

    static TEST_LOCK: Mutex<()> = Mutex::new(());

    fn cs(s: &str) -> CharSlice<'_> {
        CharSlice::from(s)
    }

    unsafe extern "C" fn capture_ptr_cb(
        c: *const SpanConcentrator,
        userdata: *mut c_void,
    ) -> Option<Box<OwnedShmSpanInput>> {
        let out = &mut *(userdata as *mut usize);
        *out = c as usize;
        None
    }

    unsafe extern "C" fn capture_peer_tags_cb(
        c: *const SpanConcentrator,
        userdata: *mut c_void,
    ) -> Option<Box<OwnedShmSpanInput>> {
        let out = &mut *(userdata as *mut (usize, Vec<String>));
        let mut count = 0usize;
        let ptr = ddog_span_concentrator_peer_tag_keys(&*c, &mut count);
        let keys = if count > 0 && !ptr.is_null() {
            std::slice::from_raw_parts(ptr, count)
                .iter()
                .map(|s| char_slice_str(*s).to_owned())
                .collect()
        } else {
            vec![]
        };
        *out = (Arc::as_ptr(&(*c).inner) as usize, keys);
        None
    }

    unsafe extern "C" fn clear_inside_cb(
        c: *const SpanConcentrator,
        userdata: *mut c_void,
    ) -> Option<Box<OwnedShmSpanInput>> {
        let out = &mut *(userdata as *mut usize);
        *out = c as usize;
        ddog_span_concentrators_clear();
        None
    }

    #[test]
    fn thread_local_cache_hits_and_clears() {
        let _guard = TEST_LOCK.lock().unwrap_or_else(|e| e.into_inner());
        ddog_span_concentrators_clear();

        let mut ptr1 = 0usize;
        let mut ptr2 = 0usize;
        unsafe {
            assert!(ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("web"),
                capture_ptr_cb,
                &mut ptr1 as *mut usize as *mut c_void,
            ));
            assert!(ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("web"),
                capture_ptr_cb,
                &mut ptr2 as *mut usize as *mut c_void,
            ));
        }
        assert_ne!(ptr1, 0);
        assert_eq!(ptr1, ptr2, "repeated lookups should reuse the cached entry");

        ddog_span_concentrators_clear();
        assert!(
            THREAD_CONCENTRATOR.with(|cell| {
                let slot = cell.take();
                let is_none = slot.is_none();
                cell.set(slot);
                is_none
            }),
            "clear() must evict the calling thread's TLS slot"
        );
        assert!(SPAN_CONCENTRATORS.read().unwrap().is_empty());

        let mut ptr_a = 0usize;
        let mut ptr_b = 0usize;
        let mut ptr_a2 = 0usize;
        unsafe {
            ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("svc-a"),
                capture_ptr_cb,
                &mut ptr_a as *mut usize as *mut c_void,
            );
            ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("svc-b"),
                capture_ptr_cb,
                &mut ptr_b as *mut usize as *mut c_void,
            );
            ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("svc-a"),
                capture_ptr_cb,
                &mut ptr_a2 as *mut usize as *mut c_void,
            );
        }
        assert_ne!(ptr_a, ptr_b);
        assert_eq!(ptr_a, ptr_a2);
    }

    #[test]
    fn clear_invalidates_other_thread_tls_cache() {
        let _guard = TEST_LOCK.lock().unwrap_or_else(|e| e.into_inner());
        ddog_span_concentrators_clear();

        let (tx_ready, rx_ready) = std::sync::mpsc::channel();
        let (tx_go, rx_go) = std::sync::mpsc::channel();

        let handle = std::thread::spawn(move || {
            let mut before: (usize, Vec<String>) = (0, vec![]);
            unsafe {
                ddog_span_concentrator_with(
                    std::ptr::null_mut(),
                    cs("prod"),
                    cs("1.0"),
                    cs("cross-thread"),
                    capture_peer_tags_cb,
                    &mut before as *mut (usize, Vec<String>) as *mut c_void,
                );
            }
            let pinned = {
                let guard = SPAN_CONCENTRATORS.read().unwrap();
                guard.get("prod\01.0\0cross-thread").cloned().unwrap()
            };
            tx_ready.send(Arc::as_ptr(&pinned) as usize).unwrap();
            rx_go.recv().unwrap();

            let mut after_ptr = 0usize;
            unsafe {
                ddog_span_concentrator_with(
                    std::ptr::null_mut(),
                    cs("prod"),
                    cs("1.0"),
                    cs("cross-thread"),
                    capture_ptr_cb,
                    &mut after_ptr as *mut usize as *mut c_void,
                );
            }
            let old_ptr = Arc::as_ptr(&pinned) as usize;
            drop(pinned);
            (old_ptr, after_ptr)
        });

        let old_ptr = rx_ready.recv().unwrap();
        ddog_span_concentrators_clear();
        tx_go.send(()).unwrap();

        let (pinned_ptr, after_ptr) = handle.join().unwrap();
        assert_eq!(old_ptr, pinned_ptr);
        assert_ne!(
            pinned_ptr, after_ptr,
            "worker thread must observe clear() performed on another thread"
        );
    }

    #[test]
    fn apply_config_updates_peer_tags_and_preserves_inner() {
        let _guard = TEST_LOCK.lock().unwrap_or_else(|e| e.into_inner());
        ddog_span_concentrators_clear();
        apply_concentrator_config(
            vec!["db.hostname".to_owned()],
            vec!["client".to_owned()],
            vec![],
            vec![],
            vec![],
            vec![],
            vec![],
            true,
            Some("7.65.0"),
        );

        let mut first: (usize, Vec<String>) = (0, vec![]);
        unsafe {
            ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("cfg-svc"),
                capture_peer_tags_cb,
                &mut first as *mut (usize, Vec<String>) as *mut c_void,
            );
        }
        assert_eq!(first.1, vec!["db.hostname"]);

        apply_concentrator_config(
            vec!["db.hostname".to_owned(), "out.host".to_owned()],
            vec!["client".to_owned(), "producer".to_owned()],
            vec![],
            vec![],
            vec![],
            vec![],
            vec![],
            true,
            Some("7.65.0"),
        );

        let mut second: (usize, Vec<String>) = (0, vec![]);
        unsafe {
            ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("cfg-svc"),
                capture_peer_tags_cb,
                &mut second as *mut (usize, Vec<String>) as *mut c_void,
            );
        }
        assert_eq!(
            first.0, second.0,
            "config update must preserve the underlying SHM reader OnceLock"
        );
        assert_eq!(second.1, vec!["db.hostname", "out.host"]);
    }

    #[test]
    fn clear_inside_callback_does_not_repopulate_stale_tls() {
        let _guard = TEST_LOCK.lock().unwrap_or_else(|e| e.into_inner());
        ddog_span_concentrators_clear();

        let mut ptr = 0usize;
        unsafe {
            assert!(ddog_span_concentrator_with(
                std::ptr::null_mut(),
                cs("prod"),
                cs("1.0"),
                cs("reentrant"),
                clear_inside_cb,
                &mut ptr as *mut usize as *mut c_void,
            ));
        }
        assert_ne!(ptr, 0);
        assert!(THREAD_CONCENTRATOR.with(|cell| {
            let slot = cell.take();
            let is_none = slot.is_none();
            cell.set(slot);
            is_none
        }));
    }
}
