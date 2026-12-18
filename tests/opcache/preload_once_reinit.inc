<?php

// Preloaded by preload_once_reinit.phpt

// Not empty: OPcache optimizes calls to empty preloaded functions away
function preload_once_reinit_preloaded()
{
    static $calls = 0;
    return ++$calls;
}

preload_once_reinit_preloaded();
