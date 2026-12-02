<?php

// On a timeout, run-tests.php kills only the cmd.exe wrapper. Kill the whole tree
// so the test's php.exe releases <test>.php before the retry rewrites it.

$path = $argv[1] ?? 'run-tests.php';
$src = file_get_contents($path);
if ($src === false) {
    fwrite(STDERR, "patch-windows-run-tests: cannot read $path\n");
    exit(1);
}

$kill_tree = <<<'PHP'
$dd_pid = proc_get_status($proc)['pid'];
exec("taskkill /T /F /PID $dd_pid 2>&1", $dd_output);
preg_match_all('/with PID (\d+)/', implode("\n", $dd_output), $dd_pids);
foreach (array_unique($dd_pids[1]) as $dd_killed) {
    for ($dd_try = 0; $dd_try < 100; $dd_try++) {
        $dd_list = [];
        exec("tasklist /NH /FO CSV /FI \"PID eq $dd_killed\" 2>NUL", $dd_list);
        if (strpos(implode("\n", $dd_list), "\"$dd_killed\"") === false) {
            break;
        }
        usleep(100000);
    }
}
proc_terminate($proc, 9);
PHP;

$src = preg_replace_callback('/^([ \t]*)proc_terminate\(\$proc, 9\);/m', function ($m) use ($kill_tree) {
    return $m[1] . str_replace("\n", "\n" . $m[1], $kill_tree);
}, $src, -1, $count);
if ($count !== 1) {
    fwrite(STDERR, "patch-windows-run-tests: expected 1 proc_terminate(\$proc, 9) in $path, found $count\n");
    exit(1);
}

if (file_put_contents($path, $src) === false) {
    fwrite(STDERR, "patch-windows-run-tests: cannot write $path\n");
    exit(1);
}
echo "patch-windows-run-tests: patched $path\n";
