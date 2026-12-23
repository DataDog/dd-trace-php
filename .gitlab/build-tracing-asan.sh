#!/usr/bin/env bash
set -e -o pipefail

MAKE_JOBS=${MAKE_JOBS:-$(nproc)}

# shellcheck source=.gitlab/sccache.sh
source "$(dirname "${BASH_SOURCE[0]}")/sccache.sh"
if [[ -n ${DD_SCCACHE_CC:-} ]]; then
    export CC="${CC:-$DD_SCCACHE_CC}" CXX="${CXX:-$DD_SCCACHE_CXX}"
fi

mkdir -p extensions_$(uname -m)

# Build extension basic .so
switch-php "debug-zts-asan"
.gitlab/run-with-retryable-download.sh make RUST_DEBUG_BUILD=1
cp -v "tmp/build_extension/modules/ddtrace.so" "extensions_$(uname -m)/ddtrace-${ABI_NO}-debug-zts.so"

# Compress debug info
cd extensions_$(uname -m)
for FILE in $(find . -name "*.so"); do
    objcopy --compress-debug-sections $FILE
done
