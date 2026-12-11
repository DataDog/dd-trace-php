<?php
// R9: another process sharing opcache SHM (FPM workers) runs code compiled after the swap in the first process (a user
// subclass copy of an internal method with handler = vp_handler) without having wrapped the method itself.
// Needs pcntl + opcache (enable_cli). Expected output: "child B: 2020".
use function DDTrace\VirtualPatches\wrap_internal;
if (!function_exists('pcntl_fork') || !function_exists('opcache_get_status') || !(@opcache_get_status(false)['opcache_enabled'] ?? false)) {
    echo "child B: skipped (no pcntl/opcache)\n";
    exit(0);
}
$file = sys_get_temp_dir() . '/vp_fork_' . getmypid() . '.php';
file_put_contents($file, '<?php class VpForkDT extends DateTime {} function vp_fork_fmt($d) { return $d->format("Y"); } return 1;');
$pid = pcntl_fork();
if ($pid === 0) {
    wrap_internal('DateTime::format', function ($a, $t, $orig) { return 'A'; });
    include $file;
    echo 'child A: ', vp_fork_fmt(new VpForkDT('2020-01-01')), "\n";
    exit(0);
}
pcntl_waitpid($pid, $st);
$pid = pcntl_fork();
if ($pid === 0) {
    include $file;
    try { echo 'child B: ', vp_fork_fmt(new VpForkDT('2020-01-01')), "\n"; }
    catch (Throwable $e) { echo 'child B: ', get_class($e), ': ', $e->getMessage(), "\n"; }
    exit(0);
}
pcntl_waitpid($pid, $st);
@unlink($file);
