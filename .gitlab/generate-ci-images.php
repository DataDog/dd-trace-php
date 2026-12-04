<?php

/**
 * Generates the CI image build + publish GitLab child pipeline.
 *
 * Source of truth (NO duplication):
 *   - each $dirs compose file      : service name -> image:TAG
 *   - each $dirs .env              : $BOOKWORM_NEXT_VERSION etc.
 *
 * The compose service name is the `docker buildx bake` target and the build
 * matrix value; the `image:` tag (with env vars resolved) is the published tag.
 * This script prints a literal preamble (stages, job templates), then loops
 * over the parsed compose services to emit, per Linux OS, one build matrix job
 * over PHP versions (bake builds and pushes the multi-arch image, then ddsign
 * signs it) plus a manual publish matrix job that mirrors the tags to the public
 * registries. Windows is emitted the same way but single-arch (no manifest) with its
 * own build runner/script; its images are signed by a separate Linux job
 * (ddsign has no Windows binary), see .image_sign. Last come the manual retag
 * jobs that start a new generation by copying the current images, see
 * .image_retag.
 */

$root = dirname(__DIR__);

// Load KEY=VALUE pairs from a .env file (used by substitute()).
function parse_env(string $path): array
{
    $env = [];
    foreach (@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $line, $m)) {
            $env[$m[1]] = $m[2];
        }
    }
    return $env;
}

function substitute(string $s, array $env): string
{
    return preg_replace_callback('/\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?/', function ($m) use ($env) {
        return $env[$m[1]] ?? $m[0];
    }, $s);
}

// Compose's own filename precedence; the first that exists wins.
function compose_file(string $dir): string
{
    foreach (["compose.yaml", "compose.yml", "docker-compose.yaml", "docker-compose.yml"] as $name) {
        if (is_file("$dir/$name")) {
            return "$dir/$name";
        }
    }
    return "$dir/compose.yaml"; // nonexistent: the caller fails on the empty parse
}

// Parse a compose file into [service => tag], preserving file order.
function parse_compose(string $path, array $env): array
{
    $services = [];
    $cur = null;
    $inServices = false;
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^services:\s*$/', $line)) {
            $inServices = true;
            continue;
        }
        if (!$inServices) {
            continue;
        }
        if (preg_match('/^\S/', $line)) { // back to a top-level key
            $inServices = false;
            continue;
        }
        if (preg_match('/^  ([A-Za-z0-9][A-Za-z0-9._-]*):\s*$/', $line, $m)) {
            $cur = $m[1];
            $services[$cur] = null;
            continue;
        }
        // image: ${CI_REGISTRY_IMAGE:-...}:TAG   (first image: wins per service)
        if ($cur !== null && $services[$cur] === null
            && preg_match('/^    image:\s*[\'"]?\$\{[^}]+\}:([^\s\'"]+)/', $line, $m)) {
            $services[$cur] = substitute($m[1], $env);
        }
    }
    return array_filter($services, fn($v) => $v !== null);
}

$dirs = [
    "Bookworm" => "dockerfiles/ci/bookworm",
    "CentOS"   => "dockerfiles/ci/centos/7",
    "Alpine"   => "dockerfiles/ci/alpine_compile_extension",
    "Services" => "dockerfiles/services",
    "Packaging" => "dockerfiles/packaging/fpm_packaging",
    "Randomized" => "tests/randomized",
];

$registryOverrides = [
    "Services" => "registry.ddbuild.io/ci/dd-trace-php/request-replayer",
];

$osList = [];
foreach ($dirs as $os => $dir) {
    $services = parse_compose(compose_file("$root/$dir"), parse_env("$root/$dir/.env"));
    if (!$services) {
        // Continuing would emit a valid-looking pipeline with this OS's jobs
        // silently missing, so fail the generator instead.
        fwrite(STDERR, "ERROR: no services parsed for $os ($dir)\n");
        exit(1);
    }
    $osList[] = ["name" => $os, "dir" => $dir, "services" => $services];
}

// Windows is single-arch (no multi-arch manifest) and uses a different build
// runner/script, so it is emitted separately from the Linux loop below.
$winServices = parse_compose(compose_file("$root/dockerfiles/ci/windows"), parse_env("$root/dockerfiles/ci/windows/.env"));
if (!$winServices) {
    fwrite(STDERR, "ERROR: no services parsed for Windows\n");
    exit(1);
}

// One retag job per OS with a next generation. RETAG_EXCLUDE comes from the
// .env (<OS>_RETAG_EXCLUDE): the services that generation rebuilds instead.
$retagDirs = array_column($osList, "dir", "name") + ["Windows" => "dockerfiles/ci/windows"];
$retags = [];
$retagExclude = [];
foreach (["Bookworm", "CentOS", "Alpine", "Windows"] as $os) {
    $dir = "$root/{$retagDirs[$os]}";
    $next = parse_env("$dir/.env");
    // The current generation's env: each *_NEXT_* key takes its *_CURRENT_* value.
    $current = $next;
    foreach (array_keys($next) as $key) {
        $currentKey = str_replace("_NEXT_", "_CURRENT_", $key);
        if ($currentKey !== $key) {
            if (!isset($next[$currentKey])) {
                fwrite(STDERR, "ERROR: $key has no $currentKey in $dir/.env\n");
                exit(1);
            }
            $current[$key] = $next[$currentKey];
        }
    }
    $from = parse_compose(compose_file($dir), $current);
    // Tags without a generation (e.g. base images) are the same in both: not copied.
    foreach (parse_compose(compose_file($dir), $next) as $svc => $tag) {
        if ($from[$svc] !== $tag) {
            $retags[$os][] = "$svc {$from[$svc]} $tag";
        }
    }
    // NEXT == CURRENT (e.g. a temporary in-place rebuild): nothing to copy, so no job.
    if (empty($retags[$os])) {
        fwrite(STDERR, "NOTE: no $os retag job: its next-generation tags are the current ones\n");
        continue;
    }
    $retagExclude[$os] = $next[strtoupper($os) . "_RETAG_EXCLUDE"] ?? "";
}

?>
# CI image build + publish child pipeline, generated by
# .gitlab/generate-ci-images.php from the docker-compose.yml + .env files.
# Edit the generator, never this generated file. Windows is generated too
# (single-arch, no multi-arch manifest, different build runner/script).

stages:
  - ci-build
  - ci-publish

variables:
  CI_REGISTRY_IMAGE: "registry.ddbuild.io/ci/dd-trace-php/dd-trace-ci"

.linux_image_build:
  stage: ci-build
  rules:
    - when: manual
      allow_failure: true
  needs: []
  timeout: 4h
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  # Requested so `ddsign sign` (run after the push, see script below) can
  # authenticate as this CI job. https://datadoghq.atlassian.net/wiki/spaces/SECENG/pages/2744681107
  id_tokens:
    DDSIGN_ID_TOKEN:
      aud: image-integrity
  variables:
    DDCI_CONFIGURE_OTEL_EXPORTER: "true"
    # Compile runs on the buildx "ci" builder instance, not this job pod, so the
    # pod uses cluster defaults. MAKE_JOBS sets the builder's compile parallelism.
    MAKE_JOBS: "8"

# Mirrors an existing registry.ddbuild.io tag to the public registries via
# artifact-gateway. tags: is required — this replaced a trigger/bridge job, which
# needed no runner, and neither the parent pipeline nor this generated child sets
# a `default:`.
.image_publish:
  stage: ci-publish
  rules:
    - when: manual
      allow_failure: true
  # No deps: a publish just mirrors whatever already exists in
  # registry.ddbuild.io, so it can run without (re)building.
  needs: []
  image: registry.ddbuild.io/agent-delivery/dd-pkg:v0.10.0@sha256:8be3aa0cf72ceebe98f1683af84b943fec34d3ca410530f6301f13b6b6894eb1
  tags: ["arch:arm64"]
  # $TAG is supplied per matrix entry by the generated publish jobs.
  variables:
    # "dev" (Docker Hub + registry.datadoghq.com), not "public": this is a
    # CI/dev image, not a shipped product, and it has no ECR repository, which
    # "public" would also try to publish to.
    IMG_REGISTRIES: "dev"
    IMG_SIGNING: "false"
    IMG_SOURCES: "${CI_REGISTRY_IMAGE}:${TAG}"
    IMG_DESTINATIONS: "dd-trace-ci:${TAG}"
    PUBLIC_IMAGES_PUBLISH_TIMEOUT: "1800"
  script:
    - |
      set -euo pipefail
      dd-pkg version
      args=(publish-image --timeout "${PUBLIC_IMAGES_PUBLISH_TIMEOUT}" --poll-interval 30 --signing="${IMG_SIGNING}")
      if [[ -n "${IMG_REGISTRIES:-}" ]]; then args+=(--registries "${IMG_REGISTRIES}"); fi
      if [[ -n "${IMG_SOURCES:-}" ]]; then args+=(--sources "${IMG_SOURCES}"); fi
      if [[ -n "${IMG_DESTINATIONS:-}" ]]; then args+=(--destinations "${IMG_DESTINATIONS}"); fi
      dd-pkg "${args[@]}"

# Signs an already-pushed tag in registry.ddbuild.io. Used for the Windows
# images: they're built without buildx (see .windows_image_build), so unlike
# the Linux builds they can't sign via `ddsign --docker-metadata-file` right
# after the push. Runs on Linux regardless of build platform: it only needs
# network access to inspect the pushed manifest, not the build runner itself.
.image_sign:
  stage: ci-publish
  rules:
    - when: manual
      allow_failure: true
  needs: []
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: ["arch:amd64"]
  id_tokens:
    DDSIGN_ID_TOKEN:
      aud: image-integrity
  # $TAG is supplied per matrix entry by the generated sign jobs.
  script:
    - DIGEST=$(docker buildx imagetools inspect "${CI_REGISTRY_IMAGE}:${TAG}" --format '{{.Manifest.Digest}}')
    - ddsign sign "${CI_REGISTRY_IMAGE}:${TAG}@${DIGEST}"

# Starts a new generation: copies each current tag to its next tag by digest and signs it,
# except the RETAG_EXCLUDE services, which are rebuilt instead. See dockerfiles/ci/README.md.
.image_retag:
  stage: ci-build
  rules:
    - when: manual
      allow_failure: true
  needs: []
  image: 486234852809.dkr.ecr.us-east-1.amazonaws.com/docker:29.4.0-noble
  tags: ["arch:amd64"]
  id_tokens:
    DDSIGN_ID_TOKEN:
      aud: image-integrity
  # $RETAG_TAGS ("<service> <current tag> <next tag>" lines) and $RETAG_EXCLUDE
  # (space-separated services, or "none") are set by the generated jobs.
  script:
    - |
      set -euo pipefail
      read -ra exclude <<< "${RETAG_EXCLUDE:-}"
      if [[ ${#exclude[@]} -eq 0 ]]; then
        echo "ERROR: set RETAG_EXCLUDE (in the .env or when running the job) to the services this generation rebuilds, or none"; exit 1
      fi
      # The skip tests below match " ${svc} ", so any other separator would copy the excluded services.
      if [[ ! "${RETAG_EXCLUDE}" =~ ^[^[:space:]]+(\ [^[:space:]]+)*$ ]]; then
        echo "ERROR: separate the RETAG_EXCLUDE services with single spaces: '${RETAG_EXCLUDE}'"; exit 1
      fi
      if [[ ${#exclude[@]} -gt 1 && " ${RETAG_EXCLUDE} " == *" none "* ]]; then echo "ERROR: RETAG_EXCLUDE none cannot be combined with services"; exit 1; fi
      for svc in "${exclude[@]}"; do
        if [[ "${svc}" != none && $'\n'"${RETAG_TAGS}" != *$'\n'"${svc} "* ]]; then
          echo "ERROR: RETAG_EXCLUDE service ${svc} has no next-generation tag"; exit 1
        fi
      done
      # Prints a tag's digest, or nothing if the tag does not exist; fails on any other error.
      digest_of() {
        local out
        if out=$(docker buildx imagetools inspect "${CI_REGISTRY_IMAGE}:$1" --format '{{.Manifest.Digest}}' 2>&1); then
          echo "${out}"
        elif [[ "${out}" != *": not found"* ]]; then
          echo "ERROR: cannot check ${CI_REGISTRY_IMAGE}:$1: ${out}" >&2; return 1
        fi
      }
      declare -A src dst
      # Pre-flight, before any push: every next tag is free or already right, and every copy keeps its digest.
      while read -r svc from to <&3; do
        dst[$svc]=$(digest_of "${to}")
        if [[ " ${RETAG_EXCLUDE} " == *" ${svc} "* ]]; then continue; fi
        src[$svc]=$(digest_of "${from}")
        if [[ -z "${src[$svc]}" ]]; then echo "ERROR: ${CI_REGISTRY_IMAGE}:${from} does not exist"; exit 1; fi
        if [[ -n "${dst[$svc]}" ]]; then
          if [[ "${dst[$svc]}" != "${src[$svc]}" ]]; then
            echo "ERROR: ${CI_REGISTRY_IMAGE}:${to} already exists as ${dst[$svc]}, not a copy of ${from}@${src[$svc]}"; exit 1
          fi
          continue
        fi
        # --dry-run prints the manifest the copy would push. --prefer-index=false keeps a
        # single-arch manifest as is instead of wrapping it in a new index.
        dry=$(docker buildx imagetools create --dry-run --prefer-index=false -t "${CI_REGISTRY_IMAGE}:${to}" "${CI_REGISTRY_IMAGE}@${src[$svc]}" | head -c -1 | sha256sum)
        if [[ "sha256:${dry%% *}" != "${src[$svc]}" ]]; then
          echo "ERROR: copying ${CI_REGISTRY_IMAGE}:${from} would change its digest ${src[$svc]}"; exit 1
        fi
      done 3<<< "${RETAG_TAGS}"
      while read -r svc from to <&3; do
        if [[ " ${RETAG_EXCLUDE} " == *" ${svc} "* ]]; then
          echo "Skipping ${svc} (RETAG_EXCLUDE): ${CI_REGISTRY_IMAGE}:${to}@${dst[$svc]:-<not built yet>}"; continue
        fi
        if [[ -z "${dst[$svc]}" ]]; then
          docker buildx imagetools create --prefer-index=false -t "${CI_REGISTRY_IMAGE}:${to}" "${CI_REGISTRY_IMAGE}@${src[$svc]}"
          new=$(digest_of "${to}")
          if [[ "${new}" != "${src[$svc]}" ]]; then echo "ERROR: ${CI_REGISTRY_IMAGE}:${to} is ${new}, not ${src[$svc]}"; exit 1; fi
        fi
        ddsign sign "${CI_REGISTRY_IMAGE}:${to}@${src[$svc]}"
        echo "${CI_REGISTRY_IMAGE}:${from}@${src[$svc]} -> ${CI_REGISTRY_IMAGE}:${to}${dst[$svc]:+ (already copied)}"
      done 3<<< "${RETAG_TAGS}"

.windows_image_build:
  stage: ci-build
  rules:
    - when: manual
      allow_failure: true
  needs: []
  timeout: 6h
  tags: ["windows-v2:2019"]
  id_tokens:
    CI_IDENTITIES_GITLAB_ID_TOKEN:
      aud: ci-identities
  variables:
    DDCI_CONFIGURE_OTEL_EXPORTER: "true"
    GIT_STRATEGY: none
  script: |
    # Kill leftover containers; a previous run may still hold php_ddtrace.dll open.
    $containers = docker ps -aq 2>$null
    if ($containers) { docker rm -f $containers 2>$null }

    # Use cmd.exe rd from the parent dir: handles junctions/symlinks that PS5.1 Remove-Item cannot.
    Write-Host "Performing workspace cleanup..."
    $workspace = $PWD.Path
    Push-Location ..
    cmd /c "rd /s /q ""$workspace"""
    if (-not (Test-Path $workspace)) {
        New-Item -ItemType Directory -Path $workspace -Force | Out-Null
    }
    Pop-Location
    $remaining = Get-ChildItem -Path . -Force -ErrorAction SilentlyContinue
    if ($remaining) { Write-Host "WARNING: could not remove: $($remaining.Name -join ', ')" }
    Write-Host "Cleanup complete."

    # PS 5.1 ignores $PSNativeCommandUseErrorActionPreference; use $LASTEXITCODE checks instead.
    $ErrorActionPreference = 'Stop'

    Write-Host "Cloning repository..."
    git config --global core.longpaths true
    git config --global core.symlinks true
    git clone --branch $env:CI_COMMIT_REF_NAME $env:CI_REPOSITORY_URL .
    if ($LASTEXITCODE -ne 0) {
        Write-Host "ERROR: git clone failed. Remaining workspace contents:"
        Get-ChildItem -Force | Select-Object Name
        exit $LASTEXITCODE
    }
    git checkout $env:CI_COMMIT_SHA
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

    Write-Host "Initializing submodules..."
    git submodule update --init --recursive -- libdatadog tests/FeatureFlags/ffe-system-test-data appsec/third_party/libddwaf-rust
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    Write-Host "Git setup complete."

    Write-Host "Downloading docker-compose..."
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $dockerCompose = "$PWD\docker-compose.exe"
    # Plain GET: BITS sends HEAD first, which the releases mirror rejects with 405.
    $ProgressPreference = 'SilentlyContinue'
    Invoke-WebRequest -UseBasicParsing -Uri "$env:GITHUB_RELEASES_MIRROR/docker/compose/releases/download/v2.36.0/docker-compose-windows-x86_64.exe" -OutFile $dockerCompose

    # Scope Docker auth to this job: CI Identities for registry.ddbuild.io only,
    # no ECR catch-all that would fail without AWS_DEFAULT_REGION. Docker calls
    # `list` on the default credsStore (ecr-login) during compose init regardless
    # of which registries the Dockerfiles reference, so override the config here.
    $env:DOCKER_CONFIG = "$env:TEMP\docker-config-job"
    New-Item -ItemType Directory -Path $env:DOCKER_CONFIG -Force | Out-Null
    [IO.File]::WriteAllText(
        "$env:DOCKER_CONFIG\config.json",
        '{"credHelpers":{"registry.ddbuild.io":"ci-identities"}}'
    )

    cd dockerfiles\ci\windows

    docker version
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

    & $dockerCompose version
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

    foreach ($target in ($env:WINDOWS_IMAGE_TARGETS -split ' ')) {
      if ([string]::IsNullOrWhiteSpace($target)) { continue }

      # Pass CI_REGISTRY_IMAGE so the Dockerfile FROM (ARG default
      # datadog/dd-trace-ci) matches the registry.ddbuild.io image: push target.
      Write-Host "Building Windows CI image target $target..."
      & $dockerCompose build --pull --no-cache --build-arg CI_REGISTRY_IMAGE=$env:CI_REGISTRY_IMAGE $target
      if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

      Write-Host "Pushing Windows CI image target $target..."
      & $dockerCompose push $target
      if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    }

<?php /*
  Windows: single matrix over every compose service (base tools + tools + php).
  No needs/deps - like the Linux base/php builds, you manually run the base
  matrix entries before the dependent ones.
*/ ?>
Windows build:
  extends: .windows_image_build
  parallel:
    matrix:
      - WINDOWS_IMAGE_TARGETS:
<?php foreach (array_keys($winServices) as $svc): ?>
        - "<?= $svc ?>"
<?php endforeach; ?>

Windows publish:
  extends: .image_publish
  parallel:
    matrix:
      - TAG:
<?php foreach ($winServices as $tag): ?>
        - "<?= $tag ?>"
<?php endforeach; ?>

Windows sign:
  extends: .image_sign
  parallel:
    matrix:
      - TAG:
<?php foreach ($winServices as $tag): ?>
        - "<?= $tag ?>"
<?php endforeach; ?>
<?php foreach ($osList as ['name' => $os, 'dir' => $dir, 'services' => $services]): ?>
<?php /*
  One build job per PHP version. buildx bake reads the x-bake platforms from
  the compose file and builds both arches on the amd64 runner's "ci" builder,
  pushing a multi-arch manifest to the tag in the compose `image:` field.
*/ ?>

<?= $os ?> build:
  extends: .linux_image_build
  tags: ["arch:amd64"]
<?php if ($registry = $registryOverrides[$os] ?? null): ?>
  variables:
    CI_REGISTRY_IMAGE: "<?= $registry ?>"
<?php endif; ?>
  parallel:
    matrix:
<?php foreach ($services as $svc => $tag): ?>
      - PHP_VERSION: "<?= $svc ?>"
        TAG: "<?= $tag ?>"
<?php endforeach; ?>
  script:
    - cd <?= $dir, "\n" ?>
    - METADATA_FILE=$(mktemp)
    - docker buildx bake --no-cache --pull --push --metadata-file "${METADATA_FILE}" "${PHP_VERSION}"
    # Unlike `docker buildx build`, `bake` nests its metadata under the target
    # name instead of writing it flat, so reslice it to what
    # `ddsign --docker-metadata-file` expects. Take the (only) top-level key
    # rather than looking up "${PHP_VERSION}" directly: bake sanitizes target
    # names for the metadata file (e.g. "7.0-alpine" -> "7_0-alpine"), so the
    # literal name doesn't always match.
    - jq 'keys[0] as $k | .[$k]' "${METADATA_FILE}" > "${METADATA_FILE}.flat"
    - ddsign sign "${CI_REGISTRY_IMAGE}:${TAG}" --docker-metadata-file "${METADATA_FILE}.flat"
<?php /*
  Mirror to Docker Hub: one matrix job per OS, independent (needs: [] via
  .image_publish) so it can sync existing images without rebuilding.
*/ ?>

<?= $os ?> publish:
  extends: .image_publish
<?php if ($registry = $registryOverrides[$os] ?? null): ?>
  variables:
    CI_REGISTRY_IMAGE: "<?= $registry ?>"
    IMG_DESTINATIONS: "<?= basename($registry) ?>:${TAG}"
<?php endif; ?>
  parallel:
    matrix:
      - TAG:
<?php foreach ($services as $tag): ?>
          - "<?= $tag ?>"
<?php endforeach; ?>
<?php endforeach; ?>
<?php foreach ($retags as $os => $lines): ?>

<?= $os ?> retag:
  extends: .image_retag
  variables:
    RETAG_EXCLUDE: "<?= $retagExclude[$os] ?>"
    RETAG_TAGS: |-
<?php foreach ($lines as $line): ?>
      <?= $line, "\n" ?>
<?php endforeach; ?>
<?php endforeach; ?>
