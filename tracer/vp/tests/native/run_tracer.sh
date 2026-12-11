#!/bin/bash
# Ordering test (order.php) against a full ddtrace.so build, with tracing enabled and disabled.
# Usage (in a dd-trace-ci container): run_tracer.sh <ddtrace.so> <build dir>
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
so="$1"
build="${2:-/tmp/vptracer-build}"
rm -rf "$build"; mkdir -p "$build"
cp -r "$here" "$build/native"
cd "$build/native/testlib"
make -s API_H="$here/../../include/dd_vp_native.h" vph.so vporder_a.so vporder_b.so
cd ..
lib="$PWD/testlib"
php -v | head -1
export DD_INSTRUMENTATION_TELEMETRY_ENABLED=0 DD_TRACE_AGENT_URL=http://127.0.0.1:1 DD_TRACE_LOG_LEVEL=off
for enabled in 1 0; do
  echo "--- order: ddtrace.so, DD_TRACE_ENABLED=$enabled"
  log="$build/order.log"; rm -f "$log" "$build/order.jsonl"
  DD_TRACE_ENABLED=$enabled VP_ORDER_LOG="$log" DD_VIRTUAL_PATCHES_REPORT_FILE="$build/order.jsonl" \
    php -n -d extension="$lib/vporder_a.so" -d extension="$so" -d extension="$lib/vporder_b.so" \
    order.php "$lib" | tee "$build/order.out"
  if grep -q FAIL "$build/order.out"; then exit 1; fi
  php -n check_order.php "$log" 1 tracer
  grep -q '"phase":"ending","details":{"reason":"request_shutdown"}' "$build/order.jsonl"
done
echo "RUN OK"
