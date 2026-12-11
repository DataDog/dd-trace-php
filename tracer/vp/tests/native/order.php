<?php
// Ordering test of the request end points (run by run.sh):
//   php -d extension=vporder_a.so -d extension=vpmini.so -d extension=vporder_b.so order.php <testlib>
// with VP_ORDER_LOG=<file>; installs native handlers that append to that file, which run.sh
// then checks with check_order.php. Also used as the router script of `php -S`.
namespace DDTrace\VirtualPatches;

$dir = isset($argv[1]) ? $argv[1] : getenv('VP_TESTLIB');
$h = "$dir/vph.so";
if (native_info('ord') === false) { // handlers are process-wide: install once (php -S)
    $ok = native_load('ord', file_get_contents($h), hash_file('sha256', $h))
        && native_install('ord', 'vp_h_order_shutdown', ['php_engine' => 'request_shutdown'], 'pre', 10) === 'installed'
        && native_install('ord', 'vp_h_order_ure', ['php_engine' => 'user_request_end'], 'pre', 9) === 'installed'
        && native_set_mode('ord', true);
    if (!$ok) {
        echo "FAIL install: ", native_last_error(), "\n";
        exit(1);
    }
}
native_set_active('ord', true); // as the PHP engine does each request for an active patch
// a sink must not receive the end-of-request reports (PHP is gone by then)
native_set_report_sink(function ($id, $level, $kv) {
    echo "FAIL sink called for $id: ", json_encode($kv), "\n";
});
echo "order: installed\n";
