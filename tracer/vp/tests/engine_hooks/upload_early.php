<?php
// Stand-in for bootstrap.php in upload_test.sh (VPMINI_EARLY_BOOT): run by vp_engine_hooks.c at the first rfc1867
// event of a request body parsed before RINIT. Records the events; rejects those whose key, field name or file name
// carries an object header (O:<n>:") together with "enforce" ("monitor": observed only); a key "throw" throws.
final class VpUp
{
    public static $boots = 0;
    public static $early = null;
    public static $events = [];
}
VpUp::$boots++;
VpUp::$early = DDTrace\VirtualPatches\engine_early_boot();
VpUp::$events = [];
DDTrace\VirtualPatches\engine_hook('session_upload_progress', null, static function (array $a) {
    $d = $a[1];
    VpUp::$events[] = [$d['event'], $a[0], $d['name'] ?? null, $d['filename'] ?? null];
    if ($a[0] === 'upload_progress_throw') {
        throw new RuntimeException('handler exception before RINIT');
    }
    $s = $a[0] . ' ' . ($d['name'] ?? '') . ' ' . ($d['filename'] ?? '');
    return preg_match('/[OC]:\d+:"/', $s) === 1 && strpos($s, 'enforce') !== false;
});
