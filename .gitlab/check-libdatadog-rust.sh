#!/usr/bin/env bash
set -euo pipefail

LOCKED_ARGS=()
KEEP_GOING=false

for arg in "$@"; do
  case "${arg}" in
    --locked) LOCKED_ARGS=("--locked") ;;
    --keep-going) KEEP_GOING=true ;;
    *) echo "ERROR: unknown argument '${arg}'" >&2; exit 2 ;;
  esac
done

switch-php nts
export RUSTFLAGS="${RUSTFLAGS:+$RUSTFLAGS }--cfg php_shared_build"
DDTRACE_PHP_INCLUDES="$(php-config --includes)"
export DDTRACE_PHP_INCLUDES

FAILED=0
run_check() {
  local rc=0
  .gitlab/run-with-retryable-download.sh cargo check "${LOCKED_ARGS[@]}" "$@" || rc=$?
  if [ "${rc}" -eq 75 ]; then
    exit 75
  elif [ "${rc}" -ne 0 ]; then
    if [ "${KEEP_GOING}" != "true" ]; then
      exit "${rc}"
    fi
    FAILED="${rc}"
  fi
}

run_check --package datadog-php --lib --no-default-features --features tracer,tracer-runtime,profiling-embedded,profiling-runtime
run_check --package datadog-php --package datadog-php-common --lib --no-default-features --features datadog-php/profiling-embedded,datadog-php-common/tracer-runtime,datadog-php-common/profiling-runtime,datadog-php-common/profiling-dependencies
run_check --package datadog-php --lib --no-default-features --features profiling-standalone

exit "${FAILED}"
