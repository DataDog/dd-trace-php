#!/bin/bash

set -eux

# v1.13.4 is the first release that builds against PHP 8.6.
if [[ -z "${FRANKENPHP_VERSION:-}" ]]; then
  if [[ $(php-config --vernum) -ge 80600 ]]; then FRANKENPHP_VERSION=v1.13.5; else FRANKENPHP_VERSION=v1.12.7; fi
fi
frankenphpTarGzPath=github.com/dunglas/frankenphp/archive/refs/tags/${FRANKENPHP_VERSION}.tar.gz
if [[ -n "${GITLAB_CI:-}" ]]; then
  frankenphpTarGzUrl=https://depot-read-api-bzl.us1.ddbuild.io/${frankenphpTarGzPath}
else
  frankenphpTarGzUrl=https://${frankenphpTarGzPath}
fi
FRANKENPHP_SRC_DIR=/usr/local/src/frankenphp

rm -rf $FRANKENPHP_SRC_DIR
mkdir -p $FRANKENPHP_SRC_DIR

# Retries transient failures (Depot 5xx) and then exits 75, which GitLab retries.
"$(dirname "${BASH_SOURCE[0]}")/../../.gitlab/download-file.sh" "${frankenphpTarGzUrl}" /tmp/frankenphp.tar.gz
tar xf /tmp/frankenphp.tar.gz -C ${FRANKENPHP_SRC_DIR} --strip-components=1
rm -f /tmp/frankenphp.tar.gz

cd ${FRANKENPHP_SRC_DIR}
cd caddy/frankenphp

# The CI images are clang-built and clang links the ASAN runtime statically by default, so `ldd`
# alone never sees it -- check for the runtime's init symbol as well, or ASAN silently stays off.
php_bin=$(readlink -f "$(command -v php)")
if ldd "$php_bin" 2>/dev/null | grep -qE 'libasan|libclang_rt\.asan' || nm -a "$php_bin" 2>/dev/null | grep -q __asan_init; then
  # -shared-libasan is required, not optional: libphp.so links the shared ASAN runtime, while clang
  # links the static one into executables by default, and mixing the two makes ASAN abort at startup
  # with "Your application is linked against incompatible ASan runtimes".
  ASAN="-fsanitize=address -shared-libasan"
  # That runtime lives in clang's resource dir, which is not on the default loader path.
  asan_rt_dir=$("${CC:-cc}" -print-runtime-dir 2>/dev/null || true)
  ASAN_LD=${asan_rt_dir:+-Wl,-rpath,${asan_rt_dir}}
else
  ASAN=""
  ASAN_LD=""
fi

# CGO_ENABLED=1 is not redundant: the CI images bake CGO_ENABLED=0 into the Go env, which drops every cgo file...
# -tags nowatcher: the file watcher pulls in a cgo module whose C headers are not vendored in the
# release tarball, and we do not need worker file watching in tests.
# nobrotli: since v1.13.4 (the first to build on PHP 8.6) the Brotli module needs libbrotli >= 1.1,
# newer than the images' Debian 1.0.9; the tests never compress responses.
CGO_ENABLED=1 CC="${CC:-cc}" CGO_CFLAGS="$(php-config --includes) $ASAN" CGO_LDFLAGS="$(php-config --ldflags) $(php-config --libs) $ASAN $ASAN_LD" go build -tags nowatcher,nobrotli

mv frankenphp $(readlink /usr/local/bin/frankenphp)
