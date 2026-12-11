<?php
// php -S router: ?step=set sets and pins entries; ?step=check (next request, same process) must see
// the original values, unpinned.
namespace DDTrace\VirtualPatches;
header('Content-Type: text/plain');
if (($_GET['step'] ?? '') === 'set') {
    $ok = ini_set_internal('precision', '3', true) && ini_set_internal('allow_url_fopen', '0', true)
        && (!extension_loaded('session') || ini_set_internal('session.upload_progress.enabled', '0', true));
    echo $ok && ini_get('precision') === '3' && ini_set('precision', '9') === false ? "set ok\n" : "set FAIL\n";
} else {
    $vals = [ini_get('precision'), ini_get('allow_url_fopen'), extension_loaded('session') ? ini_get('session.upload_progress.enabled') : '1'];
    $unpinned = ini_set('precision', '9') === '14';
    echo $vals === ['14', '1', '1'] && $unpinned ? "check ok\n" : 'check FAIL ' . json_encode([$vals, $unpinned]) . "\n";
}
