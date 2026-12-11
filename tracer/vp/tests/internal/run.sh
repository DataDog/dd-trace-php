#!/bin/sh
export DD_VIRTUAL_PATCHES_FORCE=1
# Build + test inside the container (cwd = this dir). $1 = php install dir (default /opt/php/debug)
P=${1:-/opt/php/debug}
set -e
$P/bin/phpize >/dev/null && ./configure --enable-vpmini=shared --with-php-config=$P/bin/php-config >/dev/null && make -j4 >build.log 2>&1 || { cat build.log; exit 1; }
grep -i 'warning:' build.log || true
PHP="$P/bin/php -n -d extension=$PWD/modules/vpmini.so"
OPC=""
[ -f "$($P/bin/php-config --extension-dir)/opcache.so" ] && OPC="-d zend_extension=opcache.so"
OPC="$OPC -d opcache.enable_cli=1 -d opcache.file_update_protection=0"
JIT="-d opcache.jit_buffer_size=32M"
$P/bin/php -v | head -1
$PHP test.php 2>&1 || true
echo "== test.php with opcache"; $PHP $OPC test.php 2>&1 | grep -v '^ok' || true
echo "== review (plain)"; $PHP test_review.php 2>&1 | grep -v '^ok' || true
echo "== review (opcache)"; $PHP $OPC test_review.php 2>&1 | grep -v '^ok' || true
if [ "$($PHP $OPC $JIT -d opcache.jit=function -r 'echo (opcache_get_status()["jit"]["enabled"] ?? false) ? 1 : 0;' 2>/dev/null)" = 1 ]; then
  echo "== review (function JIT)"; $PHP $OPC $JIT -d opcache.jit=function test_review.php 2>&1 | grep -v '^ok' || true
  echo "== review (tracing JIT)"; $PHP $OPC $JIT -d opcache.jit=tracing -d opcache.jit_hot_func=1 -d opcache.jit_hot_loop=1 -d opcache.jit_hot_return=1 -d opcache.jit_hot_side_exit=1 test_review.php 2>&1 | grep -v '^ok' || true
else
  echo "== JIT not available"
fi
echo "== scope (plain)"; $PHP test_scope.php 2>&1 | grep -v '^ok' || true
echo "== scope (opcache)"; $PHP $OPC test_scope.php 2>&1 | grep -v '^ok' || true
echo "== bailout in wrapper"; $PHP review_bailout.php 2>&1 | tail -n 3 || true
echo "== fork (shared opcache)"; $PHP $OPC review_fork.php 2>&1 || true
# request isolation: two requests served by one process (built-in web server)
$PHP -S 127.0.0.1:18080 >srv.log 2>&1 &
sleep 1
for i in 1 2 3; do
  for r in srv_a srv_b; do $P/bin/php -n -r 'echo "$argv[1]: ".file_get_contents("http://127.0.0.1:18080/$argv[1].php");' $r; done
done
kill %1 2>/dev/null || true
