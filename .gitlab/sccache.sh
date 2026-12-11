#!/usr/bin/env bash
dd_sccache_disable() {
  export DD_USE_SCCACHE=0
  [[ -z "${SCCACHE_ENABLED_MARKER:-}" ]] || rm -f "$SCCACHE_ENABLED_MARKER" || true
  printf 'sccache disabled: %s\n' "$1" >&2
}
if [[ "${DD_USE_SCCACHE:-}" == "1" && "$(uname -s)" == "Linux" ]]; then
  sccache_version=0.21.0
  SCCACHE_INSTALL_DIR=/tmp/dd-trace-php-sccache SCCACHE_BIN=/tmp/dd-trace-php-sccache/sccache
  SCCACHE_ENABLED_MARKER=${SCCACHE_INSTALL_DIR}/enabled
  if ! rm -f "$SCCACHE_ENABLED_MARKER"; then
    dd_sccache_disable "could not remove the stale success marker"
  fi
  sccache_arch=$(uname -m)
  case "$sccache_arch" in
    x86_64) sccache_sha256=178e37c0b0d48f8f95f72b6ea9e1f2c1327be93822dc98de36d25c851dc65c80 ;;
    aarch64) sccache_sha256=3665b29aa28a6bf40eb13cbc559a0597822d3cf6c868015de1dacd8372266918 ;;
    *)
      dd_sccache_disable "unsupported runner architecture: ${sccache_arch}"
      ;;
  esac
  if [[ "${DD_USE_SCCACHE}" == "1" ]]; then
    sccache_asset="sccache-v${sccache_version}-${sccache_arch}-unknown-linux-musl.tar.gz"
    sccache_mirror=${GITHUB_RELEASES_MIRROR:-https://depot-read-api-github-releases.us1.ddbuild.io/internal/mirror/github-releases}
    sccache_url="${sccache_mirror%/}/mozilla/sccache/releases/download/v${sccache_version}/${sccache_asset}"
    sccache_archive="${SCCACHE_INSTALL_DIR}/${sccache_asset}"
    if ! mkdir -p "$SCCACHE_INSTALL_DIR" ||
      ! curl --fail --location --silent --show-error "$sccache_url" -o "$sccache_archive"; then
      dd_sccache_disable "download failed: ${sccache_url}"
    elif ! printf '%s  %s\n' "$sccache_sha256" "$sccache_archive" | sha256sum --check --status; then
      dd_sccache_disable "checksum verification failed for ${sccache_asset}"
    elif ! tar -xzf "$sccache_archive" -C "$SCCACHE_INSTALL_DIR" --strip-components=1 \
      "sccache-v${sccache_version}-${sccache_arch}-unknown-linux-musl/sccache" ||
      ! chmod 0755 "$SCCACHE_BIN"; then
      dd_sccache_disable "installation failed for ${sccache_asset}"
    fi
    rm -f "$sccache_archive" || true
  fi
  if [[ "${DD_USE_SCCACHE}" == "1" ]] &&
    ! sccache_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd); then
    dd_sccache_disable "could not determine the checkout root"
  fi
  if [[ "${DD_USE_SCCACHE}" == "1" ]]; then
    if [[ -n "${SCCACHE_DIR:-}" ]]; then
      export SCCACHE_DIR
    else
      export SCCACHE_BUCKET=${SCCACHE_BUCKET:-dd-sccache-storage-us1-ddbuild-io} \
        SCCACHE_REGION=${SCCACHE_REGION:-us-east-1} \
        SCCACHE_S3_KEY_PREFIX=${SCCACHE_S3_KEY_PREFIX:-dd-trace-php/tracer/sccache}
      [[ -z "${SCCACHE_ENDPOINT:-}" ]] || export SCCACHE_ENDPOINT
    fi
    export SCCACHE_IGNORE_SERVER_IO_ERROR=1 CARGO_INCREMENTAL=0 SCCACHE_BASEDIRS=$sccache_root
    export SCCACHE_ERROR_LOG=${SCCACHE_ERROR_LOG:-${SCCACHE_INSTALL_DIR}/sccache-error.log}
    sccache_started=0
    # Startup performs the storage health check; retry transient backend failures.
    for sccache_attempt in 1 2 3; do
      printf 'sccache startup attempt %d/3\n' "$sccache_attempt"
      if sccache_start_output=$(timeout 30s "$SCCACHE_BIN" --start-server 2>&1); then
        printf '%s\n' "$sccache_start_output"
        sccache_started=1
        break
      else
        sccache_start_status=$?
      fi
      printf 'sccache startup attempt %d failed (exit %d): %s\n' \
        "$sccache_attempt" "$sccache_start_status" "${sccache_start_output:-<no output>}" >&2
      "$SCCACHE_BIN" --stop-server >/dev/null 2>&1 || true
      if [[ "$sccache_attempt" -lt 3 ]]; then
        sleep $((1 << (sccache_attempt - 1)))
      fi
    done
    if [[ "$sccache_started" != "1" ]]; then
      dd_sccache_disable "server failed its storage health check after 3 attempts"
    elif ! printf '#!/usr/bin/env bash\nexec "%s" cc "$@"\n' "$SCCACHE_BIN" >"${SCCACHE_INSTALL_DIR}/cc" ||
      ! printf '#!/usr/bin/env bash\nexec "%s" c++ "$@"\n' "$SCCACHE_BIN" >"${SCCACHE_INSTALL_DIR}/c++" ||
      ! chmod 0755 "${SCCACHE_INSTALL_DIR}/cc" "${SCCACHE_INSTALL_DIR}/c++" ||
      ! touch "$SCCACHE_ENABLED_MARKER"; then
      "$SCCACHE_BIN" --stop-server >/dev/null 2>&1 || true
      dd_sccache_disable "compiler wrapper installation failed"
    else
      export RUSTC_WRAPPER=$SCCACHE_BIN
      export DD_SCCACHE_CC=${SCCACHE_INSTALL_DIR}/cc
      export DD_SCCACHE_CXX=${SCCACHE_INSTALL_DIR}/c++
    fi
  fi
fi
