<?php

/*
 * End-to-end boot through the C loader: run with
 *   DD_VIRTUAL_PATCHES_FILE=src/vp/tests/fixtures/boot_bundle.json
 *   DD_VIRTUAL_PATCHES_REPORT_FILE=<file> [DD_VIRTUAL_PATCHES_MODE=enforce] [VP_BOOT_COMPOSER=1]
 * Prints one JSON line with what happened; the report is written at shutdown.
 */

namespace Composer\Autoload {
    // minimal stand-in for Composer's loader (only what the engine looks at)
    class ClassLoader
    {
        public function register($prepend = false)
        {
            spl_autoload_register(array($this, 'loadClass'), true, $prepend);
        }

        public function loadClass($class)
        {
            return false;
        }

        public function findFile($class)
        {
            return false;
        }
    }
}

namespace {
    function vp_boot_target($a)
    {
        return 'ORIGINAL';
    }

    $out = array('booted' => class_exists('DDTrace\\VirtualPatches\\Engine', false));
    if (getenv('VP_BOOT_COMPOSER')) {
        (new \Composer\Autoload\ClassLoader())->register();
    }
    $e = $out['booted'] ? \DDTrace\VirtualPatches\Engine::instance() : null;
    if ($e) {
        $out['before_hit'] = array($e->patchState('dd-vp-boot-0001')['state'], $e->patchState('dd-vp-boot-0002')['state']);
    }
    $out['good'] = vp_boot_target('good');
    $out['bad'] = vp_boot_target('bad');
    if ($e) {
        $out['after_hit'] = array($e->patchState('dd-vp-boot-0001')['state'], $e->patchState('dd-vp-boot-0002')['state']);
        $out['targets_dropped'] = $e->patchState('dd-vp-boot-0002')['targets'];
        $out['calls_dropped'] = $e->callCount('dd-vp-boot-0002');
    }
    echo json_encode($out), "\n";
}
