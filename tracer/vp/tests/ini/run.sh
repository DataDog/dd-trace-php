#!/bin/bash
# Build vpmini (tracer/vp/vp_ini.c) and run test.php + srv.php. Inside a
# datadog/dd-trace-ci:php-X.Y_bookworm-15 container. Usage: run.sh [build dir] [php install dir]
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
build="${1:-/tmp/vpini-build}"
P="${2:-}"
[ -n "$P" ] && export PATH="$P/bin:$PATH"
rm -rf "$build"
mkdir -p "$build/tracer/vp/tests"
cp "$here/../../vp_ini.c" "$here/../../vp.h" "$build/tracer/vp/"
cp -r "$here" "$build/tracer/vp/tests/ini"
cd "$build/tracer/vp/tests/ini"
phpize >/dev/null
./configure -q CFLAGS="-O1 -g ${EXTRA_CFLAGS:-}" LDFLAGS="${EXTRA_LDFLAGS:-}"
make -j"$(nproc)" >build.log 2>&1 || { cat build.log; exit 1; }
grep -i 'warning:' build.log || true
php -v | head -1
PHP="php -n -d extension=$PWD/modules/vpmini.so"
$PHP test.php 2>&1 | tee test.out
grep -q '^ALL OK' test.out
VPMINI_PRE_RINIT_PIN=precision=3 $PHP prerinit.php 2>&1 | tee prerinit.out
grep -q '^PRE-RINIT OK' prerinit.out
$PHP -S 127.0.0.1:18182 srv.php >srv.log 2>&1 &
srv=$!
for t in 1 2 3 4 5 6 7 8 9 10; do
  php -n -r 'exit(@file_get_contents("http://127.0.0.1:18182/?step=check") === false ? 1 : 0);' && break
  sleep 0.3
done
res=""
for i in 1 2 3; do
  for s in set check; do
    out="$(php -n -r 'echo file_get_contents("http://127.0.0.1:18182/?step=" . $argv[1]);' $s)"
    echo "request $s: $out"
    res="$res$out"
  done
done
kill $srv; wait $srv 2>/dev/null || true
cat srv.log | grep -v 'Accepted\|Closing\|\[200\]' || true
case "$res" in *FAIL*) exit 1;; esac
echo "RUN OK"
