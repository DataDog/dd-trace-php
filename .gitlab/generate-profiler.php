<?php

include "generate-common.php";

?>
stages:
  - test

.all_profiler_targets: &all_profiler_targets
<?php
foreach ($profiler_minor_major_targets as $version) {
    echo "  - \"{$version}\"\n";
}
?>
<?php
// ARM64 runs a reduced PHP version matrix: amd64 and arm64 behave the same
// across PHP versions (both LP64), so we only run the newest version.
$arm64_latest = [end($profiler_minor_major_targets)];
?>
.arm64_latest_targets: &arm64_latest_targets
<?php
foreach ($arm64_latest as $version) {
    echo "  - \"{$version}\"\n";
}
?>

.profiler_correctness_targets: &profiler_correctness_targets
<?php
foreach ($profiler_minor_major_targets as $version) {
    if (version_compare($version, "8.0", ">=")) {
        echo "  - \"{$version}\"\n";
    }
}
?>

"prof-correctness":
  stage: test
  tags: [ "arch:amd64" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-${PHP_MAJOR_MINOR}_bookworm-17
  retry: 1
  needs:
    - job: "prof-correctness-analyzer"
      artifacts: true
  variables:
    KUBERNETES_CPU_REQUEST: 5
    KUBERNETES_CPU_LIMIT: 5
    KUBERNETES_MEMORY_REQUEST: 6Gi
    KUBERNETES_MEMORY_LIMIT: 6Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 2Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 2Gi
    PROFILER_SO: "${CI_PROJECT_DIR}/tmp/build_profiler/modules/datadog-profiling.so"
    DD_PROFILING_ENABLED: "true"
    DD_TRACE_ENABLED: "false"
    DD_INSTRUMENTATION_TELEMETRY_ENABLED: "false"
    DD_REMOTE_CONFIG_ENABLED: "false"
    PROFILER_LOG: "${CI_PROJECT_DIR}/artifacts/prof-correctness/profiler.log"
    PROF_ANALYZE: "${CI_PROJECT_DIR}/tmp/prof-analyze"
    CARGO_HOME: "${CI_PROJECT_DIR}/.cache/prof-correctness-cargo"
    CACHE_COMPRESSION_FORMAT: tarzstd
    CACHE_COMPRESSION_LEVEL: fastest
  cache:
    key:
      prefix: "prof-correctness-v5-bookworm15-${PHP_MAJOR_MINOR}-${FLAVOUR}"
      files:
        - Cargo.lock
        - rust-toolchain.toml
    paths:
      - .cache/prof-correctness-cargo/registry/index/
      - .cache/prof-correctness-cargo/registry/cache/
      - tmp/build_profiler/target-common/
      - tmp/build_combined/target-common/
  parallel:
    matrix:
      - PHP_MAJOR_MINOR: *profiler_correctness_targets
        FLAVOUR: [nts, zts]
  before_script:
<?php unset_dd_runner_env_vars(); ?>
  script:
    - switch-php "${FLAVOUR}"
    - php -r 'exit((int) ((bool) PHP_ZTS !== (getenv("FLAVOUR") === "zts")));' || { echo "ERROR expected ${FLAVOUR} PHP"; exit 1; }
    - |
      if [ "${FLAVOUR}" = "zts" ]; then
        # The CI image ships parallel for ZTS builds (see
        # dockerfiles/ci/bookworm/build-extensions.sh).
        php -r 'exit(extension_loaded("parallel") ? 0 : 1);' || { echo "ERROR parallel not loaded"; exit 1; }
      fi
    - mkdir -p "$(dirname "${PROFILER_LOG}")"
    - ': > "${PROFILER_LOG}"'
    - |
      if [ "${PHP_MAJOR_MINOR}" = "8.5" ]; then
        # Exercise the shipped self-contained tracer+profiler product.
        export PROFILER_SO="${CI_PROJECT_DIR}/tmp/build_combined/modules/ddtrace.so"
        profiler_ri=ddtrace
        .gitlab/run-with-retryable-download.sh make compile_combined || exit $?
      else
        profiler_ri=datadog-profiling
        make compile_profiler PROFILER_FEATURES=trigger_time_sample
      fi
    - php -v
    - php -d extension="${PROFILER_SO}" --ri "${profiler_ri}"
    - ulimit -c unlimited
    - |
      export DD_PROFILING_ENABLED=Off
      export DD_PROFILING_EXPERIMENTAL_FEATURES_ENABLED=1
      export DD_PROFILING_EXCEPTION_MESSAGE_ENABLED=1
      test_cases=(
        allocations
        allocation_upscaling_mixed_sizes
        time
        strange_frames
        timeline
        exceptions
        io
        socket_io
        io_upscaling
        allocation_time_combined
        generators
        stack_depth
      )
      for test_case in allocation_sampling_distance "${test_cases[@]}"; do
        output="${CI_PROJECT_DIR}/profiling/tests/correctness/${test_case}/test.pprof"
        mkdir -p "$(dirname "${output}")"
        DD_PROFILING_OUTPUT_PPROF="${output}" \
          php -d extension="${PROFILER_SO}" \
          "profiling/tests/correctness/${test_case}.php" \
          2>> "${PROFILER_LOG}"
        if compgen -G "${output}.*" > /dev/null; then
          echo "Profile output should not exist:"
          ls -l "${output}".*
          exit 1
        fi
      done
      export DD_PROFILING_ENABLED=true
    - |
      export DD_PROFILING_EXPERIMENTAL_FEATURES_ENABLED=1
      export DD_PROFILING_EXPERIMENTAL_EXCEPTION_SAMPLING_DISTANCE=1
      export DD_PROFILING_EXCEPTION_MESSAGE_ENABLED=1
      for test_case in "${test_cases[@]}"; do
        output="${CI_PROJECT_DIR}/profiling/tests/correctness/${test_case}/test.pprof"
        mkdir -p "$(dirname "${output}")"
        DD_PROFILING_OUTPUT_PPROF="${output}" \
          php -d extension="${PROFILER_SO}" \
          "profiling/tests/correctness/${test_case}.php" \
          2>> "${PROFILER_LOG}"
      done

      output="${CI_PROJECT_DIR}/profiling/tests/correctness/allocation_sampling_distance/test.pprof"
      mkdir -p "$(dirname "${output}")"
      DD_PROFILING_OUTPUT_PPROF="${output}" \
        php -d extension="${PROFILER_SO}" \
        -d datadog.profiling.allocation_sampling_distance=1 \
        profiling/tests/correctness/allocation_sampling_distance.php \
        2>> "${PROFILER_LOG}"

      export DD_PROFILING_ALLOCATION_SAMPLING_DISTANCE=1
      output="${CI_PROJECT_DIR}/profiling/tests/correctness/allocations_1byte/test.pprof"
      mkdir -p "$(dirname "${output}")"
      DD_PROFILING_OUTPUT_PPROF="${output}" \
        php -d extension="${PROFILER_SO}" \
        profiling/tests/correctness/allocations.php \
        2>> "${PROFILER_LOG}"

      output="${CI_PROJECT_DIR}/profiling/tests/correctness/allocations_1byte_no_zend_alloc/test.pprof"
      mkdir -p "$(dirname "${output}")"
      DD_PROFILING_OUTPUT_PPROF="${output}" USE_ZEND_ALLOC=0 \
        php -d extension="${PROFILER_SO}" \
        profiling/tests/correctness/allocations.php \
        2>> "${PROFILER_LOG}"
      unset DD_PROFILING_ALLOCATION_SAMPLING_DISTANCE
    - |
      if [ "${FLAVOUR}" = "zts" ]; then
        output="${CI_PROJECT_DIR}/profiling/tests/correctness/exceptions_zts/test.pprof"
        mkdir -p "$(dirname "${output}")"
        DD_PROFILING_OUTPUT_PPROF="${output}" \
          php -d extension="${PROFILER_SO}" \
          profiling/tests/correctness/exceptions_zts.php \
          2>> "${PROFILER_LOG}"
      fi
    - |
      if [ "${PHP_MAJOR_MINOR}" = "8.4" ] && [ "${FLAVOUR}" = "nts" ]; then
        mkdir -p /tmp/otel-sdk
        .gitlab/run-with-retryable-download.sh composer require --working-dir=/tmp/otel-sdk --no-interaction --no-progress open-telemetry/sdk:^1.0 || exit $?
        php -d "extension=${PROFILER_SO}" -r '
          require "/tmp/otel-sdk/vendor/autoload.php";
          $provider = new OpenTelemetry\SDK\Trace\TracerProvider();
          $tracer = $provider->getTracer("datadog-profiler-coexistence");
          $span = $tracer->spanBuilder("coexistence")->startSpan();
          $scope = $span->activate();
          if (!extension_loaded("datadog-profiling") || extension_loaded("ddtrace")) {
              throw new RuntimeException("expected only the standalone profiler extension");
          }
          if (!filter_var(ini_get("datadog.profiling.enabled"), FILTER_VALIDATE_BOOL)) {
              throw new RuntimeException("profiling is not enabled");
          }
          $scope->detach();
          $span->end();
          $provider->shutdown();
          echo "standalone profiler and OpenTelemetry SDK tracer coexist\n";
        '
      fi
    - |
      if [ "${PHP_MAJOR_MINOR}" = "8.5" ] && [ "${FLAVOUR}" = "nts" ]; then
        export DD_TRACE_ENABLED=true
        export TEST_PHP_EXECUTABLE="$(command -v php)"
        php "$(php-config --prefix)/lib/php/build/run-tests.php" -q \
          -d "extension=${PROFILER_SO}" \
          tests/ext/extension_disabled.phpt \
          tests/ext/profiling/runtime_id_01.phpt \
          tests/ext/profiling/runtime_id_02.phpt

        endpoint_output=$(
          DD_TRACE_CLI_ENABLED=true \
          DD_PROFILING_LOG_LEVEL=trace \
          DD_PROFILING_OUTPUT_PPROF=/tmp/combined-endpoint.pprof \
          php -d "extension=${PROFILER_SO}" \
            -r '$span = DDTrace\active_span(); $span->type = "web"; $span->resource = "combined-endpoint-test";' \
            2>&1
        )
        echo "${endpoint_output}"
        grep -q 'Enqueued endpoint profiling information for span id:' <<<"${endpoint_output}"
        export DD_TRACE_ENABLED=false
      fi
    - |
      check_correctness() {
        expected="$1"
        profile="${2:-$1}"
        "${PROF_ANALYZE}" \
          -expectedJson "profiling/tests/correctness/${expected}.json" \
          -pprofPath "profiling/tests/correctness/${profile}/"
      }

      check_correctness allocation_sampling_distance
      check_correctness allocations
      check_correctness allocations allocations_1byte
      check_correctness allocations allocations_1byte_no_zend_alloc
      check_correctness time
      check_correctness strange_frames
      check_correctness timeline
      check_correctness allocation_time_combined
      check_correctness generators
      check_correctness stack_depth
      check_correctness io
      check_correctness socket_io
      check_correctness io_upscaling
      if [ "${FLAVOUR}" = "zts" ]; then
        check_correctness exceptions_zts
      fi
      check_correctness exceptions
      check_correctness allocation_upscaling_mixed_sizes
  after_script:
    - .gitlab/collect-crashes.sh
    # Final archives are rebuilt for the checked-out PHP headers, not cached twice via hard links.
    - if [ -d tmp ]; then find tmp -path '*/target-common/*' -type f -name 'libdatadog_php.*' -delete; fi
    - |
      mkdir -p "${CI_PROJECT_DIR}/artifacts/prof-correctness"
      if [ -f "${PROFILER_LOG}" ]; then
        if [ "${CI_JOB_STATUS}" = "failed" ]; then
          tail -n 100 "${PROFILER_LOG}"
        fi
        gzip -9 -f "${PROFILER_LOG}"
      fi
  artifacts:
    when: always
    paths:
      - artifacts/core-dumps/
      - artifacts/prof-correctness/
      - profiling/tests/correctness/*/test.pprof*

"prof-correctness-analyzer":
  stage: test
  tags: [ "arch:amd64" ]
  image: registry.ddbuild.io/images/mirror/golang:1.25.13
  retry: 1
  variables:
    GIT_STRATEGY: empty
    GOMODCACHE: "${CI_PROJECT_DIR}/tmp/go/pkg/mod"
    GOCACHE: "${CI_PROJECT_DIR}/tmp/go/build-cache"
  cache:
    key: prof-correctness-go
    paths:
      - tmp/go/
  script:
    - |
      unset GOPRIVATE
      depot_host="depot-read-api-go.us1.ddbuild.io"
      export GOPROXY="https://${depot_host}/magicmirror/magicmirror/@current/"
      export GONOPROXY=none
      export GONOSUMDB="github.com/DataDog,go.ddbuild.io"
      export GOTOOLCHAIN=local
      go env GOPROXY GONOPROXY GONOSUMDB GOSUMDB GOTOOLCHAIN
      git clone --depth 1 --branch main https://github.com/DataDog/prof-correctness.git \
        "${CI_PROJECT_DIR}/tmp/prof-correctness"
      cd "${CI_PROJECT_DIR}/tmp/prof-correctness" || exit 1
      git rev-parse HEAD
      # Build in the checkout to verify dependencies using its go.sum.
      go build -o "${CI_PROJECT_DIR}/tmp/prof-analyze" ./cmd/prof-analyze
  artifacts:
    paths:
      - tmp/prof-analyze

"profiling tests":
  stage: test
  tags: [ "arch:${ARCH}" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:${IMAGE_PREFIX}${PHP_MAJOR_MINOR}${IMAGE_SUFFIX}
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  # Setting the *_REQUEST and *_LIMIT variables to be the same, and setting
  # them for both the build and helper allows using Guaranteed QoS instead of
  # Burstable. This means nproc and similar tools will work as expected.
  variables:
    KUBERNETES_CPU_REQUEST: 5
    KUBERNETES_CPU_LIMIT: 5
    KUBERNETES_MEMORY_REQUEST: 6Gi
    KUBERNETES_MEMORY_LIMIT: 6Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 2Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 2Gi
    CARGO_TARGET_DIR: "${CI_PROJECT_DIR}/.cache/profiler-target"
    CACHE_COMPRESSION_FORMAT: tarzstd
    CACHE_COMPRESSION_LEVEL: fastest
  cache:
    key:
      prefix: "prof-phpt-v4-${ARCH}-${IMAGE_PREFIX}${PHP_MAJOR_MINOR}${IMAGE_SUFFIX}"
      files:
        - Cargo.lock
        - rust-toolchain.toml
    paths:
      - .cache/profiler-target/
  parallel:
    matrix:
      - PHP_MAJOR_MINOR: *all_profiler_targets
        ARCH: amd64
        IMAGE_PREFIX: php-compile-extension-alpine-
        IMAGE_SUFFIX: ["-3"]
      - PHP_MAJOR_MINOR: *arm64_latest_targets
        ARCH: arm64
        IMAGE_PREFIX: php-compile-extension-alpine-
        IMAGE_SUFFIX: ["-3"]
      - PHP_MAJOR_MINOR: *all_profiler_targets
        ARCH: amd64
        IMAGE_PREFIX: php-
        IMAGE_SUFFIX: _centos-7-6
      - PHP_MAJOR_MINOR: *arm64_latest_targets
        ARCH: arm64
        IMAGE_PREFIX: php-
        IMAGE_SUFFIX: _centos-7-6
  script:
    - if [ -d '/opt/rh/devtoolset-7' ]; then set +eo pipefail; source scl_source enable devtoolset-7; set -eo pipefail; fi
    - if [ -d '/opt/rh/devtoolset-7' ] && [ "$(uname -m)" = "aarch64" ]; then export BINDGEN_EXTRA_CLANG_ARGS="-I$(clang --print-resource-dir)/include"; fi
    - if [ -f /sbin/apk ] && [ $(uname -m) = "aarch64" ]; then ln -sf ../lib/llvm17/bin/clang /usr/bin/clang; fi
    - export DD_PROFILING_OUTPUT_PPROF=/tmp/

    - cd profiling
    - 'echo "nproc: $(nproc)"'
    - 'echo "KUBERNETES_CPU_REQUEST: ${KUBERNETES_CPU_REQUEST:-<unset>}"'
    - run_tests_php=$(find $(php-config --prefix) -name run-tests.php) # don't anticipate there being more than one
    - cp -v "${run_tests_php}" tests
    - '# run-tests.php is parallel by default since PHP 8.6; keep these tests serial (-j exists since 7.4)'
    - run_tests_jobs=$(php -n -r 'echo PHP_VERSION_ID >= 70400 ? "-j1":"";')
    - unset DD_SERVICE; unset DD_ENV
    - mkdir -p "${CI_PROJECT_DIR}/artifacts/profiler-tests"

    # This PHPT suite builds and tests the shipped combined ddtrace.so. The
    # package pipeline's product-loading job checks a release combined artifact
    # against ordinary standalone profiling, without this suite's test features.
    # The suite remains compatible with a standalone build for local testing.
    - shopt -s expand_aliases # Alpine defines switch-php as an alias.
    - ulimit -c unlimited
    - '# NTS combined (tracer + profiling in one ddtrace.so, as shipped)'
    - switch-php "${PHP_MAJOR_MINOR}"
    - echo nts > /tmp/profiler-test-flavour
    - php -r 'exit((int) PHP_ZTS);' || { echo 'ERROR expected NTS PHP'; exit 1; }
    - (cd ..; phpize && DDTRACE_PROFILING_FEATURES="debug_stats,test,tracing,tracing-subscriber,trigger_time_sample" ./configure --enable-ddtrace-tracer --enable-ddtrace-profiling --enable-ddtrace-rust-build-std && "${CI_PROJECT_DIR}/.gitlab/run-with-retryable-download.sh" make -j$(nproc)) || exit $?
    - test -f "${CI_PROJECT_DIR}/modules/ddtrace.so" || { echo "ERROR combined build did not produce modules/ddtrace.so"; find "${CI_PROJECT_DIR}/modules" -maxdepth 1 -type f -print; exit 1; }
    - php -d "extension=${CI_PROJECT_DIR}/modules/ddtrace.so" -r 'if (!extension_loaded("ddtrace") || ini_get("datadog.profiling.enabled") === false) { exit(1); }'
    - (cd ../; TEST_PHP_JUNIT="${CI_PROJECT_DIR}/artifacts/profiler-tests/nts-combined-results.xml" php profiling/tests/run-tests.php -P ${run_tests_jobs} -d "extension=${CI_PROJECT_DIR}/modules/ddtrace.so" --show-diff -g "FAIL,XFAIL,BORK,WARN,LEAK,XLEAK,SKIP" "profiling/tests/phpt")
    - bash "${CI_PROJECT_DIR}/.gitlab/collect-crashes.sh" --tag nts

    # Re-running configure/make below switches from NTS to ZTS PHP headers
    # while reusing the same checkout and CARGO_TARGET_DIR. `make`'s
    # Rust-library rule now lists the generated top-level Makefile as a
    # prerequisite (see config.m4), and that Makefile's `INCLUDES = ...`
    # line changes between NTS and ZTS configure runs, so `make` correctly
    # detects the change and rebuilds libdatadog_php.a instead of reusing the
    # NTS-flavoured archive. Without that fix, this phase would silently
    # relink a stale, ABI-incompatible archive into ddtrace.so, producing a
    # combined ZTS build that segfaults immediately on load.
    - '# ZTS combined (tracer + profiling in one ddtrace.so, as shipped)'
    - switch-php "${PHP_MAJOR_MINOR}-zts"
    - echo zts > /tmp/profiler-test-flavour
    - php -r 'exit((int) !PHP_ZTS);' || { echo 'ERROR expected ZTS PHP'; exit 1; }
    - touch ../profiling/build.rs # regenerate PHP bindings after switching ABI
    - |
      (cd ..;
        # PHP's distclean recursively removes native archives and proc-macro DSOs.
        cache_keep="${CI_PROJECT_DIR}/../profiler-target-${CI_JOB_ID}"
        mv "${CARGO_TARGET_DIR}" "${cache_keep}" || exit $?
        make distclean || true
        mv "${cache_keep}" "${CARGO_TARGET_DIR}" || exit $?
        phpize && DDTRACE_PROFILING_FEATURES="debug_stats,test,tracing,tracing-subscriber,trigger_time_sample" ./configure --enable-ddtrace-tracer --enable-ddtrace-profiling --enable-ddtrace-rust-build-std && "${CI_PROJECT_DIR}/.gitlab/run-with-retryable-download.sh" make -j$(nproc)
      ) || exit $?
    - test -f "${CI_PROJECT_DIR}/modules/ddtrace.so" || { echo "ERROR combined ZTS build did not produce modules/ddtrace.so"; find "${CI_PROJECT_DIR}/modules" -maxdepth 1 -type f -print; exit 1; }
    - php -d "extension=${CI_PROJECT_DIR}/modules/ddtrace.so" -r 'if (!extension_loaded("ddtrace") || ini_get("datadog.profiling.enabled") === false) { exit(1); }'
    - (cd ../; TEST_PHP_JUNIT="${CI_PROJECT_DIR}/artifacts/profiler-tests/zts-combined-results.xml" php profiling/tests/run-tests.php -P ${run_tests_jobs} -d "extension=${CI_PROJECT_DIR}/modules/ddtrace.so" --show-diff -g "FAIL,XFAIL,BORK,WARN,LEAK,XLEAK,SKIP" "profiling/tests/phpt")
  after_script:
    - |
      flavour="$(cat /tmp/profiler-test-flavour 2>/dev/null || echo "after")"
      "${CI_PROJECT_DIR}/.gitlab/collect-crashes.sh" --tag "${flavour}"
    - if [ -d "${CARGO_TARGET_DIR}" ]; then find "${CARGO_TARGET_DIR}" -type f -name 'libdatadog_php.*' -delete; fi
    - |
      case "${IMAGE_SUFFIX}" in
        _centos-7*)
          echo "Skipping JUnit upload on CentOS 7 (old glibc/OpenSSL incompatible with datadog-ci)"
          ;;
        *)
          .gitlab/silent-upload-junit-to-datadog.sh "test.source.file:profiling/"
          ;;
      esac
  artifacts:
    reports:
      junit: "artifacts/profiler-tests/*.xml"
    paths:
      - "artifacts/"
    when: "always"

"Clippy":
  stage: test
  tags: [ "arch:${ARCH}" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-${PHP_MAJOR_MINOR}_bookworm-17
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    KUBERNETES_CPU_REQUEST: 5
    KUBERNETES_CPU_LIMIT: 5
    KUBERNETES_MEMORY_REQUEST: 3Gi
    KUBERNETES_MEMORY_LIMIT: 3Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 2Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 2Gi
    # CARGO_TARGET_DIR: /mnt/ramdisk/cargo # ramdisk??
  parallel:
    matrix:
      - PHP_MAJOR_MINOR: *all_profiler_targets
        ARCH: amd64
      - PHP_MAJOR_MINOR: *arm64_latest_targets
        ARCH: arm64
  script:
    - switch-php nts # not compatible with debug
    - php -r 'exit((int) PHP_ZTS);' || { echo 'ERROR expected NTS PHP'; exit 1; }
    # SSI has two distinct Rust links: the PHP-independent common library and
    # the private PHP-ABI archive. Check all four feature sets with both PHP
    # ABIs in this job to reuse its Cargo cache across products and NTS/ZTS.
    # --lib avoids linting workspace binaries/tests under incompatible product features.
    # Start with combined: its larger feature set warms more of the shared dependencies.
    - export RUSTFLAGS="${RUSTFLAGS:+$RUSTFLAGS }--cfg php_shared_build" # matches SHARED=1 for loadable artifacts
    - export DDTRACE_PHP_INCLUDES="$(php-config --includes)"
    - .gitlab/run-with-retryable-download.sh cargo clippy --package datadog-php --lib --no-deps --no-default-features --features tracer,tracer-runtime,profiling-embedded,profiling-runtime -- -D warnings -Aunknown-lints || exit $? # non-SSI combined
    - .gitlab/run-with-retryable-download.sh cargo clippy --package datadog-php --package datadog-php-common --lib --no-deps --no-default-features --features datadog-php/profiling-embedded,datadog-php-common/tracer-runtime,datadog-php-common/profiling-runtime,datadog-php-common/profiling-dependencies -- -D warnings -Aunknown-lints || exit $? # paired SSI targets
    - .gitlab/run-with-retryable-download.sh cargo clippy --package datadog-php --lib --no-deps --no-default-features --features profiling-standalone -- -D warnings -Aunknown-lints || exit $? # standalone profiler
    - switch-php zts # not compatible with debug
    - php -r 'exit((int) !PHP_ZTS);' || { echo 'ERROR expected ZTS PHP'; exit 1; }
    - touch profiling/build.rs # make sure the build helper runs after switch-php
    - export DDTRACE_PHP_INCLUDES="$(php-config --includes)"
    - .gitlab/run-with-retryable-download.sh cargo clippy --package datadog-php --lib --no-deps --no-default-features --features tracer,tracer-runtime,profiling-embedded,profiling-runtime -- -D warnings -Aunknown-lints || exit $? # non-SSI combined
    - .gitlab/run-with-retryable-download.sh cargo clippy --package datadog-php --package datadog-php-common --lib --no-deps --no-default-features --features datadog-php/profiling-embedded,datadog-php-common/tracer-runtime,datadog-php-common/profiling-runtime,datadog-php-common/profiling-dependencies -- -D warnings -Aunknown-lints || exit $? # paired SSI targets
    - .gitlab/run-with-retryable-download.sh cargo clippy --package datadog-php --lib --no-deps --no-default-features --features profiling-standalone -- -D warnings -Aunknown-lints || exit $? # standalone profiler

"Cargo test":
  stage: test
  tags: [ "arch:${ARCH}" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.5_bookworm-17
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    KUBERNETES_CPU_REQUEST: 5
    KUBERNETES_CPU_LIMIT: 5
    KUBERNETES_MEMORY_REQUEST: 3Gi
    KUBERNETES_MEMORY_LIMIT: 3Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 2Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 2Gi
    # CARGO_TARGET_DIR: /mnt/ramdisk/cargo # ramdisk??
    libdir: /tmp/datadog-profiling
  parallel:
    matrix:
       - ARCH: *arch_targets
  script:
    - switch-php nts
    - php -r 'exit((int) PHP_ZTS);' || { echo 'ERROR expected NTS PHP'; exit 1; }
    - DDTRACE_PHP_INCLUDES="$(php-config --includes)" cargo test --no-default-features --features profiling,profiling-runtime,test,debug_stats,tracing,tracing-subscriber,trigger_time_sample
    - switch-php zts
    - php -r 'exit((int) !PHP_ZTS);' || { echo 'ERROR expected ZTS PHP'; exit 1; }
    - touch profiling/build.rs # make sure the build helper runs after switch-php
    - DDTRACE_PHP_INCLUDES="$(php-config --includes)" cargo test --no-default-features --features profiling,profiling-runtime,test,debug_stats,tracing,tracing-subscriber,trigger_time_sample

"PHP language tests":
  stage: test
  tags: [ "arch:${ARCH}" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-${PHP_MAJOR_MINOR}_bookworm-17
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    KUBERNETES_CPU_REQUEST: 5
    KUBERNETES_CPU_LIMIT: 5
    KUBERNETES_MEMORY_REQUEST: 3Gi
    KUBERNETES_MEMORY_LIMIT: 3Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 2Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 2Gi
    CARGO_TARGET_DIR: /tmp/cargo
    SKIP_ONLINE_TESTS: "1"
    REPORT_EXIT_STATUS: "1"
    TEST_PHP_JUNIT: "${CI_PROJECT_DIR}/artifacts/tests/php-tests.xml"
    DD_PROFILING_OUTPUT_PPROF: /tmp/
    XFAIL_LIST: dockerfiles/ci/xfail_tests/${PHP_MAJOR_MINOR}.list
  parallel:
    matrix:
      - PHP_MAJOR_MINOR: *all_profiler_targets
        ARCH: amd64
        FLAVOUR: [nts, zts]
      - PHP_MAJOR_MINOR: *arm64_latest_targets
        ARCH: arm64
        FLAVOUR: [nts, zts]
  script:
    - unset DD_SERVICE; unset DD_ENV
    - command -v switch-php && switch-php "${FLAVOUR}"
    - php -r 'exit((int) ((bool) PHP_ZTS !== (getenv("FLAVOUR") === "zts")));' || { echo "ERROR expected ${FLAVOUR} PHP"; exit 1; }
    - phpize
    - ./configure --disable-ddtrace-tracer --enable-ddtrace-profiling
    - make -j$(nproc)
    - echo "extension=${CI_PROJECT_DIR}/modules/datadog-profiling.so" > /opt/php/${FLAVOUR}/conf.d/profiling.ini
    - php -v
    # Fail loudly if the profiler did not load: otherwise the language tests
    # would run profiler-less and pass, giving a false green.
    - php -r 'exit((int) !extension_loaded("datadog-profiling"));' || { echo 'ERROR datadog-profiling extension is not loaded'; exit 1; }
    - cat "${XFAIL_LIST}" profiling/tests/php-language-xfail.list > /tmp/profiler-php-language-xfail.list
    - "if php -r 'exit(PHP_VERSION_ID < 80400 ? 0 : 1);'; then cat profiling/tests/php-language-xfail-pre84.list >> /tmp/profiler-php-language-xfail.list; fi"
    # Profiler interrupts expose upstream JIT bugs fixed in PHP 8.4.28 / 8.5.13:
    # https://github.com/php/php-src/pull/24610
    # https://github.com/php/php-src/pull/24793
    - |
      if php -r 'exit((version_compare(PHP_VERSION, "8.4.28", "<") || (PHP_VERSION_ID >= 80500 && version_compare(PHP_VERSION, "8.5.13", "<"))) ? 0 : 1);'; then
        echo 'ext/opcache/tests/jit' >> /tmp/profiler-php-language-xfail.list
        # Also exclude JIT-specific PHPTs outside the main JIT test directory.
        (cd /usr/local/src/php && { grep -rlF --include='*.phpt' 'opcache.jit' . || [ "$?" -eq 1 ]; }) >> /tmp/profiler-php-language-xfail.list
        echo 'Skipping all JIT tests in the profiler PHP language suite until PHP 8.4.28 / 8.5.13'
      fi
    - export XFAIL_LIST=/tmp/profiler-php-language-xfail.list
    # Keep version-specific ARM64 failures running as XFAILs.
    - |
      php -r '
      $xfail_list = getenv("CI_PROJECT_DIR") . "/dockerfiles/ci/xfail_tests/"
          . PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION . "-arm64.list";
      if (php_uname("m") === "aarch64" && is_file($xfail_list)) {
          foreach (file($xfail_list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $test) {
              $test = "/usr/local/src/php/" . $test;
              $contents = file_get_contents($test);
              if (!preg_match("/^--XFAIL--\r?$/m", $contents)) {
                  file_put_contents($test, str_replace("--FILE--", "--XFAIL--\nKnown failure listed in " . basename($xfail_list) . "\n--FILE--", $contents));
              }
          }
      }
      '
    - ulimit -c unlimited
    - .gitlab/run_php_language_tests.sh
  after_script:
    - .gitlab/collect-crashes.sh --search /usr/local/src/php
    # Prefix suite names to separate profiler fingerprints from tracer runs and keep test.codeowners stable.
    - |
      if [ -s "${TEST_PHP_JUNIT}" ]; then
        php -n -r '
        $path = $argv[1];
        $xml = file_get_contents($path);
        if ($xml === false) {
            fwrite(STDERR, "WARNING: failed to read $path\n");
            exit(0);
        }
        $updated = preg_replace(
            "/(<testsuite\\b[^>]*\\bname=[\"\\x27])(?!profiling\\.)/",
            "\$1profiling.",
            $xml,
            -1,
            $count
        );
        if ($updated === null) {
            $err = function_exists("preg_last_error_msg") ? preg_last_error_msg() : preg_last_error();
            fwrite(STDERR, "WARNING: failed to prefix testsuite names in $path ($err)\n");
        } elseif ($count > 0) {
            file_put_contents($path, $updated);
        } elseif (preg_match("/<testsuite\\b(?![^>]*\\bname=[\"\\x27]profiling\\.)/", $xml)) {
            fwrite(STDERR, "WARNING: no testsuite names prefixed in $path\n");
        }
        ' -- "${TEST_PHP_JUNIT}"
      fi
    - .gitlab/silent-upload-junit-to-datadog.sh "test.source.file:profiling/"
  artifacts:
    when: always
    paths:
      - artifacts/core-dumps/

"coredump-smoke":
  stage: test
  tags: [ "arch:${ARCH}" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:${IMAGE}
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    GIT_SUBMODULE_STRATEGY: none
  parallel:
    matrix:
      - ARCH: *arch_targets
        IMAGE:
          - php-8.5_bookworm-17
          - php-compile-extension-alpine-8.5-3
          - php-8.5_centos-7-6
  script:
    - if [ -d '/opt/rh/devtoolset-7' ]; then set +eo pipefail; source scl_source enable devtoolset-7; set -eo pipefail; fi
    - if command -v switch-php >/dev/null 2>&1; then switch-php nts 2>/dev/null || switch-php 8.5; fi
    - bash .gitlab/crash-collection-smoke.sh
  artifacts:
    when: always
    expire_in: 1 week
    paths:
      - artifacts/core-dumps/
