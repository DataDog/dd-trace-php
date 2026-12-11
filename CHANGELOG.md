Changelog for older versions can be found in our [release page](https://github.com/DataDog/dd-trace-php/releases).

## All products
### Changed
- Build and verify packages against PHP 8.6.0 GA [#4528](https://github.com/DataDog/dd-trace-php/pull/4528)
- Group tracer, profiler, and AppSec information and settings separately in `phpinfo()` [#4548](https://github.com/DataDog/dd-trace-php/pull/4548)

### Fixed
- Preserve PHP's `memory_limit` error when a delayed out-of-memory error reaches an instrumentation hook [#4542](https://github.com/DataDog/dd-trace-php/pull/4542)
- Avoid crashes when initializing or sampling a fiber without a function handler [#4600](https://github.com/DataDog/dd-trace-php/pull/4600)

### Internal
- Update libdatadog to v51.0.0 [#4534](https://github.com/DataDog/dd-trace-php/pull/4534)
- Reuse the TLS root configuration for direct and proxied sidecar connections [DataDog/libdatadog#2895](https://github.com/DataDog/libdatadog/pull/2895)

## Tracer
### Added
- Support variant prerequisites in the native Feature Flags client and OpenFeature provider [#4421](https://github.com/DataDog/dd-trace-php/pull/4421)
- Support split features in flag metadata and telemetry. The new `DDTrace\OpenFeature\ExposureHook` lets applications record exposures in their own store. Set `DD_FEATURE_FLAGS_EXPOSURES_DATADOG_LOGGING_ENABLED=false` to disable Datadog exposure delivery without disabling the hook [#4431](https://github.com/DataDog/dd-trace-php/pull/4431)
- Tag Kafka produce and consume spans with `messaging.kafka.cluster_id` when available, even when Data Streams Monitoring is disabled [#4529](https://github.com/DataDog/dd-trace-php/pull/4529)

### Changed
- Send the normalized APM service name as `DD-Service` on agentless Feature Flags configuration requests when the service is known [#4495](https://github.com/DataDog/dd-trace-php/pull/4495)

### Fixed
- Deduplicate Feature Flags exposures across PHP workers in the sidecar so an assignment that changes from A to B and back to A is recorded correctly [#4551](https://github.com/DataDog/dd-trace-php/pull/4551)

### Internal
- Stabilize the cross-worker Feature Flags exposure test on Windows and under Valgrind [#4565](https://github.com/DataDog/dd-trace-php/pull/4565)

## Profiling
### Changed
- Reduce internal-call overhead when no profiler interrupt is pending [#4536](https://github.com/DataDog/dd-trace-php/pull/4536), [#4546](https://github.com/DataDog/dd-trace-php/pull/4546)
- Reduce allocation-hook overhead and avoid an extra thread CPU clock syscall when collecting time and allocation samples [#4586](https://github.com/DataDog/dd-trace-php/pull/4586), [#4622](https://github.com/DataDog/dd-trace-php/pull/4622)

### Fixed
- Use the correct runtime cache when profiling `eval()` on PHP 8.4 and later [#4602](https://github.com/DataDog/dd-trace-php/pull/4602)
- Fix endpoint profiling on ZTS builds and skip endpoint data rather than aborting if allocation fails [#4613](https://github.com/DataDog/dd-trace-php/pull/4613)

## AppSec
### Added
- Attach normalized route patterns to spans for supported web frameworks and share the route cache across PHP-FPM workers [#4101](https://github.com/DataDog/dd-trace-php/pull/4101), [#4578](https://github.com/DataDog/dd-trace-php/pull/4578)
- Inspect Slim 3 and 4 path parameters with the WAF and collect Slim endpoints for API Security [#4573](https://github.com/DataDog/dd-trace-php/pull/4573), [#4575](https://github.com/DataDog/dd-trace-php/pull/4575)

### Fixed
- Resolve trace sampling priority before making the API Security sampling decision [#4478](https://github.com/DataDog/dd-trace-php/pull/4478)
