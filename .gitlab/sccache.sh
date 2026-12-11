#!/usr/bin/env bash
# Install and configure sccache for Linux compile jobs, failing open on cache outages.
dd_sccache_setup() {
  local version=0.21.0 install_dir=/tmp/dd-trace-php-sccache arch sha asset url archive repo_root
  local bin=$install_dir/sccache rustc_wrapper=$install_dir/rustc-sccache
  local marker=$install_dir/enabled output status attempt started=0
  if [[ -z "${SCCACHE_DIR:-}" ]]; then
    export SCCACHE_BUCKET=${SCCACHE_BUCKET:-dd-sccache-storage-us1-ddbuild-io}
    export SCCACHE_REGION=${SCCACHE_REGION:-us-east-1}
    export SCCACHE_S3_KEY_PREFIX=${SCCACHE_S3_KEY_PREFIX:-dd-trace-php/sccache}
  fi
  export SCCACHE_IGNORE_SERVER_IO_ERROR=1 CARGO_INCREMENTAL=0
  # keep C cache keys per architecture even when a compiler wrapper is arch-neutral
  SCCACHE_C_CUSTOM_CACHE_BUSTER="$(uname -m)"
  export SCCACHE_C_CUSTOM_CACHE_BUSTER
  repo_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
  export SCCACHE_BASEDIRS=$repo_root
  mkdir -p "$install_dir" || { printf 'sccache could not create %s\n' "$install_dir" >&2; return 1; }
  # Rewrite wrappers on every call so a reused server never runs stale ones; scripts
  # (not sccache symlinks) stop cc-rs re-wrapping CC and avoid argv[0] masquerade.
  if ! printf '#!/usr/bin/env bash\n# Key crates that can expand the sidecar version proc macro.\nfor arg in "$@"; do\n  if [[ "$arg" == datadog_sidecar_macros=* ]]; then\n    export CARGO_DD_SIDECAR_VERSION="${SIDECAR_VERSION-}"\n    break\n  fi\ndone\nexec "%s" "$@"\n' "$bin" >"$rustc_wrapper" ||
    ! printf '#!/usr/bin/env bash\nexport SCCACHE_C_CUSTOM_CACHE_BUSTER="$(uname -m):$PWD"\nexec "%s" cc "$@"\n' "$bin" >"$install_dir/cc" ||
    ! printf '#!/usr/bin/env bash\nexport SCCACHE_C_CUSTOM_CACHE_BUSTER="$(uname -m):$PWD"\nexec "%s" c++ "$@"\n' "$bin" >"$install_dir/c++" ||
    ! chmod 0755 "$rustc_wrapper" "$install_dir/cc" "$install_dir/c++"; then
    printf 'sccache compiler wrapper installation failed\n' >&2; return 1
  fi
  if [[ -f "$marker" && -x "$bin" && -x "$rustc_wrapper" &&
    -x "$install_dir/cc" && -x "$install_dir/c++" ]] &&
    "$bin" --show-stats >/dev/null 2>&1; then
    printf 'sccache server already running; reusing it\n'
    export RUSTC_WRAPPER=$rustc_wrapper DD_SCCACHE_CC=$install_dir/cc DD_SCCACHE_CXX=$install_dir/c++
    export DD_SCCACHE_BIN=$bin
    return 0
  fi
  rm -f "$marker"
  arch=$(uname -m)
  case "$arch" in
    x86_64) sha=178e37c0b0d48f8f95f72b6ea9e1f2c1327be93822dc98de36d25c851dc65c80 ;;
    aarch64) sha=3665b29aa28a6bf40eb13cbc559a0597822d3cf6c868015de1dacd8372266918 ;;
    *) printf 'sccache unsupported runner architecture: %s\n' "$arch" >&2; return 1 ;;
  esac
  asset="sccache-v${version}-${arch}-unknown-linux-musl.tar.gz"
  url="${GITHUB_RELEASES_MIRROR:-https://depot-read-api-github-releases.us1.ddbuild.io/internal/mirror/github-releases}"
  url="${url%/}/mozilla/sccache/releases/download/v${version}/${asset}"
  archive="${install_dir}/${asset}"
  curl --fail --location --silent --show-error "$url" -o "$archive" ||
    { printf 'sccache download failed: %s\n' "$url" >&2; return 1; }
  printf '%s  %s\n' "$sha" "$archive" | sha256sum --check --status ||
    { printf 'sccache checksum verification failed for %s\n' "$asset" >&2; return 1; }
  if ! tar -xzf "$archive" -C "$install_dir" --strip-components=1 \
    "sccache-v${version}-${arch}-unknown-linux-musl/sccache" || ! chmod 0755 "$bin"; then
    printf 'sccache installation failed for %s\n' "$asset" >&2; return 1
  fi
  rm -f "$archive"
  # The startup storage check ignores SCCACHE_IGNORE_SERVER_IO_ERROR, so retry it.
  for attempt in 1 2 3; do
    printf 'sccache startup attempt %d/3\n' "$attempt"
    if output=$(timeout 30s "$bin" --start-server 2>&1); then
      printf '%s\n' "$output"
      started=1
      break
    else status=$?
    fi
    printf 'sccache startup attempt %d failed (exit %d): %s\n' \
      "$attempt" "$status" "${output:-<no output>}" >&2
    "$bin" --stop-server >/dev/null 2>&1 || true
    [[ "$attempt" == 3 ]] || sleep "$attempt"
  done
  [[ "$started" == 1 ]] || { printf 'sccache server failed its storage health check after 3 attempts\n' >&2; return 1; }
  touch "$marker" || { "$bin" --stop-server >/dev/null 2>&1 || true; printf 'sccache marker installation failed\n' >&2; return 1; }
  export RUSTC_WRAPPER=$rustc_wrapper DD_SCCACHE_CC=$install_dir/cc DD_SCCACHE_CXX=$install_dir/c++
  export DD_SCCACHE_BIN=$bin
}
if [[ "${DD_USE_SCCACHE:-}" == "1" ]] && ! dd_sccache_setup; then
  echo "sccache unavailable, building without it" >&2
  unset RUSTC_WRAPPER DD_SCCACHE_CC DD_SCCACHE_CXX DD_SCCACHE_BIN
  export DD_USE_SCCACHE=0
fi
