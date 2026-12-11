<?php
// Evidence for the session_upload_progress timing limitation (see notes/review_internal_engine_hooks.md):
// run through php-cgi with a multipart POST body. With enable_post_data_reading=1 the body is parsed (and the rfc1867
// callback fired) before RINIT, so a hook registered by the request never sees it; with enable_post_data_reading=0 and
// request_parse_body() (8.4+) the parse happens at run time and the hook fires.
// This is the per-request registration without the MINIT arming (vpmini without VPMINI_EARLY_BOOT); with it, the
// early boot sees bodies parsed at startup: upload_test.sh (R9).
use function DDTrace\VirtualPatches\engine_hook;
$events = [];
engine_hook('session_upload_progress', null, function ($a) use (&$events) { $events[] = $a[1]['event']; return false; });
echo 'files parsed at startup: ', count($_FILES), "\n";
if (!ini_get('enable_post_data_reading') && function_exists('request_parse_body')) {
    list(, $files) = request_parse_body();
    echo 'files parsed by request_parse_body: ', count($files), "\n";
}
echo 'hook events: ', count($events), "\n";
