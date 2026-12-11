#!/bin/bash
# Build vpmini + test libraries and run test.php. Intended to run inside a
# datadog/dd-trace-ci:php-X.Y_bookworm-15 container with the repo's tracer/vp mounted.
# Usage: [BUNDLE=<patches.json>] run.sh <build dir>   (sources are copied there; the checkout
# stays clean; with BUNDLE, the real built native libraries are loaded too)
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
build="${1:-/tmp/vpmini-build}"
rm -rf "$build"
mkdir -p "$build/tracer/vp/tests"
cp "$here/../../vp_native.c" "$here/../../vp_ini.c" "$here/../../vp.h" "$build/tracer/vp/"
cp -r "$here/../../include" "$build/tracer/vp/include"
cp -r "$here" "$build/tracer/vp/tests/native"
cd "$build/tracer/vp/tests/native/testlib"
make -s
cd ..
phpize >/dev/null
./configure -q CFLAGS="-O1 -g -Wall -Wextra -Wno-unused-parameter -Wno-missing-field-initializers ${EXTRA_CFLAGS:-}"
make -s -j"$(nproc)" 2>&1 | grep -v '^Libraries have been installed' || true
test -f modules/vpmini.so
php -v | head -1
report="$build/reports.jsonl"
rm -f "$report"
if [ -z "${ORDER_ONLY:-}" ]; then # ORDER_ONLY=1: only the ordering test (e.g. ASAN builds,
                                  # where test.php's RTLD_DEEPBIND dlopen is refused)
DD_VIRTUAL_PATCHES_NATIVE_TEST=1 DD_VIRTUAL_PATCHES_REPORT_FILE="$report" \
  php -n -d extension="$PWD/modules/vpmini.so" test.php "$PWD/testlib"
echo "--- report file (written at RSHUTDOWN and zend_extension deactivate, no sink):"
cat "$report"
grep -q '"patch_id":"eng".*"reason":"shutdown"' "$report"
grep -q '"phase":"ending"' "$report"
# test-only functions are inert without the env var
php -n -d extension="$PWD/modules/vpmini.so" -r 'var_dump(DDTrace\VirtualPatches\native_test_dlopen("/nonexistent"));' | grep -q 'bool(false)'
grep -q '"patch_id":"eng".*"reason":"user_request_end"' "$report"

# --- held reports (held.php): a report made in phase NONE after the request ended
VM="-d extension=$PWD/modules/vpmini.so"
held="$build/held.jsonl"
echo "--- held: CLI, no request follows"
rm -f "$held"
VPMINI_POST_DEACTIVATE_FIRE=1 DD_VIRTUAL_PATCHES_REPORT_FILE="$held" php -n $VM held.php "$PWD/testlib" | tee "$build/held.out"
grep -q 'held: ok (0 delivered)' "$build/held.out"
cat "$held"
# written at MSHUTDOWN, with the phase it was made in and the outcome of its action
[ "$(grep -c '"patch_id":"held"' "$held")" = 2 ]
grep -q '"patch_id":"held","level":"attack","outcome":"blocked","source":"native","mode":"enforce","phase":"none","details":{"reason":"act"}' "$held"
echo "--- held: CLI, fork outside a request (the parent writes at the fork, the child inherits nothing)"
rm -f "$held"
VPMINI_POST_DEACTIVATE_FIRE=1 VPMINI_POST_DEACTIVATE_FORK=1 DD_VIRTUAL_PATCHES_REPORT_FILE="$held" php -n $VM held.php "$PWD/testlib" >/dev/null
cat "$held"
[ "$(grep -c '"patch_id":"held"' "$held")" = 2 ]
echo "--- held: php -S, 2 requests (the 2nd request's sink gets the report made after the 1st)"
rm -f "$held"
VPMINI_POST_DEACTIVATE_FIRE=1 VP_TESTLIB="$PWD/testlib" DD_VIRTUAL_PATCHES_REPORT_FILE="$held" \
  php -n $VM -S 127.0.0.1:18182 held.php >"$build/held_srv.log" 2>&1 &
srv=$!
for i in 1 2; do
  for t in 1 2 3 4 5 6 7 8 9 10; do
    out="$(php -n -r 'echo @file_get_contents("http://127.0.0.1:18182/");')" && [ -n "$out" ] && break
    sleep 0.3
  done
  echo "request $i: $out"
  case "$out" in *FAIL*|"") exit 1;; esac
done
kill $srv; wait $srv 2>/dev/null || true
case "$out" in *"held: ok (6 delivered)"*) ;; *) echo "FAIL held: 2nd request"; exit 1;; esac
if [ -f "$held" ] && grep '"patch_id":"held"' "$held" | grep -qv '"phase":"none"'; then
  echo "FAIL held: a delivered report was also written"; exit 1
fi
fi

# --- ordering of the request end points (order.php, check_order.php): vporder_a/_b are
# loaded before/after vpmini, so one RSHUTDOWN runs before vpmini's and one after
lib="$PWD/testlib"
ORD="-d extension=$lib/vporder_a.so -d extension=$PWD/modules/vpmini.so -d extension=$lib/vporder_b.so"
extdir="$(php-config --extension-dir)"
run_order() { # <label> <php args...>
  local label="$1"; shift
  echo "--- order: $label"
  local log="$build/order.log"; rm -f "$log" "$build/order.jsonl"
  VP_ORDER_LOG="$log" DD_VIRTUAL_PATCHES_REPORT_FILE="$build/order.jsonl" php -n "$@" $ORD order.php "$lib" | tee "$build/order.out"
  if grep -q FAIL "$build/order.out"; then exit 1; fi
  php -n check_order.php "$log" 1
  grep -q '"phase":"ending","details":{"reason":"request_shutdown"}' "$build/order.jsonl"
}
run_order "plain"
OPC=""
if php -n -m | grep -q 'Zend OPcache'; then # built in (PHP >= 8.5)
  OPC="-d opcache.enable_cli=1"
elif [ -f "$extdir/opcache.so" ]; then
  OPC="-d zend_extension=opcache.so -d opcache.enable_cli=1"
fi
[ -n "$OPC" ] && run_order "opcache" $OPC
if [ -f "$extdir/xdebug.so" ]; then
  run_order "xdebug+opcache" $OPC -d zend_extension=xdebug.so -d xdebug.mode=develop
fi
echo "--- order: php -S, 2 requests"
log="$build/order.log"; rm -f "$log"
VP_ORDER_LOG="$log" VP_TESTLIB="$lib" DD_VIRTUAL_PATCHES_REPORT_FILE="$build/order.jsonl" \
  php -n $ORD -S 127.0.0.1:18181 order.php >"$build/srv.log" 2>&1 &
srv=$!
for i in 1 2; do
  for t in 1 2 3 4 5 6 7 8 9 10; do
    out="$(php -n -r 'echo @file_get_contents("http://127.0.0.1:18181/");')" && [ -n "$out" ] && break
    sleep 0.3
  done
  echo "request $i: $out"
  case "$out" in *FAIL*|"") exit 1;; esac
done
kill $srv; wait $srv 2>/dev/null || true
php -n check_order.php "$log" 2

if [ -n "${BUNDLE:-}" ] && [ -f "$BUNDLE" ]; then
  echo "--- real bundle builds ($BUNDLE)"
  php -n -d extension="$PWD/modules/vpmini.so" test_bundle.php "$BUNDLE"
fi
echo "RUN OK"
