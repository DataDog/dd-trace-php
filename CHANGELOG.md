Changelog for older versions can be found in our [release page](https://github.com/DataDog/dd-trace-php/releases).

## All products

### Changed
- Build and verify packages against PHP 8.6.0 GA #4528
- Group tracer, profiler, and AppSec information and settings separately in `phpinfo()` #4548

### Fixed
- Preserve PHP's `memory_limit` error when a delayed out-of-memory error reaches an instrumentation hook #4542
- Avoid crashes when initializing or sampling a fiber without a function handler #4600
- Keep the sidecar serving when it runs out of file descriptors and cap shutdown after SIGTERM at 10 seconds #4637, DataDog/libdatadog#2908
- Start the sidecar idle timer only when it can accept connections DataDog/libdatadog#3008
- Recover Remote Configuration when switching data centers that share the same signing root DataDog/libdatadog#2968

### Internal
- Update libdatadog to v51.0.0 #4534
- Reuse the TLS root configuration for direct and proxied sidecar connections DataDog/libdatadog#2895

## Tracer

### Added
- Support variant prerequisites in the native Feature Flags client and OpenFeature provider #4421
- Support split features in flag metadata and telemetry. The new `DDTrace\OpenFeature\ExposureHook` lets applications record exposures in their own store, and the sidecar deduplicates exposures across PHP workers. Set `DD_FEATURE_FLAGS_EXPOSURES_DATADOG_LOGGING_ENABLED=false` to disable Datadog exposure delivery without disabling the hook #4431, #4551
- Tag Kafka produce and consume spans with `messaging.kafka.cluster_id` when available, even when Data Streams Monitoring is disabled #4529

### Changed
- Send the normalized APM service name as `DD-Service` on agentless Feature Flags configuration requests when the service is known #4495

### Internal
- Stabilize the cross-worker Feature Flags exposure test on Windows and under Valgrind #4565

## Profiling

### Changed
- Reduce internal-call overhead when no profiler interrupt is pending #4536, #4546
- Reduce allocation-hook overhead and avoid an extra thread CPU clock syscall when collecting time and allocation samples #4586, #4622

### Fixed
- Use the correct runtime cache when profiling `eval()` on PHP 8.4 and later #4602
- Fix endpoint profiling on ZTS builds and skip endpoint data rather than aborting if allocation fails #4613
- Warn that `disable_functions` can trigger an upstream PHP crash during profiler startup on PHP 8.4 and later #4604
- Avoid invalid memory reads when profiling internal PHP functions #4605
- Enforce the 512-frame stack limit without truncating stacks that fit, and avoid duplicate frameless call frames on PHP 8.4 and later #4638

## AppSec

### Added
- Attach normalized route patterns to spans for supported web frameworks and share the route cache across PHP-FPM workers #4101, #4578
- Inspect Slim 3 and 4 path parameters with the WAF and collect Slim endpoints for API Security #4573, #4575

### Fixed
- Report HTTP endpoints as REST instead of sending an empty endpoint type #4637

### Internal
- Resolve trace sampling priority before making the API Security sampling decision #4478
