<?php

// Preloaded by preload_appsec_backoff.phpt. No helper answers: the connection fails and backs off.
function preload_appsec_backoff_preloaded()
{
}

\datadog\appsec\testing\helper_mgr_acquire_conn();
file_put_contents(__DIR__ . '/preload_appsec_backoff.state',
    \datadog\appsec\testing\backoff_status()['failed_count']);
