#!/usr/bin/env bash

set -euo pipefail

STEPS_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
export SCENARIO=$BP_SCENARIO
unset CI DD_TRACE_ASSUME_COMPILED

# Stop any lingering sidecar from the previous revision before starting this one:
# revisions that end up with the same VERSION (e.g. same commit or +dev fallback)
# share the sidecar socket whose IPC protocol may differ, and any leftover sidecar
# from the previous revision would otherwise run in the background during this run.
sidecar_pids() {
  local stat pid comm state rest
  for stat in /proc/[0-9]*/stat; do
    read -r pid comm state rest 2>/dev/null <"$stat" || continue
    # A zombie has already released the socket.
    if [ "$comm" = "(dd-ipc-helper)" ] && [ "$state" != Z ]; then echo "$pid"; fi
  done
}
pids=$(sidecar_pids)
if [ -n "$pids" ]; then
  kill $pids 2>/dev/null || :
  # The sidecar forces its own exit 10.1 s after SIGTERM (SHUTDOWN_DEADLINE in libdatadog's datadog-sidecar/src/entry.rs).
  for _ in $(seq 200); do
    [ -z "$(sidecar_pids)" ] && break
    sleep 0.1
  done
  if [ -n "$(sidecar_pids)" ]; then
    echo "The previous revision's sidecar did not exit on SIGTERM" >&2
    exit 1
  fi
fi

if [ "$BOLT_MODE" != off ]; then
  EXTENSION_DIR=$(php -n -r 'echo ini_get("extension_dir");')
  # A previous worker may still map the installed library; replace it atomically.
  TEMP_MODULE=$(mktemp "$EXTENSION_DIR/ddtrace.XXXXXX.so")
  cp "$BOLT_DIR/$BASELINE_OR_CANDIDATE.so" "$TEMP_MODULE"
  chmod 755 "$TEMP_MODULE"
  mv -f "$TEMP_MODULE" "$EXTENSION_DIR/ddtrace.so"
  export DD_TRACE_ASSUME_COMPILED=1
else
  # Without BOLT, runall.sh compiles directly in CODE_SRC; stamp VERSION with +dev
  # for the build and restore it on exit so the checkout stays clean for analysis.
  ORIG_VERSION_FILE=$(mktemp)
  cp "$CODE_SRC/VERSION" "$ORIG_VERSION_FILE"
  restore_version() {
    cp "$ORIG_VERSION_FILE" "$CODE_SRC/VERSION"
    rm -f "$ORIG_VERSION_FILE"
  }
  trap restore_version EXIT
  "$STEPS_DIR/set-benchmark-version.sh" "$CODE_SRC"
fi

cd "$CODE_SRC/benchmark/"
rm -rf /tmp/logs/
mkdir -p /tmp/logs
# A baseline predating TRACER_PART or PHPBENCH_SHARD runs the candidate's copy.
if { [ -n "${TRACER_PART:-}" ] && ! grep -q TRACER_PART runall.sh; } ||
  { [ -n "${PHPBENCH_SHARD:-}" ] && ! grep -q PHPBENCH_SHARD runall.sh; }; then
  cp "$CI_PROJECT_DIR/benchmark/runall.sh" runall.sh
fi
taskset -c 34-47 ./runall.sh

if [ "$BOLT_MODE" != off ]; then
  # Detect future build-script changes that discard the rewritten module.
  cmp "$BOLT_DIR/$BASELINE_OR_CANDIDATE.so" "$EXTENSION_DIR/ddtrace.so"
  cmp "$BOLT_DIR/$BASELINE_OR_CANDIDATE.so" "$CODE_SRC/tmp/build_combined/modules/ddtrace.so"
fi

if [ "$SCENARIO" = profiler ]; then
  mv "$ARTIFACTS_DIR/sirun_timeline.ndjson" "$ARTIFACTS_DIR/$BASELINE_OR_CANDIDATE-sirun_timeline.ndjson"
  mv "$ARTIFACTS_DIR/sirun_exceptions.ndjson" "$ARTIFACTS_DIR/$BASELINE_OR_CANDIDATE-sirun_exceptions.ndjson"
elif [ "$SCENARIO" = tracer ]; then
  suffix="${PHPBENCH_SHARD:+-$PHPBENCH_SHARD}"
  if [ -z "${TRACER_PART:-}" ] || [ "$TRACER_PART" = phpbench-opcache ]; then
    # The third CSV column is the subject; distinguish OPcache subjects.
    name="tracer-bench-results-opcache$suffix"
    awk -F ',' -v OFS=',' 'NR == 1 { print } NR > 1 { $3 = $3 "-opcache"; print }' \
      "$ARTIFACTS_DIR/$name.csv" > "$ARTIFACTS_DIR/tracer-bench-results-opcache.tmp"
    mv "$ARTIFACTS_DIR/tracer-bench-results-opcache.tmp" "$ARTIFACTS_DIR/$BASELINE_OR_CANDIDATE-$name.csv"
    rm "$ARTIFACTS_DIR/$name.csv"
  fi
  if [ -z "${TRACER_PART:-}" ] || [ "$TRACER_PART" = phpbench ]; then
    mv "$ARTIFACTS_DIR/tracer-bench-results$suffix.csv" "$ARTIFACTS_DIR/$BASELINE_OR_CANDIDATE-tracer-bench-results$suffix.csv"
  fi
  if [ -z "${TRACER_PART:-}" ] || [ "$TRACER_PART" = tea ]; then
    mv "$ARTIFACTS_DIR/tracer-tea-bench-results.json" "$ARTIFACTS_DIR/$BASELINE_OR_CANDIDATE-tracer-tea-bench-results.json"
  fi
elif [ "$SCENARIO" = appsec ]; then
  awk -F ',' -v OFS=',' 'NR == 1 { print } NR > 1 { $3 = $3 "-appsec"; print }' \
    "$ARTIFACTS_DIR/appsec-bench-results.csv" > "$ARTIFACTS_DIR/appsec-bench-results.tmp"
  mv "$ARTIFACTS_DIR/appsec-bench-results.tmp" "$ARTIFACTS_DIR/$BASELINE_OR_CANDIDATE-appsec-bench-results.csv"
  rm "$ARTIFACTS_DIR/appsec-bench-results.csv"
fi

tar -zcf "$CI_PROJECT_DIR/$BASELINE_OR_CANDIDATE.tar.gz" /tmp/logs
rm -rf /tmp/logs
