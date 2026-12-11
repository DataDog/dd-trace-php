<?php

/*
 * Virtual patches engine entry point, executed per request by tracer/vp/vp.c
 * when DD_VIRTUAL_PATCHES_FILE (or datadog.virtual_patches_file) is set: at
 * RINIT, and before it for a request body with upload progress events.
 * No Composer autoload: the engine files are required here. Tests set
 * VP_NO_AUTOBOOT=1 and drive the Engine themselves.
 */

require_once __DIR__ . '/Range.php';
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/Gate.php';
require_once __DIR__ . '/Call.php';
require_once __DIR__ . '/Patch.php';
require_once __DIR__ . '/Report.php';
require_once __DIR__ . '/Compiler.php';
require_once __DIR__ . '/Targets.php';
require_once __DIR__ . '/Engine.php';

if (!getenv('VP_NO_AUTOBOOT') && getenv('DD_VIRTUAL_PATCHES_FILE') && function_exists('DDTrace\\install_hook')) {
    // Also run before RINIT, from the first upload progress event of a request body (tracer/vp/vp_engine_hooks.c)
    if (function_exists('DDTrace\\VirtualPatches\\engine_early_boot') && \DDTrace\VirtualPatches\engine_early_boot()) {
        \DDTrace\VirtualPatches\Engine::bootEarly();
    } else {
        \DDTrace\VirtualPatches\Engine::boot();
    }
}
