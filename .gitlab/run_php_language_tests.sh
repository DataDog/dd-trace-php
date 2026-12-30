#!/usr/bin/env bash
set -eo pipefail

# The Fabric proxy changes network failure semantics and leaks HTTP_PROXY into $_SERVER.
unset HTTP_PROXY HTTPS_PROXY http_proxy https_proxy ALL_PROXY all_proxy

# Helper to parse version strings for comparison
function version { echo "$@" | awk -F. '{ printf("%d%03d%03d%03d\n", $1,$2,$3,$4); }'; }

# Remove extensions whose mere presence changes PHP language test behavior:
#  - memcache initializes $_SERVER during RINIT, breaking tests that need it
#    uninitialized (e.g. ext/phar/tests/webphar_cgi_no_path_info.phpt)
#  - rdkafka emits CONFWARN lines, breaking Zend/tests/instantiate_all_classes.phpt
#  - parallel (ZTS-only) defers 'PHP Startup' diagnostics until after the
#    script's first output, breaking ~56 deprecation/warning-ordering tests
# Derive the scan dir from the active PHP so this works for every build
# variant (debug for the tracer job, nts/zts for the profiler job) instead
# of hardcoding the debug path.
scan_dir="$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')"
sudo rm -f "${scan_dir}/memcache.ini"
sudo rm -f "${scan_dir}/memcached.ini"
sudo rm -f "${scan_dir}/rdkafka.ini"
sudo rm -f "${scan_dir}/parallel.ini"
if [[ ! "${XFAIL_LIST:-none}" == "none" ]]; then
  cp "${XFAIL_LIST}" /usr/local/src/php/xfail_tests.list
  (
    cd /usr/local/src/php
    (cat xfail_tests.list; grep -lrFx zend_test.observer.enabled=0 .) | xargs -n 1 -I{} find {} -name "*.phpt" -delete || true
  )
fi

cd /usr/local/src/php
mkdir -p "${CI_PROJECT_DIR}/artifacts/tests"

# Let the kernel assign UDP ports, as in https://github.com/php/php-src/commit/07f6c61c8eae
socket_test=ext/sockets/tests/socket_import_stream-4.phpt
if [[ ${PHP_MAJOR_MINOR} == 7.* && -f $socket_test ]]; then
  sed -Ei 's#udp://0\.0\.0\.0:[0-9]+#udp://0.0.0.0:0#g' "$socket_test"
fi

# The PHP < 7.4 test assumes stderr data arrives before stdout EOF.
# Use the PHP 8.0 version: https://github.com/php/php-src/commit/3852a35fdb
proc_open_test=ext/standard/tests/streams/proc_open_bug60120.phpt
if [[ ${PHP_MAJOR_MINOR} =~ ^7\.[0-3]$ && -f $proc_open_test ]]; then
  cp "${CI_PROJECT_DIR}/.gitlab/patches/php-7-proc_open_bug60120.phpt" "$proc_open_test"
fi

# curl_basic_017 expects each multi handle's body to reach the output whole.
# Hold one body's second write behind the others to check it deterministically.
curl_multi_test=ext/curl/tests/curl_basic_017.phpt
if [[ ${PHP_MAJOR_MINOR} =~ ^7\.[0-3]$ && -f $curl_multi_test ]]; then
  cp "${CI_PROJECT_DIR}/.gitlab/patches/php-7-curl_basic_017_held_write.phpt" ext/curl/tests/curl_basic_017_held_write.phpt
  # The responder sends that body in two writes, so other handles' data could land
  # in between. php-src dropped the test instead: https://github.com/php/php-src/commit/959c84b249
  curl_patch="${CI_PROJECT_DIR}/.gitlab/patches/php-7-curl-responder-single-write.patch"
  if ! patch -p1 --reverse --force --dry-run --fuzz=0 < "$curl_patch" > /dev/null; then
    patch -p1 --forward --fuzz=0 < "$curl_patch"
  fi
fi

if [[ ${PHP_MAJOR_MINOR} == 8.* ]]; then
  curl_patch="${CI_PROJECT_DIR}/.gitlab/patches/php-8-curl-server-startup.patch"
  if ! patch -p1 --reverse --force --dry-run --fuzz=0 < "$curl_patch" > /dev/null; then
    patch -p1 --forward --fuzz=0 < "$curl_patch"
  fi
  # php -S localhost:0 binds only [::1] on bookworm, so the kernel can hand out
  # a port already held by an IPv4-only pod sidecar (e.g. Envoy) on 127.0.0.1,
  # which libcurl then hits first. Backport https://github.com/php/php-src/commit/174df2785f.
  if [[ -f ext/curl/tests/server.inc ]]; then
    sed -i "s/'localhost:0'/'127.0.0.1:0'/" ext/curl/tests/server.inc
  fi
  if [[ -f ext/curl/tests/bug79033.phpt ]]; then
    sed -i 's/Host: localhost:%d/Host: 127.0.0.1:%d/' ext/curl/tests/bug79033.phpt
  fi
  # PHP 8.0 has no ext/curl/tests/CONFLICTS (added in 8.1); keep curl tests
  # ordered relative to each other without blocking other suites.
  if [[ -d ext/curl/tests && ! -f ext/curl/tests/CONFLICTS ]]; then
    printf 'curl\n' > ext/curl/tests/CONFLICTS
  fi
fi

# replace all hardcoded object ids in tests by %d as ddtrace creates its own objects
php <<'PHP'
<?php
// zend_mem_block_size() returns 0 for custom allocators, including the profiler.
// Keep this bin-inspection test running, but without allocation profiling hooks.
$realloc_boundary_test = 'Zend/tests/zend_alloc_realloc_shrink_boundary.phpt';
if (is_file($realloc_boundary_test)) {
    $contents = file_get_contents($realloc_boundary_test);
    if (!preg_match('/^--INI--\r?$/m', $contents)) {
        file_put_contents($realloc_boundary_test, str_replace('--FILE--', "--INI--\ndatadog.profiling.allocation_enabled=0\n--FILE--", $contents));
    }
}

// This hard-timeout test depends on timing; retry it on newer PHP runners.
// PHP <= 8.2 excludes it through the version-specific xfail lists.
$hard_timeout_test = 'Zend/tests/bug74093.phpt';
if (PHP_VERSION_ID >= 80300 && is_file($hard_timeout_test)) {
    $contents = file_get_contents($hard_timeout_test);
    if (!preg_match('/^--FLAKY--\r?$/m', $contents)) {
        file_put_contents($hard_timeout_test, str_replace('--SKIPIF--', "--FLAKY--\n--SKIPIF--", $contents));
    }
}

// The tracing JIT (PHP 8.4+) can lose a register-allocated loop variable when
// EG(vm_interrupt) is set mid-iteration, which the profiler does from its
// sampling thread: https://github.com/php/php-src/pull/24610
// Fixed in 8.4.28 and 8.5.13.
$jit_interrupt_test = 'ext/opcache/tests/jit/gh20838.phpt';
$jit_interrupt_affected = (PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80428)
    || (PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80513);
if ($jit_interrupt_affected && is_file($jit_interrupt_test)) {
    $contents = file_get_contents($jit_interrupt_test);
    if (!preg_match('/^--FLAKY--\r?$/m', $contents)) {
        file_put_contents($jit_interrupt_test, str_replace('--INI--', "--FLAKY--\nhttps://github.com/php/php-src/pull/24610\n--INI--", $contents));
    }
}

$phar_gzip_test = 'ext/phar/tests/phar_gzip.phpt';
if (PHP_VERSION_ID < 70400 && is_file($phar_gzip_test)) {
    // Backport the flaky mtime check removal: https://github.com/php/php-src/commit/228388447509107d61cb253acb614d8d3e5efabf
    $mtime_check = <<<'MTIME_CHECK'
$a = stat($pname . '/test');
$b = stat($pname2 . '/test');
if ($a['mtime'] != $b['mtime']) {
	echo "timestamp changed, was $a[mtime], now $b[mtime]!\n";
}
MTIME_CHECK;
    $contents = file_get_contents($phar_gzip_test);
    file_put_contents($phar_gzip_test, str_replace($mtime_check . "\n", '', $contents));
}

// phpinfo module diagnostics can query a live agent and change between calls.
// This zlib regression needs stable input, not repeated extension diagnostics.
$zlib_phpinfo_test = 'ext/zlib/tests/bug60761.phpt';
if (is_file($zlib_phpinfo_test)) {
    $contents = file_get_contents($zlib_phpinfo_test);
    file_put_contents($zlib_phpinfo_test, str_replace('phpinfo();', 'phpinfo(INFO_ALL & ~INFO_MODULES);', $contents));
}

// readgzfile_basic and readgzfile_basic2 both create/remove 'readgzfile_temp'
// on PHP < 8.6 (fixed in https://github.com/php/php-src/commit/1d2ea5ce22).
$readgzfile_test = 'ext/zlib/tests/readgzfile_basic2.phpt';
if (is_file($readgzfile_test)) {
    $contents = file_get_contents($readgzfile_test);
    file_put_contents($readgzfile_test, str_replace("'readgzfile_temp'", "'readgzfile_basic2_temp'", $contents));
}

// gzfile_basic and gzfile_basic2 both create/remove 'gzfile_temp' on PHP < 7.4.
$gzfile_test = 'ext/zlib/tests/gzfile_basic2.phpt';
if (PHP_VERSION_ID < 70400 && is_file($gzfile_test)) {
    $contents = file_get_contents($gzfile_test);
    file_put_contents($gzfile_test, str_replace("'gzfile_temp'", "'gzfile_temp2'", $contents));
}

// The old fixture finds an unused PID with ps, then sends SIGKILL: another
// parallel test may have acquired that PID in between. Linux's pid_max limit
// is at most 2^22; INT_MAX fits pid_t but cannot name a live Linux process.
$posix_kill_test = 'ext/posix/tests/posix_kill_basic.phpt';
if (is_file($posix_kill_test)) {
    $contents = file_get_contents($posix_kill_test);
    $contents = preg_replace(
        '/\$pid = 999;\s*do \{.*?\} while \(stripos\(\$result, \(string\)\$pid\) != FALSE\);/s',
        '$pid = 2147483647;',
        $contents
    );
    file_put_contents($posix_kill_test, $contents);
}

// bug55509 holds ~2 GiB; its SKIPIF reads the node's /proc/meminfo, not the
// job's memory limit. Run it alone so parallel tests can't OOM the job.
$big_memory_test = 'Zend/tests/bug55509.phpt';
if (is_file($big_memory_test)) {
    $contents = file_get_contents($big_memory_test);
    if (!preg_match('/^--CONFLICTS--\r?$/m', $contents)) {
        file_put_contents($big_memory_test, str_replace('--FILE--', "--CONFLICTS--\nall\n--FILE--", $contents));
    }
}

foreach (explode("\0", trim(shell_exec("find . -type f -name '*.phpt' -print0"))) as $f) {
    $c = file_get_contents($f);
    $n = preg_replace(["/\)#[0-9]+ \(/", "/[0-9]+ is not a valid/"], [")#%d (", "%d is not a valid"], $c);
    if ($c !== $n) {
        file_put_contents($f, str_replace("--EXPECT--", "--EXPECTF--", $n));
    }
}
PHP

# -j flag is only available in PHP 7.4+.
extra_args=""
parallelize=()
test_paths=()
if [[ -n "${PHP_MAJOR_MINOR}" && $(version $PHP_MAJOR_MINOR) -ge $(version 7.4) ]]; then
  extra_args="-j$(nproc)"
elif [[ ${PHP_MAJOR_MINOR} =~ ^7\.[0-3]$ && $(nproc) -gt 1 ]]; then
  parallelize=("${CI_PROJECT_DIR}/tooling/parallelize-run-tests.sh" "-j$(nproc)")
  # Old suites share files and ports across directories; keep them in one ordered batch.
  for suite in tests/{basic,security} sapi/cli/tests \
      ext/standard/tests/{http,network,streams,url,file,dir,mail} \
      ext/{session,curl,openssl,sockets,opcache,soap,phar,spl}/tests; do
    while IFS= read -r -d '' dir; do
      printf 'legacy-shared\n' > "$dir/CONFLICTS"
    done < <(find "$suite" -type f -name '*.phpt' -printf '%h\0' | sort -zu)
  done
  # Both bug61964 variants create and remove the same test-folder.
  printf 'fileinfo\n' > ext/fileinfo/tests/CONFLICTS
  # xmlwriter's 001, 004-006 and OO_ variants write and unlink the same 001.xml.
  if [[ -d ext/xmlwriter/tests ]]; then
    printf 'xmlwriter\n' > ext/xmlwriter/tests/CONFLICTS
  fi
  # oo_addglob globs *.{txt,baz} in ext/zip/tests/ while oo_addpattern creates bar.txt there.
  if [[ -d ext/zip/tests ]]; then
    printf 'zip\n' > ext/zip/tests/CONFLICTS
  fi
  # proc_open_pipes1-3 run proc_open_pipes_sleep.php, which each one's --CLEAN-- unlinks;
  # fprintf_variation_* write, read back and unlink the same dump.txt. Group them with a
  # --CONFLICTS-- section (allowed by 7.3's run-tests.php, ignored by older ones):
  # a CONFLICTS file would serialize their large directories.
  for group in general_functions/proc_open_pipes strings/fprintf_variation; do
    for test in ext/standard/tests/"$group"*.phpt; do
      if [[ -f $test ]] && ! grep -q '^--CONFLICTS--' "$test"; then
        sed -i "0,/^--FILE--\$/s//--CONFLICTS--\n${group#*/}\n&/" "$test"
      fi
    done
  done
  # Match run-tests.php's default discovery: core tests and loaded extensions.
  mapfile -t test_paths < <(php -r '
    $extensions = array_map("strtolower", get_loaded_extensions());
    $extensions = str_replace("zend opcache", "opcache", $extensions);
    foreach (["tests", "Zend", "sapi"] as $dir) {
        if (is_dir($dir)) echo $dir, "\n";
    }
    foreach (glob("ext/*", GLOB_ONLYDIR) as $dir) {
        if (in_array(strtolower(basename($dir)), $extensions, true)) echo $dir, "\n";
    }
  ')
fi

# PHP < 8.2 already hides progress when -g filters the displayed results.
if [[ -n "${PHP_MAJOR_MINOR}" && $(version $PHP_MAJOR_MINOR) -ge $(version 8.2) ]]; then
  extra_args="$extra_args --no-progress"
fi

# Automatic retries for selected flaky functions are available since PHP 8.1.
if [[ -n "${PHP_MAJOR_MINOR}" && $(version $PHP_MAJOR_MINOR) -ge $(version 8.1) ]]; then
  sed -i "/flaky_functions = /a 'socket_create','stream_context_create'," run-tests.php
fi

"${parallelize[@]}" php run-tests.php -q \
  -p /usr/local/bin/php \
  --show-diff \
  -g FAIL,XFAIL,BORK,WARN,LEAK,XLEAK \
  -d datadog.trace.sources_path=/home/circleci/datadog/src \
  $extra_args "${test_paths[@]}"
