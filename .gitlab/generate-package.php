<?php

include "generate-common.php";

const FRANKENPHP_ALPINE_PHP_VERSION = "8.3.12";

$build_platforms = [
    [
        "triplet" => "x86_64-alpine-linux-musl",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-compile-extension-alpine-%s-5",
        "arch" => "amd64",
        "host_os" => "linux-musl",
        "targets" => [
            ".apk.x86_64"
        ],
    ],
    [
      "triplet" => "aarch64-alpine-linux-musl",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-compile-extension-alpine-%s-5",
        "arch" => "arm64",
        "host_os" => "linux-musl",
        "targets" => [
            ".apk.aarch64"
        ],
    ],
    [
        "triplet" => "x86_64-unknown-linux-gnu",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-%s_centos-7-8",
        "arch" => "amd64",
        "host_os" => "linux-gnu",
        "targets" => [
            ".rpm.x86_64",
            ".deb.x86_64",
            ".tar.gz.x86_64",
        ],
    ],
    [
        "triplet" => "aarch64-unknown-linux-gnu",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-%s_centos-7-8",
        "arch" => "arm64",
        "host_os" => "linux-gnu",
        "targets" => [
            ".rpm.arm64",
            ".deb.arm64",
            ".tar.gz.aarch64",
        ],
    ]
];

/**
 * Names of the packaging jobs of a build platform.
 *
 * Each platform is split into one job per native installer format
 * (.rpm/.deb/.tar.gz/.apk, keyed by make target), the combined bundle
 * (dd-library-php-<v>-<arch>-<libc>.tar.gz) and the per-PHP-API bundles; keeping
 * them together overflows the project's max_artifacts_size, and most consumers
 * only need one of them.
 *
 * $kind is "installers", "bundles" (the combined bundle), "per-api bundles" or "all".
 */
function package_extension_jobs(array $platform, string $kind = "all"): array
{
    $jobs = [];
    if ($kind === "all" || $kind === "installers") {
        foreach ($platform['targets'] as $target) {
            // .rpm.x86_64 -> rpm, .tar.gz.aarch64 -> tar.gz, .apk.x86_64 -> apk
            $format = preg_replace('(^\.(.+)\.[^.]+$)', '$1', $target);
            $jobs[$target] = "package extension ($format): [{$platform['arch']}, {$platform['triplet']}]";
        }
    }
    foreach (["bundles", "per-api bundles"] as $job_kind) {
        if ($kind === "all" || $kind === $job_kind) {
            $jobs[] = "package extension ($job_kind): [{$platform['arch']}, {$platform['triplet']}]";
        }
    }
    return $jobs;
}

/**
 * Emits a job script step that runs each listed system-tests scenario in sequence.
 * Every scenario runs even when an earlier one fails; the step then fails, listing the failed scenarios.
 *
 * @param string $scenarios Shell words expanding to the scenario names: a variable reference such as '$TESTSUITE', or literal names.
 */
function system_tests_run_scenarios(string $scenarios): void
{
?>
    - FAILED=""; for S in <?= $scenarios ?>; do echo "=== Running $S ==="; ./run.sh $S || FAILED="$FAILED $S"; done; if [ -n "$FAILED" ]; then echo "Failed scenarios:$FAILED"; exit 1; fi
<?php
}

// Files a PR branch changed since its merge-base with master, listed by generate-templates.
// No list (master, releases, tags, schedules, web/api runs, or a git failure) means every job runs.
$branch_changed_files = array_filter(explode("\n", (string)@file_get_contents(__DIR__ . "/changed-files.txt")));

// Shipping builds keep tracer-release's single codegen unit (#2696).
$pr_branch_build = (string)getenv('CI_COMMIT_TAG') === ''
    && !preg_match('(^(master|ddtrace-.*|release-.*)$)', (string)getenv('CI_COMMIT_BRANCH'));

// A PR branch runs these job families only when it changes one of their paths; master and the rest run them always.
// Generic build inputs (sources, config.m4, shared build scripts) stay out: the always-on compile and test jobs cover them.
$generator_paths = [".gitlab/generate-package.php", ".gitlab/generate-common.php"];
$ssi_test_paths = array_merge($generator_paths, ["libdatadog", "loader/*", ".gitlab/build-loader.sh", ".gitlab/build-sidecar.sh",
    ".gitlab/build-ssi-combined-alpine.sh", "tooling/bin/build-ssi-common", "tooling/bin/build-xlang-lto",
    "tooling/bin/build-ddtrace-php-abi-archive", "tooling/bin/generate-ssi-package.sh", ".gitlab/one-pipeline.locked.yml",
    ".gitlab/prepare-oci-package.sh", "Cargo.lock"]);
$installer_test_paths = array_merge($generator_paths, ["datadog-setup.php", "dockerfiles/verify_packages/*", "tooling/bin/*", ".gitlab/apt-install-ubuntu.sh"]);
$verify_paths = array_merge($installer_test_paths, ["package/*", "dockerfiles/packaging/*", ".gitlab/package-extension.sh", ".gitlab/link-tracing-extension.sh", ".gitlab/build-*.sh", ".gitlab/compile_extension.sh", "config.m4", "Makefile", "compile_rust.sh", "*.sym", "rust-toolchain*"]);

/**
 * Rules making a job manual on a PR branch that changes none of $globs (`*` also matches `/`).
 * Empty without a changed-file list, so the job runs as before.
 *
 * @param string[] $never_if Conditions of the job's own `when: never` rules, kept ahead of the manual one.
 */
function manual_unless_changed(array $globs, array $never_if = []): string
{
    global $branch_changed_files;
    if (!$branch_changed_files) {
        return "";
    }
    foreach ($globs as $glob) {
        if (preg_grep('(^' . str_replace('\*', '.*', preg_quote($glob)) . '$)', $branch_changed_files)) {
            return "";
        }
    }
    $rules = "  rules:\n";
    foreach ($never_if as $condition) {
        $rules .= "    - if: $condition\n      when: never\n";
    }
    return $rules . "    - when: manual\n      allow_failure: true\n";
}

$asan_build_platforms = [
    [
        "triplet" => "x86_64-unknown-linux-gnu",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-%s_bookworm-19",
        "arch" => "amd64",
        "host_os" => "linux-gnu",
    ],
    [
        "triplet" => "aarch64-unknown-linux-gnu",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-%s_bookworm-19",
        "arch" => "arm64",
        "host_os" => "linux-gnu",
    ]
];

$windows_build_platforms = [
    [
        "triplet" => "x86_64-pc-windows-msvc",
        "image_template" => "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-%s_windows-4",
        "arch" => "amd64",
        "host_os" => "windows-msvc",
        "targets" => [
            "dbgsym.tar.gz",
        ],
    ],
];

?>

<?php
function alpine_mimalloc(array $platform): void
{
    if ($platform['host_os'] !== 'linux-musl') {
        return;
    }
?>
    # Installed by dockerfiles/ci/alpine_compile_extension/base.Dockerfile; nodes with a stale cached image fall back to apk.
    - test -f /usr/lib/libmimalloc-insecure.so.2 || apk add -q --no-cache mimalloc2-insecure || exit 75
    - export LD_PRELOAD=/usr/lib/libmimalloc-insecure.so.2
<?php
}
?>
stages:
  - prepare
  - combined
  - tracing
  - packaging
  - benchmarks
  - benchmarks-report
  - gate
  - notify
  - verify
  - shared-pipeline-build # OCI packaging
  - shared-pipeline-test
  - shared-pipeline-publish
  - php-laravel-realworld-parallel
  - php-laravel-realworld-parallel-slo
  - php-symfony-realworld-parallel
  - php-symfony-realworld-parallel-slo
  - php-wordpress-parallel
  - php-wordpress-parallel-slo
  - pre-release
  - release

variables:
  FF_ENABLE_BASH_EXIT_CODE_CHECK: "true"
  FF_USE_NEW_BASH_EVAL_STRATEGY: "true"
  GIT_SUBMODULE_STRATEGY: recursive
  GIT_SUBMODULE_PATHS: libdatadog tests/FeatureFlags/ffe-system-test-data appsec/third_party/libddwaf-rust
  GITHUB_RELEASES_MIRROR: "https://depot-read-api-github-releases.us1.ddbuild.io/internal/mirror/github-releases"
  RELIABILITY_ENV_BRANCH: "master"
  SYSTEM_TESTS_LIBRARY: php
  CARGO_HOME: "${CI_PROJECT_DIR}/.cache/cargo"
<?php if ($pr_branch_build): ?>
  CARGO_PROFILE_TRACER_RELEASE_CODEGEN_UNITS: "16"
<?php endif; ?>

  # One pipeline injection package size ratchet.
  # LIB_INJECTION_IMAGE_MAX_SIZE_BYTES was set to 210M in April as a tightening
  # of the template's 250M default. Since then, real measured size has grown
  # to ~292-306M compressed (per-arch) purely from upstream libdatadog/Rust
  # dependency growth (crashtracker, stats computation, FFE metrics, dynamic
  # multi-config, etc.) -- NOT from combining tracer+profiling into one
  # ddtrace.so (that change actually reduces per-PHP-API-version size, since
  # it eliminates a second, separately-linked copy of the shared Rust runtime).
  # Raised to give headroom over the current measured max; revisit if it
  # keeps climbing.
  OCI_PACKAGE_MAX_SIZE_BYTES: 150_000_000
  LIB_INJECTION_IMAGE_MAX_SIZE_BYTES: 320_000_000

  REPO_NOTIFICATION_CHANNEL: "#guild-dd-php"

include:
  - local: .gitlab/one-pipeline.locked.yml
  - local: .gitlab/benchmarks.yml

# One pipeline job overrides
validate_supported_configurations_v2_local_file:
  needs: []
  extends: .validate_supported_configurations_v2_local_file
  variables:
    LOCAL_JSON_PATH: "metadata/supported-configurations.json"
    BACKFILLED: "true"

update_central_configurations_version_range_v2:
  extends: .update_central_configurations_version_range_v2
  variables:
    LOCAL_REPO_NAME: "dd-trace-php"
    LOCAL_JSON_PATH: "metadata/supported-configurations.json"
    LANGUAGE_NAME: "php"
    MULTIPLE_RELEASE_LINES: "false"

configure_system_tests:
  variables:
    SYSTEM_TESTS_SCENARIOS_GROUPS: "simple_onboarding,simple_onboarding_profiling,simple_onboarding_appsec,lib-injection,lib-injection-profiling,docker-ssi"
    ALLOW_MULTIPLE_CHILD_LEVELS: "false"
<?php if ($_libdatadog_sha !== ''): ?>
  # system-tests generates its own child pipeline, so generate-common.php can't tag it.
  after_script:
    - test -f system_tests_pipeline.yml && cat .gitlab/green-ci-exclude-job.yml >> system_tests_pipeline.yml
<?php endif; ?>
<?php $ssi_test_rules = manual_unless_changed($ssi_test_paths, ['$SKIP_SHARED_PIPELINE == "true"', '$DANGEROUSLY_SKIP_SHARED_PIPELINE_TESTS == "true"']); ?>
<?= $ssi_test_rules ?>
<?php if ($ssi_test_rules): ?>

system_tests:
<?= $ssi_test_rules ?>
<?php endif; ?>

package-oci:
  # Linux only: prepare-oci-package.sh exits at once for other OSes, after downloading both loaders.
  parallel:
    matrix:
      - OS: [ linux ]
        ARCH: [ amd64, arm64 ]
  needs:
<?php
foreach ($arch_targets as $arch) {
?>
    - job: "package loader: [<?= $arch ?>]"
      artifacts: true
<?php
}
?>

# Local override: the shared one-pipeline.yml template only reports the
# final decomposed image size against LIB_INJECTION_IMAGE_MAX_SIZE_BYTES, not
# what's actually inside it. This prints a per-file size breakdown of both
# architectures' decomposed package contents (which the template's own
# script already produces at /scripts/lib-injection/decomposed-{amd64,arm64}/
# contents, before the size check runs) so we can see what's driving the
# size without needing to reproduce the build locally. Runs unconditionally
# (not just on failure) so we always have a trend, not just a snapshot when
# it's already over threshold.
create-multiarch-lib-injection-image:
  after_script:
    - |
      for arch in amd64 arm64; do
        dir="/scripts/lib-injection/decomposed-${arch}/contents"
        if [ -d "$dir" ]; then
          echo "=== ${arch} decomposed package contents (total: $(du -sh "$dir" | cut -f1)) ==="
          find "$dir" -type f -printf '%s\t%p\n' | sort -rn | awk 'BEGIN{FS="\t"} {printf "%10.1f MB  %s\n", $1/1048576, $2}' | head -50
        else
          echo "=== ${arch} decomposed package directory not found at ${dir} ==="
        fi
      done

requirements_json_test:
  rules:
    - when: on_success
  variables:
    REQUIREMENTS_BLOCK_JSON_PATH: "loader/packaging/block_tests.json"
    REQUIREMENTS_ALLOW_JSON_PATH: "loader/packaging/allow_tests.json"

# One-pipeline bookkeeping job: its script is `exit 0`, so skip the clone and the packaging image.
finished:
  image: registry.ddbuild.io/images/mirror/alpine:3.20
  variables:
    GIT_STRATEGY: none


# dd-trace-php release packaging
"prepare code":
  stage: prepare
  image: registry.ddbuild.io/images/mirror/composer:2.10.3@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac
  tags: [ "arch:amd64" ]
  script:
    - ./.gitlab/append-build-id.sh
    - ./.gitlab/resolve-system-tests-ref.sh system-tests.env
    # Installing dependencies with composer
    - |
      export COMPOSER_MEMORY_LIMIT=-1 # disable composer memory limit completely
      .gitlab/run-with-retryable-download.sh composer update --no-interaction || exit $?
    # Compiling dd-tace-php files into single file
    - make generate
    # Showing folder containing generated files
    - ls -al ${CI_PROJECT_DIR:-.}/src/bridge
  artifacts:
    paths:
      - VERSION
      - ./src/bridge/_generated*.php
      - .gitlab/dockerhub-login.sh
      - .gitlab/read-vault-secret.sh
      - .gitlab/silent-upload-junit-to-datadog.sh
      - .gitlab/upload-junit-to-datadog.sh
      - .gitlab/download-file.sh
      - .gitlab/transient-curl-error.sh
    reports:
      dotenv: system-tests.env

<?php
foreach ($build_platforms as $platform) {
    foreach ($profiler_minor_major_targets as $major_minor) {
        $abi_no = $php_versions_to_abi[$major_minor];
        // NTS and ZTS are independent builds, so they run as two parallel jobs.
        foreach (["nts", "zts"] as $flavour) {
?>
"compile combined extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, <?= $flavour ?>]":
  stage: combined
  image: "<?= sprintf($platform['image_template'], $major_minor) ?>"
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    CARGO_BUILD_JOBS: 12
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
  script:
<?php alpine_mimalloc($platform) ?>
<?php if ($platform['host_os'] === 'linux-gnu'): ?>
<?php if ($flavour === 'nts'): ?>
    # CentOS 7 release artifacts use Clang/Rust ThinLTO for NTS and ZTS.
    - switch-php "${PHP_VERSION}"
    - .gitlab/run-with-retryable-download.sh make -s xlang-lto || exit $?
    - mkdir -p "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>"
    - cp "tmp/release-variants/<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>/php-${PHP_VERSION}/nts/combined/ddtrace.so" "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>/ddtrace-${ABI_NO}.so"
    # The PHP debug ABI still uses the regular non-LTO build.
    - .gitlab/run-with-retryable-download.sh .gitlab/build-profiler.sh "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>" "debug" "combined" "ddtrace-${ABI_NO}-debug.so" || exit $?
<?php else: ?>
    - switch-php "${PHP_VERSION}-zts"
    - .gitlab/run-with-retryable-download.sh make -s xlang-lto || exit $?
    - mkdir -p "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>"
    - cp "tmp/release-variants/<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>/php-${PHP_VERSION}/zts/combined/ddtrace.so" "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>/ddtrace-${ABI_NO}-zts.so"
<?php endif; ?>
<?php else: ?>
    # Alpine exposes switch_php as a function; switch-php is only an alias,
    # which the non-interactive runner shell does not expand.
    - source "$BASH_ENV"
    - switch_php "${PHP_VERSION}<?= $flavour === 'zts' ? '-zts' : '' ?>"
    - .gitlab/run-with-retryable-download.sh make -s xlang-lto || exit $?
    - mkdir -p "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>"
    - cp "tmp/release-variants/<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>/php-${PHP_VERSION}/<?= $flavour ?>/combined/ddtrace.so" "extensions_<?= $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64' ?>/ddtrace-${ABI_NO}-alpine<?= $flavour === 'zts' ? '-zts' : '' ?>.so"
<?php endif; ?>
  artifacts:
    paths:
      - "extensions_*"

<?php
        }
    }
}
?>



"pecl build":
  stage: tracing
  image: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-7.4_bookworm-19"
  tags: [ "arch:amd64" ]
  needs: [ "prepare code" ]
  script:
    - make build_pecl_package
    - mkdir -p ./pecl && cp datadog_trace-*.tgz ./pecl
  artifacts:
    paths:
      - pecl

# Package sources, root-vendor dependencies, then build/install/test both PHP ABIs.
"pecl offline vendored build":
  stage: verify
  image: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.4_bookworm-19"
  tags: [ "arch:amd64" ]
  services:
    - !reference [.services, request-replayer]
    - !reference [.services, httpbin-integration]
  needs:
    - job: "pecl build"
      artifacts: true
  variables:
    MAKE_JOBS: 8
    KUBERNETES_CPU_REQUEST: 8
    KUBERNETES_MEMORY_REQUEST: 8Gi
    KUBERNETES_MEMORY_LIMIT: 16Gi
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - sudo apt-get update -qq
    - sudo apt-get install -y --no-install-recommends gcc g++ rpm pigz
  script:
    - switch-php nts
    - HTTPBIN_HOSTNAME=httpbin-integration HTTPBIN_PORT=8080 DATADOG_HAVE_DEV_ENV=1 tooling/bin/pecl-offline-vendored-build ./pecl/datadog_trace-*.tgz
  artifacts:
    when: always
    paths:
      - artifacts/pecl-offline/
    reports:
      junit: artifacts/pecl-offline/*-junit.xml
  after_script:
    # No trailing slash: Datadog resolves no CODEOWNERS owner for "tests/".
    - .gitlab/silent-upload-junit-to-datadog.sh "test.source.file:tests/ext"

<?php
foreach ($build_platforms as $platform) {
    foreach ($php_versions_to_abi as $major_minor => $abi_no) {
        if ($major_minor !== "7.0") {
            continue;
        }
        $image = sprintf($platform['image_template'], $major_minor);
        $suffix = ($platform['triplet'] === "x86_64-alpine-linux-musl" || $platform['triplet'] === "aarch64-alpine-linux-musl") ? "-alpine" : "";
        $arch_dir = $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64';
?>
"compile tracing extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    MAKE_JOBS: 12
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
  script:
<?php alpine_mimalloc($platform) ?>
    # Fix for $BASH_ENV not having a newline at the end of the file
    - echo "" >> "$BASH_ENV"
    - ./.gitlab/build-tracing.sh "<?= $suffix ?>"
  artifacts:
    paths:
      - "extensions_*"
      - "ddtrace_*-fat.ldflags"
      - "ddtrace_*-fat.sym"

<?php foreach (["nts" => "", "zts" => "-zts"] as $flavour => $zts_suffix): ?>
"compile tracing extension LTO: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, <?= $flavour ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    MAKE_JOBS: 12
    CARGO_BUILD_JOBS: 12
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
  script:
<?php alpine_mimalloc($platform) ?>
<?php if ($platform['host_os'] === 'linux-musl'): ?>
    - source "$BASH_ENV"
    - switch_php "${PHP_VERSION}<?= $zts_suffix ?>"
<?php else: ?>
    - switch-php "${PHP_VERSION}<?= $zts_suffix ?>"
<?php endif; ?>
    # PHP 7.0 remains tracer-only in both self-contained and SSI builds.
    - .gitlab/run-with-retryable-download.sh make -s xlang-lto || exit $?
    - mkdir -p "extensions_<?= $arch_dir ?>"
    - cp "tmp/release-variants/<?= $arch_dir ?>/php-${PHP_VERSION}/<?= $flavour ?>/combined/ddtrace.so" "extensions_<?= $arch_dir ?>/ddtrace-${ABI_NO}<?= $suffix ?><?= $zts_suffix ?>.so"
  artifacts:
    paths:
      - "extensions_*"

<?php endforeach; ?>
"compile tracing extension SSI: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
    - job: "compile tracing sidecar: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    MAKE_JOBS: 12
    CARGO_BUILD_JOBS: 12
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
  script:
<?php alpine_mimalloc($platform) ?>
<?php if ($platform['host_os'] === 'linux-musl'): ?>
    - source "$BASH_ENV"
<?php endif; ?>
    # Every SSI common rebuild must match the canonical DSO, including DWARF.
    - export SSI_COMMON_REFERENCE="$PWD/libdatadog_php_<?= $arch_dir ?><?= $suffix ?>.so"
    - mkdir -p "standalone_<?= $arch_dir ?>"
<?php foreach (["nts" => "", "zts" => "-zts"] as $flavour => $zts_suffix): ?>
<?php if ($platform['host_os'] === 'linux-musl'): ?>
    - switch_php "${PHP_VERSION}<?= $zts_suffix ?>"
<?php else: ?>
    - switch-php "${PHP_VERSION}<?= $zts_suffix ?>"
<?php endif; ?>
    - .gitlab/run-with-retryable-download.sh make -s build-ssi-ddtrace || exit $?
    - cp "tmp/release-variants/<?= $arch_dir ?>/php-${PHP_VERSION}/<?= $flavour ?>/ssi/ddtrace.so" "standalone_<?= $arch_dir ?>/ddtrace-${ABI_NO}<?= $suffix ?><?= $zts_suffix ?>.so"
    - rm "tmp/release-variants/<?= $arch_dir ?>/php-${PHP_VERSION}/<?= $flavour ?>/ssi/libdatadog_php.so"
<?php endforeach; ?>
  artifacts:
    when: always
    paths:
      - "standalone_*"
      # Retain the candidate common DSO if its identity check failed.
      - "tmp/release-variants/**/ssi/libdatadog_php.so"


<?php
    }
}
?>

<?php foreach ($arch_targets as $arch): ?>
"aggregate tracing extension: [<?= $arch ?>]":
  stage: tracing
  image: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-7.4_bookworm-19"
  tags: [ "arch:amd64" ]
  script: ls ./
  variables:
    GIT_STRATEGY: none
  needs:
<?php
    foreach ($build_platforms as $platform):
        if ($platform["arch"] == $arch):
?>
    - job: "link tracing extension: [<?= $arch ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
<?php
        endif;
    endforeach;
?>
  artifacts:
    paths:
      # Its only consumer, package loader, reads only the standalone builds (generate-ssi-package.sh).
      - "standalone_*"
<?php
endforeach;
?>

<?php
foreach ($build_platforms as $platform) {
    $image = sprintf($platform['image_template'], "8.1");
    $suffix = ($platform['triplet'] === "x86_64-alpine-linux-musl" || $platform['triplet'] === "aarch64-alpine-linux-musl") ? "-alpine" : "";
?>
"compile tracing sidecar: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    HOST_OS: "<?= $platform['host_os'] ?>"
<?php if ($platform['host_os'] === "linux-gnu"): ?>
    CC: clang
    CXX: clang++
    CARGO_TARGET_<?= strtoupper(str_replace('-', '_', $platform['triplet'])) ?>_LINKER: clang
<?php endif; ?>
    CARGO_BUILD_JOBS: 16
    KUBERNETES_CPU_REQUEST: 16
    KUBERNETES_MEMORY_REQUEST: 5Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
  script:
<?php alpine_mimalloc($platform) ?>
    - echo "" >> "$BASH_ENV"
    - ./.gitlab/build-sidecar.sh "<?= $suffix ?>"
  artifacts:
    paths:
      - "libdatadog_php_*.*"
<?php
}
?>


<?php
foreach ($build_platforms as $platform) {
    foreach ($profiler_minor_major_targets as $major_minor) {
        $abi_no = $php_versions_to_abi[$major_minor];
        $image = sprintf($platform['image_template'], $major_minor);
        $arch_dir = $platform['arch'] === 'amd64' ? 'x86_64' : 'aarch64';
        $suffix = $platform['host_os'] === 'linux-musl' ? '-alpine' : '';
?>
"compile SSI combined extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
    - job: "compile tracing sidecar: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    ARCH: "<?= $platform['arch'] ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    HOST_OS: "<?= $platform['host_os'] ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    CARGO_BUILD_JOBS: 12
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 5Gi
    KUBERNETES_MEMORY_LIMIT: 10Gi
  script:
<?php alpine_mimalloc($platform) ?>
    - echo "" >> "$BASH_ENV"
    - mkdir -p "ssi_<?= $arch_dir ?>"
    - export SSI_COMMON_REFERENCE="$PWD/libdatadog_php_<?= $arch_dir . $suffix ?>.so"
<?php if ($platform['host_os'] === 'linux-gnu'): ?>
    - switch-php "${PHP_VERSION}"
    - .gitlab/run-with-retryable-download.sh ./tooling/bin/build-xlang-lto ssi-combined "$PWD/ssi_<?= $arch_dir ?>" || exit $?
    - mv "ssi_<?= $arch_dir ?>/ddtrace.so" "ssi_<?= $arch_dir ?>/ddtrace-${ABI_NO}.so"
    - switch-php "${PHP_VERSION}-zts"
    - .gitlab/run-with-retryable-download.sh ./tooling/bin/build-xlang-lto ssi-combined "$PWD/ssi_<?= $arch_dir ?>" || exit $?
    - mv "ssi_<?= $arch_dir ?>/ddtrace.so" "ssi_<?= $arch_dir ?>/ddtrace-${ABI_NO}-zts.so"
<?php else: ?>
    - .gitlab/run-with-retryable-download.sh ./.gitlab/build-ssi-combined-alpine.sh "ssi_<?= $arch_dir ?>" "${ABI_NO}" || exit $?
<?php endif; ?>
    # The shared DSO is packaged from the single sidecar job, not each PHP job.
    - rm "ssi_<?= $arch_dir ?>/libdatadog_php.so"
  artifacts:
    when: always
    paths:
      - "ssi_*"
<?php
    }
}
?>

<?php foreach ($arch_targets as $arch): ?>
"aggregate SSI combined extension: [<?= $arch ?>]":
  stage: tracing
  image: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-7.4_bookworm-19"
  tags: [ "arch:amd64" ]
  variables:
    GIT_STRATEGY: none
  script: ls ssi_*
  needs:
<?php
    foreach ($build_platforms as $platform):
        if ($platform['arch'] !== $arch) continue;
        foreach ($profiler_minor_major_targets as $major_minor):
?>
    - job: "compile SSI combined extension: [<?= $major_minor ?>, <?= $arch ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
<?php
        endforeach;
    endforeach;
?>
  artifacts:
    paths:
      - "ssi_*"
<?php endforeach; ?>

<?php
foreach ($build_platforms as $platform) {
    $image = sprintf($platform['image_template'], "8.1");
    $suffix = ($platform['triplet'] === "x86_64-alpine-linux-musl" || $platform['triplet'] === "aarch64-alpine-linux-musl") ? "-alpine" : "";
?>
"link tracing extension: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":

  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "compile tracing sidecar: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
    - job: "compile tracing extension: [7.0, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
    - job: "compile tracing extension LTO: [7.0, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, nts]"
      artifacts: true
    - job: "compile tracing extension LTO: [7.0, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, zts]"
      artifacts: true
<?php
foreach ($profiler_minor_major_targets as $major_minor) {
?>
    - job: "compile combined extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, nts]"
      artifacts: true
    - job: "compile combined extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, zts]"
      artifacts: true
<?php
}
?>
  variables:
    IMAGE: "<?= $image ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 8Gi
    KUBERNETES_MEMORY_LIMIT: 16Gi
  script:
    # Fix for $BASH_ENV not having a newline at the end of the file
    - echo "" >> "$BASH_ENV"
    - ./.gitlab/link-tracing-extension.sh "<?= $suffix ?>"
  artifacts:
    paths:
      - "extensions_*"
      - "standalone_*"
      - "ddtrace_*.ldflags"
<?php
}
?>

<?php
foreach ($asan_build_platforms as $platform) {
    foreach ($asan_minor_major_targets as $major_minor) {
        $abi_no = $php_versions_to_abi[$major_minor];
        $image = sprintf($platform['image_template'], $major_minor);
?>
"compile tracing extension asan: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    ARCH: "<?= $platform['arch'] ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    MAKE_JOBS: 12
    KUBERNETES_CPU_REQUEST: 12
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
  script: ./.gitlab/build-tracing-asan.sh
  artifacts:
    paths:
      - "extensions_*"
<?php
    }
}
?>

<?php
foreach ($windows_build_platforms as $platform) {
    foreach ($windows_minor_major_targets as $major_minor) {
        $abi_no = $php_versions_to_abi[$major_minor];
        $image = sprintf($platform['image_template'], $major_minor);
?>
"compile extension windows: [<?= $major_minor ?>]":
  stage: tracing
  tags: [ "windows-v2:2019"]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    ABI_NO: "<?= $abi_no ?>"
    PHP_VERSION: "<?= $major_minor ?>"
    GIT_STRATEGY: none
    CONTAINER_NAME: ${CI_JOB_NAME_SLUG}-${CI_JOB_ID}
  script: |
<?php windows_git_setup() ?>

    mkdir extensions_x86_64
    mkdir extensions_x86_64_debugsymbols

    # Start the container
    docker run --env GITLAB_CI=$env:GITLAB_CI -v ${pwd}:C:\Users\ContainerAdministrator\app -d --name ${CONTAINER_NAME} ${IMAGE} ping -t localhost
    if ($LASTEXITCODE -ne 0) { Write-Host "docker run failed (exit $LASTEXITCODE); exiting 75 so GitLab retries"; exit 75 }

    # Build nts (fail fast on any step); capture combined output for failure classification.
    # ErrorActionPreference=Continue so the build's native stderr (e.g. cargo warnings) is not
    # turned into a terminating NativeCommandError by the 2>&1 capture under GitLab's default Stop.
    $ErrorActionPreference = 'Continue'
    docker exec ${CONTAINER_NAME} powershell.exe -Command "`$ErrorActionPreference='Stop'; `$PSNativeCommandUseErrorActionPreference=`$true; cd app; switch-php nts; & 'C:\\php\\SDK\\phpize.bat'; if (`$LASTEXITCODE -ne 0) { exit `$LASTEXITCODE }; .\\configure.bat --enable-debug-pack; if (`$LASTEXITCODE -ne 0) { exit `$LASTEXITCODE }; nmake; if (`$LASTEXITCODE -ne 0) { exit `$LASTEXITCODE }; Move-Item x64\\Release\\php_ddtrace.dll extensions_x86_64\\php_ddtrace-${ABI_NO}.dll -ErrorAction Stop; Move-Item x64\\Release\\php_ddtrace.pdb extensions_x86_64_debugsymbols\\php_ddtrace-${ABI_NO}.pdb -ErrorAction Stop" 2>&1 | Tee-Object -FilePath nts-build.log
    $ntsCode = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'
    # Only transient network failures (e.g. crates.io DNS) get exit 75 for GitLab auto-retry; real compile breaks keep their native code and fail fast.
    if ($ntsCode -ne 0) { if (Select-String -Path nts-build.log -Pattern 'Could not resolve host','spurious network error','failed to download','could not download file' -Quiet) { Write-Host "Transient network failure during nts build; exiting 75 so GitLab auto-retries (see default retry.exit_codes in generate-common.php)"; exit 75 } else { exit $ntsCode } }

    # Reuse the common/tracer Cargo build (fail if move fails)
    docker exec ${CONTAINER_NAME} powershell.exe -Command "`$ErrorActionPreference='Stop'; `$PSNativeCommandUseErrorActionPreference=`$true; New-Item -ItemType Directory -Force -Path 'app\\x64\\Release_TS' | Out-Null; Move-Item 'app\\x64\\Release\\target-common' 'app\\x64\\Release_TS\\target-common' -ErrorAction Stop"
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }  # local file move, not network — fail fast (no retry)

    # Build zts (fail fast on any step); capture combined output for failure classification.
    # ErrorActionPreference=Continue so the build's native stderr (e.g. cargo warnings) is not
    # turned into a terminating NativeCommandError by the 2>&1 capture under GitLab's default Stop.
    $ErrorActionPreference = 'Continue'
    docker exec ${CONTAINER_NAME} powershell.exe -Command "`$ErrorActionPreference='Stop'; `$PSNativeCommandUseErrorActionPreference=`$true; cd app; switch-php zts; & 'C:\\php\\SDK\\phpize.bat'; if (`$LASTEXITCODE -ne 0) { exit `$LASTEXITCODE }; .\\configure.bat --enable-debug-pack; if (`$LASTEXITCODE -ne 0) { exit `$LASTEXITCODE }; nmake; if (`$LASTEXITCODE -ne 0) { exit `$LASTEXITCODE }; Move-Item x64\\Release_TS\\php_ddtrace.dll extensions_x86_64\\php_ddtrace-${ABI_NO}-zts.dll -ErrorAction Stop; Move-Item x64\\Release_TS\\php_ddtrace.pdb extensions_x86_64_debugsymbols\\php_ddtrace-${ABI_NO}-zts.pdb -ErrorAction Stop" 2>&1 | Tee-Object -FilePath zts-build.log
    $ztsCode = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'
    # Only transient network failures (e.g. crates.io DNS) get exit 75 for GitLab auto-retry; real compile breaks keep their native code and fail fast.
    if ($ztsCode -ne 0) { if (Select-String -Path zts-build.log -Pattern 'Could not resolve host','spurious network error','failed to download','could not download file' -Quiet) { Write-Host "Transient network failure during zts build; exiting 75 so GitLab auto-retries (see default retry.exit_codes in generate-common.php)"; exit 75 } else { exit $ztsCode } }

    # Try to stop the container, don't care if we fail
    try { docker stop -t 5 ${CONTAINER_NAME} } catch { }
  artifacts:
    paths:
      - "extensions_x86_64"
      - "./extensions_x86_64_debugsymbols"
<?php
    }
}
?>

<?php
foreach ($build_platforms as $platform) {
    $image = sprintf($platform['image_template'], "8.3");
?>
"compile loader: [<?= $platform['host_os'] ?>, <?= $platform['arch'] ?>]":
  stage: tracing
  image: $IMAGE
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "prepare code"
      artifacts: true
  variables:
    IMAGE: "<?= $image ?>"
    ARCH: "<?= $platform['arch'] ?>"
    HOST_OS: "<?= $platform['host_os'] ?>"
    MAKE_JOBS: 2
  script:
    # Fix for $BASH_ENV not having a newline at the end of the file
    - echo "" >> "$BASH_ENV"
    - ./.gitlab/build-loader.sh
  artifacts:
    paths:
      - "dd_library_loader-*.so"
<?php
}
?>

.package_extension_base:
  stage: packaging
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php_fpm_packaging-5
  tags: [ "arch:amd64" ]
  after_script:
    - |
      if [ -d packages ]; then
        echo "Package artifact total size:"
        du -sh packages
        echo "Package artifact files, sorted by size:"
        find packages -type f -exec du -h {} + | sort -h
      fi
      echo "Extension input total sizes:"
      du -sh extensions_*
      echo "Extension input files, sorted by size:"
      find extensions_* -type f -exec du -h {} + | sort -h
  artifacts:
    paths:
      - "packages/"

<?php
// needs: of a platform's "package extension" jobs. Native installers (FPM_FILES) hold only the
// linked tracer; $bundle_inputs adds the combined extensions the bundles need.
$package_extension_needs = function (array $platform, bool $bundle_inputs = true) use ($profiler_minor_major_targets) {
?>
  needs:
    - job: "prepare code"
      artifacts: true

    # Link tracing extension
    - job: "link tracing extension: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true

    # Compile tracing sidecar: linked into the tracer already, no packaging step reads it
    - job: "compile tracing sidecar: [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: false

<?php
    if (!$bundle_inputs) {
        return;
    }
    foreach ($profiler_minor_major_targets as $major_minor) {
?>
    # Combined tracer+profiling+AppSec extension
    - job: "compile combined extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, nts]"
      artifacts: true
    - job: "compile combined extension: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>, zts]"
      artifacts: true
<?php
    }
};

foreach ($build_platforms as $platform) {
    // Each native installer (.rpm/.deb/.tar.gz or .apk) and bundle kind gets its own job (the
    // steps share no state), so consumers download only the file they install.
    foreach (package_extension_jobs($platform, "installers") as $target => $job) {
?>
"<?= $job ?>":
  extends: .package_extension_base
  variables:
    ARCH: "<?= $platform['arch'] ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
  script:
    - make -j 4 <?= $target ?>

    - mv build/packages/ packages/
<?php
        $package_extension_needs($platform, false);
    }
?>

<?php
    foreach (["bundles" => "combined", "per-api bundles" => "per-api"] as $job_kind => $bundles) {
?>
"package extension (<?= $job_kind ?>): [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]":
  extends: .package_extension_base
  variables:
    ARCH: "<?= $platform['arch'] ?>"
    TRIPLET: "<?= $platform['triplet'] ?>"
    DDTRACE_MAKE_BUNDLES: "<?= $bundles ?>"
  script:
    - ./tooling/bin/generate-final-artifact.sh $(<VERSION) "build/packages" "${CI_PROJECT_DIR}"
    - mv build/packages/ packages/
<?php
        $package_extension_needs($platform);
    }
}
?>

"package extension windows":
  extends: .package_extension_base
  variables:
    TRIPLET: "x86_64-pc-windows-msvc"
  script:
    - make -j 4 <?= implode(' ', $windows_build_platforms[0]['targets']), "\n" ?>
    - ./tooling/bin/generate-final-artifact.sh $(<VERSION) "build/packages" "${CI_PROJECT_DIR}"
    - mv build/packages/ packages/
  needs:
    - job: "prepare code"
      artifacts: true
<?php
foreach ($windows_minor_major_targets as $major_minor) {
?>
    - job: "compile extension windows: [<?= $major_minor ?>]"
      artifacts: true
<?php
}
?>

<?php foreach ($asan_build_platforms as $platform): ?>
# Only the combined bundle, one job per arch: its sole consumer (randomized tests) installs nothing else.
"package extension asan: [<?= $platform['arch'] ?>]":
  extends: .package_extension_base
  script:
    - ./tooling/bin/generate-final-artifact.sh $(<VERSION) "build/packages" "${CI_PROJECT_DIR}"
    - mv build/packages/ packages/
  needs:
    - job: "prepare code"
      artifacts: true
<?php foreach ($asan_minor_major_targets as $major_minor): ?>
    - job: "compile tracing extension asan: [<?= $major_minor ?>, <?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
<?php endforeach; ?>
  variables:
    DDTRACE_MAKE_PACKAGES_ASAN: 1
    TRIPLET: "<?= $platform['triplet'] ?>"
    DDTRACE_MAKE_BUNDLES: "combined"

<?php endforeach; ?>

<?php foreach ($arch_targets as $arch): ?>
"package loader: [<?= $arch ?>]":
  extends: .package_extension_base
  variables:
    ARCHITECTURE: "<?= ($arch == 'amd64') ? 'x86_64' : 'aarch64' ?>"
  script:
    - mkdir -p build/packages tmp/
    - ./tooling/bin/generate-ssi-package.sh $(<VERSION) "build/packages"
    - mv build/packages/ packages/
  needs:
    - job: "prepare code"
      artifacts: true
    - job: "compile loader: [linux-gnu, <?= $arch ?>]"
      artifacts: true
    - job: "compile loader: [linux-musl, <?= $arch ?>]"
      artifacts: true
    - job: "aggregate SSI combined extension: [<?= $arch ?>]"
      artifacts: true
<?php
    foreach ($build_platforms as $platform):
        if ($platform["arch"] == $arch):
?>
    # PHP 7.0 still uses the split SSI extension (tracer and AppSec only).
    - job: "compile tracing extension SSI: [7.0, <?= $arch ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
    - job: "compile tracing sidecar: [<?= $arch ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
<?php
        endif;
    endforeach;
endforeach;
?>

"datadog-setup.php":
  stage: packaging
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php_fpm_packaging-5
  tags: [ "arch:amd64" ]
  script:
    - mkdir -p "build/packages"
    - make "build/packages/datadog-setup.php"
    - mv "build/packages/" "packages/"
    - mkdir -p ci-ca-bundle && cp /etc/ssl/certs/ca-certificates.crt ci-ca-bundle/
  needs:
    - job: "prepare code"
      artifacts: true
  artifacts:
    paths:
      - "packages/datadog-setup.php"
      - "ci-ca-bundle/ca-certificates.crt"

# Loading compatibility consumes ordinary release artifacts, not correctness
# builds with test-only functions that can collide before MINIT.
"profiler product-loading":
  stage: verify
  tags: [ "arch:amd64" ]
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-${PHP_MAJOR_MINOR}_bookworm-19
  needs:
    - job: "compile combined extension: [8.5, amd64, x86_64-unknown-linux-gnu, nts]"
      artifacts: true
    - job: "compile combined extension: [8.5, amd64, x86_64-unknown-linux-gnu, zts]"
      artifacts: true
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    PHP_MAJOR_MINOR: "8.5"
    KUBERNETES_CPU_REQUEST: 5
    KUBERNETES_CPU_LIMIT: 5
    KUBERNETES_MEMORY_REQUEST: 6Gi
    KUBERNETES_MEMORY_LIMIT: 6Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 2Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 2Gi
    CARGO_HOME: "${CI_PROJECT_DIR}/.cache/product-loading-cargo"
    CARGO_TARGET_DIR: "${CI_PROJECT_DIR}/tmp/product-loading-cargo"
    REPORT_EXIT_STATUS: "1"
    DD_PROFILING_ENABLED: "false"
    DD_PROFILING_LOG_LEVEL: "off"
    DD_TRACE_ENABLED: "false"
    DD_INSTRUMENTATION_TELEMETRY_ENABLED: "false"
    DD_REMOTE_CONFIG_ENABLED: "false"
  cache:
    key:
      prefix: "profiler-product-loading-${PHP_MAJOR_MINOR}-${FLAVOUR}"
      files:
        - Cargo.lock
        - rust-toolchain.toml
    paths:
      - .cache/product-loading-cargo/registry/index/
      - .cache/product-loading-cargo/registry/cache/
      - tmp/product-loading-cargo/
  parallel:
    matrix:
      - FLAVOUR: [nts, zts]
  before_script:
<?php unset_dd_runner_env_vars(); ?>
  script:
    - switch-php "${FLAVOUR}"
    - ulimit -c unlimited
    # Reuse combined NTS/ZTS artifacts from the release build. Only build the
    # standalone comparison product here, without extra profiler features.
    - make compile_profiler PROFILER_BUILD_SUFFIX=product_standalone PROFILER_FEATURES=
    - |
      export TEST_PHP_EXECUTABLE="$(command -v php)"
      php_api="$(php -n -i | awk '/^PHP API => / {print $4}')"
      suffix=
      if [ "${FLAVOUR}" = "zts" ]; then suffix=-zts; fi
      export DDTRACE_TEST_TRACER_EXTENSION="${CI_PROJECT_DIR}/extensions_x86_64/ddtrace-${php_api}${suffix}.so"
      export DDTRACE_TEST_PROFILER_EXTENSION="${CI_PROJECT_DIR}/tmp/build_product_standalone/modules/datadog-profiling.so"
      # Ensure both artifacts load alone, without test-only profiler functions.
      for extension in "${DDTRACE_TEST_TRACER_EXTENSION}" "${DDTRACE_TEST_PROFILER_EXTENSION}"; do
        php -n -d "extension=${extension}" -r '
          if (ini_get("datadog.profiling.enabled") === false
              || function_exists("Datadog\\Profiling\\trigger_time_sample")
              || function_exists("Datadog\\Profiling\\run_on_native_thread")) {
              exit(1);
          }
        '
      done
      mkdir -p "${CI_PROJECT_DIR}/artifacts/product-loading"
      TEST_PHP_JUNIT="${CI_PROJECT_DIR}/artifacts/product-loading/conflicts-${FLAVOUR}.xml" \
        php "$(php-config --prefix)/lib/php/build/run-tests.php" -q --show-diff \
          profiling/tests/phpt/standalone_conflict_ddtrace_first.phpt \
          profiling/tests/phpt/standalone_conflict_profiler_first.phpt
  after_script:
    - .gitlab/collect-crashes.sh
  artifacts:
    when: always
    reports:
      junit: artifacts/product-loading/*.xml
    paths:
      - artifacts/core-dumps/
      - artifacts/product-loading/
      - profiling/tests/phpt/standalone_conflict_*.out
      - profiling/tests/phpt/standalone_conflict_*.diff
      - profiling/tests/phpt/standalone_conflict_*.log

"x-profiling phpt tests on Alpine":
  stage: verify
  image: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-compile-extension-alpine-${PHP_VERSION}-5"
  tags: [ "arch:amd64" ]
  parallel:
    matrix:
      - PHP_VERSION: <?= json_encode($profiler_minor_major_targets), "\n" ?>
  needs:
    - job: "package extension (bundles): [amd64, x86_64-alpine-linux-musl]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
  before_script:
    - php -r 'exit((int) PHP_ZTS);' || { echo 'ERROR expected NTS PHP'; exit 1; }
    - installable_bundle=$(find packages -maxdepth 1 -name 'dd-library-php-*-x86_64-linux-musl.tar.gz')
    - php datadog-setup.php --file "${installable_bundle}" --php-bin php --enable-profiling
    - phpize # run phpize just to get run-tests.php
  script:
    - ulimit -c unlimited
    # run-tests.php is parallel by default since PHP 8.6; keep these tests serial (-j exists since 7.4)
    - php run-tests.php $(php -n -r 'echo PHP_VERSION_ID >= 70400 ? "-j1":"";') -p $(which php) -d datadog.remote_config_enabled=false --show-diff -g "FAIL,XFAIL,BORK,WARN,LEAK,XLEAK,SKIP" tests/ext/profiling
  after_script:
    - .gitlab/collect-crashes.sh
  artifacts:
    when: always
    paths:
      - artifacts/core-dumps/

<?php foreach ($build_platforms as $platform): ?>
<?php if ($platform['host_os'] !== 'linux-gnu') continue; ?>
# glibc actually unloads extensions at shutdown, exposing dangling profiler
# pthread destructors that musl's no-op dlclose cannot catch (issue #4349).
"frankenphp profiler shutdown: [<?= $platform['arch'] ?>]":
  stage: verify
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.5_bookworm-19
  tags: [ "arch:<?= $platform['arch'] ?>" ]
  needs:
    - job: "package extension (per-api bundles): [<?= $platform['arch'] ?>, <?= $platform['triplet'] ?>]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
  variables:
    GIT_SUBMODULE_STRATEGY: none
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_CPU_LIMIT: 2
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    FRANKENPHP_VERSION: v1.13.1
    GOPROXY: "https://depot-read-api-go.us1.ddbuild.io/magicmirror/magicmirror/@current/"
    GOPRIVATE: ""
    GONOPROXY: "none"
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - switch-php zts
    - php -r 'exit((int) !PHP_ZTS);' || { echo 'ERROR expected ZTS PHP'; exit 1; }
    - unset HTTP_PROXY HTTPS_PROXY http_proxy https_proxy ALL_PROXY all_proxy
    - tooling/bin/install-frankenphp.sh || exit $?
    - sudo php packages/datadog-setup.php --php-bin php --enable-profiling --enable-appsec --file packages/dd-library-php-*-$(uname -m)-linux-gnu-<?= $php_versions_to_abi['8.5'] ?>-zts.tar.gz
    - "php --ri ddtrace | grep 'Profiling Enabled'"
  script:
    - ulimit -c unlimited
    - GOTRACEBACK=crash bash profiling/tests/frankenphp/shutdown.sh artifacts/frankenphp
  after_script:
    - .gitlab/collect-crashes.sh --fallback-exe "$(command -v frankenphp 2>/dev/null || true)"
  artifacts:
    paths:
      - artifacts/core-dumps/
      - artifacts/frankenphp/
    when: always

<?php endforeach; ?>

# The tracer pipeline only runs the FrankenPHP suite on amd64/glibc. musl differs in ways that bite specifically here - see issue #4163, where the SIGTERM handler's clone() is rejected outright by musl and FrankenPHP consequently never shuts down.
# Thus we so run the same suite once against the official FrankenPHP image on arm64/Alpine.
"frankenphp test on arm64 alpine":
  stage: verify
  image: registry.ddbuild.io/images/mirror/dunglas/frankenphp:php<?= FRANKENPHP_ALPINE_PHP_VERSION ?>-alpine
  tags: [ "arch:arm64" ]
  needs:
    - job: "package extension (bundles): [arm64, aarch64-alpine-linux-musl]"
      artifacts: true
    - job: "prepare code"
      artifacts: true
  services:
    - !reference [.services, test-agent]
    - !reference [.services, request-replayer]
    - !reference [.services, httpbin-integration]
  variables:
    KUBERNETES_CPU_REQUEST: 2 # one for PHP and one for the webserver
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    COMPOSER_PROCESS_TIMEOUT: 0
    DD_TRACE_ASSUME_COMPILED: "1"
    DD_AGENT_HOST: test-agent
    DD_TRACE_AGENT_PORT: 9126
    HTTPBIN_HOSTNAME: httpbin-integration
    HTTPBIN_PORT: 8080
    WAIT_FOR: test-agent:9126
  before_script:
<?php unset_dd_runner_env_vars() ?>
    # coreutils/findutils/grep: the Makefile and the artifact-collection scripts rely on GNU flags
    # that BusyBox does not implement. Deliberately not apk's `composer`: that pulls in Alpine's
    # own php83, and composer would then resolve the test requirements against that PHP instead of
    # the image's ZTS build (which is the one under test).
    - apk add --no-cache bash coreutils curl findutils git grep libgcc make || exit 75
    # The only two the official image lacks out of what composer.json and tests/composer.json ask
    # for (zip for the root install, sockets for tests/).
    - install-php-extensions sockets zip || exit 75
    - .gitlab/download-file.sh https://getcomposer.org/installer /tmp/composer-setup.php
    - php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
    - git config --global --add safe.directory "${CI_PROJECT_DIR}"
    - git config --global --add safe.directory "${CI_PROJECT_DIR}/*"
    - mkdir -p tmp/build_extension/modules artifacts
    - tar -xzf packages/dd-library-php-*-aarch64-linux-musl.tar.gz
    - php_api=$(php -i | awk '/^PHP[ \t]+API[ \t]+=>/ { print $NF }')
    - cp "dd-library-php/trace/ext/${php_api}/ddtrace-zts.so" tmp/build_extension/modules/ddtrace.so
    - COMPOSER_MEMORY_LIMIT=-1 .gitlab/run-with-retryable-download.sh composer update --no-interaction || exit $?
    - .gitlab/run-with-retryable-download.sh make composer_tests_update || exit $?
    - .gitlab/wait-for-service-ready.sh
  script:
    # The Fabric proxy changes network failure semantics in integration tests.
    - unset HTTP_PROXY HTTPS_PROXY http_proxy https_proxy ALL_PROXY all_proxy
    - DD_TRACE_AGENT_TIMEOUT=1000 make test_integrations_frankenphp PHPUNIT_JUNIT="artifacts/tests/results.xml"
  after_script:
    - .gitlab/collect_artifacts.sh .
    - find tests -type f \( -name 'frankenphp_error.log' -o -name 'phpunit_error.log' \) -exec cp --parents '{}' artifacts \;
  artifacts:
    paths:
      - "artifacts/"
    when: "always"

.randomized_tests:
  stage: verify
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble # TODO: use a proper docker image with make, php and git pre-installed
  variables:
    KUBERNETES_CPU_REQUEST: 7
    KUBERNETES_MEMORY_REQUEST: 30Gi
    KUBERNETES_MEMORY_LIMIT: 40Gi
    RUST_BACKTRACE: 1
    DOCKER_COMPOSE_DOWNLOAD_NAME: docker-compose-linux-x86_64
  before_script:
<?php dockerhub_login() ?>
    - .gitlab/apt-install-ubuntu.sh php-cli make || exit $?
    - .gitlab/download-file.sh "${GITHUB_RELEASES_MIRROR}/docker/compose/releases/download/v2.36.0/${DOCKER_COMPOSE_DOWNLOAD_NAME}" /usr/local/bin/docker-compose
    - chmod +x /usr/local/bin/docker-compose
    - mv packages/* .
    - docker network create randomized_tests_baseservices
    - make -C tests/randomized library.local # Copy tracer package
    - make -C tests/randomized generate PLATFORMS=$RANDOMIZED_RESTRICT_PLATFORMS NUMBER_OF_SCENARIOS=4
  script:
    - make -C tests/randomized test CONCURRENT_JOBS=2 DURATION=1m30s # Execute
  after_script:
  # - sudo chown -R circleci:circleci tests/randomized/.tmp.scenarios/.results
    - make -C tests/randomized analyze
  artifacts:
    paths:
      - tests/randomized/.tmp.scenarios/.results


<?php foreach (range(1, 5) as $i): ?>
"randomized tests: [amd64, no-asan, <?= $i ?>]":
  extends: .randomized_tests
  tags: [ "docker-in-docker:amd64" ]
  variables:
    RANDOMIZED_RESTRICT_PLATFORMS: centos7
  needs:
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true

<?php endforeach; ?>

<?php foreach (range(1, 5) as $i): ?>
"randomized tests: [amd64, asan, <?= $i ?>]":
  extends: .randomized_tests
  tags: [ "docker-in-docker:amd64" ]
  variables:
    RANDOMIZED_RESTRICT_PLATFORMS: buster
  needs:
    - job: "package extension asan: [amd64]"
      artifacts: true

<?php endforeach; ?>

<?php foreach (range(1, 5) as $i): ?>

# Skip until docker-in-docker:arm64 runner is available
# "randomized tests: [arm64, no-asan, <?= $i ?>]":
#   extends: .randomized_tests
#   tags: [ "docker-in-docker:arm64" ]
#   variables:
#     DOCKER_COMPOSE_DOWNLOAD_NAME: docker-compose-linux-aarch64
#     RANDOMIZED_RESTRICT_PLATFORMS: centos7
#   needs:
#     - job: "package extension (bundles): [arm64, aarch64-unknown-linux-gnu]"
#       artifacts: true
<?php endforeach; ?>

<?php foreach (range(1, 5) as $i): ?>

# Skip until docker-in-docker:arm64 runner is available
# "randomized tests: [arm64, asan, <?= $i ?>]":
#   extends: .randomized_tests
#   tags: [ "docker-in-docker:arm64" ]
#   variables:
#     DOCKER_COMPOSE_DOWNLOAD_NAME: docker-compose-linux-aarch64
#     RANDOMIZED_RESTRICT_PLATFORMS: buster
#   needs:
#     - job: "package extension asan: [arm64]"
#       artifacts: true
<?php endforeach; ?>

"installer tests":
  stage: verify
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: [ "docker-in-docker:amd64" ]
<?= manual_unless_changed($installer_test_paths) ?>
  needs:
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: "package extension (bundles): [arm64, aarch64-unknown-linux-gnu]"
      artifacts: true
    # datadog-setup.php fetches a per-PHP-API bundle when it targets one PHP; the containers run on this amd64 host.
    - job: "package extension (per-api bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: "package extension (bundles): [amd64, x86_64-alpine-linux-musl]"
      artifacts: true
    - job: "package extension (bundles): [arm64, aarch64-alpine-linux-musl]"
      artifacts: true
    - job: "package extension (per-api bundles): [amd64, x86_64-alpine-linux-musl]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
  variables:
    INSTALLER_ARTIFACT_SERVER: installer-artifacts
    INSTALLER_DOCKER_NETWORK: installer-tests
    INSTALLER_REPOSITORY_URL: http://installer-artifacts
    # Expand the DinD loopback volume to avoid running out of disk space.
    DOCKER_LOOPBACK_SIZE: 50G
    KUBERNETES_CPU_REQUEST: 8
    KUBERNETES_MEMORY_REQUEST: 8Gi
    KUBERNETES_MEMORY_LIMIT: 16Gi
    RUST_BACKTRACE: 1
  before_script:
<?php dockerhub_login() ?>
    - .gitlab/apt-install-ubuntu.sh make || exit $?
    - mkdir build
    - mv packages build
    - |
      set -- build/packages/dd-library-php-*-x86_64-linux-gnu.tar.gz
      if [ "$#" -ne 1 ] || [ ! -f "$1" ]; then
        echo "Expected exactly one full x86_64 GNU bundle, found: $*"
        exit 1
      fi
      version=${1#build/packages/dd-library-php-}
      version=${version%-x86_64-linux-gnu.tar.gz}
      printf '%s\n' "$version" > VERSION
      for platform in \
        x86_64-linux-gnu \
        aarch64-linux-gnu \
        x86_64-linux-musl \
        aarch64-linux-musl; do
        bundle="build/packages/dd-library-php-${version}-${platform}.tar.gz"
        if [ ! -f "$bundle" ]; then
          echo "Missing installer bundle: $bundle"
          exit 1
        fi
      done
    - docker network create "$INSTALLER_DOCKER_NETWORK"
    - |
      docker run --detach --rm \
        --name "$INSTALLER_ARTIFACT_SERVER" \
        --network "$INSTALLER_DOCKER_NETWORK" \
        --volume "$CI_PROJECT_DIR/build/packages:/usr/share/nginx/html/releases/download/$(<VERSION):ro" \
        nginx:1.27-alpine
    - |
      for attempt in $(seq 1 10); do
        if docker exec "$INSTALLER_ARTIFACT_SERVER" wget --quiet --spider \
          "http://127.0.0.1/releases/download/$(<VERSION)/datadog-setup.php"; then
          break
        fi
        if [ "$attempt" -eq 10 ]; then
          docker logs "$INSTALLER_ARTIFACT_SERVER"
          exit 1
        fi
        sleep 1
      done
  script:
    - make -C dockerfiles/verify_packages -j 8 --output-sync=target test_installer
  after_script:
    - docker rm --force "$INSTALLER_ARTIFACT_SERVER" || true
    - docker network rm "$INSTALLER_DOCKER_NETWORK" || true

"test early PHP 8.1":
  stage: verify
  image: registry.ddbuild.io/images/mirror/ubuntu:jammy
  tags: [ "arch:amd64" ]
  needs:
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
  variables:
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_MEMORY_REQUEST: 2Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    RUST_BACKTRACE: 1
    APT_CA_BUNDLE: "$CI_PROJECT_DIR/ci-ca-bundle/ca-certificates.crt"
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - .gitlab/apt-install-ubuntu.sh php8.1-cli php8.1-dom php8.1-opcache php-pear libcurl4 || exit $?
    - rm /etc/php/8.1/cli/conf.d/10-opcache.ini
  script:
    - php datadog-setup.php --php-bin all --file $(ls packages/dd-library-php-*-x86_64-linux-gnu.tar.gz)
    - sed -i 's/datadog.trace.sources_path/\;datadog.trace.sources_path/' /etc/php/8.1/cli/conf.d/98-ddtrace.ini
    # Ubuntu's PHP 8.1 OOM mitigation calls _exit(), bypassing error and shutdown hooks.
    - >-
      rm tests/ext/autoload-php-files/ignores_fatal_errors.phpt
      tests/ext/fibers/fiber_observer_bailout.phpt
      tests/ext/sandbox/fatal_errors_are_tracked_002.phpt
      tests/ext/sandbox/fatal_errors_ignored_in_shutdown.phpt
    - DD_TRACE_GIT_METADATA_ENABLED=0 pecl run-tests --showdiff --ini=" -d datadog.trace.cli_enabled=1" $(find tests/ext -type d)
    # Ubuntu's PHP is GCC-built (HYBRID VM): the only place the JIT declare-handler register bugs can show up.
    - phpenmod -v 8.1 -s cli opcache
    - php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=64M -r 'exit((int) !opcache_get_status()["jit"]["on"]);' || { echo "JIT is not enabled, the JIT tests would be meaningless"; exit 1; }
    - DD_TRACE_GIT_METADATA_ENABLED=0 pecl run-tests --showdiff --ini=" -d datadog.trace.cli_enabled=1 -d opcache.protect_memory=1" tests/opcache/resolver_jit.phpt tests/opcache/resolver_jit_function.phpt tests/opcache/override_argument_jit.phpt

"framework test":
  stage: verify
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: [ "docker-in-docker:amd64" ]
  variables:
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_MEMORY_REQUEST: 2Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
  needs:
    - job: "package extension (deb): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
  parallel:
    matrix:
      - TESTSUITE:
        - flow
        - flow_no_ddtrace
        - mongodb-driver
        - mongodb-driver_no_ddtrace
        - phpredis3
        - phpredis3_no_ddtrace
        - phpredis4
        - phpredis4_no_ddtrace
        - phpredis5
        - phpredis5_no_ddtrace
        - wordpress
        - wordpress_no_ddtrace

        # The dd-trace-ci:php-framework-laravel docker image needs to be modified to handle the laravel queue integration
        # - laravel_no_ddtrace
        # - laravel
        # Symfony path needs to be updated as symfony/contracts 2.0 has been released and it changes
        # - symfony_no_ddtrace
        # - symfony
  before_script:
<?php dockerhub_login() ?>
    - .gitlab/download-file.sh "${GITHUB_RELEASES_MIRROR}/docker/compose/releases/download/v2.36.0/docker-compose-linux-x86_64" /usr/local/bin/docker-compose
    - chmod +x /usr/local/bin/docker-compose
    - mkdir build
    - mv packages build
    - docker-compose --version
  script:
    - |
      arch=$([ "$(uname -m)" = "aarch64" ] && echo aarch64 || echo amd64)
      cp build/packages/*"${arch}"*.deb dockerfiles/frameworks/nginx_file_server/ddtrace.deb
      docker-compose --log-level debug -f dockerfiles/frameworks/nginx_file_server.yml build --no-cache nginx_file_server
      case "$TESTSUITE" in
        *_no_ddtrace)
          suite="${TESTSUITE%_no_ddtrace}"
          echo "Running without ddtrace enabled ${suite}"
          docker-compose --log-level debug -f dockerfiles/frameworks/nginx_file_server.yml -f "dockerfiles/frameworks/${suite}.yml" pull
          docker-compose --log-level debug -f dockerfiles/frameworks/nginx_file_server.yml -f "dockerfiles/frameworks/${suite}.yml" run -e NO_DDTRACE=true "$suite"
          ;;
        *)
          echo "Running ${TESTSUITE}"
          docker-compose --log-level debug -f dockerfiles/frameworks/nginx_file_server.yml -f "dockerfiles/frameworks/${TESTSUITE}.yml" pull
          docker-compose --log-level debug -f dockerfiles/frameworks/nginx_file_server.yml -f "dockerfiles/frameworks/${TESTSUITE}.yml" run "$TESTSUITE"
          ;;
      esac
  artifacts:
    paths:
      - tests/randomized/.tmp.scenarios/.results

.verify_job:
  stage: verify
  image: "registry.ddbuild.io/images/mirror/$IMAGE"
  tags: [ "arch:amd64" ]
<?= manual_unless_changed($verify_paths) ?>
  services:
    - !reference [.services, request-replayer]
  variables:
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_MEMORY_REQUEST: 2Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    DD_AGENT_HOST: request-replayer
    DD_TRACE_AGENT_PORT: 80
    DD_TRACE_AGENT_FLUSH_INTERVAL: 1000
  script:
    # `|| exit $?` keeps install.sh's exit 75 on centos:7, where bash 4.2 turns an errexit status into 1.
    - ./dockerfiles/verify_packages/verify.sh || exit $?


.verify_alpine:
  extends: .verify_job
  variables:
    VERIFY_APACHE: "no"
  parallel:
    matrix:
      - INSTALL_PACKAGES: php7 php7-fpm php7-json
        IMAGE:
          - alpine:3.8
          - alpine:3.9
          - alpine:3.11
          - alpine:3.15
      - INSTALL_PACKAGES: php php-fpm php-json
        IMAGE:
          - alpine:3.15
          - alpine:3.16
          - alpine:3.21
          - alpine:3.24
      # Pre-GA versions only exist as -rc tags on Docker Hub.
      - IMAGE: <?= json_encode(array_map(function ($v) use ($latest_ga_minor_major) { return version_compare($v, $latest_ga_minor_major, ">") ? "php:$v-rc-fpm-alpine" : "php:$v-fpm-alpine"; }, $all_minor_major_targets)), "\n" ?>
  before_script: &verify_alpine_before_script
<?php dockerhub_login() ?>
    - mkdir build
    - mv packages build
    - apk add --no-cache ca-certificates || exit 75 # see https://support.circleci.com/hc/en-us/articles/360016505753-Resolve-Certificate-Signed-By-Unknown-Authority-error-in-Alpine-images?flash_digest=39b76521a337cecacac0cc10cb28f3747bb5fc6a
    - apk add curl ${INSTALL_PACKAGES:-} || exit 75

# Split by INSTALL_TYPE so each half downloads only the package it installs.
"verify alpine: native_package":
  extends: .verify_alpine
  variables:
    INSTALL_TYPE: native_package
  needs:
    - job: "package extension (apk): [amd64, x86_64-alpine-linux-musl]"
      artifacts: true

"verify alpine: php_installer":
  extends: .verify_alpine
  variables:
    INSTALL_TYPE: php_installer
  needs:
    - job: "package extension (bundles): [amd64, x86_64-alpine-linux-musl]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true

.verify_centos:
  extends: .verify_job
  variables:
    IMAGE: centos:7
  parallel:
    matrix:
      - PHP_MINOR_MAJOR:
          - 70
          - 71
          - 72
          - 73
          - 74
          - 80
          - 81
          - 82
          - 83
  before_script:
<?php dockerhub_login() ?>
    - mkdir build
    - mv packages build
    - '# Fix yum config, as centos 7 is EOL and mirrorlist.centos.org does not resolve anymore - https://serverfault.com/a/1161847'
    - '# vault.centos.org is read through the depot cache: vault answers 403 for 20+ min windows under our parallel jobs'
    - sed -i 's|http://mirror.centos.org|https://depot-read-api-bzl.us1.ddbuild.io/vault.centos.org|g' /etc/yum.repos.d/*.repo
    - sed -i s/^#.*baseurl=http/baseurl=http/g /etc/yum.repos.d/*.repo
    - sed -i s/^mirrorlist=http/#mirrorlist=http/g /etc/yum.repos.d/*.repo
    - |
      # Retry yum update as the CentOS vault can be slow/unreliable
      for i in 1 2 3; do
        if yum update -y; then
          echo "yum update succeeded on attempt $i"
          break
        fi
        echo "yum update failed (attempt $i/3), retrying in 5 seconds..."
        sleep 5
        if [ $i -eq 3 ]; then
          echo "yum update failed after 3 attempts, signaling retry (exit 75)"
          exit 75
        fi
      done

# Split by INSTALL_TYPE so each half downloads only the package it installs.
"verify centos: native_package":
  extends: .verify_centos
  variables:
    INSTALL_TYPE: native_package
  needs:
    - job: "package extension (rpm): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true

"verify centos: php_installer":
  extends: .verify_centos
  variables:
    INSTALL_TYPE: php_installer
  needs:
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true

.verify_debian:
  extends: .verify_job
  variables:
    INSTALL_MODE: sury
  parallel:
    matrix:
      # Bullseye's Sury only has 8.6.0~rc3.
      - PHP_VERSION: <?= json_encode(array_filter(array_map(function ($v) { return version_compare($v, "8.5", ">") ? "" : $v; }, $all_minor_major_targets))), "\n" ?>
        IMAGE:
          - "debian:bullseye-slim"
      - PHP_VERSION: <?= json_encode(array_filter(array_map(function ($v) use ($latest_ga_minor_major) { return version_compare($v, $latest_ga_minor_major, ">") ? "" : $v; }, $all_minor_major_targets))), "\n" ?>
        IMAGE:
          - "debian:bookworm-slim"
          - "debian:trixie-slim"
  before_script: &verify_debian_before_script
<?php dockerhub_login() ?>
    - mkdir build
    - mv packages build
    - '# Fix apt sources, as debian 11 is EOL: bullseye-security expired and part of its pool is purged from deb.debian.org'
    - '# Pinned at the snapshot taken when bullseye LTS ended (2026-08-31), so there is nothing newer for the pin to drift from'
    - |
      if [ "$(. /etc/os-release; echo $VERSION_CODENAME)" = "bullseye" ]; then
        # Say so rather than skipping: a bullseye image with deb822 sources would otherwise fail later as exit 75, which reads as infra flakiness.
        if [ ! -f /etc/apt/sources.list ]; then echo "FAIL: bullseye image has no /etc/apt/sources.list; the snapshot pin does not apply to this layout"; exit 1; fi
        sed -i -e 's|http://deb.debian.org/debian-security|http://snapshot.debian.org/archive/debian-security/20260901T000000Z|g' \
               -e 's|http://deb.debian.org/debian|http://snapshot.debian.org/archive/debian/20260901T000000Z|g' /etc/apt/sources.list
        echo 'Acquire::Check-Valid-Until "false";' > /etc/apt/apt.conf.d/99no-check-valid-until
        # Keep the last Bullseye PHP builds; the live Sury pool returns 404.
        export SURY_MIRROR="https://depot-read-api-bzl.us1.ddbuild.io/debian.octopuce.fr/snapshots/sury-php/20261111010406/"
      fi
    # Bound apt: a stalled deb.debian.org fetch otherwise hangs until the 1 h job timeout; 75 is retried.
    - timeout 300 apt-get -o Acquire::http::Timeout=30 -o Acquire::Retries=3 update || exit 75
    - |
      # apt-get update still exits 0 when the rewrite silently no-ops, so assert on the URIs apt would actually fetch from.
      if [ "$(. /etc/os-release; echo $VERSION_CODENAME)" = "bullseye" ]; then
        uris=$(apt-get install -y --print-uris apt-transport-https lsb-release ca-certificates curl \
                 nginx apache2 procps gnupg \
               | grep -oE "https?://[a-z0-9.-]+" | sort -u || true)
        bad=$(echo "$uris" | grep -v '^http://snapshot\.debian\.org$' || true)
        if [ -z "$uris" ]; then echo "FAIL: could not resolve any apt URIs"; exit 1; fi
        if [ -n "$bad" ]; then echo "FAIL: bullseye apt sources not pinned; apt would still fetch from: $bad"; exit 1; fi
      fi
    - timeout 300 apt-get -o Acquire::http::Timeout=30 -o Acquire::Retries=3 install -y curl || exit 75

# Split by INSTALL_TYPE so each half downloads only the package it installs.
"verify debian: native_package":
  extends: .verify_debian
  variables:
    INSTALL_TYPE: native_package
  needs: &verify_debian_native_needs
    - job: "package extension (deb): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true

"verify debian: php_installer":
  extends: .verify_debian
  variables:
    INSTALL_TYPE: php_installer
  needs:
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true

# Thread-mode sidecar under a privilege-dropping PHP-FPM: root master, www-data pool workers.
# One combination only - this verifies runtime behaviour of the sidecar's privilege drop, not
# packaging, so it does not need the install-type/image matrix the other verify jobs carry.
"verify fpm thread sidecar uid":
  extends: .verify_job
  variables:
    INSTALL_MODE: sury
    PHP_VERSION: "<?= $latest_ga_minor_major ?>"
    INSTALL_TYPE: native_package
    IMAGE: "debian:bookworm-slim"
  script:
    - ./dockerfiles/verify_packages/verify_fpm_thread_sidecar_uid.sh
  needs: *verify_debian_native_needs
  before_script: *verify_debian_before_script

<?php foreach ([["8.1", "arm64", "aarch64"], ["7.0", "amd64", "x86_64"]] as [$major_minor, $arch, $pkgprefix]): ?>
"verify .tar.gz: [<?= $arch ?>]":
  stage: verify
  image: registry.ddbuild.io/images/mirror/debian:bookworm-slim
  tags: [ "arch:<?= $arch ?>" ]
<?= manual_unless_changed($verify_paths) ?>
  variables:
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_MEMORY_REQUEST: 2Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    PHP_VERSION: "<?= $major_minor ?>"
  needs:
    - job: "package extension (tar.gz): [<?= $arch ?>, <?= $pkgprefix ?>-unknown-linux-gnu]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
  before_script:
    - mkdir build
    - mv packages build
  script:
    - ./dockerfiles/verify_packages/verify_tar_gz_root.sh

<?php endforeach; ?>

"verify no json ext":
  stage: verify
  image: registry.ddbuild.io/images/mirror/alpine:3.12
  tags: [ "arch:amd64" ]
<?= manual_unless_changed($verify_paths) ?>
  variables:
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_MEMORY_REQUEST: 2Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
  needs:
    - job: "package extension (apk): [amd64, x86_64-alpine-linux-musl]"
      artifacts: true
  before_script: *verify_alpine_before_script
  script:
    - ./dockerfiles/verify_packages/verify_no_ext_json.sh

"verify windows":
  stage: verify
  tags: [ "windows-v2:2019"]
<?= manual_unless_changed($verify_paths) ?>
  variables:
    GIT_STRATEGY: none
  needs:
    - job: "package extension windows"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
  before_script: |
<?php windows_git_setup_with_packages() ?>
    mkdir build
    move packages build
  script:
    - |
      $maxAttempts = 3
      for ($attempt = 1; $attempt -le $maxAttempts; $attempt++) {
          try {
              Set-ExecutionPolicy Bypass -Scope Process -Force
              [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072
              Invoke-Expression ((New-Object System.Net.WebClient).DownloadString('https://community.chocolatey.org/install.ps1'))
              break
          } catch {
              Write-Host "Chocolatey install attempt $attempt/$maxAttempts failed: $_"
              if ($attempt -eq $maxAttempts) {
                  Write-Host "Infrastructure failure: Chocolatey download failed after $maxAttempts attempts, signaling retry (exit 75)"
                  exit 75
              }
              Start-Sleep -Seconds 15
          }
      }
    - .\dockerfiles\verify_packages\verify_windows.ps1

"pecl tests":
  stage: verify
  image: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-${PHP_VERSION}_bookworm-19"
  tags: [ "arch:amd64" ]
  services:
    - !reference [.services, request-replayer]
    - !reference [.services, httpbin-integration]
  variables:
    CARGO_BUILD_JOBS: 4
    # lld can crash if the available CPUs change while linking (see llvm/llvm-project#208959).
    # Keep requests equal to limits so k8s pins the CPUs.
    # Remove this workaround once both ld and rust-lld use LLVM 23 or newer.
    KUBERNETES_CPU_REQUEST: 4
    KUBERNETES_CPU_LIMIT: 4
    KUBERNETES_MEMORY_REQUEST: 8Gi
    KUBERNETES_MEMORY_LIMIT: 8Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 1Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 1Gi
    KUBERNETES_POD_ANNOTATIONS_1: "ci.ddbuild.io/enforce-static-cpus=true"
  parallel:
    matrix:
      - PHP_VERSION: <?= json_encode($all_minor_major_targets), "\n" ?>
  needs:
    - job: "pecl build"
      artifacts: true
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - cp ./pecl/datadog_trace-*.tgz ./datadog_trace.tgz
  script:
    - enable_ddtrace_libddwaf_source=yes pecl install datadog_trace.tgz
    - echo "extension=ddtrace.so" | sudo tee $(php -i | awk -F"=> " '/Scan this dir for additional .ini files/ {print $2}')/ddtrace.ini
    - php --ri=ddtrace
    # The Fabric proxy changes network failure semantics in PECL tests.
    - unset HTTP_PROXY HTTPS_PROXY http_proxy https_proxy ALL_PROXY all_proxy
    - TERM=dumb HTTPBIN_HOSTNAME=httpbin-integration HTTPBIN_PORT=8080 DATADOG_HAVE_DEV_ENV=1 DD_TRACE_GIT_METADATA_ENABLED=0 pecl run-tests --showdiff --ini=" -d datadog.trace.sources_path=" -p datadog_trace
  after_script:
    - mkdir artifacts
    - find $(pecl config-get test_dir) -type f -name '*.diff' -exec cp --parents '{}' artifacts \;
  artifacts:
    paths:
      - "artifacts/"
    when: "always"

"min install tests":
  stage: verify
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.0-shared-ext-19
  tags: [ "arch:amd64" ]
  variables:
    MAX_TEST_PARALLELISM: 8
    DDAGENT_HOSTNAME: 127.0.0.1
    DD_AGENT_HOST: 127.0.0.1
    DATADOG_HAVE_DEV_ENV: 1
    _DD_DEBUG_SIDECAR_LOG_LEVEL: trace
    _DD_DEBUG_SIDECAR_LOG_METHOD: "file://${CI_PROJECT_DIR}/artifacts/sidecar.log"
  needs:
    - job: "package extension (deb): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
  services:
    - !reference [.services, request-replayer]
    - !reference [.services, httpbin-integration]
  before_script:
<?php dockerhub_login() ?>
    - mkdir -p artifacts
    - switch-php debug
  script:
    - sudo dpkg -i packages/*amd64*.deb
    - make run_tests TESTS="-d 'extension=/opt/datadog-php/extensions/ddtrace-$(php -i | awk '/^PHP[ \t]+API[ \t]+=>/ { print $NF }')-debug.so' tests/ext" MAX_TEST_PARALLELISM=8
    - make test_c
  after_script:
    - .gitlab/collect_artifacts.sh .
  artifacts:
    paths:
      - "artifacts/"
    when: "always"

.system_tests:
  stage: verify
  image: $SYSTEM_TESTS_CI_IMAGE
  tags: [ "docker-in-docker:amd64" ]
  variables:
    GIT_STRATEGY: none
    GIT_SUBMODULE_STRATEGY: none
    TEST_LIBRARY: php
    KUBERNETES_CPU_REQUEST: 8
    PYTEST_XDIST_AUTO_NUM_WORKERS: 8
    KUBERNETES_MEMORY_REQUEST: 3Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    RUST_BACKTRACE: 1
    BUILD_SH_ARGS: "-i weblog php"
    USE_IMAGE_MIRROR: "1"
    DOCKER_DEFAULT_PLATFORM: linux/amd64
    # TODO DD_API_KEY; SYSTEM_TESTS_AWS_ACCESS_KEY_ID; SYSTEM_TESTS_AWS_SECRET_ACCESS_KEY
  needs:
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: datadog-setup.php
      artifacts: true
    - job: "prepare code"
      artifacts: true
  before_script:
    # SYSTEM_TESTS_SHA (prepare code's dotenv) is SYSTEM_TESTS_REF (default main) resolved once, so all jobs and shards run the same scenario list.
    - |
      set -e
      if ! printf '%s\n' "${SYSTEM_TESTS_SHA:-}" | grep -Eq '^[0-9a-f]{40}$'; then
        echo "Missing or invalid SYSTEM_TESTS_SHA: ${SYSTEM_TESTS_SHA:-}"
        exit 1
      fi
      git init -q system-tests
      git -C system-tests fetch --quiet --depth 1 https://github.com/DataDog/system-tests.git "$SYSTEM_TESTS_SHA"
      git -C system-tests checkout --quiet --detach "$SYSTEM_TESTS_SHA"
      test "$(git -C system-tests rev-parse HEAD)" = "$SYSTEM_TESTS_SHA"
      test "$(git -C system-tests rev-parse --is-shallow-repository)" = "true"
    - CI_IMAGE="$CI_JOB_IMAGE" python3 system-tests/utils/ci/gitlab/build_ci_image.py --check-only
<?php dockerhub_login() ?>
    - .gitlab/read-vault-secret.sh "kv/k8s/gitlab-runner/dd-trace-php/datadoghq-api-key" | python3 -c "import sys,json;print(json.load(sys.stdin)['data']['data']['key'])" > /tmp/.dd-api-key 2>/dev/null || echo "Could not fetch the Datadog API key from Vault" >&2
    - mv packages/{datadog-setup.php,dd-library-php-*x86_64-linux-gnu.tar.gz} system-tests/binaries
    - cd system-tests
    - ln -sf /system-tests/venv venv
    - source venv/bin/activate
    - export PYTHONPATH="$CI_PROJECT_DIR/system-tests"
    - |
      if [ -n "$BUILD_SH_ARGS" ]; then
        weblog=$(echo " $BUILD_SH_ARGS " | sed -n 's/.* -w \([^ ]*\) .*/\1/p')
        contexts=$(python3 utils/scripts/resolve-base-images-contexts.py --build-contexts "utils/build/docker/php/${weblog:-apache-mod-8.0}.Dockerfile") || exit 1
        for image in $(printf '%s\n' "$contexts" | sed 's|^[^=]*=docker-image://||'); do
          { docker pull -q "registry.ddbuild.io/system-tests/mirror/$image" && docker tag "registry.ddbuild.io/system-tests/mirror/$image" "$image"; } || exit 75
        done
        USE_IMAGE_MIRROR=0 ./build.sh $BUILD_SH_ARGS
      fi
    # The build cache keeps another copy of the weblog layers and of the library bundle in its build context.
    # The scenarios only run the loaded images: free that space for their services, RabbitMQ blocks publishers
    # below 50 MB of free disk.
    - docker builder prune -af 2>/dev/null || true
    - docker system df || true
  after_script:
    - DATADOG_API_KEY=$(cat /tmp/.dd-api-key 2>/dev/null) || true
    - mkdir -p artifacts && for f in system-tests/logs*/reportJunit.xml; do dir=$(basename $(dirname "$f")); cp "$f" "artifacts/reportJunit_${dir}.xml" 2>/dev/null || true; done
    - DATADOG_API_KEY=${DATADOG_API_KEY:-} DD_SERVICE=system-tests DD_JUNIT_XPATH_TAGS="test.codeowners=/testcase/properties/property[@name='test.codeowners']" .gitlab/silent-upload-junit-to-datadog.sh
  artifacts:
    paths:
      - "system-tests/logs*/"
    when: "always"

"System Tests: [default]":
  extends: .system_tests
  script:
    - ./run.sh

"System Tests":
  extends: .system_tests
  parallel:
    matrix:
      - TESTSUITE:
        - APM_TRACING_EFFICIENT_PAYLOAD
        - APPSEC_API_SECURITY
        - APPSEC_API_SECURITY_RC
        - APPSEC_API_SECURITY_NO_RESPONSE_BODY
        - APPSEC_STANDALONE_APM_STANDALONE
        - APPSEC_RUNTIME_ACTIVATION
        - INTEGRATIONS
        - CROSSED_TRACING_LIBRARIES
        - FEATURE_FLAGGING_AND_EXPERIMENTATION
        - "DEBUGGER_PROBES_SNAPSHOT_WITH_SCM DEBUGGER_EXPRESSION_LANGUAGE DEBUGGER_INPRODUCT_ENABLEMENT"
  script:
<?php system_tests_run_scenarios('$TESTSUITE') ?>

"System Tests: [php-fpm-8.5, default]":
  extends: .system_tests
  variables:
    BUILD_SH_ARGS: "-i weblog -w php-fpm-8.5 php"
  script:
    - ./run.sh

"System Tests: [php-fpm-8.5]":
  extends: .system_tests
  variables:
    BUILD_SH_ARGS: "-i weblog -w php-fpm-8.5 php"
  parallel:
    matrix:
      - TESTSUITE:
        - APPSEC_API_SECURITY
        - APPSEC_API_SECURITY_RC
        - APPSEC_API_SECURITY_NO_RESPONSE_BODY
        - APPSEC_STANDALONE_APM_STANDALONE
        - APPSEC_RUNTIME_ACTIVATION
        - INTEGRATIONS
        - CROSSED_TRACING_LIBRARIES
        - "DEBUGGER_PROBES_SNAPSHOT_WITH_SCM DEBUGGER_TELEMETRY DEBUGGER_EXCEPTION_REPLAY"
  script:
<?php system_tests_run_scenarios('$TESTSUITE') ?>

"System Tests: [apache-mod-8.0-zts, debugger]":
  extends: .system_tests
  variables:
    BUILD_SH_ARGS: "-i weblog -w apache-mod-8.0-zts php"
  script:
<?php system_tests_run_scenarios('DEBUGGER_PROBES_SNAPSHOT DEBUGGER_PII_REDACTION') ?>

<?php
$system_tests_weblogs = [
    "apache-mod-7.0", "apache-mod-7.0-zts",
    "apache-mod-7.1", "apache-mod-7.1-zts",
    "apache-mod-7.2", "apache-mod-7.2-zts",
    "apache-mod-7.3", "apache-mod-7.3-zts",
    "apache-mod-7.4", "apache-mod-7.4-zts",
    "apache-mod-8.0", "apache-mod-8.0-zts",
    "apache-mod-8.1", "apache-mod-8.1-zts",
    "apache-mod-8.2", "apache-mod-8.2-zts",
    "php-fpm-7.0", "php-fpm-7.1", "php-fpm-7.2", "php-fpm-7.3", "php-fpm-7.4",
    "php-fpm-8.0", "php-fpm-8.1", "php-fpm-8.2", "php-fpm-8.5",
];

// Pack the tracer-release scenarios longest-first into the least-loaded shard, from measured durations
// (refresh them with .gitlab/refresh-system-tests-durations.py). Every weblog takes ~the same time per scenario.
$system_tests_shard_count = 8;
$system_tests_durations = json_decode(file_get_contents(__DIR__ . "/system-tests-durations.json"), true)["scenarios"];
arsort($system_tests_durations);
$system_tests_shards = array_fill(0, $system_tests_shard_count, []);
$system_tests_shard_load = array_fill(0, $system_tests_shard_count, 0);
foreach ($system_tests_durations as $scenario => $seconds) {
    $shard = array_search(min($system_tests_shard_load), $system_tests_shard_load);
    $system_tests_shards[$shard][] = $scenario;
    $system_tests_shard_load[$shard] += $seconds;
}
?>
.system_tests_tracer_release_shards:
  variables:
<?php foreach ($system_tests_shards as $shard => $scenarios): ?>
    # ~<?= round($system_tests_shard_load[$shard] / 60) ?> min of scenarios
    SHARD_<?= $shard + 1 ?>_SCENARIOS: "<?= implode(" ", $scenarios) ?>"
<?php endforeach; ?>

<?php foreach ($system_tests_weblogs as $weblog): ?>
"System Tests: [<?= $weblog ?>, tracer-release]":
  extends: [ .system_tests, .system_tests_tracer_release_shards ]
  parallel: <?= $system_tests_shard_count, "\n" ?>
  # ~2x the expected worst shard (~27 min), so a hung DinD job is retried sooner.
  timeout: 55m
  variables:
    BUILD_SH_ARGS: "-i weblog -w <?= $weblog ?> php"
    # Expand the DinD loopback volume to avoid running out of disk space.
    # See https://datadoghq.atlassian.net/wiki/spaces/K8S/pages/2874901299/How+to+use+Micro+VMs#DinD-in-CI
    DOCKER_LOOPBACK_SIZE: 50G
  rules:
    - if: $CI_COMMIT_REF_NAME == "master"
      when: on_success
    - if: $CI_PIPELINE_SOURCE == "schedule"
      when: on_success
    - when: manual
      allow_failure: true
  script:
    - DD_API_KEY=$(cat /tmp/.dd-api-key 2>/dev/null) && [ -n "$DD_API_KEY" ] || { echo "Failed to fetch DD_API_KEY"; exit 1; }
    - export DD_API_KEY
    # PARAMETRIC is weblog-independent: it runs once, in "System Tests: [parametric]".
    # THREAD_CONTEXT_SHARING needs the CWS runners; it has its own jobs below.
    - SCENARIOS=$(PYTHONPATH=. venv/bin/python utils/scripts/compute-workflow-parameters.py php -g tracer_release --excluded-scenarios PARAMETRIC,THREAD_CONTEXT_SHARING -f json | python3 -c "import sys,json,hashlib;d=json.load(sys.stdin);s=set();[s.update(v['scenarios']) for v in d.values() if isinstance(v,dict) and 'scenarios' in v];print(' '.join(sorted(s,key=lambda n:(hashlib.sha256(n.encode()).digest(),n))))")
    - test -n "$SCENARIOS" || { echo "system-tests returned no tracer-release scenarios"; exit 1; }
    # Run this shard's packed scenarios that system-tests still lists, plus every CI_NODE_TOTAL-th (hash order) of those the durations file lacks.
    - SCENARIOS=$(echo $SCENARIOS | python3 -c "import os,sys;n=int(os.environ['CI_NODE_TOTAL']);k=int(os.environ['CI_NODE_INDEX']);p=[os.environ.get(f'SHARD_{i}_SCENARIOS','').split() for i in range(1,n+1)];known={s for x in p for s in x};a=sys.stdin.read().split();print(' '.join([s for s in a if s in p[k-1]]+[s for s in a if s not in known][k-1::n]))")
    - echo "Shard $CI_NODE_INDEX/$CI_NODE_TOTAL scenarios:" $SCENARIOS
<?php system_tests_run_scenarios('$SCENARIOS') ?>

<?php endforeach; ?>
# THREAD_CONTEXT_SHARING needs CWS, which needs the kernel filesystems and the
# PID namespace of the Kata guest. The DIND service only sees its own. The
# docker-in-docker:amd64-cws runners (micro-vms-cws in dd-source) are the
# kata-qemu DIND runners plus hostPath volumes of the guest's /proc,
# /sys/fs/cgroup and /sys/kernel/{debug,tracing,security} under /vm-host.
# system-tests detects /vm-host and makes the Agent use them.
# The cws pool is small, so only this scenario runs there, on a few weblogs:
# both Apache MPMs and FPM.
<?php
$thread_context_sharing_weblogs = ["apache-mod-8.0", "apache-mod-8.2-zts", "php-fpm-8.5"];
?>
<?php foreach ($thread_context_sharing_weblogs as $weblog): ?>
"System Tests: [<?= $weblog ?>, THREAD_CONTEXT_SHARING]":
  extends: .system_tests
  tags: [ "docker-in-docker:amd64-cws" ]
  variables:
    BUILD_SH_ARGS: "-i weblog -w <?= $weblog ?> php"
  script:
    - ./run.sh THREAD_CONTEXT_SHARING

<?php endforeach; ?>
"System Tests: [parametric]":
  extends: .system_tests
  # pytest-split (in system-tests' requirements) gives each job half of the tests, as system-tests' own CI does.
  parallel: 2
  variables:
    BUILD_SH_ARGS: ""
    # system-tests #8121's buildx --load stores the client image twice, overflowing the 20G default.
    DOCKER_LOOPBACK_SIZE: 50G
  script:
    - ./run.sh PARAMETRIC --splits=$CI_NODE_TOTAL --group=$CI_NODE_INDEX

<?php foreach ($arch_targets as $arch): ?>
"Loader test on <?= $arch ?> libc":
  stage: verify
  image: "${LOADER_IMAGE_REPO}:php-${MAJOR_MINOR}_${CONTAINER_SUFFIX}"
  tags: [ "arch:$ARCH" ]
  variables:
    VALGRIND: false
    ARCH: "<?= $arch ?>"
    CONTAINER_SUFFIX: bookworm-19
    LOADER_IMAGE_REPO: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci"
  needs:
    - job: "package loader: [<?= $arch ?>]"
      artifacts: true
  parallel:
    matrix:
<?php if ($arch == "amd64"): ?>
      - MAJOR_MINOR:
          - "5.6"
        PHP_FLAVOUR: nts
        CONTAINER_SUFFIX: buster
        LOADER_IMAGE_REPO: "registry.ddbuild.io/images/mirror/datadog/dd-trace-ci"
      - MAJOR_MINOR:
          - "7.0"
          - "7.1"
          - "7.2"
          - "7.3"
        PHP_FLAVOUR: nts
      - MAJOR_MINOR: <?= json_encode($asan_minor_major_targets), "\n" ?>
        PHP_FLAVOUR:
          - nts
          - zts
        ARCH: amd64
        USE_VALGRIND: "true"
<?php else: ?>
      - MAJOR_MINOR:
          - "7.0"
          - "7.1"
          - "7.2"
          - "7.3"
        PHP_FLAVOUR: nts
      - MAJOR_MINOR: <?= json_encode($asan_minor_major_targets), "\n" ?>
        PHP_FLAVOUR:
          - nts
          - zts
        ARCH: arm64
<?php endif; ?>
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - |
     if [[ "$MINOR_MAJOR" == "8.4" ]]; then
       export XDEBUG_SO_NAME=xdebug-3.4.0.so
     elif [[ "$MINOR_MAJOR" == "8.3" ]]; then
       export XDEBUG_SO_NAME=xdebug-3.3.2.so
     elif [[ "$MINOR_MAJOR" == "8.2" ]]; then
       export XDEBUG_SO_NAME=xdebug-3.2.2.so
     elif [[ "$MINOR_MAJOR" == "8.1" ]]; then
       export XDEBUG_SO_NAME=xdebug-3.1.0.so
     elif [[ "$MINOR_MAJOR" == "8.0" ]]; then
       export XDEBUG_SO_NAME=xdebug-3.0.0.so
     elif [[ "$MINOR_MAJOR" == "7.4" ]]; then
       export XDEBUG_SO_NAME=xdebug-2.9.5.so
     fi
    - switch-php $PHP_FLAVOUR
    - mkdir extracted/
    - tar --no-same-owner --no-same-permissions --touch -xzf packages/dd-library-php-ssi-*-linux.tar.gz -C extracted/
    - export DD_LOADER_PACKAGE_PATH=${PWD}/extracted/dd-library-php-ssi

    - cd loader
    - mkdir -p modules
    - cp ${DD_LOADER_PACKAGE_PATH}/linux-gnu/loader/dd_library_loader.so modules/
  script:
    - ./bin/test.sh
    - |
      # Profiling starts at PHP 7.1. Run only NTS because multiple ZTS threads could race
      # while writing to the single DD_PROFILING_OUTPUT_PPROF file used by this test.
      if [[ "$PHP_FLAVOUR" == "nts" ]] && php -r 'exit(PHP_VERSION_ID >= 70100 ? 0 : 1);'; then
        SSI_PROFILE_ARTIFACT_DIR="${CI_PROJECT_DIR}/artifacts/loader-ssi-profile/${ARCH}/${MAJOR_MINOR}" \
          ./bin/test_ssi_profile.sh
      else
        echo "Skipping SSI profile validation for PHP ${MAJOR_MINOR} ${PHP_FLAVOUR}"
      fi

    # FIXME: Now that we strip the symbols, our suppression file is useless
    #if [[ "$MINOR_MAJOR" == "8.3" ]]; then
    #  true
    #  <<# parameters.use_valgrind >>echo "Run with Valgrind" ; TEST_USE_VALGRIND=1 ./bin/test.sh<</ parameters.use_valgrind >>
    #fi
    - ./bin/check_glibc_version.sh
  artifacts:
    when: always
    expire_in: 1 week
    paths:
      - artifacts/loader-ssi-profile/

"Loader test on <?= $arch ?> alpine":
  stage: verify
  image: "registry.ddbuild.io/images/mirror/alpine:3.20"
  tags: [ "arch:$ARCH" ]
  needs:
    - job: "package loader: [<?= $arch ?>]"
      artifacts: true
  variables:
    ARCH: "<?= $arch ?>"
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - apk add --no-cache curl-dev php83 php83-dev php83-pecl-xdebug bash
    - export XDEBUG_SO_NAME=xdebug.so
    - rm -rf dd-library-php-ssi
    - tar -xzf packages/dd-library-php-ssi-*-linux.tar.gz
    - export DD_LOADER_PACKAGE_PATH=${PWD}/dd-library-php-ssi
    - cd loader
    - mkdir -p modules
    - cp ../dd-library-php-ssi/linux-musl/loader/dd_library_loader.so modules/
  script:
    - ./bin/test.sh

# Regression test for the loader crashing the Apache parent on "apachectl graceful", i.e. on a
# second php_module_startup() in the same process after the loader .so got re-mapped elsewhere
# while the injected ddtrace.so/profiler stayed resident.
"Loader Apache reload test on <?= $arch ?>":
  stage: verify
  image: "${LOADER_IMAGE_REPO}:php-${MAJOR_MINOR}_${CONTAINER_SUFFIX}"
  tags: [ "arch:$ARCH" ]
  variables:
    ARCH: "<?= $arch ?>"
    CONTAINER_SUFFIX: bookworm-19
    LOADER_IMAGE_REPO: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci"
  needs:
    - job: "package loader: [<?= $arch ?>]"
      artifacts: true
  parallel:
    matrix:
      # 7.4 is the version the first crash was reported on and reproduces reliably. 7.3 is the one
      # where opcache still frees its shared memory in MSHUTDOWN, which is what APMS-20476 tripped
      # over. The newer ones keep the mod_php reload path covered going forward.
      - MAJOR_MINOR:
          - "7.3"
          - "7.4"
          - "8.3"
          - "8.5"
        PHP_FLAVOUR: nts
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - switch-php $PHP_FLAVOUR
    - mkdir -p extracted/
    - tar --no-same-owner --no-same-permissions --touch -xzf packages/dd-library-php-ssi-*-linux.tar.gz -C extracted/
    - export DD_LOADER_PACKAGE_PATH=${PWD}/extracted/dd-library-php-ssi
    - cd loader
    - mkdir -p modules
    - cp ${DD_LOADER_PACKAGE_PATH}/linux-gnu/loader/dd_library_loader.so modules/
  script:
    - ./bin/test_apache_reload.sh

<?php endforeach; ?>

"publish to public s3":
  stage: release
  image: registry.ddbuild.io/images/mirror/amazon/aws-cli:2.17.32
  tags: [ "arch:amd64" ]
  rules:
    # Builds against an unpinned libdatadog share the version of the pinned build of this commit:
    # publishing them would overwrite the packages the system-tests nightly downloads.
    - if: $SCHEDULED_LIBDATADOG_LATEST == "true"
      when: never
    # CI_PIPELINE_SOURCE is always "parent_pipeline" in this child pipeline.
    - if: $CI_COMMIT_REF_NAME == "master" && $CI_PARENT_PIPELINE_SOURCE != "schedule"
      when: on_success
    - when: manual
      allow_failure: true
  needs:
    - job: "prepare code"
      artifacts: true
    - job: "datadog-setup.php"
      artifacts: true
# Maybe use a different base name for these
#    - job: "package extension asan"
#      artifacts: true
    - job: "package extension windows"
      artifacts: true
<?php
foreach ($build_platforms as $platform) {
    foreach (package_extension_jobs($platform) as $job) {
?>
    - job: "<?= $job ?>"
      artifacts: true
<?php
    }
}
foreach ($arch_targets as $arch) {
?>
    - job: "package loader: [<?= $arch ?>]"
      artifacts: true
<?php
}
?>
  interruptible: false
  variables:
    GIT_STRATEGY: none
  script: |
    set -e
    VERSION="$(<VERSION)"
    [[ -z "${VERSION}" ]] && echo "VERSION file is empty or not present" && exit 1
    cd packages/ && aws s3 cp --recursive . "s3://dd-trace-php-builds/${VERSION}/"
    if [ "${CI_COMMIT_REF_NAME}" = "${CI_DEFAULT_BRANCH}" ]; then
      aws s3 cp datadog-setup.php "s3://dd-trace-php-builds/latest/"
    else
      echo "Skipping latest upload for non-default branch: ${CI_COMMIT_REF_NAME} (default: ${CI_DEFAULT_BRANCH})"
    fi
    echo "https://s3.us-east-1.amazonaws.com/dd-trace-php-builds/$(echo $VERSION | sed 's/+/%2B/')/datadog-setup.php"
  artifacts:
    paths:
      - packages/datadog-setup.php

# GHCR rejects GitHub App installation tokens (dd-octo-sts) for writing org container packages,
# so GitLab stages the bundles in S3 and dispatches .github/workflows/publish-pr-image.yml, which
# pushes ghcr.io/datadog/dd-trace-php/dd-library-php:${CI_COMMIT_REF_SLUG} using GITHUB_TOKEN.
"publish docker image for system tests (stage)":
  stage: release
  image: registry.ddbuild.io/images/mirror/amazon/aws-cli:2.17.32
  tags: [ "arch:amd64" ]
  resource_group: "publish-system-tests-image-${CI_COMMIT_REF_SLUG}"
  interruptible: true
  rules:
    - if: $CI_COMMIT_TAG
      when: never
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
      when: never
    - if: $SCHEDULED_LIBDATADOG_LATEST == "true"
      when: never
    - when: on_success
  needs:
    - job: "datadog-setup.php"
      artifacts: true
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
    - job: "package extension (bundles): [arm64, aarch64-unknown-linux-gnu]"
      artifacts: true
  variables:
    GIT_STRATEGY: none
  allow_failure: true
  script: |
    set -euo pipefail
    set -- packages/dd-library-php-*-x86_64-linux-gnu.tar.gz
    [ "$#" -eq 1 ] && [ -f "$1" ] || { echo "ERROR: expected 1 amd64 bundle, found $#" >&2; exit 1; }
    AMD64_PATH="$1"
    set -- packages/dd-library-php-*-aarch64-linux-gnu.tar.gz
    [ "$#" -eq 1 ] && [ -f "$1" ] || { echo "ERROR: expected 1 arm64 bundle, found $#" >&2; exit 1; }
    ARM64_PATH="$1"
    SETUP_PATH="packages/datadog-setup.php"
    [ -f "${SETUP_PATH}" ] || { echo "ERROR: missing ${SETUP_PATH}" >&2; exit 1; }

    AMD64_SHA256=$(sha256sum "${AMD64_PATH}" | awk '{print $1}')
    ARM64_SHA256=$(sha256sum "${ARM64_PATH}" | awk '{print $1}')
    SETUP_SHA256=$(sha256sum "${SETUP_PATH}" | awk '{print $1}')

    S3_PREFIX="s3://dd-trace-php-builds/system-tests-staging/${CI_COMMIT_REF_SLUG}/${CI_PIPELINE_ID}"
    aws s3 cp "${AMD64_PATH}" "${S3_PREFIX}/amd64.tar.gz"
    aws s3 cp "${ARM64_PATH}" "${S3_PREFIX}/arm64.tar.gz"
    aws s3 cp "${SETUP_PATH}" "${S3_PREFIX}/datadog-setup.php"

    cat > system-tests-staging.env <<EOF
    STAGING_ID=${CI_PIPELINE_ID}
    AMD64_FILE=$(basename "${AMD64_PATH}")
    ARM64_FILE=$(basename "${ARM64_PATH}")
    AMD64_SHA256=${AMD64_SHA256}
    ARM64_SHA256=${ARM64_SHA256}
    SETUP_SHA256=${SETUP_SHA256}
    EOF
  artifacts:
    reports:
      dotenv: system-tests-staging.env
    expire_in: 1 hour

"publish docker image for system tests":
  stage: release
  image: registry.ddbuild.io/images/dd-octo-sts-ci-base:2025.06-1
  tags: [ "arch:amd64" ]
  resource_group: "publish-system-tests-image-${CI_COMMIT_REF_SLUG}"
  interruptible: true
  id_tokens:
    DDOCTOSTS_ID_TOKEN:
      aud: dd-octo-sts
  rules:
    - if: $CI_COMMIT_TAG
      when: never
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
      when: never
    - if: $SCHEDULED_LIBDATADOG_LATEST == "true"
      when: never
    - when: on_success
  needs:
    - job: "publish docker image for system tests (stage)"
      artifacts: true
  variables:
    GIT_STRATEGY: none
  allow_failure: true
  script: |
    set -euo pipefail
    for var in STAGING_ID AMD64_FILE ARM64_FILE AMD64_SHA256 ARM64_SHA256 SETUP_SHA256; do
      [ -n "${!var:-}" ] || { echo "ERROR: missing ${var} from stage job; skipping dispatch." >&2; exit 1; }
    done

    dd-octo-sts token --scope DataDog/dd-trace-php --policy gitlab-ci-publish-packages > github_token_system_tests.txt
    GITHUB_TOKEN=$(<github_token_system_tests.txt)

    STATUS=$(curl -s --get --retry 5 --retry-delay 2 --retry-connrefused \
      -o /tmp/pulls.json -w "%{http_code}" \
      -H "Authorization: Bearer ${GITHUB_TOKEN}" \
      -H "Accept: application/vnd.github+json" \
      --data-urlencode "head=DataDog:${CI_COMMIT_BRANCH}" \
      --data "state=open" \
      "https://api.github.com/repos/DataDog/dd-trace-php/pulls") || true
    # `|| true`: with no response, curl exits non-zero and writes 000, which must reach the retry mapping below (set -e)
    if [ "${STATUS}" != "200" ]; then
      echo "ERROR: failed to check for an open PR on branch ${CI_COMMIT_BRANCH} (HTTP ${STATUS}):"; cat /tmp/pulls.json || true
      case "${STATUS}" in 000|5??) exit 75 ;; esac
      exit 1
    fi
    PR_COUNT=$(jq 'length' /tmp/pulls.json)
    if [ "${PR_COUNT}" -eq 0 ]; then
      echo "No open PR for branch ${CI_COMMIT_BRANCH}; skipping system-tests image publish."
      exit 0
    fi
    echo "Found open PR(s) on branch ${CI_COMMIT_BRANCH}; dispatching GitHub Actions publish workflow"

    PAYLOAD=$(jq -n \
      --arg ref "${CI_DEFAULT_BRANCH}" \
      --arg branch_slug "${CI_COMMIT_REF_SLUG}" \
      --arg staging_id "${STAGING_ID}" \
      --arg amd64_file "${AMD64_FILE}" \
      --arg arm64_file "${ARM64_FILE}" \
      --arg amd64_sha256 "${AMD64_SHA256}" \
      --arg arm64_sha256 "${ARM64_SHA256}" \
      --arg setup_sha256 "${SETUP_SHA256}" \
      '{
        ref: $ref,
        inputs: {
          branch_slug: $branch_slug,
          staging_id: $staging_id,
          amd64_file: $amd64_file,
          arm64_file: $arm64_file,
          amd64_sha256: $amd64_sha256,
          arm64_sha256: $arm64_sha256,
          setup_sha256: $setup_sha256
        }
      }')

    EXPECTED_TITLE="Publish PR image (${CI_COMMIT_REF_SLUG} #${STAGING_ID})"
    PREV_MAX_ID=0
    STATUS=$(curl -s --retry 5 --retry-delay 2 --retry-connrefused \
      -o /tmp/runs_before.json -w "%{http_code}" \
      -H "Authorization: Bearer ${GITHUB_TOKEN}" \
      -H "Accept: application/vnd.github+json" \
      "https://api.github.com/repos/DataDog/dd-trace-php/actions/workflows/publish-pr-image.yml/runs?event=workflow_dispatch&per_page=20") || true
    if [ "${STATUS}" = "200" ]; then
      PREV_MAX_ID=$(jq -r --arg title "${EXPECTED_TITLE}" \
        '[.workflow_runs[] | select(.display_title == $title) | .id] | max // 0' /tmp/runs_before.json)
    fi

    STATUS=$(curl -s --retry 5 --retry-delay 2 --retry-connrefused \
      -o /tmp/dispatch.json -w "%{http_code}" -X POST \
      -H "Authorization: Bearer ${GITHUB_TOKEN}" \
      -H "Accept: application/vnd.github+json" \
      -H "Content-Type: application/json" \
      -d "${PAYLOAD}" \
      "https://api.github.com/repos/DataDog/dd-trace-php/actions/workflows/publish-pr-image.yml/dispatches") || true
    if [ "${STATUS}" != "204" ]; then
      echo "ERROR: failed to dispatch publish-pr-image.yml (HTTP ${STATUS}):"; cat /tmp/dispatch.json || true
      case "${STATUS}" in 000|5??) exit 75 ;; esac
      exit 1
    fi
    echo "Dispatched publish-pr-image.yml (${EXPECTED_TITLE}); waiting for completion..."

    RUN_ID=""
    RUN_URL=""
    for _ in $(seq 1 18); do
      sleep 5
      STATUS=$(curl -s --retry 5 --retry-delay 2 --retry-connrefused \
        -o /tmp/runs.json -w "%{http_code}" \
        -H "Authorization: Bearer ${GITHUB_TOKEN}" \
        -H "Accept: application/vnd.github+json" \
        "https://api.github.com/repos/DataDog/dd-trace-php/actions/workflows/publish-pr-image.yml/runs?event=workflow_dispatch&per_page=20") || true
      if [ "${STATUS}" = "200" ]; then
        RUN_ID=$(jq -r --arg title "${EXPECTED_TITLE}" --argjson prev_max_id "${PREV_MAX_ID}" \
          '[.workflow_runs[] | select(.display_title == $title and .id > $prev_max_id) | .id] | first // empty' /tmp/runs.json)
        RUN_URL=$(jq -r --arg title "${EXPECTED_TITLE}" --argjson prev_max_id "${PREV_MAX_ID}" \
          '[.workflow_runs[] | select(.display_title == $title and .id > $prev_max_id) | .html_url] | first // empty' /tmp/runs.json)
        [ -n "${RUN_ID}" ] && break
      fi
    done
    if [ -z "${RUN_ID}" ]; then
      echo "ERROR: could not find dispatched workflow run '${EXPECTED_TITLE}' after 90s" >&2
      exit 1
    fi
    echo "Tracking workflow run ${RUN_ID}: ${RUN_URL}"

    for _ in $(seq 1 60); do
      STATUS=$(curl -s --retry 5 --retry-delay 2 --retry-connrefused \
        -o /tmp/run.json -w "%{http_code}" \
        -H "Authorization: Bearer ${GITHUB_TOKEN}" \
        -H "Accept: application/vnd.github+json" \
        "https://api.github.com/repos/DataDog/dd-trace-php/actions/runs/${RUN_ID}") || true
      if [ "${STATUS}" != "200" ]; then
        case "${STATUS}" in 000|5??) sleep 15; continue ;; esac
        echo "ERROR: failed to poll workflow run ${RUN_ID} (HTTP ${STATUS}):"; cat /tmp/run.json || true
        exit 1
      fi
      RUN_STATUS=$(jq -r '.status // empty' /tmp/run.json)
      if [ "${RUN_STATUS}" = "completed" ]; then
        CONCLUSION=$(jq -r '.conclusion // empty' /tmp/run.json)
        if [ "${CONCLUSION}" = "success" ]; then
          echo "Published ghcr.io/datadog/dd-trace-php/dd-library-php:${CI_COMMIT_REF_SLUG} (${RUN_URL})"
          exit 0
        elif [ "${CONCLUSION}" = "cancelled" ]; then
          echo "Workflow run ${RUN_ID} was superseded/cancelled by a newer push (${RUN_URL})"
          exit 0
        else
          echo "ERROR: publish-pr-image.yml finished with conclusion '${CONCLUSION}' (${RUN_URL})" >&2
          exit 1
        fi
      fi
      sleep 15
    done
    echo "ERROR: timed out waiting for publish-pr-image.yml run ${RUN_ID} (${RUN_URL})" >&2
    exit 1
  after_script:
    - if [ -f github_token_system_tests.txt ]; then dd-octo-sts revoke -t "$(cat github_token_system_tests.txt)" || true; rm -f github_token_system_tests.txt; fi

"bundle for reliability env":
  stage: shared-pipeline-build
  image: registry.ddbuild.io/images/base/gbi-ubuntu_2404:release
  tags: [ "arch:amd64" ]
  rules:
    # NIGHTLY_BUILD is non-empty outside the rel-env nightly, so a bare `if: $NIGHTLY_BUILD` matched every pipeline.
    - if: $NIGHTLY_BUILD == "true"
      when: on_success
    - if: $CI_COMMIT_REF_NAME =~ /^ddtrace-/
      when: on_success
    - when: manual
      allow_failure: true
  needs:
    - job: "prepare code"
      artifacts: true
    - job: "datadog-setup.php"
      artifacts: true
    - job: "package extension (bundles): [amd64, x86_64-unknown-linux-gnu]"
      artifacts: true
  script:
    - |
      if [ "$CI_COMMIT_REF_NAME" = "master" ]; then
        echo UPSTREAM_TRACER_VERSION=dev-master > upstream.env
      else
        echo "UPSTREAM_TRACER_VERSION=$(<VERSION)" > upstream.env
      fi
    - cp packages/dd-library-php-*-x86_64-linux-gnu.tar.gz dd-library-php-x86_64-linux-gnu.tar.gz
    - tar -cf 'datadog-setup-x86_64-linux-gnu.tar' 'datadog-setup.php' 'dd-library-php-x86_64-linux-gnu.tar.gz'
  artifacts:
    paths:
      - 'upstream.env'
      - 'datadog-setup-x86_64-linux-gnu.tar'

deploy_to_reliability_env:
  stage: shared-pipeline-publish
  allow_failure: true
  needs:
    - job: "bundle for reliability env"
  rules:
    - if: $NIGHTLY_BUILD == "true"
      when: on_success
    - when: manual
      allow_failure: true
  # Global variables (GIT_SUBMODULE_*) are forwarded downstream and override the reliability-env checkout.
  inherit:
    variables: [ RELIABILITY_ENV_BRANCH ]
  trigger:
    project: DataDog/apm-reliability/datadog-reliability-env
    branch: $RELIABILITY_ENV_BRANCH
  variables:
    UPSTREAM_PACKAGE_JOB: "bundle for reliability env"
    UPSTREAM_PROJECT_ID: $CI_PROJECT_ID
    UPSTREAM_PROJECT_NAME: $CI_PROJECT_NAME
    UPSTREAM_PIPELINE_ID: $CI_PIPELINE_ID
    UPSTREAM_BRANCH: $CI_COMMIT_REF_NAME
    UPSTREAM_COMMIT_SHA: $CI_COMMIT_SHA

"generate github token":
  stage: pre-release
  image: registry.ddbuild.io/images/dd-octo-sts-ci-base:2025.06-1
  tags: [ "arch:amd64" ]
  only:
    refs:
      - /^ddtrace-.*$/
  needs:
    - job: "datadog-setup.php"
      artifacts: false
    - job: "package extension windows"
      artifacts: false
<?php foreach ($build_platforms as $platform): ?>
<?php foreach (package_extension_jobs($platform) as $job): ?>
    - job: "<?= $job ?>"
      artifacts: false
<?php endforeach; ?>
<?php endforeach; ?>
  id_tokens:
    DDOCTOSTS_ID_TOKEN:
      aud: dd-octo-sts
  script:
    - echo "Generating GitHub token for release..."
    - dd-octo-sts debug --scope DataDog/dd-trace-php --policy gitlab-ci-publish-release
    - dd-octo-sts token --scope DataDog/dd-trace-php --policy gitlab-ci-publish-release > github_token.txt
    # Verify token works
    - export GITHUB_TOKEN=$(cat github_token.txt)
    - 'curl -f --retry 5 --retry-delay 2 --retry-connrefused -H "Authorization: token $GITHUB_TOKEN" https://api.github.com/repos/DataDog/dd-trace-php | jq -r .name'
    - echo "Token generated and verified successfully"
  artifacts:
    paths:
      - github_token.txt
    expire_in: 1 hour
    when: on_success
  variables:
    # Prevent token from appearing in logs
    GITHUB_TOKEN: "[MASKED]"

"upload SSI debug symbols":
  stage: pre-release
  image: registry.ddbuild.io/images/bazel:dynamic-22.04
  tags: [ "arch:amd64" ]
  only:
    - tags
  needs:
<?php
foreach ($arch_targets as $arch) {
?>
    - job: "package loader: [<?= $arch ?>]"
      artifacts: true
<?php
}
?>
  before_script:
    - mkdir build
    - find packages -name "*.tar.gz" -exec tar xzf {} -C build/ \;
  script:
    - export DATADOG_API_KEY_PROD=$(aws ssm get-parameter --region us-east-1 --name ci.async-profiler-build.api_key_public_symbols_prod_us1 --with-decryption --query "Parameter.Value" --out text)
    - export DATADOG_API_KEY_STAGING=$(aws ssm get-parameter --region us-east-1 --name ci.async-profiler-build.api_key_public_symbols_staging --with-decryption --query "Parameter.Value" --out text)
    - DATADOG_API_KEY=$DATADOG_API_KEY_STAGING DATADOG_SITE=datad0g.com DD_BETA_COMMANDS_ENABLED=1 datadog-ci elf-symbols upload --disable-git ./build
    - DATADOG_API_KEY=$DATADOG_API_KEY_PROD DATADOG_SITE=datadoghq.com DD_BETA_COMMANDS_ENABLED=1 datadog-ci elf-symbols upload --disable-git ./build

"publish release to github":
  stage: release
  image: registry.ddbuild.io/images/mirror/php:8.2-cli
  tags: [ "arch:amd64" ]
  variables: # enough memory for the individual artifacts
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 5Gi
  only:
    refs:
      - /^ddtrace-.*$/
  needs:
    - job: "generate github token"
      artifacts: true
    - job: "datadog-setup.php"
      artifacts: true
    - job: "package extension windows"
      artifacts: true
<?php foreach ($build_platforms as $platform): ?>
<?php foreach (package_extension_jobs($platform) as $job): ?>
    - job: "<?= $job ?>"
      artifacts: true
<?php endforeach; ?>
<?php endforeach; ?>
  script:
    - echo "Using pre-generated GitHub token for release..."
    - export GITHUB_RELEASE_PAT=$(cat github_token.txt)
    - php -d memory_limit=4G tooling/ci/create_release.php packages
  after_script:
    # Clean up token file (token will expire automatically in 1 hour)
    - rm -f github_token.txt
  variables:
    # Prevent token from appearing in logs
    GITHUB_RELEASE_PAT: "[MASKED]"
