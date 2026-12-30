<?php

include "generate-common.php";

$ecrLoginSnippet = <<<'EOT'
    - |
      if [ "${ARCH}" = "amd64" ]; then
        .gitlab/download-file.sh "https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip" "awscliv2.zip" || exit $?
      else
        .gitlab/download-file.sh "https://awscli.amazonaws.com/awscli-exe-linux-aarch64.zip" "awscliv2.zip" || exit $?
      fi
      unzip awscliv2.zip > /dev/null
      ./aws/install
      aws --version
    - |
      echo Assuming ddbuild-agent-ci role
      roleoutput="$(aws sts assume-role --role-arn arn:aws:iam::669783387624:role/ddbuild-dd-trace-php-ci \
        --external-id ddbuild-dd-trace-php-ci --role-session-name RoleSession)"

      export AWS_ACCESS_KEY_ID="$(echo "$roleoutput" | jq -r '.Credentials.AccessKeyId')"
      export AWS_SECRET_ACCESS_KEY="$(echo "$roleoutput" | jq -r '.Credentials.SecretAccessKey')"
      export AWS_SESSION_TOKEN="$(echo "$roleoutput" | jq -r '.Credentials.SessionToken')"
      echo "AWS_ACCESS_KEY_ID: $AWS_ACCESS_KEY_ID"

      echo "Logging in to ECR"
      aws ecr get-login-password | docker login --username AWS --password-stdin 669783387624.dkr.ecr.us-east-1.amazonaws.com
EOT;

// Keep these groups aligned with allPushTasks in gradle/images.gradle.
$appsecImageTagGroups = [];
foreach ($all_minor_major_targets as $version) {
    $tags = [];
    foreach (["php", "apache2-mod-php", "apache2-fpm-php", "nginx-fpm-php"] as $prefix) {
        foreach (["release", "debug", "release-zts"] as $variant) {
            $tags[] = "$prefix-$version-$variant";
        }
    }
    $appsecImageTagGroups["PHP $version"] = $tags;
}
$appsecImageTagGroups["other"] = [
    "toolchain",
    "php-deps",
    "frankenphp-8.4-release-zts",
    "php-buildonly-rust",
    "nginx-fpm-php-8.5-release-musl",
    "apache2-mod-php-8.5-release-zts-musl",
];
?>
variables:
  FF_ENABLE_BASH_EXIT_CODE_CHECK: "true"
  FF_USE_NEW_BASH_EVAL_STRATEGY: "true"
  MAVEN_REPOSITORY_PROXY: "https://depot-read-api-java.us1.ddbuild.io/magicmirror/magicmirror/@current/"
  CI_REGISTRY_USER:
    value: ""
    description: "Your docker hub username"
  CI_REGISTRY_TOKEN:
    value: ""
    description: "Your docker hub personal access token, can be created following this doc https://docs.docker.com/docker-hub/access-tokens/#create-an-access-token"
  CI_REGISTRY:
    value: "docker.io"
  APPSEC_IMAGE_REPO: "registry.ddbuild.io/ci/dd-trace-php/dd-appsec-php-ci"

stages:
  - test
  - docker-build
  - docker-publish

.appsec_test:
  tags: [ "arch:${ARCH}" ]
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  before_script:
<?php unset_dd_runner_env_vars() ?>
    - sudo apt install -y clang-tidy-21 libc++-21-dev libc++abi-21-dev
    - mkdir -p appsec/build boost-cache boost-cache
  cache:
    - key: "appsec boost cache"
      paths:
        - boost-cache

.docker_push_job:
  stage: docker-build
  timeout: 3h
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  before_script:
<?php echo $ecrLoginSnippet, "\n"; ?>
    - .gitlab/apt-install-ubuntu.sh openjdk-17-jre-headless || exit $?

.appsec_image_publish:
  stage: docker-publish
  needs:
    - "push appsec docker images multiarch"
  image: registry.ddbuild.io/agent-delivery/dd-pkg:v0.10.0@sha256:8be3aa0cf72ceebe98f1683af84b943fec34d3ca410530f6301f13b6b6894eb1
  tags: [ "arch:arm64" ]
  variables:
    IMG_REGISTRIES: "dev"
    IMG_SIGNING: "false"
    PUBLIC_IMAGES_PUBLISH_TIMEOUT: "1800"
  script:
    - |
      set -euo pipefail
      dd-pkg version

      read -r -a tags <<< "${TAGS}"
      pids=()
      for tag in "${tags[@]}"; do
        (
          set -o pipefail
          dd-pkg publish-image \
            --timeout "${PUBLIC_IMAGES_PUBLISH_TIMEOUT}" \
            --poll-interval 30 \
            --signing="${IMG_SIGNING}" \
            --registries "${IMG_REGISTRIES}" \
            --sources "${APPSEC_IMAGE_REPO}:${tag}" \
            --destinations "dd-appsec-php-ci:${tag}" 2>&1 \
            | sed -u "s/^/[${tag}] /"
        ) &
        pids+=("$!")
      done

      failed=0
      for i in "${!pids[@]}"; do
        if wait "${pids[$i]}"; then
          echo "Published ${tags[$i]}"
        else
          echo "Failed to publish ${tags[$i]}" >&2
          failed=1
        fi
      done
      exit "${failed}"

# G3.10: in the debug-zts and debug-zts-asan legs the native layer must be on:
# curl_linkage_info.phpt fails (never skips) when it is off, which the other
# curl phpts would otherwise hide by skipping. Its SKIPIF can still skip (no
# testing functions, unknown platform) and run-tests exits 0 on a skip, so the
# zts legs and the pinned leg also fail when the run lists it as SKIP.
"test appsec extension":
  stage: test
  extends: .appsec_test
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-${PHP_MAJOR_MINOR}_bookworm-19
  variables:
    KUBERNETES_CPU_REQUEST: 3
    KUBERNETES_CPU_LIMIT: 3
    KUBERNETES_MEMORY_REQUEST: 6Gi
    KUBERNETES_MEMORY_LIMIT: 6Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 3Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 3Gi
    TEST_PHP_JUNIT: "${CI_PROJECT_DIR}/artifacts/tests/appsec-extension-tests.xml"
  parallel:
    matrix:
      - PHP_MAJOR_MINOR: *all_minor_major_targets
        ARCH: *arch_targets
        SWITCH_PHP_VERSION: debug
      - PHP_MAJOR_MINOR: *no_asan_minor_major_targets
        ARCH: *arch_targets
        SWITCH_PHP_VERSION: debug-zts
      - PHP_MAJOR_MINOR: *asan_minor_major_targets
        ARCH: *arch_targets
        SWITCH_PHP_VERSION: debug-zts-asan
  script:
    - switch-php $SWITCH_PHP_VERSION
    - mkdir -p "${CI_PROJECT_DIR}/artifacts/tests"
    - cd appsec/build
    - if [[ "$SWITCH_PHP_VERSION" == *"asan"* ]]; then ASAN_FLAG=ON; else ASAN_FLAG=OFF; fi
    # FetchContent downloads boost and rapidjson at configure time: a Depot 503 or a boost transfer error there exits 75 and is retried.
    - "../../.gitlab/run-with-retryable-download.sh cmake .. -DCMAKE_BUILD_TYPE=Debug
      -DCMAKE_CXX_FLAGS='-stdlib=libc++' -DCMAKE_CXX_LINK_FLAGS='-stdlib=libc++'
	  -DDD_APPSEC_TESTING=ON -DBOOST_CACHE_PREFIX=$CI_PROJECT_DIR/boost-cache
      -DENABLE_ASAN=$ASAN_FLAG || exit $?"
    # The C harnesses (linkage, collector, handle probe, calibration) are not dependencies of xtest: they are explicit steps on every leg.
    - make -j 4 curl_linkage_test || exit $?
    - make -j 4 curl_collect_test || exit $?
    - make -j 4 curl_handle_validate_test || exit $?
    - make -j 4 curl_calibrate_test || exit $?
    - ASAN_OPTIONS=malloc_context_size=0 ../../.gitlab/run-with-retryable-download.sh make -j 4 xtest 2>&1 | tee xtest.log; test "${PIPESTATUS[0]}" -eq 0 || exit 1
    - if [[ "$SWITCH_PHP_VERSION" == *zts* ]] && grep -E '^SKIP .*curl_linkage_info' xtest.log; then echo "curl_linkage_info.phpt skipped (G3.10)"; exit 1; fi
  after_script:
    - .gitlab/silent-upload-junit-to-datadog.sh "test.source.file:appsec/"
  artifacts:
    reports:
      junit: "artifacts/tests/*.xml"
    paths:
      - "artifacts/"
    when: "always"

<?php
// G10.3, G10.4: one leg runs every curl phpt against a libcurl pinned below
// 7.80, on every pipeline. The libcurl builds are in the image of
// dockerfiles/ci/libcurl (built by the ci-images pipeline), which is not the
// image the tests run in: a job running in it copies the lib/ directories to
// an artifact, and the test job selects one with LD_LIBRARY_PATH, so PHP is not
// rebuilt. The builds carry versioned symbols (as the distro's), so ld.so
// prints no "no version information available" line into the phpt output
// (Q10.1). The leg expects 7.79.1: curl_linkage_info.phpt compares that to
// the libcurl the extension resolved and to curl_version().
$pinnedLibcurl = "7.79.1";
// the image tag comes from the .env that generate-ci-images.php builds it from
preg_match('/^LIBCURL_IMAGE_VERSION=(\S+)/m',
    file_get_contents(__DIR__ . "/../dockerfiles/ci/libcurl/.env"), $m);
$libcurlImageTag = "libcurl-" . $m[1];
foreach ($arch_targets as $arch_target):
?>

"appsec libcurl builds <?= $arch_target ?>":
  stage: test
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:<?= $libcurlImageTag, "\n" ?>
  tags: [ "arch:<?= $arch_target ?>" ]
  interruptible: true
  variables:
    KUBERNETES_CPU_REQUEST: 1
    KUBERNETES_MEMORY_REQUEST: 1Gi
  script:
    - mkdir -p libcurl-builds
    - cp -a /opt/libcurl/. libcurl-builds/
    - ls libcurl-builds
  artifacts:
    paths:
      - libcurl-builds/
    expire_in: 1 day

"test appsec extension libcurl <?= $pinnedLibcurl ?> <?= $arch_target ?>":
  stage: test
  extends: .appsec_test
  needs:
    - "appsec libcurl builds <?= $arch_target ?>"
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.3_bookworm-15
  variables:
    ARCH: <?= $arch_target, "\n" ?>
    SWITCH_PHP_VERSION: debug
    KUBERNETES_CPU_REQUEST: 3
    KUBERNETES_CPU_LIMIT: 3
    KUBERNETES_MEMORY_REQUEST: 6Gi
    KUBERNETES_MEMORY_LIMIT: 6Gi
    KUBERNETES_HELPER_CPU_REQUEST: 1
    KUBERNETES_HELPER_CPU_LIMIT: 1
    KUBERNETES_HELPER_MEMORY_REQUEST: 3Gi
    KUBERNETES_HELPER_MEMORY_LIMIT: 3Gi
    # the version curl_linkage_info.phpt expects the process to be bound to
    DD_APPSEC_TEST_EXPECTED_LIBCURL: "<?= $pinnedLibcurl ?>"
  script:
    - switch-php $SWITCH_PHP_VERSION
    - mkdir -p "${CI_PROJECT_DIR}/artifacts/tests"
    - cd appsec/build
    - "../../.gitlab/run-with-retryable-download.sh cmake .. -DCMAKE_BUILD_TYPE=Debug
      -DCMAKE_CXX_FLAGS='-stdlib=libc++' -DCMAKE_CXX_LINK_FLAGS='-stdlib=libc++'
      -DDD_APPSEC_TESTING=ON -DBOOST_CACHE_PREFIX=$CI_PROJECT_DIR/boost-cache
      -DENABLE_ASAN=OFF || exit $?"
    # Build with the system libcurl (cmake and the compilers load it too); only
    # the tests run against the pinned one.
    - make -j 4 xtest-prepare ddtrace mock_helper || exit $?
    # Every curl phpt (the below-7.80 tests included), and none other.
    - export TESTS="$(cd ..; ls tests/extension/curl_*.phpt | tr '\n' ' ')"
    - export LD_LIBRARY_PATH="$CI_PROJECT_DIR/libcurl-builds/$DD_APPSEC_TEST_EXPECTED_LIBCURL/lib"
    - test -n "$DD_APPSEC_TEST_EXPECTED_LIBCURL" || exit 1
    - ls "$LD_LIBRARY_PATH"
    # The calibration harness scans the private struct of the real libcurl the
    # process is bound to: it must also run against the pinned one (it prints
    # the version it loaded).
    - make -j 4 curl_calibrate_test 2>&1 | tee calibrate.log; test "${PIPESTATUS[0]}" -eq 0 || exit 1
    - grep -E "^libcurl $DD_APPSEC_TEST_EXPECTED_LIBCURL " calibrate.log || exit 1
    - make -j 4 xtest 2>&1 | tee xtest.log; test "${PIPESTATUS[0]}" -eq 0 || exit 1
    - if grep -E '^SKIP .*curl_linkage_info' xtest.log; then echo "curl_linkage_info.phpt skipped (G10.4)"; exit 1; fi
<?php
endforeach;
?>

.appsec_integration_tests:
  stage: test
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble # TODO: use a proper docker image with java pre-installed?
  tags: [ "docker-in-docker:amd64" ]
  variables:
    KUBERNETES_CPU_REQUEST: 8
    KUBERNETES_MEMORY_REQUEST: 24Gi
    KUBERNETES_MEMORY_LIMIT: 30Gi
    DOCKER_LOOPBACK_SIZE: 30G
    ARCH: amd64
    GRADLE_USER_HOME: "$CI_PROJECT_DIR/.gradle-home"
    DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED: "0"
  before_script:
<?php echo $ecrLoginSnippet, "\n"; ?>
<?php dockerhub_login() ?>
  script:
    - .gitlab/apt-install-ubuntu.sh openjdk-17-jre-headless || exit $?
    - find "$CI_PROJECT_DIR"/appsec/tests/integration/build || true
    - |
      cd appsec/tests/integration
      CACHE_PATH=build/php-appsec-volume-caches-${ARCH}.tar.gz
      if [ -f "$CACHE_PATH" ]; then
        echo "Loading cache from $CACHE_PATH"
        TERM=dumb ./gradlew loadCaches --info
      fi

      # Gradle forwards the appsec CMake output: a Depot 503 in its FetchContent exits 75, which is retried.
      TERM=dumb ../../../.gitlab/run-with-retryable-download.sh ./gradlew $targets --info -Pbuildscan --scan -PcheckCoreDumps -PwithFatLTO || exit $?
      TERM=dumb ./gradlew saveCaches --info
  after_script:
    - mkdir -p "${CI_PROJECT_DIR}/artifacts"
    - find appsec/tests/integration/build/test-results -name "*.xml" -exec cp --parents '{}' "${CI_PROJECT_DIR}/artifacts/" \;
    - .gitlab/silent-upload-junit-to-datadog.sh "test.source.file:appsec/"
  artifacts:
    reports:
      junit: "artifacts/**/test-results/**/TEST-*.xml"
    paths:
      - "artifacts/"
    when: "always"
  cache:
    - key: "appsec int test cache"
      paths:
        - appsec/tests/integration/build/*.tar.gz
        - .gradle-home/wrapper/dists/

"appsec integration tests":
  extends: .appsec_integration_tests
  parallel:
    matrix:
      - targets:
          - test7.0-release
          - test7.0-release-zts
          - test7.1-release
          - test7.1-release-zts
          - test7.2-release
          - test7.2-release-zts
          - test7.3-release
          - test7.3-release-zts
          - test7.4-release
          - test7.4-release-zts
          - test8.0-release
          - test8.0-release-zts
          - test8.1-release
          - test8.1-release-zts
          - test8.2-release
          - test8.2-release-zts
          - test8.3-release
          - test8.3-release-zts
          - test8.4-release
          - test8.4-release-zts
          - test8.5-release
          - test8.5-release-zts
          - test8.6-release
          - test8.6-release-zts
          - test8.5-release-musl
          - test8.5-release-zts-musl

"appsec integration tests (ssi)":
  extends: .appsec_integration_tests
  parallel:
    matrix:
      - targets:
          - test8.3-release-ssi

"build and test appsec crates":
  stage: test
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: [ "docker-in-docker:amd64" ]
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    KUBERNETES_CPU_REQUEST: 4
    KUBERNETES_MEMORY_REQUEST: 8Gi
    KUBERNETES_MEMORY_LIMIT: 10Gi
    ARCH: amd64
  before_script:
<?php echo $ecrLoginSnippet, "\n"; ?>
<?php dockerhub_login() ?>
  script:
    - .gitlab/apt-install-ubuntu.sh openjdk-17-jre-headless || exit $?
    - |
      cd appsec/tests/integration
      CACHE_PATH=build/php-appsec-volume-caches-${ARCH}.tar.gz
      if [ -f "$CACHE_PATH" ]; then
        echo "Loading cache from $CACHE_PATH"
        TERM=dumb ./gradlew loadCaches --info
      fi
      TERM=dumb ./gradlew testHelperRust testAppsecBody --info -Pbuildscan --scan -PwithFatLTO
      TERM=dumb ./gradlew saveCaches --info
  cache:
    - key: "appsec int test cache"
      paths:
        - appsec/tests/integration/build/*.tar.gz
        - .gradle-home/wrapper/dists/

"appsec crates code coverage":
  stage: test
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: [ "docker-in-docker:amd64" ]
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    KUBERNETES_CPU_REQUEST: 4
    KUBERNETES_MEMORY_REQUEST: 8Gi
    KUBERNETES_MEMORY_LIMIT: 10Gi
    ARCH: amd64
  before_script:
<?php echo $ecrLoginSnippet, "\n"; ?>
<?php dockerhub_login() ?>
  script:
    - .gitlab/apt-install-ubuntu.sh openjdk-17-jre-headless || exit $?
    - |
      cd appsec/tests/integration
      CACHE_PATH=build/php-appsec-volume-caches-${ARCH}.tar.gz
      if [ -f "$CACHE_PATH" ]; then
        echo "Loading cache from $CACHE_PATH"
        TERM=dumb ./gradlew loadCaches --info
      fi
      # Run unit tests with coverage instrumentation
      TERM=dumb ./gradlew coverageHelperRust coverageAppsecBody --info -Pbuildscan --scan -PwithFatLTO
      TERM=dumb ./gradlew saveCaches --info
    - |
      echo "Extracting coverage data from Docker volume"
      mkdir -p "$CI_PROJECT_DIR"/appsec/helper-rust "$CI_PROJECT_DIR"/components-rs/appsec_body
      docker run --rm -v php-helper-rust-coverage:/vol alpine cat /vol/coverage-unit.lcov > "$CI_PROJECT_DIR"/appsec/helper-rust/coverage-unit.lcov
      docker run --rm -v php-appsec-body-coverage:/vol alpine cat /vol/coverage-unit.lcov > "$CI_PROJECT_DIR"/components-rs/appsec_body/coverage-unit.lcov
    - |
      cd "$CI_PROJECT_DIR"
      DD_COVERAGE_FLAGS=helper-rust-unit \
        .gitlab/upload-code-coverage-to-datadog.sh appsec/helper-rust/coverage-unit.lcov
      DD_COVERAGE_FLAGS=appsec-body-unit \
        .gitlab/upload-code-coverage-to-datadog.sh components-rs/appsec_body/coverage-unit.lcov
  artifacts:
    paths:
      - appsec/helper-rust/coverage-unit.lcov
      - components-rs/appsec_body/coverage-unit.lcov
    when: always
  cache:
    - key: "appsec int test cache"
      paths:
        - appsec/tests/integration/build/*.tar.gz
        - .gradle-home/wrapper/dists/

"helper-rust integration coverage":
  stage: test
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: [ "docker-in-docker:amd64" ]
  interruptible: true
  rules:
    - if: $CI_COMMIT_BRANCH == "master"
      interruptible: false
    - when: on_success
  variables:
    KUBERNETES_CPU_REQUEST: 8
    KUBERNETES_MEMORY_REQUEST: 24Gi
    KUBERNETES_MEMORY_LIMIT: 30Gi
    # Coverage instrumentation makes this build strictly bigger than the 30G
    # its non-coverage sibling needs, and the DinD helper only defaults to 20G.
    DOCKER_LOOPBACK_SIZE: 50G
    ARCH: amd64
    GRADLE_USER_HOME: "$CI_PROJECT_DIR/.gradle-home"
  before_script:
<?php echo $ecrLoginSnippet, "\n"; ?>
<?php dockerhub_login() ?>
  script:
    - .gitlab/apt-install-ubuntu.sh openjdk-17-jre-headless || exit $?
    - |
      cd appsec/tests/integration
      CACHE_PATH=build/php-appsec-volume-caches-${ARCH}.tar.gz
      if [ -f "$CACHE_PATH" ]; then
        echo "Loading cache from $CACHE_PATH"
        TERM=dumb ./gradlew loadCaches --info
      fi

      echo "=== disk before buildPortableLibdatadogPhp ==="
      df -h /
      docker system df
      docker run --rm -v php-portable-libdatadog-php:/vol alpine df -h /vol

      # Keep the exit status but always report disk after the build: an
      # exhausted loopback is the hypothesis these numbers exist to settle.
      TERM=dumb ./gradlew buildPortableLibdatadogPhp \
        --info -Pbuildscan --scan -PuseHelperRustCoverage -PwithFatLTO && rc=0 || rc=$?

      echo "=== disk after buildPortableLibdatadogPhp (gradle exit $rc) ==="
      df -h /
      docker system df
      docker run --rm -v php-portable-libdatadog-php:/vol alpine df -h /vol
      [ "$rc" -eq 0 ] || exit "$rc"

      # Coverage-instrumented artifacts are bulky: this leaves ~6G of cargo
      # intermediates in php-portable-libdatadog-php, over a quarter of the
      # ~20G available, and the tests then run the disk out. The build copies
      # libdatadog_php.so out of the target directory, and that copy is what
      # both the tests and the coverage report use, so the intermediates are
      # dead weight from here on. Unlike the cargo caches, this volume is not
      # part of loadCaches/saveCaches, so nothing later reuses them either.
      # Dropped here rather than in the Gradle task so local incremental
      # rebuilds keep working.
      docker run --rm -v php-portable-libdatadog-php:/vol alpine \
        rm -rf /vol/cargo-target
      # Gradle forwards the appsec CMake output: a Depot 503 in its FetchContent exits 75, which is retried.
      TERM=dumb ../../../.gitlab/run-with-retryable-download.sh ./gradlew test8.3-release-ssi test8.4-release-zts-ssi \
        --info -Pbuildscan --scan -PcheckCoreDumps -PuseHelperRustCoverage -PwithFatLTO || exit $?
      TERM=dumb ./gradlew saveCaches --info
    - |
      cd "$CI_PROJECT_DIR"
      DD_COVERAGE_FLAGS=helper-rust-integration-8.3-release-ssi \
        .gitlab/upload-code-coverage-to-datadog.sh \
          appsec/tests/integration/build/reports/coverage/8.3-release-ssi/helper-rust-integration.lcov
      DD_COVERAGE_FLAGS=helper-rust-integration-8.4-release-zts-ssi \
        .gitlab/upload-code-coverage-to-datadog.sh \
          appsec/tests/integration/build/reports/coverage/8.4-release-zts-ssi/helper-rust-integration.lcov
  after_script:
    - mkdir -p "${CI_PROJECT_DIR}/artifacts"
    - find appsec/tests/integration/build/test-results -name "*.xml" -exec cp --parents '{}' "${CI_PROJECT_DIR}/artifacts/" \; || true
    - cp -r appsec/tests/integration/build/test-logs "${CI_PROJECT_DIR}/artifacts/" 2>/dev/null || true
    - .gitlab/silent-upload-junit-to-datadog.sh "test.source.file:appsec/"
  artifacts:
    reports:
      junit: "artifacts/**/test-results/**/TEST-*.xml"
    paths:
      - "artifacts/"
      - appsec/tests/integration/build/reports/coverage/*/helper-rust-integration.lcov
    when: always
  cache:
    - key: "appsec int test cache"
      paths:
        - appsec/tests/integration/build/*.tar.gz
        - .gradle-home/wrapper/dists/

"appsec code coverage":
  stage: test
  extends: .appsec_test
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.3_bookworm-19
  variables:
    KUBERNETES_CPU_REQUEST: 3
    KUBERNETES_MEMORY_REQUEST: 3Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    ARCH: amd64
  script:
    - |
      echo "Installing dependencies"
      sudo apt-get update && sudo apt-get install -y jq gcovr llvm-21 clang-21
    - cd appsec/build
    - |
      ../../.gitlab/run-with-retryable-download.sh cmake .. -DCMAKE_BUILD_TYPE=Debug -DDD_APPSEC_ENABLE_COVERAGE=ON \
        -DDD_APPSEC_TESTING=ON -DDD_APPSEC_DDTRACE_ALT=ON -DCMAKE_CXX_FLAGS="-stdlib=libc++" \
        -DCMAKE_C_COMPILER=/usr/bin/clang-21 -DCMAKE_CXX_COMPILER=/usr/bin/clang++-21 \
        -DCMAKE_CXX_LINK_FLAGS="-stdlib=libc++" \
        -DBOOST_CACHE_PREFIX="$CI_PROJECT_DIR/boost-cache" || exit $?
    - |
      export PATH=$PATH:$HOME/.cargo/bin
      LLVM_PROFILE_FILE="/tmp/cov-ext/%p.profraw" \
        VERBOSE=1 ../../.gitlab/run-with-retryable-download.sh make -j 4 xtest || exit $?
    - |
      cd /tmp/cov-ext
      llvm-profdata-21 merge -sparse *.profraw -o default.profdata
      llvm-cov-21 export "$CI_PROJECT_DIR"/appsec/build/ddtrace.so \
        -format=lcov -instr-profile=default.profdata \
        "$CI_PROJECT_DIR"/appsec/src/extension \
        > "$CI_PROJECT_DIR"/appsec/build/coverage-ext.lcov
    - |
      echo "Uploading coverage to Datadog"
      cd "$CI_PROJECT_DIR"
      .gitlab/upload-code-coverage-to-datadog.sh appsec/build/coverage-ext.lcov

"push appsec images":
  extends: .docker_push_job
  tags: [ "docker-in-docker:${ARCH}" ]
  variables:
    KUBERNETES_CPU_REQUEST: 8
    KUBERNETES_MEMORY_REQUEST: 16Gi
    KUBERNETES_MEMORY_LIMIT: 24Gi
    # The DinD helper defaults to 20G, but this job retains >100 images with
    # shared layers while it builds and pushes the complete matrix.
    DOCKER_LOOPBACK_SIZE: 100G
    DOCKER_LOOPBACK_PATH: "/var"
  parallel:
    matrix:
      - ARCH: ["amd64", "arm64"]
  rules:
    - when: manual
      allow_failure: true
  needs: []
  artifacts:
    when: on_failure
    paths:
      - appsec/tests/integration/appsec-image-push.log.gz
  script:
    - cd appsec/tests/integration
    - |
      set +e
      TERM=dumb ./gradlew pushAll --info -Pbuildscan --scan \
        -PfloatingImageTags -PdockerArch="${ARCH}" \
        -PpushRepo="${APPSEC_IMAGE_REPO}" 2>&1 | tee appsec-image-push.log
      gradle_status="${PIPESTATUS[0]}"
      set -e
      if [ "$gradle_status" -ne 0 ]; then
        gzip appsec-image-push.log
        exit "$gradle_status"
      fi

"push appsec docker images multiarch":
  extends: .docker_push_job
  tags: [ "arch:amd64" ]
  id_tokens:
    DDSIGN_ID_TOKEN:
      aud: image-integrity
  before_script:
    - .gitlab/apt-install-ubuntu.sh openjdk-17-jre-headless || exit $?
  variables:
    KUBERNETES_CPU_REQUEST: 2
    KUBERNETES_MEMORY_REQUEST: 4Gi
    KUBERNETES_MEMORY_LIMIT: 6Gi
    ARCH: amd64
  needs:
    - "push appsec images"
  script:
    - cd appsec/tests/integration
    - |
      TERM=dumb ./gradlew signMultiArch --info -Pbuildscan --scan \
        -PfloatingImageTags -PpushRepo="${APPSEC_IMAGE_REPO}"

<?php foreach ($appsecImageTagGroups as $group => $tags): ?>
"publish appsec docker images: <?= $group ?>":
  extends: .appsec_image_publish
  variables:
    TAGS: >-
<?php foreach ($tags as $tag): ?>
      <?= $tag, "\n" ?>
<?php endforeach; ?>
<?php endforeach; ?>

# Publishing rewrites the multi-arch indexes, so their Docker Hub digests,
# which tag_mappings.gradle pins, only exist there. Copy them back next to the
# per-arch images they list, for environments that can't pull from Docker Hub.
.appsec_image_dockerhub_index_copy:
  extends: .docker_push_job
  stage: docker-publish
  tags: [ "arch:amd64" ]
  variables:
    KUBERNETES_CPU_REQUEST: 1
    KUBERNETES_MEMORY_REQUEST: 2Gi
    KUBERNETES_MEMORY_LIMIT: 4Gi
    ARCH: amd64
  before_script:
<?php echo $ecrLoginSnippet, "\n"; ?>
  script:
    - |
      read -r -a tags <<< "${TAGS}"
      .gitlab/copy-appsec-dockerhub-indexes.sh "${APPSEC_IMAGE_REPO}" "${tags[@]}"

<?php foreach ($appsecImageTagGroups as $group => $tags): ?>
"copy appsec docker hub indexes: <?= $group ?>":
  extends: .appsec_image_dockerhub_index_copy
  needs:
    - "publish appsec docker images: <?= $group ?>"
  variables:
    TAGS: >-
<?php foreach ($tags as $tag): ?>
      <?= $tag, "\n" ?>
<?php endforeach; ?>
<?php endforeach; ?>

"appsec lint":
  stage: test
  extends: .appsec_test
  image: registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci:php-8.3_bookworm-19
  variables:
    KUBERNETES_CPU_REQUEST: 3
    KUBERNETES_MEMORY_REQUEST: 9Gi
    KUBERNETES_MEMORY_LIMIT: 10Gi
    ARCH: amd64
  script:
    - sudo apt install -y clang-format-21
    - cd appsec/build
    - |
      cmake .. -DCMAKE_BUILD_TYPE=Debug -DDD_APPSEC_ENABLE_COVERAGE=OFF \
        -DDD_APPSEC_TESTING=OFF -DDD_APPSEC_DDTRACE_ALT=ON -DCMAKE_CXX_FLAGS="-stdlib=libc++" \
        -DCMAKE_CXX_LINK_FLAGS="-stdlib=libc++" \
        -DBOOST_CACHE_PREFIX="$CI_PROJECT_DIR/boost-cache" \
        -DCLANG_TIDY=/usr/bin/run-clang-tidy-21 \
        -DCLANG_FORMAT=/usr/bin/clang-format-21
    - make format tidy
