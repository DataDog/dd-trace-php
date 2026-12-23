include(ExternalProject)

set(DD_APPSEC_LIBDATADOG_PHP "" CACHE FILEPATH
    "Path to a prebuilt libdatadog_php library")
set(DD_APPSEC_PHP_SIDECAR_MOCKGEN "" CACHE FILEPATH
    "Path to a prebuilt php_sidecar_mockgen executable")

set(CARGO_RUSTC_ARGS "")
if(DD_APPSEC_SSI)
    set(CARGO_BUILD_CMD "cargo build")
else()
    # Only the static library is linked into ddtrace. Building the cdylib as well fails on macOS
    # because it references symbols that are provided by the final ddtrace extension.
    set(CARGO_BUILD_CMD "cargo rustc --lib --crate-type staticlib")
    # As compile_rust.sh does for a shared extension. Without it, Linux spawns
    # the sidecar through the trampoline rather than from ddtrace.so, and
    # AppSec then fails to start in the sidecar.
    set(CARGO_RUSTC_ARGS "-- --cfg php_shared_build")
endif()
# PHP headers are needed by the C target, not this tracer-only Cargo build.
set(CARGO_BUILD_ENV "")

# Variables for cmake -E env, whose values may contain spaces.
set(CARGO_ENV "")
if(CMAKE_BUILD_TYPE STREQUAL "Debug")
    # Abort on panic, as tracer-release does. Before Rust 1.92, rustc then
    # emits no unwind tables, and RUST_BACKTRACE stops at the panicking frame.
    # Append to the caller's RUSTFLAGS (e.g. to build bindgen build scripts
    # without crt-static on musl) rather than replace them.
    set(CARGO_BUILD_ENV "${CARGO_BUILD_ENV} CARGO_PROFILE_DEV_PANIC=abort")
    string(STRIP "$ENV{RUSTFLAGS} -C force-unwind-tables=yes" _rustflags)
    list(APPEND CARGO_ENV "RUSTFLAGS=${_rustflags}")
    set(CARGO_PROFILE_DIR debug)
else()
    # The profile config.m4 builds ddtrace.so with: panic=abort, debug=1.
    set(CARGO_BUILD_CMD "${CARGO_BUILD_CMD} --profile tracer-release")
    set(CARGO_PROFILE_DIR tracer-release)
    if(CMAKE_BUILD_TYPE STREQUAL "RelWithDebInfo")
        set(CARGO_BUILD_ENV
            "${CARGO_BUILD_ENV} CARGO_PROFILE_TRACER_RELEASE_DEBUG=2")
    endif()
endif()

# Like config.m4's --enable-ddtrace-profiling: the profiler in ddtrace.so.
# Its Rust code is built against this PHP's headers, so it can't come from a
# prebuilt or split (SSI) library.
option(DD_APPSEC_DDTRACE_PROFILING "Build the profiler into ddtrace.so" OFF)
if(DD_APPSEC_DDTRACE_PROFILING)
    if(DD_APPSEC_SSI OR DD_APPSEC_LIBDATADOG_PHP)
        message(FATAL_ERROR "DD_APPSEC_DDTRACE_PROFILING can't be combined "
            "with DD_APPSEC_SSI or DD_APPSEC_LIBDATADOG_PHP")
    endif()
    set(CARGO_BUILD_CMD "${CARGO_BUILD_CMD} --no-default-features --features tracer,tracer-runtime,profiling-embedded,profiling-runtime")
    execute_process(
        COMMAND ${PhpConfig_EXECUTABLE} --includes
        OUTPUT_VARIABLE DDTRACE_PHP_INCLUDES
        OUTPUT_STRIP_TRAILING_WHITESPACE COMMAND_ERROR_IS_FATAL ANY)
    list(APPEND CARGO_ENV "DDTRACE_PHP_INCLUDES=${DDTRACE_PHP_INCLUDES}")
endif()
set(CARGO_ENV_COMMAND "")
if(CARGO_ENV)
    set(CARGO_ENV_COMMAND ${CMAKE_COMMAND} -E env ${CARGO_ENV})
endif()

set(LIBDATADOG_DIR "${CMAKE_SOURCE_DIR}/../libdatadog")
set(LIBDATADOG_STAMP_FILE "${CMAKE_BINARY_DIR}/libdatadog.stamp")
set(DDTRACE_EXPORT_VARIANT "slim")
set(DDTRACE_EXPORT_SYMBOL_FILES
    "${CMAKE_SOURCE_DIR}/../ddtrace-extension.sym")
if(${CMAKE_SYSTEM_NAME} STREQUAL "Linux")
    list(APPEND DDTRACE_EXPORT_SYMBOL_FILES
        "${CMAKE_SOURCE_DIR}/../ddtrace-extension-linux.sym")
endif()
if(NOT DD_APPSEC_SSI)
    set(DDTRACE_EXPORT_VARIANT "fat")
    list(APPEND DDTRACE_EXPORT_SYMBOL_FILES
        "${CMAKE_SOURCE_DIR}/../components-rs/libdatadog-php.sym")
    if(UNIX)
        list(APPEND DDTRACE_EXPORT_SYMBOL_FILES
            "${CMAKE_SOURCE_DIR}/../components-rs/libdatadog-php-unix.sym")
    endif()
endif()
string(JOIN "' '" DDTRACE_EXPORT_SYMBOL_ARGUMENTS
    ${DDTRACE_EXPORT_SYMBOL_FILES})

add_custom_target(libdatadog_stamp
    COMMAND ${CMAKE_COMMAND}
        "-DCOMPONENTS_RS=${CMAKE_SOURCE_DIR}/../components-rs"
        "-DLIBDATADOG=${LIBDATADOG_DIR}"
        "-DSTAMP_FILE=${LIBDATADOG_STAMP_FILE}"
        -P "${CMAKE_CURRENT_LIST_DIR}/update_rust_stamp.cmake"
    BYPRODUCTS ${LIBDATADOG_STAMP_FILE}
)

if(${CMAKE_SYSTEM_NAME} STREQUAL "Linux")
set(EXPORTS_FILE
    "${CMAKE_BINARY_DIR}/ddtrace-${DDTRACE_EXPORT_VARIANT}.version")
add_custom_target(ddtrace_exports
    COMMAND bash -c "{ echo -e '{\\nglobal:'; sed 's/$/;/' '${DDTRACE_EXPORT_SYMBOL_ARGUMENTS}'; echo -e 'local:\\n*;\\n};'; } > '${EXPORTS_FILE}'"
    BYPRODUCTS ${EXPORTS_FILE}
    DEPENDS ${DDTRACE_EXPORT_SYMBOL_FILES}
    VERBATIM
)
elseif(APPLE)
set(EXPORTS_FILE
    "${CMAKE_BINARY_DIR}/ddtrace-${DDTRACE_EXPORT_VARIANT}.sym")
add_custom_target(ddtrace_exports
    COMMAND bash -c "sed 's/^/_/' '${DDTRACE_EXPORT_SYMBOL_ARGUMENTS}' > '${EXPORTS_FILE}'"
    BYPRODUCTS ${EXPORTS_FILE}
    DEPENDS ${DDTRACE_EXPORT_SYMBOL_FILES}
    VERBATIM
)
endif()

file(READ "${CMAKE_SOURCE_DIR}/../VERSION" VERSION_CONTENTS)
set_property(DIRECTORY APPEND PROPERTY CMAKE_CONFIGURE_DEPENDS "${CMAKE_SOURCE_DIR}/../VERSION")
string(STRIP "${VERSION_CONTENTS}" PHP_DDTRACE_VERSION)
file(MAKE_DIRECTORY "${CMAKE_BINARY_DIR}/gen_ddtrace/ext")
set(VERSION_H_PATH "${CMAKE_BINARY_DIR}/gen_ddtrace/ext/version.h")

add_custom_command(
    OUTPUT "${VERSION_H_PATH}"
    COMMAND ${CMAKE_COMMAND} -E cmake_echo_color --switch= --green "Updating version.h"
    COMMAND ${CMAKE_COMMAND} -E remove -f "${VERSION_H_PATH}"
    COMMAND ${CMAKE_COMMAND} -E touch "${VERSION_H_PATH}"
    COMMAND printf "\\#ifndef PHP_DDTRACE_VERSION\\\\n\\#define PHP_DDTRACE_VERSION \"%s\"\\\\n\\#endif" "'\"${PHP_DDTRACE_VERSION}\"'" >> "${VERSION_H_PATH}"
    DEPENDS "${CMAKE_SOURCE_DIR}/../VERSION"
    COMMENT "Generating version.h"
)
add_custom_target(update_version_h ALL DEPENDS "${VERSION_H_PATH}")

if(DD_APPSEC_LIBDATADOG_PHP)
    if(NOT EXISTS "${DD_APPSEC_LIBDATADOG_PHP}")
        message(FATAL_ERROR
            "Prebuilt libdatadog_php does not exist: ${DD_APPSEC_LIBDATADOG_PHP}")
    endif()

    if(DD_APPSEC_SSI)
        add_library(ddtrace_php SHARED IMPORTED GLOBAL)
        set_target_properties(ddtrace_php PROPERTIES
            IMPORTED_LOCATION "${DD_APPSEC_LIBDATADOG_PHP}")
    else()
        add_library(components_rs STATIC IMPORTED)
        set_target_properties(components_rs PROPERTIES
            IMPORTED_LOCATION "${DD_APPSEC_LIBDATADOG_PHP}")
    endif()
else()
    ExternalProject_Add(components_rs_proj
        PREFIX ${CMAKE_BINARY_DIR}/components_rs
        SOURCE_DIR ${CMAKE_SOURCE_DIR}/../components-rs
        CONFIGURE_COMMAND ""
        BUILD_COMMAND ${CARGO_ENV_COMMAND} sh -c ${CARGO_BUILD_ENV}\ ${CARGO_BUILD_CMD}\ --target-dir=${CMAKE_BINARY_DIR}/components_rs\ ${CARGO_RUSTC_ARGS}
        INSTALL_COMMAND ""
        DEPENDS libdatadog_stamp
        BUILD_IN_SOURCE TRUE
    )
    # DEPENDS on a non-ExternalProject target only orders the builds; the
    # stamp must be a file input of the build step for Cargo to run again.
    ExternalProject_Add_StepDependencies(components_rs_proj build
        ${LIBDATADOG_STAMP_FILE})

    add_library(components_rs STATIC IMPORTED)
    set(CARGO_BUILD_LOCATION ${CMAKE_BINARY_DIR}/components_rs/${CARGO_PROFILE_DIR})
    set_property(TARGET components_rs PROPERTY IMPORTED_LOCATION
        ${CARGO_BUILD_LOCATION}/libdatadog_php.a)
    add_dependencies(components_rs components_rs_proj)

    if(DD_APPSEC_SSI)
        add_library(ddtrace_php INTERFACE IMPORTED GLOBAL)
        set_target_properties(ddtrace_php PROPERTIES
            IMPORTED_LIBNAME ddtrace_php)
        add_dependencies(ddtrace_php components_rs_proj)
    endif()
endif()


execute_process(
    COMMAND ${PhpConfig_EXECUTABLE} --vernum
    RESULT_VARIABLE PhpConfig_VERNUM_RESULT
    OUTPUT_VARIABLE PhpConfig_VERNUM
    OUTPUT_STRIP_TRAILING_WHITESPACE COMMAND_ERROR_IS_FATAL ANY)

file(GLOB_RECURSE FILES_DDTRACE
    CONFIGURE_DEPENDS
    "${CMAKE_SOURCE_DIR}/../ext/*.c"
    "${CMAKE_SOURCE_DIR}/../ext/**/*.c"
    "${CMAKE_SOURCE_DIR}/../tracer/*.c"
    "${CMAKE_SOURCE_DIR}/../tracer/**/*.c"
    "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/*.c"
    "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/**/*.c"
)

list(APPEND FILES_DDTRACE
    "${CMAKE_SOURCE_DIR}/../src/dogstatsd/client.c"
    "${CMAKE_SOURCE_DIR}/../components/log/log.c"
    "${CMAKE_SOURCE_DIR}/../components/sapi/sapi.c"
    "${CMAKE_SOURCE_DIR}/../components/string_view/string_view.c"
    "${CMAKE_SOURCE_DIR}/../tracer/vendor/mpack/mpack.c"
    "${CMAKE_SOURCE_DIR}/../tracer/vendor/mt19937/mt19937-64.c"
)
if (PhpConfig_VERNUM GREATER_EQUAL 80000)
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../tracer/handlers_curl_php7.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php7/interceptor.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php7/resolver.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/sandbox/php7/sandbox.c")
else() # PHP 7
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../tracer/handlers_curl.c"
        "${CMAKE_SOURCE_DIR}/../tracer/hook/uhook_attributes.c"
        "${CMAKE_SOURCE_DIR}/../tracer/hook/uhook_otel.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php8/interceptor.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php8/resolver.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php8/resolver_pre-8_2.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/jit_utils/jit_blacklist.c"
        "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/sandbox/php8/sandbox.c")
endif()
if (PhpConfig_VERNUM GREATER_EQUAL 70300)
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../ext/zend_hrtime.c")
endif()
# config.m4 adds these two together, for 8.0 <= PHP_VERSION_ID < 8.2 only.
if (PhpConfig_VERNUM LESS 80000 OR PhpConfig_VERNUM GREATER_EQUAL 80200)
    list(REMOVE_ITEM FILES_DDTRACE
        "${CMAKE_SOURCE_DIR}/../ext/patch_zend_call_known_function.c"
        "${CMAKE_SOURCE_DIR}/../tracer/weakrefs.c")
endif()
if (PhpConfig_VERNUM LESS 80200)
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php8/resolver.c")
else() # PHP 8.2+
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../zend_abstract_interface/interceptor/php8/resolver_pre-8_2.c")
endif()
if (PhpConfig_VERNUM LESS 80100)
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../tracer/handlers_fiber.c")
endif()
list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../ext/crashtracking_windows.c")
list(APPEND FILES_DDTRACE ${APPSEC_EXTENSION_SOURCES})
if(NOT CMAKE_SYSTEM_NAME STREQUAL "Linux")
    list(REMOVE_ITEM FILES_DDTRACE "${CMAKE_SOURCE_DIR}/../tracer/otel_context.c")
endif()

find_package(CURL REQUIRED)
message(STATUS "CURL version: ${CURL_VERSION_STRING}")


add_library(ddtrace_objects OBJECT ${FILES_DDTRACE})
set_target_properties(ddtrace_objects PROPERTIES
    C_VISIBILITY_PRESET hidden
    POSITION_INDEPENDENT_CODE ON)
target_compile_options(ddtrace_objects PRIVATE
    -fms-extensions -Wno-microsoft-anon-tag)
if(${CMAKE_SYSTEM_NAME} STREQUAL "Linux")
    target_compile_definitions(ddtrace_objects PRIVATE _GNU_SOURCE)
    if(CMAKE_SYSTEM_PROCESSOR MATCHES "^(x86_64|amd64|AMD64)$")
        include(CheckCCompilerFlag)
        check_c_compiler_flag("-mtls-dialect=gnu2" COMPILER_HAS_GNU2_TLS_DIALECT)
        if(NOT COMPILER_HAS_GNU2_TLS_DIALECT)
            message(FATAL_ERROR "x86-64 Linux OTel context sharing requires compiler support for -mtls-dialect=gnu2")
        endif()
        target_compile_options(ddtrace_objects PRIVATE -mtls-dialect=gnu2)
    endif()
endif()
target_compile_definitions(ddtrace_objects PRIVATE
    ZEND_ENABLE_STATIC_TSRMLS_CACHE=1 MPACK_HAS_CONFIG=1 COMPILE_DL_DDTRACE=1 TRACER=1 SIDECAR=1 APPSEC=1 TESTING=1)
if(DD_APPSEC_DDTRACE_PROFILING)
    target_compile_definitions(ddtrace_objects PRIVATE PROFILING=1)
endif()
# Coverage is reported for AppSec only
maybe_enable_coverage_for_sources(${APPSEC_EXTENSION_SOURCES})
# config.m4 writes ext/version.h into the source tree, where it is stale if
# VERSION changed since the last make build. ext/ includes it as "version.h",
# which resolves next to the including file before any include directory. So
# define PHP_DDTRACE_VERSION here: the include guard of every version.h then
# turns it into a no-op. (Not -include: clang-tidy's llvm-include-order would
# take that for the main header of every file.)
target_compile_definitions(ddtrace_objects PRIVATE
    PHP_DDTRACE_VERSION="${PHP_DDTRACE_VERSION}")
target_include_directories(ddtrace_objects PRIVATE
    ${CMAKE_BINARY_DIR}/gen_ddtrace
    ${CMAKE_BINARY_DIR}/gen_ddtrace/ext
    ${CURL_INCLUDE_DIRS}
    ${CMAKE_SOURCE_DIR}/..
    ${CMAKE_SOURCE_DIR}/../src/dogstatsd
    ${CMAKE_SOURCE_DIR}/../zend_abstract_interface
    ${CMAKE_SOURCE_DIR}/../ext
    ${CMAKE_SOURCE_DIR}/../tracer
    ${CMAKE_SOURCE_DIR}/../tracer/integrations
    ${CMAKE_SOURCE_DIR}/../tracer/vendor
    ${CMAKE_SOURCE_DIR}/../tracer/vendor/mpack
    ${CMAKE_SOURCE_DIR}/../tracer/vendor/mt19937
)
target_link_libraries(ddtrace_objects PRIVATE
    PhpConfig ${CURL_LIBRARIES} PCRE2::pcre2)
if(CURL_DEFINITIONS)
    target_compile_definitions(ddtrace_objects PRIVATE ${CURL_DEFINITIONS})
endif()
add_dependencies(ddtrace_objects update_version_h)

if(DD_APPSEC_PHP_SIDECAR_MOCKGEN)
    if(NOT EXISTS "${DD_APPSEC_PHP_SIDECAR_MOCKGEN}")
        message(FATAL_ERROR
            "Prebuilt php_sidecar_mockgen does not exist: ${DD_APPSEC_PHP_SIDECAR_MOCKGEN}")
    endif()
    # With the profiler, its Rust code references PHP symbols too (config.m4
    # weakens the Rust archive in that case as well).
    set(DDTRACE_WEAKEN_RUST "")
    set(DDTRACE_WEAKEN_DEPENDS ddtrace_objects)
    if(DD_APPSEC_DDTRACE_PROFILING)
        set(DDTRACE_WEAKEN_RUST "${CARGO_BUILD_LOCATION}/libdatadog_php.a")
        list(APPEND DDTRACE_WEAKEN_DEPENDS components_rs_proj)
    endif()
    add_custom_target(ddtrace_weaken_php_symbols
        COMMAND "${DD_APPSEC_PHP_SIDECAR_MOCKGEN}" weaken-dynsym
            $<TARGET_OBJECTS:ddtrace_objects> ${DDTRACE_WEAKEN_RUST}
            "${PhpConfig_PHP_BINARY}"
        DEPENDS ${DDTRACE_WEAKEN_DEPENDS}
        COMMAND_EXPAND_LISTS
        VERBATIM)
endif()

add_library(ddtrace SHARED $<TARGET_OBJECTS:ddtrace_objects>)
set_target_properties(ddtrace PROPERTIES
    OUTPUT_NAME ddtrace
    DEBUG_POSTFIX ""
    PREFIX "")
if(${CMAKE_SYSTEM_NAME} STREQUAL "Linux")
    target_link_options(ddtrace PRIVATE "-Wl,--version-script=${EXPORTS_FILE}")
    if(NOT DD_APPSEC_SSI)
        target_link_options(ddtrace PRIVATE
            "-Wl,-e,ddog_spawn_direct_entry")
    endif()
elseif(APPLE)
    target_link_options(ddtrace PRIVATE "-exported_symbols_list" "${EXPORTS_FILE}")
else()
    message(FATAL_ERROR "Only Linux and Apple supported")
endif()
if(DD_APPSEC_SSI)
    if(NOT DD_APPSEC_LIBDATADOG_PHP)
        target_link_directories(ddtrace PRIVATE ${CARGO_BUILD_LOCATION})
    endif()
    target_link_libraries(ddtrace PRIVATE PhpConfig ddtrace_php ${CURL_LIBRARIES} PCRE2::pcre2)
    if(APPLE)
        set_target_properties(ddtrace PROPERTIES BUILD_RPATH "@loader_path")
    else()
        set_target_properties(ddtrace PROPERTIES BUILD_RPATH "\$ORIGIN" INSTALL_RPATH "\$ORIGIN")
    endif()
else()
    target_link_libraries(ddtrace PRIVATE PhpConfig components_rs ${CURL_LIBRARIES} PCRE2::pcre2)
endif()
if(DD_APPSEC_PHP_SIDECAR_MOCKGEN)
    add_dependencies(ddtrace ddtrace_weaken_php_symbols)
endif()
maybe_enable_coverage(ddtrace)
add_dependencies(ddtrace ddtrace_exports)
