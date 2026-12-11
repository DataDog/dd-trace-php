#!/bin/bash
# Real multipart uploads against php -S with vpmini (vp_engine_hooks.c) and the upload progress point armed at MINIT
# (VPMINI_EARLY_BOOT=upload_early.php stands in for bootstrap.php). Checks (upload_check.php) that the closures
# registered by the early boot see the rfc1867 events of a body parsed before RINIT and that a reject drops the
# session's progress record (session.upload_progress.cleanup=0, record read back by a follow-up request).
# Runs plain and with opcache. Intended for a datadog/dd-trace-ci:php-X.Y_bookworm-15 container with the repo's
# tracer/vp mounted. Usage: upload_test.sh <build dir>  (sources are copied there; the checkout stays clean)
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
build="${1:-/tmp/vpmini-eh-build}"
rm -rf "$build"
mkdir -p "$build/tracer/vp/tests"
cp "$here/../../vp_engine_hooks.c" "$here/../../vp_ini.c" "$here/../../vp.h" "$build/tracer/vp/"
cp -r "$here" "$build/tracer/vp/tests/engine_hooks"
cd "$build/tracer/vp/tests/engine_hooks"
phpize >/dev/null
./configure -q CFLAGS="-O1 -g -Wall -Wextra -Wno-unused-parameter -Wno-missing-field-initializers ${EXTRA_CFLAGS:-}"
make -s -j"$(nproc)" 2>&1 | grep -v '^Libraries have been installed' || true
test -f modules/vpmini.so
php -v | head -1
extdir="$(php-config --extension-dir)"
OPC=""
if php -n -m | grep -q 'Zend OPcache'; then
  OPC="-d opcache.enable=1"
elif [ -f "$extdir/opcache.so" ]; then
  OPC="-d zend_extension=opcache.so -d opcache.enable=1"
fi
rc=0
port=18290
for variant in plain opcache; do
  [ "$variant" = opcache ] && [ -z "$OPC" ] && continue
  extra=""; [ "$variant" = opcache ] && extra="$OPC -d opcache.file_update_protection=0"
  sess="$build/sess-$variant"; mkdir -p "$sess"
  port=$((port + 1))
  echo "--- php -S, $variant"
  VPMINI_EARLY_BOOT="$PWD/upload_early.php" php -n $extra -d extension="$PWD/modules/vpmini.so" \
    -d session.save_path="$sess" -d session.upload_progress.enabled=1 -d session.upload_progress.cleanup=0 \
    -d session.use_strict_mode=0 -d display_errors=stderr -S 127.0.0.1:$port upload_router.php >"$build/srv-$variant.log" 2>&1 &
  srv=$!
  for t in $(seq 1 30); do php -n -r 'exit(@file_get_contents("http://127.0.0.1:'$port'/") === false ? 1 : 0);' && break; sleep 0.2; done
  php -n upload_check.php "http://127.0.0.1:$port" || rc=1
  kill $srv 2>/dev/null || true; wait $srv 2>/dev/null || true
  if grep -E -i 'segmentation|assertion|leaked|fatal' "$build/srv-$variant.log"; then rc=1; fi
done
# setIni before RINIT (S1b): the early boot pins precision at the first rfc1867 event; the request must keep the
# pin (RINIT must not take it for a leftover), the next request (no body, no early boot) must start clean
port=$((port + 1))
echo "--- php -S, setIni pinned by the early boot"
VPMINI_EARLY_BOOT="$PWD/upload_ini_early.php" php -n -d extension="$PWD/modules/vpmini.so" \
  -d session.save_path="$build" -d session.upload_progress.enabled=1 -d display_errors=stderr \
  -S 127.0.0.1:$port upload_ini_router.php >"$build/srv-ini.log" 2>&1 &
srv=$!
for t in $(seq 1 30); do php -n -r 'exit(@file_get_contents("http://127.0.0.1:'$port'/") === false ? 1 : 0);' && break; sleep 0.2; done
php -n upload_ini_check.php "http://127.0.0.1:$port" || rc=1
kill $srv 2>/dev/null || true; wait $srv 2>/dev/null || true
if grep -E -i 'segmentation|assertion|leaked|fatal' "$build/srv-ini.log"; then rc=1; fi
exit $rc
