<?php

// Preloaded by preload_appsec_enabled.phpt
function preload_appsec_enabled_preloaded()
{
}

file_put_contents(
    __DIR__ . '/preload_appsec_enabled.state',
    var_export(\datadog\appsec\is_enabled(), true)
);
