<?php
// Client of the setIni pass of upload_test.sh (php -n): a multipart POST (early boot pins precision=3 before RINIT),
// then a GET in the same server process (must start clean). Twice.
$base = $argv[1];
$fail = 0;
function req($url, $post) {
    $opts = ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 10];
    if ($post) {
        $b = 'vpini' . bin2hex(random_bytes(6));
        $opts['method'] = 'POST';
        $opts['header'] = "Content-Type: multipart/form-data; boundary=$b";
        $opts['content'] = "--$b\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nhello\r\n--$b--\r\n";
    }
    return json_decode((string) @file_get_contents($url, false, stream_context_create(['http' => $opts])), true);
}
for ($i = 1; $i <= 2; $i++) {
    $r = req("$base/", true);
    $ok = $r && $r['post'] && $r['precision'] === '3' && $r['ini_set'] === false;
    echo ($ok ? 'ok' : 'FAIL') . " POST $i: pinned before RINIT, kept: " . json_encode($r) . "\n";
    $fail += $ok ? 0 : 1;
    $r = req("$base/", false);
    $ok = $r && !$r['post'] && $r['precision'] === '14' && $r['ini_set'] === '14';
    echo ($ok ? 'ok' : 'FAIL') . " GET $i: next request clean: " . json_encode($r) . "\n";
    $fail += $ok ? 0 : 1;
}
exit($fail ? 1 : 0);
