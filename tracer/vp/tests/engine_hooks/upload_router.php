<?php
// php -S router of upload_test.sh: what the early boot saw, $_FILES, and (?sess=<id>) the session contents.
header('Content-Type: application/json');
$out = ['early_class' => class_exists('VpUp', false)];
if ($out['early_class']) {
    $out += ['boots' => VpUp::$boots, 'early' => VpUp::$early, 'events' => VpUp::$events];
}
$out['early_now'] = function_exists('DDTrace\\VirtualPatches\\engine_early_boot') ? DDTrace\VirtualPatches\engine_early_boot() : null;
$out['files'] = array_map(function ($f) { return $f['name']; }, $_FILES);
$out['post'] = $_POST;
if (isset($_GET['sess'])) {
    session_id($_GET['sess']);
    session_start();
    $out['session'] = $_SESSION;
    session_write_close();
}
echo json_encode($out);
