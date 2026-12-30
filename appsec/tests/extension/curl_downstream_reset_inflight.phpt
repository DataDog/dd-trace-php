--TEST--
Downstream curl requests: curl_reset() of a handle whose transfer is in flight
--DESCRIPTION--
Exception to G5.2: curl_reset() of a handle in flight (here in a multi
handle, between two curl_multi_exec() calls and from a callback of another
transfer of the same multi; ext/curl refuses it from the handle's own
callbacks, curl_reset_refused.phpt) puts ext/curl's functions back in its
slots. The transfer is observed only up to there: no more calls of ours are
counted for it, the end of the transfer restores nothing (no slot holds ours
anymore), nothing crashes, and the app sees what it sees without the layer
(after the reset the body goes to the output, as RETURNTRANSFER was reset,
as far as libcurl delivers it).
The result libcurl gives for the handle reset in flight depends on its version
(0 up to 8.5.0, CURLE_GOT_NOTHING from 8.7.0, with ext/curl alone), and so
does whether the rest of the body is then written to the output: the same
scenario runs first with collection off as a baseline,
and the output and results of the analysed run must match it.
The baseline itself, a transfer that is not analysed, leaves the handle's
slots alone.
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
curl_skipif_needs_prereq('the write/header slots');
?>
--INI--
datadog.appsec.enabled=1
--FILE--
<?php
use function datadog\appsec\testing\{curl_downstream_slots,curl_downstream_dump,curl_downstream_installed_count,curl_downstream_collect_all};
require __DIR__ . '/inc/curl_downstream.php';
$base = cd_server_start();

// a second server, so that two transfers run at the same time
function other_server_start()
{
    $cmd = [PHP_BINARY, '-n', __DIR__ . '/inc/curl_server.php'];
    if (PHP_VERSION_ID < 70400) {
        $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', $cmd));
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, null, []);
    $line = fgets($pipes[1]);
    if (!preg_match('/^PORT (\d+)$/', trim((string)$line), $m)) {
        die("second server did not start\n");
    }
    register_shutdown_function(function () use ($proc, $pipes) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_terminate($proc);
        proc_close($proc);
    });
    return "http://127.0.0.1:{$m[1]}";
}
$other = other_server_start();

function slots($ch)
{
    $s = curl_downstream_slots($ch);
    return "write={$s['write']} header={$s['header']} read={$s['read']}";
}

// Runs the scenario; returns what the app sees (the output of the transfers
// and their results). $observe: the layer is on.
function scenario($base, $other, $mode, $observe)
{
    $log = []; // what only the analysed run can tell
    $during = null;
    $a = curl_init("$base/slow");
    $heads = 0;
    curl_setopt($a, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($a, CURLOPT_HEADERFUNCTION, function ($h, $l) use (&$heads) {
        $heads++;
        return strlen($l);
    });
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $a);
    $b = null;
    $reset = false;
    $calls_before = null;
    ob_start();
    do {
        curl_multi_exec($mh, $running);
        if (!$reset && $heads >= 5 && $b === null) {
            // a's head is in, its body is not
            $during = slots($a);
            if ($observe) {
                $log[] = "a during its transfer: $during";
                $calls_before = curl_downstream_dump($a)['slot_calls'];
            }
            if ($mode === 'between execs') {
                curl_reset($a);
                $reset = true;
            } else {
                $b = curl_init("$other/json");
                curl_setopt($b, CURLOPT_WRITEFUNCTION, function ($h, $d) use ($a, &$reset, &$log, $observe) {
                    if (!$reset) {
                        curl_reset($a);
                        $reset = true;
                        if ($observe) {
                            $log[] = "a after the reset: " . slots($a);
                        }
                    }
                    return strlen($d);
                });
                curl_multi_add_handle($mh, $b);
            }
            if ($reset && $observe) {
                $log[] = "a after the reset: " . slots($a);
            }
        }
        while ($info = curl_multi_info_read($mh)) {
            echo "done: ", $info['handle'] === $a ? 'a' : 'b', " result=", $info['result'], "\n";
        }
        if ($running) {
            curl_multi_select($mh, 0.1);
        }
    } while ($running);
    echo "a content: ", var_export(curl_multi_getcontent($a), true), "\n";
    $out = ob_get_clean();
    if ($observe) {
        $calls_after = curl_downstream_dump($a)['slot_calls'];
        $log[] = "calls of ours on a after the reset: " .
            (($calls_after['write'] - $calls_before['write']) + ($calls_after['header'] - $calls_before['header']));
    }
    curl_multi_remove_handle($mh, $a);
    if ($b) {
        curl_multi_remove_handle($mh, $b);
    }
    if ($observe) {
        $log[] = "a at the end: " . slots($a);
    }
    curl_multi_close($mh);
    return [$out, $log, $during];
}

foreach (['between execs', 'from a callback of another transfer'] as $mode) {
    echo "== reset $mode\n";
    // the baseline: nothing is collected
    curl_downstream_collect_all(false);
    list($plain) = scenario($base, $other, $mode, false);
    curl_downstream_collect_all(true);
    list($out, $log) = scenario($base, $other, $mode, true);
    echo implode("\n", $log), "\n";
    // what the app sees, with what libcurl decides normalised: the result (0
    // or 52) and whether the rest of the body still reaches the output
    echo preg_replace(['/result=\d+/', '/^0123456789(?=done)/m'], ['result=N', ''], $out);
    echo "as without the layer: ", var_export($out === $plain, true), "\n";
    echo "installed: ", curl_downstream_installed_count(), "\n";
}

// the baseline again: nothing of ours sits in the slots of a transfer that is
// not analysed
curl_downstream_collect_all(false);
foreach (['between execs', 'from a callback of another transfer'] as $mode) {
    list(, , $during) = scenario($base, $other, $mode, false);
    echo "== baseline $mode\n";
    echo "ours in a's slots during its transfer: ", var_export(strpos($during, 'ours') !== false, true), "\n";
}
?>
--EXPECT--
== reset between execs
a during its transfer: write=ours header=ours read=ours
a after the reset: write=pristine header=pristine read=pristine
calls of ours on a after the reset: 0
a at the end: write=pristine header=pristine read=pristine
done: a result=N
a content: NULL
as without the layer: true
installed: 0
== reset from a callback of another transfer
a during its transfer: write=ours header=ours read=ours
a after the reset: write=pristine header=pristine read=pristine
calls of ours on a after the reset: 0
a at the end: write=pristine header=pristine read=pristine
done: b result=N
done: a result=N
a content: NULL
as without the layer: true
installed: 0
== baseline between execs
ours in a's slots during its transfer: false
== baseline from a callback of another transfer
ours in a's slots during its transfer: false
