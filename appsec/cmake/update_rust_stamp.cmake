cmake_minimum_required(VERSION 3.14)
# Called at build time via cmake -P with COMPONENTS_RS, LIBDATADOG, STAMP_FILE
# defined on the command line. Touches STAMP_FILE only when at least one Rust
# source file (*.rs, Cargo.toml, Cargo.lock) is newer than the stamp, so that
# cargo is not re-run on every build when nothing has changed.
file(GLOB_RECURSE _sources
    "${COMPONENTS_RS}/*.rs"
    "${COMPONENTS_RS}/Cargo.toml"
    "${COMPONENTS_RS}/Cargo.lock"
    "${LIBDATADOG}/*.rs"
    "${LIBDATADOG}/Cargo.toml"
    "${LIBDATADOG}/Cargo.lock"
)
# The datadog-php crate (rooted at components-rs) also compiles these: the
# profiler through #[path] modules, the rest as path dependencies.
foreach(_dir profiling sidecar appsec/helper-rust appsec/third_party/libddwaf-rust)
    file(GLOB_RECURSE _dir_sources
        "${COMPONENTS_RS}/../${_dir}/*.rs"
        "${COMPONENTS_RS}/../${_dir}/Cargo.toml")
    list(APPEND _sources ${_dir_sources})
endforeach()
# Non-Rust inputs: declared by the build scripts with rerun-if-changed, or
# embedded with include_bytes!/include_str!.
file(GLOB_RECURSE _native_sources
    "${COMPONENTS_RS}/../profiling/*.c"
    "${COMPONENTS_RS}/../profiling/*.h"
    "${COMPONENTS_RS}/appsec_body/*")
list(APPEND _sources ${_native_sources}
    "${COMPONENTS_RS}/../Cargo.lock" "${COMPONENTS_RS}/../Cargo.toml"
    "${COMPONENTS_RS}/../VERSION"
    "${COMPONENTS_RS}/../ext/handlers_api.h"
    "${COMPONENTS_RS}/../ext/configuration.h"
    "${COMPONENTS_RS}/../ext/configuration_helpers.h"
    "${COMPONENTS_RS}/../tracer/configuration.h"
    "${COMPONENTS_RS}/../appsec/recommended.json"
    "${COMPONENTS_RS}/../appsec/helper-rust/coverage_init.c")
list(FILTER _sources EXCLUDE REGEX ".*/target/.*")
set(_newest "")
foreach(_src ${_sources})
    if(_newest STREQUAL "" OR "${_src}" IS_NEWER_THAN "${_newest}")
        set(_newest "${_src}")
    endif()
endforeach()
if(_newest STREQUAL "")
    return()
endif()
if(NOT EXISTS "${STAMP_FILE}" OR "${_newest}" IS_NEWER_THAN "${STAMP_FILE}")
    file(TOUCH "${STAMP_FILE}")
endif()
