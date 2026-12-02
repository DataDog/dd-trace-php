use crate::profiling::config::SystemSettings;
use crate::profiling::profiler::{SampleValues, ValueType};
use libdd_profiling::api::{SampleType as ApiSampleType, ValueType as ApiValueType};

const MAX_SAMPLE_TYPES: usize = 25;

#[derive(Clone)]
pub struct SampleTypeFilter {
    sample_types: Vec<ValueType>,
    sample_types_mask: [bool; MAX_SAMPLE_TYPES],
}

impl SampleTypeFilter {
    pub fn new(system_settings: &SystemSettings) -> Self {
        // Lay this out in the same order as SampleValues.
        static SAMPLE_TYPES: &[ApiSampleType; MAX_SAMPLE_TYPES] = &[
            ApiSampleType::Sample,
            ApiSampleType::WallTime,
            ApiSampleType::CpuTime,
            ApiSampleType::AllocSamples,
            ApiSampleType::AllocSize,
            ApiSampleType::HeapLiveSamples,
            ApiSampleType::HeapLiveSize,
            ApiSampleType::Timeline,
            ApiSampleType::ExceptionSamples,
            ApiSampleType::SocketReadTime,
            ApiSampleType::SocketReadTimeSamples,
            ApiSampleType::SocketWriteTime,
            ApiSampleType::SocketWriteTimeSamples,
            ApiSampleType::FileIoReadTime,
            ApiSampleType::FileIoReadTimeSamples,
            ApiSampleType::FileIoWriteTime,
            ApiSampleType::FileIoWriteTimeSamples,
            ApiSampleType::SocketReadSize,
            ApiSampleType::SocketReadSizeSamples,
            ApiSampleType::SocketWriteSize,
            ApiSampleType::SocketWriteSizeSamples,
            ApiSampleType::FileIoReadSize,
            ApiSampleType::FileIoReadSizeSamples,
            ApiSampleType::FileIoWriteSize,
            ApiSampleType::FileIoWriteSizeSamples,
        ];

        let all_sample_types: [ValueType; MAX_SAMPLE_TYPES] = std::array::from_fn(|i| {
            let value_type: ApiValueType = SAMPLE_TYPES[i].into();
            ValueType::new(value_type.r#type, value_type.unit)
        });
        let mut sample_types = Vec::with_capacity(SAMPLE_TYPES.len());
        let mut sample_types_mask = [false; MAX_SAMPLE_TYPES];

        if system_settings.profiling_enabled {
            // sample, wall-time, cpu-time
            let len = 2 + system_settings.profiling_experimental_cpu_time_enabled as usize;
            sample_types.extend_from_slice(&all_sample_types[0..len]);
            sample_types_mask[0] = true;
            sample_types_mask[1] = true;
            sample_types_mask[2] = system_settings.profiling_experimental_cpu_time_enabled;

            // alloc-samples, alloc-size
            if system_settings.profiling_allocation_enabled {
                sample_types.extend_from_slice(&all_sample_types[3..5]);
                sample_types_mask[3] = true;
                sample_types_mask[4] = true;
            }

            // heap-live-samples, heap-live-size (indices 5, 6)
            if system_settings.profiling_allocation_enabled
                && system_settings.profiling_experimental_heap_live_enabled
            {
                sample_types.extend_from_slice(&all_sample_types[5..7]);
                sample_types_mask[5] = true;
                sample_types_mask[6] = true;
            }

            if system_settings.profiling_timeline_enabled {
                sample_types.push(all_sample_types[7]);
                sample_types_mask[7] = true;
            }

            if system_settings.profiling_exception_enabled {
                sample_types.push(all_sample_types[8]);
                sample_types_mask[8] = true;
            }

            #[cfg(feature = "io_profiling")]
            if system_settings.profiling_io_enabled {
                // I/O sample types are at indices 9..=24
                for i in 9..=24 {
                    sample_types.push(all_sample_types[i]);
                    sample_types_mask[i] = true;
                }
            }
        }

        Self {
            sample_types,
            sample_types_mask,
        }
    }

    pub fn sample_types(&self) -> Vec<ValueType> {
        self.sample_types.clone()
    }

    pub fn filter(&self, sample_values: SampleValues) -> Vec<i64> {
        // Lay this out in the same order as SampleValues.
        // Allows us to slice the SampleValues as if they were an array.
        let values: [i64; MAX_SAMPLE_TYPES] = [
            sample_values.interrupt_count,
            sample_values.wall_time,
            sample_values.cpu_time,
            sample_values.alloc_samples,
            sample_values.alloc_size,
            sample_values.heap_live_samples,
            sample_values.heap_live_size,
            sample_values.timeline,
            sample_values.exception,
            sample_values.socket_read_time,
            sample_values.socket_read_time_samples,
            sample_values.socket_write_time,
            sample_values.socket_write_time_samples,
            sample_values.file_io_read_time,
            sample_values.file_io_read_time_samples,
            sample_values.file_io_write_time,
            sample_values.file_io_write_time_samples,
            sample_values.socket_read_size,
            sample_values.socket_read_size_samples,
            sample_values.socket_write_size,
            sample_values.socket_write_size_samples,
            sample_values.file_io_read_size,
            sample_values.file_io_read_size_samples,
            sample_values.file_io_write_size,
            sample_values.file_io_write_size_samples,
        ];

        values
            .into_iter()
            .zip(self.sample_types_mask.iter())
            .filter_map(|(value, &enabled)| enabled.then_some(value))
            .collect()
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::profiling::profiler::tests::{get_samples, get_system_settings};

    fn assert_filter(
        settings: &SystemSettings,
        expected_types: Vec<ValueType>,
        expected_values: Vec<i64>,
    ) {
        let filter = SampleTypeFilter::new(settings);
        assert_eq!(filter.sample_types(), expected_types);
        assert_eq!(filter.filter(get_samples()), expected_values);
    }

    #[test]
    fn filter_with_profiling_disabled() {
        let mut settings = get_system_settings();

        settings.profiling_enabled = false;
        settings.profiling_allocation_enabled = false;
        settings.profiling_experimental_cpu_time_enabled = false;

        assert_filter(&settings, Vec::<ValueType>::new(), Vec::<i64>::new());
    }

    #[test]
    fn filter_with_profiling_enabled() {
        let mut settings = get_system_settings();

        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = false;
        settings.profiling_experimental_cpu_time_enabled = false;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
            ],
            vec![10, 20],
        );
    }

    #[test]
    fn filter_with_cpu_time() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = false;
        settings.profiling_experimental_cpu_time_enabled = true;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("cpu-time", "nanoseconds"),
            ],
            vec![10, 20, 30],
        );
    }

    #[test]
    fn filter_with_allocations() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = true;
        settings.profiling_experimental_cpu_time_enabled = false;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("alloc-samples", "count"),
                ValueType::new("alloc-size", "bytes"),
            ],
            vec![10, 20, 40, 50],
        );
    }

    #[test]
    fn filter_with_allocations_and_cpu_time() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = true;
        settings.profiling_experimental_cpu_time_enabled = true;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("cpu-time", "nanoseconds"),
                ValueType::new("alloc-samples", "count"),
                ValueType::new("alloc-size", "bytes"),
            ],
            vec![10, 20, 30, 40, 50],
        );
    }

    #[test]
    fn filter_with_cpu_time_and_exceptions() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_experimental_cpu_time_enabled = true;
        settings.profiling_exception_enabled = true;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("cpu-time", "nanoseconds"),
                ValueType::new("exception-samples", "count"),
            ],
            vec![10, 20, 30, 70],
        );
    }

    #[test]
    fn filter_with_heap_live() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = true;
        settings.profiling_experimental_heap_live_enabled = true;
        settings.profiling_experimental_cpu_time_enabled = false;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("alloc-samples", "count"),
                ValueType::new("alloc-size", "bytes"),
                ValueType::new("heap-live-samples", "count"),
                ValueType::new("heap-live-size", "bytes"),
            ],
            vec![10, 20, 40, 50, 55, 56],
        );
    }

    #[test]
    fn filter_with_heap_live_requires_allocation_enabled() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = false;
        settings.profiling_experimental_heap_live_enabled = true;
        settings.profiling_experimental_cpu_time_enabled = false;

        // heap-live should NOT be included when allocation profiling is disabled
        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
            ],
            vec![10, 20],
        );
    }

    #[test]
    fn filter_with_allocations_and_heap_live_and_cpu_time() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_allocation_enabled = true;
        settings.profiling_experimental_heap_live_enabled = true;
        settings.profiling_experimental_cpu_time_enabled = true;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("cpu-time", "nanoseconds"),
                ValueType::new("alloc-samples", "count"),
                ValueType::new("alloc-size", "bytes"),
                ValueType::new("heap-live-samples", "count"),
                ValueType::new("heap-live-size", "bytes"),
            ],
            vec![10, 20, 30, 40, 50, 55, 56],
        );
    }

    #[test]
    fn filter_with_io_profiling() {
        let mut settings = get_system_settings();
        settings.profiling_enabled = true;
        settings.profiling_io_enabled = true;

        assert_filter(
            &settings,
            vec![
                ValueType::new("sample", "count"),
                ValueType::new("wall-time", "nanoseconds"),
                ValueType::new("socket-read-time", "nanoseconds"),
                ValueType::new("socket-read-time-samples", "count"),
                ValueType::new("socket-write-time", "nanoseconds"),
                ValueType::new("socket-write-time-samples", "count"),
                ValueType::new("file-io-read-time", "nanoseconds"),
                ValueType::new("file-io-read-time-samples", "count"),
                ValueType::new("file-io-write-time", "nanoseconds"),
                ValueType::new("file-io-write-time-samples", "count"),
                ValueType::new("socket-read-size", "bytes"),
                ValueType::new("socket-read-size-samples", "count"),
                ValueType::new("socket-write-size", "bytes"),
                ValueType::new("socket-write-size-samples", "count"),
                ValueType::new("file-io-read-size", "bytes"),
                ValueType::new("file-io-read-size-samples", "count"),
                ValueType::new("file-io-write-size", "bytes"),
                ValueType::new("file-io-write-size-samples", "count"),
            ],
            vec![
                10, 20, 80, 81, 90, 91, 100, 101, 110, 111, 120, 121, 130, 131, 140, 141, 150, 151,
            ],
        );
    }
}

#[cfg(kani)]
mod verification {
    use super::*;

    fn symbolic_settings() -> SystemSettings {
        use crate::profiling::config::{AgentEndpoint, SystemSettingsState};
        use log::LevelFilter;
        use std::borrow::Cow;
        use std::num::NonZeroU32;
        use std::path::PathBuf;

        // Avoid SystemSettings::initial() here because its const `&Path`
        // (`DEFAULT_UNIX_SOCKET_PATH`) is not yet supported by Kani.
        SystemSettings {
            state: SystemSettingsState::ConfigUnaware,
            profiling_enabled: kani::any(),
            profiling_experimental_features_enabled: kani::any(),
            profiling_endpoint_collection_enabled: kani::any(),
            profiling_experimental_cpu_time_enabled: kani::any(),
            profiling_allocation_enabled: kani::any(),
            profiling_allocation_sampling_distance: NonZeroU32::MAX,
            profiling_experimental_heap_live_enabled: kani::any(),
            profiling_timeline_enabled: kani::any(),
            profiling_exception_enabled: kani::any(),
            profiling_exception_message_enabled: kani::any(),
            profiling_wall_time_enabled: kani::any(),
            profiling_io_enabled: kani::any(),
            output_pprof: None,
            profiling_exception_sampling_distance: u32::MAX,
            profiling_log_level: LevelFilter::Off,
            uri: AgentEndpoint::Socket(Cow::Owned(PathBuf::new())),
        }
    }

    #[kani::proof]
    #[kani::unwind(27)]
    fn verify_new_sample_types_match_mask() {
        let settings = symbolic_settings();
        let filter = SampleTypeFilter::new(&settings);

        let mut enabled_count = 0usize;
        for &enabled in &filter.sample_types_mask {
            enabled_count += enabled as usize;
        }
        assert_eq!(filter.sample_types.len(), enabled_count);
        assert!(filter.sample_types.len() <= MAX_SAMPLE_TYPES);

        if !settings.profiling_enabled {
            assert!(filter.sample_types.is_empty());
        } else {
            assert!(filter.sample_types.len() >= 2);
            assert!(filter.sample_types_mask[0]);
            assert!(filter.sample_types_mask[1]);
        }

        // Heap-live metrics require both profiling and allocation profiling.
        let expect_heap_live = settings.profiling_enabled
            && settings.profiling_allocation_enabled
            && settings.profiling_experimental_heap_live_enabled;
        assert_eq!(filter.sample_types_mask[5], expect_heap_live);
        assert_eq!(filter.sample_types_mask[6], expect_heap_live);
    }
}
