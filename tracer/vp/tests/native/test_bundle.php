<?php
// Loads the REAL built native libraries of bundle/patches.json (native.builds[].so, the build
// matching this PHP; Native API, tracer/vp/include/dd_vp_native.h) and checks: sha verified, dd_vp_native_init
// returns 0 (it gets no original()), and every native handler resolves and installs for its
// probe (native_install with the probe's phase and index). Probes are installed in monitor
// mode and removed right away (nothing is executed on purpose). got targets are tried with the
// patch's own modules (not loaded in the CLI: pending) and also re-targeted at the php CLI
// binary, which really swaps its GOT slots when it imports the symbol.
// Run: php -d extension=modules/vpmini.so test_bundle.php <patches.json>
namespace DDTrace\VirtualPatches;

$bundle = json_decode(file_get_contents($argv[1]), true);
$api = ['7.4' => '20190902', '8.0' => '20200930', '8.1' => '20210902', '8.2' => '20220829',
        '8.3' => '20230831', '8.4' => '20240924', '8.5' => '20250925'][PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION];
$zts = PHP_ZTS ? true : false;
$fails = 0;
// init refusals expected in a php CLI process (the library's own environment check): none now
$expectRefused = [];
$exe = basename(PHP_BINARY);

foreach ($bundle['patches'] as $p) {
    if (empty($p['native'])) continue;
    $id = $p['id'];
    // most specific matching build
    $best = null; $bestScore = -1;
    foreach ($p['native']['builds'] as $b) {
        if ((isset($b['build_status']) ? $b['build_status'] : '') !== 'built') continue;
        $pl = isset($b['platform']) ? $b['platform'] : [];
        if ((isset($pl['arch']) && $pl['arch'] !== 'x86_64') || (isset($pl['libc']) && $pl['libc'] !== 'glibc')
            || (isset($pl['php_api']) && (string) $pl['php_api'] !== $api) || (isset($pl['zts']) && $pl['zts'] !== $zts)) continue;
        if (count($pl) > $bestScore) { $best = $b; $bestScore = count($pl); }
    }
    if (!$best) { echo "skip $id: no build for php_api $api" . ($zts ? ' zts' : '') . "\n"; continue; }
    if (!native_load($id, base64_decode($best['so']), $best['sha256'])) {
        $fails++; echo "FAIL $id: native_load: " . native_last_error() . "\n"; continue;
    }
    if (native_info($id)['api_version'] < 2) { // refused by the tracer: no or an older API version
        echo "skip $id: build without a supported native API version: refused (" . native_last_error() . ")\n";
        native_remove($id);
        continue;
    }
    native_set_active($id, true); // so got targets are really swapped (monitor mode)
    $refused = isset($expectRefused[$id]);
    $initOk = native_info($id)['init_ok'];
    $res = [];
    $bad = $initOk === $refused;
    foreach ($p['probes'] as $idx => $pr) {
        if (!is_array($pr['handler']) || !isset($pr['handler']['native'])) continue;
        $sym = $pr['handler']['native'];
        $t = $pr['target'];
        $phase = isset($pr['phase']) ? $pr['phase'] : 'pre';
        $r = native_install($id, $sym, $t, $phase, $idx);
        $gs = isset($t['got']) ? (is_array($t['got']['symbol']) ? implode('|', $t['got']['symbol']['any_of']) : $t['got']['symbol']) : null;
        $label = "#$idx " . ($gs !== null ? "got:$gs" : 'php_engine:' . json_encode($t['php_engine']));
        $res[] = "$label=$r";
        $okResults = $refused ? ['failed:init'] : ['installed', 'pending', 'failed:symbol_not_in_got'];
        if (!in_array($r, $okResults, true)) {
            $bad = true;
        }
        if (isset($t['got']) && !$refused) {
            $r2 = native_install($id, $sym, ['got' => ['symbol' => $t['got']['symbol'], 'in_any_of' => [$exe]]], $phase, $idx);
            $res[] = "#$idx got:$gs@$exe=$r2";
            if (!in_array($r2, ['installed', 'failed:symbol_not_in_got'], true)) $bad = true;
            if ($r2 === 'installed' && empty(native_info($id)['originals'][$idx])) $bad = true; // original(probe) set
        }
    }
    native_remove($id);
    if ($bad) $fails++;
    printf("%s %s init:%s %s\n", $bad ? 'FAIL' : 'ok  ', $id, $initOk ? 'ok' : ($refused ? 'refused (expected)' : 'REFUSED'),
        implode(' ', $res));
}
echo $fails ? "FAILURES: $fails\n" : "BUNDLE OK\n";
exit($fails ? 1 : 0);
