<?php

/*
 * Engine tests (plain PHP, needs ddtrace for install_hook). Run:
 *   php -d extension=ddtrace.so src/vp/tests/engine_test.php
 * Env: VP_SKIP_BUNDLE=1 skips the real-bundle compile check;
 * VP_COMPILE_ERRORS_OUT=<file> output of that check (default
 * mitigation-analysis/patch-model/operationalization/notes/compile_errors.txt).
 */

putenv('VP_NO_AUTOBOOT=1');
putenv('DD_VIRTUAL_PATCHES_PARAMS={"dd-vp-test-0070":{"max":5,"undeclared":1},"dd-vp-test-0071":{"max":"bad"}}');
$reportFile = sys_get_temp_dir() . '/vp-engine-test-' . getmypid() . '.jsonl';
@unlink($reportFile);
putenv('DD_VIRTUAL_PATCHES_REPORT_FILE=' . $reportFile);

require_once __DIR__ . '/../bootstrap.php';

use DDTrace\VirtualPatches\Engine;
use DDTrace\VirtualPatches\Env;
use DDTrace\VirtualPatches\RequestInputs;
use DDTrace\VirtualPatches\Compiler;

$GLOBALS['vp_fail'] = 0;
$GLOBALS['vp_pass'] = 0;
$GLOBALS['vp_section'] = '';

function check($cond, $msg)
{
    if ($cond) {
        $GLOBALS['vp_pass']++;
    } else {
        $GLOBALS['vp_fail']++;
        echo "FAIL [{$GLOBALS['vp_section']}] $msg\n";
    }
}

function eq($actual, $expected, $msg)
{
    check($actual === $expected, $msg . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
}

function section($name)
{
    if (getenv('VP_VERBOSE')) {
        echo "-- $name\n";
    }
    $GLOBALS['vp_section'] = $name;
}

/** synthetic patch */
function P($id, array $probes, array $extra = array())
{
    return array_merge(array(
        'id' => $id,
        'runtime' => 'php',
        'applies_when' => array('all_of' => array(array('deps' => array('test/pkg' => '>=1.0 <2.0')))),
        'mode' => 'monitor',
        'detects' => 'attack',
        'mitigates' => 'block',
        'probes' => $probes,
    ), $extra);
}

/** fresh engine with the given patches, gates evaluated against a synthetic env */
function engine(array $patches, $env = null)
{
    Engine::reset();
    $e = Engine::instance();
    $e->loadBundle(array('patches' => $patches));
    $e->evaluateGates($env !== null ? $env : Env::synthetic(array('deps' => array('test/pkg' => '1.5.0'))));
    $e->installProbes();
    return $e;
}

function reportOf(Engine $e, $id)
{
    foreach ($e->reports() as $r) {
        if ($r['patch_id'] === $id) {
            return $r;
        }
    }
    return null;
}

function types(array $log, $id = null)
{
    $out = array();
    foreach ($log as $a) {
        if ($id === null || $a['patch_id'] === $id) {
            $out[] = $a['type'] . ($a['applied'] ? '+' : '-');
        }
    }
    return $out;
}

if (!function_exists('DDTrace\\install_hook')) {
    echo "SKIP: ddtrace (install_hook) not loaded\n";
    exit(0);
}

// ---------------------------------------------------------------------------
section('reject');
function t1_fn($a)
{
    return 'ORIGINAL';
}
$e = engine(array(P('dd-vp-test-0001', array(array('target' => 't1_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
if ($call->arg(0) !== 'bad') {
    return;
}
$patch->report('attack', ['arg' => $call->arg(0)]);
$call->reject(function () { return 'REJECTED'; });
$patch->state['after_reject'] = true; // the handler runs to completion
PHP
)))));
eq($e->patchState('dd-vp-test-0001')['state'], 'active', 'state');
eq($e->patchState('dd-vp-test-0001')['targets'], array('t1_fn' => 'hooked'), 'targets');
eq(t1_fn('good'), 'ORIGINAL', 'no condition');
eq(reportOf($e, 'dd-vp-test-0001'), null, 'no report without condition');
eq(t1_fn('bad'), 'ORIGINAL', 'monitor: unchanged');
$r = reportOf($e, 'dd-vp-test-0001');
eq($r['outcome'], 'would_block', 'monitor outcome');
eq($r['level'], 'attack', 'level');
eq($r['details'], array('arg' => 'bad'), 'details');
eq(types($e->actionLog()), array('reject-'), 'monitor action log');
check(!empty($e->patch('dd-vp-test-0001')->state['after_reject']), 'terminating action does not end the handler');
$flushed = $e->endRequest();
eq(count($flushed), 1, 'flushed one record');
eq($e->reports(), array(), 'reports reset after endRequest');
$root = function_exists('DDTrace\\root_span') ? \DDTrace\root_span() : null;
if ($root) {
    $tag = isset($root->meta['_dd.vp.dd-vp-test-0001']) ? json_decode($root->meta['_dd.vp.dd-vp-test-0001'], true) : null;
    eq($tag ? $tag['outcome'] : null, 'would_block', 'root span tag _dd.vp.<id>');
} else {
    echo "note: no root span, span tag not checked\n";
}
$e->setMode('enforce');
eq(t1_fn('bad'), 'REJECTED', 'enforce: replaced');
eq(reportOf($e, 'dd-vp-test-0001')['outcome'], 'blocked', 'enforce outcome');
eq(types($e->actionLog()), array('reject+'), 'enforce action log');
eq(t1_fn('good'), 'ORIGINAL', 'enforce: no condition');
eq($e->callCount('dd-vp-test-0001'), 4, 'call count');
$e->endRequest();
$lines = array_values(array_filter(explode("\n", (string) @file_get_contents($reportFile))));
eq(count($lines), 2, 'JSONL lines written');
$rec = json_decode($lines[1], true);
eq($rec['patch_id'] . '/' . $rec['outcome'] . '/' . $rec['mode'], 'dd-vp-test-0001/blocked/enforce', 'JSONL record');
check(isset($rec['request_id'], $rec['ts'], $rec['actions'][0]['applied']), 'JSONL record fields');

// per-patch mode override, and env override
$e->setMode(null);
$e->setMode('enforce', 'dd-vp-test-0001');
eq(t1_fn('bad'), 'REJECTED', 'per-patch mode override');
$e->endRequest();

// ---------------------------------------------------------------------------
section('throw/block');
function t2_fn($a)
{
    return 'ORIGINAL';
}
function t2b_fn($a)
{
    return 'ORIGINAL';
}
$e = engine(array(
    P('dd-vp-test-0002', array(array('target' => 't2_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$patch->report('attack', []);
$call->throw(\InvalidArgumentException::class, 'nope');
PHP
    ))),
    P('dd-vp-test-0003', array(
        array('target' => 't2b_fn', 'phase' => 'pre', 'handler' => '$patch->report("attack", []); $call->block();'),
        array('target' => 't2b_fn', 'phase' => 'post', 'handler' => '$patch->state["post_ran"] = true;'),
    )),
));
eq(t2_fn(1), 'ORIGINAL', 'monitor throw: unchanged');
eq(t2b_fn(1), 'ORIGINAL', 'monitor block: unchanged');
check(!empty($e->patch('dd-vp-test-0003')->state['post_ran']), 'monitor: post runs after block');
eq(reportOf($e, 'dd-vp-test-0003')['outcome'], 'would_block', 'monitor block outcome');
$e->endRequest();
$e->setMode('enforce');
$ex = null;
try {
    t2_fn(1);
} catch (\Exception $x) {
    $ex = $x;
}
eq($ex ? get_class($ex) . ':' . $ex->getMessage() : null, 'InvalidArgumentException:nope', 'enforce throw');
$ex = null;
try {
    t2b_fn(1);
} catch (\Exception $x) {
    $ex = $x;
}
check($ex instanceof \DDTrace\VirtualPatches\BlockedException, 'enforce block throws BlockedException');
check(empty($e->patch('dd-vp-test-0003')->state['post_ran']), 'enforce: post does not run after block');
eq(reportOf($e, 'dd-vp-test-0003')['outcome'], 'blocked', 'enforce block outcome');
$e->endRequest();

// ---------------------------------------------------------------------------
section('setArg/defaults');
function t3_fn($a, $b = 'DEF')
{
    return $a . '|' . $b;
}
$e = engine(array(P('dd-vp-test-0004', array(array('target' => 't3_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$patch->state['b'] = $call->arg(1);
$patch->state['b_passed'] = $call->argPassed(1);
$patch->state['args'] = $call->args();
if ($call->arg(0) === 'dirty') {
    $call->setArg(0, 'clean');
    $patch->state['seen'] = $call->arg(0);
    $patch->report('anomaly', []);
}
PHP
)), array('mitigates' => 'correct'))));
eq(t3_fn('dirty'), 'dirty|DEF', 'monitor setArg: unchanged');
$st = $e->patch('dd-vp-test-0004')->state;
eq($st['seen'], 'dirty', 'monitor: read after setArg sees original');
eq($st['b'], 'DEF', 'default of omitted optional parameter');
eq($st['b_passed'], false, 'argPassed false for defaulted');
eq($st['args'], array('dirty', 'DEF'), 'args() includes defaults');
eq(reportOf($e, 'dd-vp-test-0004')['outcome'], 'would_modify', 'monitor outcome');
$e->endRequest();
$e->setMode('enforce');
eq(t3_fn('dirty'), 'clean|DEF', 'enforce setArg');
eq($e->patch('dd-vp-test-0004')->state['seen'], 'clean', 'enforce: read after setArg sees new value');
eq(reportOf($e, 'dd-vp-test-0004')['outcome'], 'modified', 'enforce outcome');
eq(t3_fn('dirty', 'X'), 'clean|X', 'enforce setArg with all args passed');
$e->endRequest();

// ---------------------------------------------------------------------------
section('post setReturn/setException/reject');
function t4_fn($a)
{
    if ($a === 'throw') {
        throw new \RuntimeException('orig');
    }
    return 'ORIGINAL';
}
$e = engine(array(P('dd-vp-test-0005', array(array('target' => 't4_fn', 'phase' => 'post', 'handler' => <<<'PHP'
$patch->state['ret'] = $call->ret();
$patch->state['exc'] = $call->exception() ? get_class($call->exception()) : null;
if ($call->arg(0) === 'ret') {
    $call->setReturn('REPLACED');
    $patch->state['ret_after'] = $call->ret();
} elseif ($call->arg(0) === 'exc') {
    $call->setException(new \LogicException('set'));
} elseif ($call->arg(0) === 'throw') {
    $call->setReturn('RECOVERED');
} elseif ($call->arg(0) === 'rej') {
    $patch->report('attack', []);
    $call->reject(function () { return 'POSTREJ'; });
}
PHP
)))));
eq(t4_fn('ret'), 'ORIGINAL', 'monitor setReturn: unchanged');
eq($e->patch('dd-vp-test-0005')->state['ret_after'], 'ORIGINAL', 'monitor: ret() after setReturn is original');
$e->endRequest();
$e->setMode('enforce');
eq(t4_fn('ret'), 'REPLACED', 'enforce setReturn');
eq($e->patch('dd-vp-test-0005')->state['ret'], 'ORIGINAL', 'post sees return value');
eq($e->patch('dd-vp-test-0005')->state['ret_after'], 'REPLACED', 'enforce: ret() after setReturn is new');
$ex = null;
try {
    t4_fn('exc');
} catch (\Exception $x) {
    $ex = $x;
}
eq($ex ? get_class($ex) : null, 'LogicException', 'enforce setException');
$ex = null;
try {
    t4_fn('throw');
} catch (\Exception $x) {
    $ex = $x;
}
eq($ex ? get_class($ex) : null, 'RuntimeException', 'setReturn cannot replace an exception of a user function (install_hook limitation)');
$last = $e->actionLog();
$last = end($last);
eq($last['type'] . ':' . var_export($last['applied'], true), 'setReturn:false', 'setReturn after exception recorded as not applied');
eq($e->patch('dd-vp-test-0005')->state['exc'], 'RuntimeException', 'post sees exception');
eq(t4_fn('rej'), 'POSTREJ', 'enforce reject in post');
eq(reportOf($e, 'dd-vp-test-0005')['outcome'], 'blocked', 'post reject outcome');
$e->endRequest();

// ---------------------------------------------------------------------------
section('several actions in one handler');
function t4b_fn($a)
{
    return 'ORIGINAL:' . $a;
}
$e = engine(array(P('dd-vp-test-0051', array(array('target' => 't4b_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
if ($call->arg(0) === 'two') {
    $call->setArg(0, 'first');
    $call->reject(function () { return 'REJ1'; });
    $call->throw(\RuntimeException::class, 'second');
    $call->setArg(0, 'late');
    $patch->state['done'] = true;
}
PHP
)))));
$e->setMode('enforce');
eq(t4b_fn('two'), 'REJ1', 'first terminating action of the handler wins');
eq(types($e->actionLog()), array('setArg+', 'reject+', 'throw-', 'setArg-'), 'actions after the first terminating one are not applied');
check(!empty($e->patch('dd-vp-test-0051')->state['done']), 'handler ran to completion');
$e->endRequest();
$e->setMode('monitor');
eq(t4b_fn('two'), 'ORIGINAL:two', 'monitor: nothing applied');
eq(types($e->actionLog()), array('setArg-', 'reject-', 'throw-', 'setArg-'), 'monitor: all recorded');
$e->endRequest();

// ---------------------------------------------------------------------------
section('detected/levels');
function t5_fn($a)
{
    return 'ORIGINAL';
}
$e = engine(array(P('dd-vp-test-0006', array(array('target' => 't5_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$patch->report($call->arg(0), ['level' => $call->arg(0)]);
PHP
)))));
$e->setMode('enforce');
t5_fn('anomaly');
t5_fn('attack');
t5_fn('anomaly');
$r = reportOf($e, 'dd-vp-test-0006');
eq($r['outcome'], 'detected', 'no action: detected');
eq($r['level'] . '/' . $r['details']['level'], 'attack/attack', 'highest level wins with its details');
eq(count($e->reports()), 1, 'one report per patch per request');
$e->endRequest();

// ---------------------------------------------------------------------------
section('ordering');
function t6_fn($a)
{
    $GLOBALS['t6'][] = 'body';
    return 'ORIGINAL';
}
$mk = function ($tag, $ret) {
    return array(
        array('target' => 't6_fn', 'phase' => 'pre', 'handler' => <<<PHP
\$GLOBALS['t6'][] = '$tag-pre:' . \$call->arg(0);
if (\$call->arg(0) === 'x') { \$call->setArg(0, 'x$tag'); }
if (\$call->arg(0) === 'rej') { \$patch->report('attack', []); \$call->reject(function () { return '$ret'; }); }
PHP
        ),
        array('target' => 't6_fn', 'phase' => 'post', 'handler' => <<<PHP
\$GLOBALS['t6'][] = '$tag-post:' . (\$call->terminationRequested() ? 'term' : 'noterm') . ':' . \$call->ret();
PHP
        ),
    );
};
// loaded in reverse id order on purpose
$e = engine(array(P('dd-vp-test-0011', $mk('B', 'RB')), P('dd-vp-test-0010', $mk('A', 'RA'))));
$GLOBALS['t6'] = array();
t6_fn('x');
eq($GLOBALS['t6'], array('A-pre:x', 'B-pre:x', 'body', 'B-post:noterm:ORIGINAL', 'A-post:noterm:ORIGINAL'),
    'monitor: pre ascending, post descending, setArg not visible');
$e->endRequest();
$GLOBALS['t6'] = array();
eq(t6_fn('rej'), 'ORIGINAL', 'monitor: two terminating patches, call proceeds');
eq($GLOBALS['t6'], array('A-pre:rej', 'B-pre:rej', 'body', 'B-post:term:ORIGINAL', 'A-post:term:ORIGINAL'),
    'monitor: both terminating handlers recorded, terminationRequested in both');
eq(types($e->actionLog()), array('reject-', 'reject-'), 'monitor: both recorded');
$e->endRequest();
$e->setMode('enforce');
$GLOBALS['t6'] = array();
t6_fn('x');
eq($GLOBALS['t6'], array('A-pre:x', 'B-pre:xA', 'body', 'B-post:noterm:ORIGINAL', 'A-post:noterm:ORIGINAL'),
    'enforce: later handler sees earlier setArg');
$GLOBALS['t6'] = array();
eq(t6_fn('rej'), 'RA', 'enforce: first terminating patch wins');
eq($GLOBALS['t6'], array('A-pre:rej', 'B-post:noterm:RA', 'A-post:term:RA'),
    'enforce: remaining pre skipped, body skipped, post always runs, terminationRequested per patch');
$e->endRequest();
// mixed modes: monitor A terminating does not stop enforce B
$e->setMode(null);
$e->setMode('monitor', 'dd-vp-test-0010');
$e->setMode('enforce', 'dd-vp-test-0011');
$GLOBALS['t6'] = array();
eq(t6_fn('rej'), 'RB', 'mixed modes: enforce patch applies after monitor patch');
eq(reportOf($e, 'dd-vp-test-0010')['outcome'], 'would_block', 'mixed: monitor outcome');
eq(reportOf($e, 'dd-vp-test-0011')['outcome'], 'blocked', 'mixed: enforce outcome');
$e->endRequest();

// ---------------------------------------------------------------------------
section('helpers/params');
function t7_fn($a)
{
    return 'ORIGINAL';
}
$e = engine(array(
    P('dd-vp-test-0070', array(array('target' => 't7_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$patch->state['up'] = shout($call->arg(0));
$patch->state['max'] = $patch->params['max'];
$patch->state['name'] = $patch->params['name'];
$patch->state['const'] = LIMIT;
$patch->state['cls'] = (new Helper())->hi();
PHP
    )), array(
        'params' => array('max' => array('type' => 'int', 'default' => 1000), 'name' => array('type' => 'string', 'default' => 'n')),
        'helpers' => "const LIMIT = 7;\nfunction shout(\$s) { return strtoupper(\$s) . '!'; }\nclass Helper { function hi() { return __CLASS__; } }\n",
    )),
    P('dd-vp-test-0071', array(array('target' => 't7_fn', 'phase' => 'pre', 'handler' => '$patch->state["max"] = $patch->params["max"];')),
        array('params' => array('max' => array('type' => 'int', 'default' => 10)))),
));
t7_fn('hey');
$st = $e->patch('dd-vp-test-0070')->state;
eq($st['up'], 'HEY!', 'helper function');
eq($st['max'], 5, 'param overridden by DD_VIRTUAL_PATCHES_PARAMS');
eq($st['name'], 'n', 'param default');
eq($st['const'], 7, 'helper constant');
eq($st['cls'], 'DDTrace\\VirtualPatches\\P_dd_vp_test_0070\\Helper', 'helper class in patch namespace');
eq($e->patch('dd-vp-test-0071')->state['max'], 10, 'invalid override ignored');
$e->endRequest();

// ---------------------------------------------------------------------------
section('fail-open');
function t8_fn($a)
{
    return $a;
}
$e = engine(array(P('dd-vp-test-0008', array(array('target' => 't8_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$call->setArg(0, 'CHANGED');
$patch->report('attack', []);
throw new \RuntimeException('handler bug');
PHP
)))));
$e->setMode('enforce');
$prevLog = ini_set('error_log', sys_get_temp_dir() . '/vp-engine-test-errors.log');
eq(t8_fn('a'), 'a', 'handler error: call proceeds, actions not applied');
t8_fn('b');
t8_fn('c');
eq($e->patchState('dd-vp-test-0008')['disabled'], true, 'disabled after 3 errors');
t8_fn('d');
eq($e->callCount('dd-vp-test-0008'), 3, 'disabled patch not called');
eq($e->actionLog(), array(), 'no actions logged on error');
$e->endRequest();
eq($e->patchState('dd-vp-test-0008')['disabled'], false, 'disable is per request');
ini_set('error_log', $prevLog === false ? '' : $prevLog);

// ---------------------------------------------------------------------------
section('pending class / failed later');
$e = engine(array(
    P('dd-vp-test-0009', array(array('target' => 'T9Late::m', 'phase' => 'pre', 'handler' => <<<'PHP'
$patch->report('attack', []);
$call->reject(function () { return 'REJECTED'; });
PHP
    ))),
    P('dd-vp-test-0091', array(array('target' => array('T9Late::m', 'T9Late::missing'), 'phase' => 'pre', 'handler' => '$patch->state["hit"] = true;'))),
));
eq($e->patchState('dd-vp-test-0009')['targets'], array('T9Late::m' => 'pending'), 'pending before class exists');
eq($e->patchState('dd-vp-test-0009')['state'], 'active', 'pending target: patch still active');
eval('class T9Late { function m() { return "ORIGINAL"; } }');
$e->setMode('enforce');
eq((new T9Late())->m(), 'REJECTED', 'class defined later is hooked');
eq($e->patchState('dd-vp-test-0009')['targets'], array('T9Late::m' => 'hooked'), 'hooked after first hit');
$e->sweep();
eq($e->patchState('dd-vp-test-0091')['targets']['T9Late::missing'], 'failed:method_missing', 'missing method detected on sweep');
eq($e->patchState('dd-vp-test-0091')['state'], 'active', 'still active until end of request');
$e->endRequest();
eq($e->patchState('dd-vp-test-0091')['state'], 'inactive', 'inactive after the request');
(new T9Late())->m();
check(empty($e->patch('dd-vp-test-0091')->state['hit']), 'inactive patch not called');
// target failed at install time
$e = engine(array(P('dd-vp-test-0092', array(array('target' => 'T9Late::nope', 'phase' => 'pre', 'handler' => 'return;')))));
eq($e->patchState('dd-vp-test-0092')['state'], 'inactive', 'failed target at install: inactive');
eq($e->patchState('dd-vp-test-0092')['reason'], 'target_failed:method_missing', 'reason');

// ---------------------------------------------------------------------------
section('trait copies');
trait T10Trait
{
    public function m($x)
    {
        return 'ORIGINAL';
    }
}
class T10Early
{
    use T10Trait;
}
(new T10Early())->m('x'); // the copy already ran before the hook is installed
$e = engine(array(P('dd-vp-test-0100', array(array('target' => array('php_trait_copies_of' => 'T10Trait::m'), 'phase' => 'pre',
    'handler' => '$patch->state["hits"][] = get_class($call->this()); if ($call->arg(0) === "bad") { $call->reject(function () { return "REJ"; }); }')))));
eval('class T10Late { use T10Trait; } class T10Child extends T10Late {} class T10Own { use T10Trait; function m($x) { return "OWN"; } }');
$e->sweep();
$st = $e->patchState('dd-vp-test-0100');
eq($st['targets'], array('php_trait_copies_of:T10Trait::m' => 'hooked', 'T10Early::m' => 'hooked', 'T10Late::m' => 'hooked'),
    'trait members');
$e->setMode('enforce');
eq((new T10Early())->m('bad'), 'REJ', 'early class');
eq((new T10Late())->m('bad'), 'REJ', 'late class');
eq((new T10Child())->m('bad'), 'REJ', 'inherited trait copy');
eq((new T10Own())->m('bad'), 'OWN', 'own override is not a trait copy');
eq($e->patch('dd-vp-test-0100')->state['hits'], array('T10Early', 'T10Late', 'T10Child'), 'each call handled exactly once');
$e->endRequest();

// ---------------------------------------------------------------------------
section('implementations_of / overrides_of');
interface T11Iface
{
    public function m();
}
abstract class T11Abs
{
    abstract public function m();
}
class T12Base
{
    public function m()
    {
        return 'BASE';
    }
}
class T11Early implements T11Iface
{
    public function m()
    {
        return 'E';
    }
}
$h = '$patch->state["hits"][] = get_class($call->this());';
$e = engine(array(
    P('dd-vp-test-0110', array(array('target' => array('implementations_of' => 'T11Iface::m'), 'phase' => 'pre', 'handler' => $h))),
    P('dd-vp-test-0111', array(array('target' => array('implementations_of' => 'T11Abs::m'), 'phase' => 'pre', 'handler' => $h))),
    P('dd-vp-test-0120', array(array('target' => array('overrides_of' => 'T12Base::m'), 'phase' => 'post', 'handler' => $h . ' $call->setReturn("P:" . $call->ret());'))),
));
eval('abstract class T11MidAbs implements T11Iface {}
class T11Late extends T11MidAbs { function m() { return "L"; } }
class T11Grand extends T11Late { function m() { return parent::m(); } }
class T11Inh extends T11Late {}
class T11A1 extends T11Abs { function m() { return "A1"; } }
class T11A2 extends T11A1 { function m() { return "A2"; } }
class T12Child extends T12Base { function m() { return "C"; } }
class T12Grand extends T12Child { function m() { return "G"; } }
class T12Inh extends T12Child {}');
$e->sweep();
foreach (array('T11Early', 'T11Late', 'T11Grand', 'T11Inh') as $c) {
    (new $c())->m();
}
eq($e->patch('dd-vp-test-0110')->state['hits'], array('T11Early', 'T11Late', 'T11Grand', 'T11Grand', 'T11Inh'),
    'interface: every implementation once per call (parent:: call counted)');
foreach (array('T11A1', 'T11A2') as $c) {
    (new $c())->m();
}
eq($e->patch('dd-vp-test-0111')->state['hits'], array('T11A1', 'T11A2'), 'abstract: implementations and overrides of overrides once each');
$e->setMode('enforce');
$rets = array();
foreach (array('T12Base', 'T12Child', 'T12Grand', 'T12Inh') as $c) {
    $rets[] = (new $c())->m();
}
eq($rets, array('P:BASE', 'P:C', 'P:G', 'P:C'), 'overrides_of: base and every override hooked once');
eq($e->patch('dd-vp-test-0120')->state['hits'], array('T12Base', 'T12Child', 'T12Grand', 'T12Inh'), 'overrides_of hits');
$t = $e->patchState('dd-vp-test-0120')['targets'];
eq(array($t['overrides_of:T12Base::m'], $t['T12Child::m'], $t['T12Grand::m']), array('hooked', 'hooked', 'hooked'), 'overrides members status');
check(!isset($t['T12Inh::m']), 'inherited method is not a separate member');
$e->endRequest();

// ---------------------------------------------------------------------------
section('gate false');
function t13_fn()
{
    return 'ORIGINAL';
}
$e = engine(array(P('dd-vp-test-0130', array(array('target' => 't13_fn', 'phase' => 'pre', 'handler' => '$patch->report("attack", []);')))),
    Env::synthetic(array('deps' => array('test/pkg' => '2.1.0'))));
eq($e->patchState('dd-vp-test-0130')['state'], 'dropped', 'gate false: dropped');
eq($e->patchState('dd-vp-test-0130')['targets'], array(), 'gate false: never hooked');
t13_fn();
eq($e->callCount('dd-vp-test-0130'), 0, 'gate false: handler not called');
$e = engine(array(P('dd-vp-test-0131', array(array('target' => 't13_fn', 'phase' => 'pre', 'handler' => 'return;')))),
    Env::synthetic(array()));
eq($e->patchState('dd-vp-test-0131')['state'], 'dropped', 'missing package: dropped');

// ---------------------------------------------------------------------------
section('anchors');
function t14_fn()
{
    return 'ORIGINAL';
}
$anch = function ($id, array $markers) {
    return P($id, array(array('target' => 't14_fn', 'phase' => 'pre', 'handler' => '$patch->state["hit"] = (isset($patch->state["hit"]) ? $patch->state["hit"] : 0) + 1;')),
        array('applies_when' => array('all_of' => array(
            array('php_version' => '>=7.0'),
            array('markers' => $markers),
        ))));
};
$anchors = array(
    array('constant' => array('name' => 'T14_BOOT', 'defined' => true), 'evaluation' => 'probe_hit_anchor'),
    array('function_exists' => 't14_boot_fn', 'evaluation' => 'probe_hit_anchor'),
);
$e = engine(array(
    $anch('dd-vp-test-0140', array_merge($anchors, array(array('constant' => array('name' => 'T14_VER', 'lt' => '2.0'), 'evaluation' => 'after_anchor')))),
    $anch('dd-vp-test-0141', array_merge($anchors, array(array('constant' => array('name' => 'T14_VER', 'ge' => '3.0'), 'evaluation' => 'after_anchor')))),
    $anch('dd-vp-test-0142', array(
        array('constant' => array('name' => 'T14_NEVER', 'defined' => true), 'evaluation' => 'probe_hit_anchor'),
        array('constant' => array('name' => 'T14_VER', 'lt' => '2.0'), 'evaluation' => 'after_anchor'),
    )),
    $anch('dd-vp-test-0143', array(array('constant' => array('name' => 'T14_VER', 'lt' => '2.0'), 'evaluation' => 'after_anchor'))),
), Env::fromRuntime());
eq($e->patchState('dd-vp-test-0140')['state'], 'pending', 'anchors: pending after packages');
eq($e->patchState('dd-vp-test-0140')['targets'], array('t14_fn' => 'hooked'), 'pending: targets hooked');
eq($e->patchState('dd-vp-test-0143')['state'], 'pending', 'after_anchor without anchor: pending');
eq(t14_fn(), 'ORIGINAL', 'no anchor: call proceeds');
eq($e->patchState('dd-vp-test-0140')['state'], 'pending', 'anchors not satisfied: still pending');
eq($e->callCount('dd-vp-test-0140'), 0, 'anchors not satisfied: handler not called');
eq($e->patchState('dd-vp-test-0143')['state'], 'dropped', 'after_anchor without anchor: decided at the first hit (T14_VER undefined)');
define('T14_BOOT', true);
define('T14_VER', '1.5');
t14_fn();
eq($e->patchState('dd-vp-test-0140')['state'], 'pending', 'anchors ANDed: one of two is not enough');
eq(count($e->patch('dd-vp-test-0140')->anchorState), 1, 'satisfied anchor cached');
eval('function t14_boot_fn() {}');
t14_fn();
eq($e->patchState('dd-vp-test-0140')['state'], 'active', 'all anchors hold: after_anchor decided true');
eq($e->patch('dd-vp-test-0140')->state['hit'], 1, 'handler runs on the deciding hit');
eq($e->patchState('dd-vp-test-0141')['state'], 'dropped', 'false at anchor: dropped');
eq($e->patchState('dd-vp-test-0141')['reason'], 'gate_false_at_anchor', 'dropped reason');
eq(t14_fn(), 'ORIGINAL', 'anchor never satisfied: call proceeds');
eq($e->patchState('dd-vp-test-0142')['state'], 'pending', 'anchor never satisfied: pending');
eq($e->callCount('dd-vp-test-0142'), 0, 'anchor never satisfied: handler never called');
eq($e->callCount('dd-vp-test-0141'), 0, 'dropped: never called');
// a new package set resets anchor decisions
$e->evaluateGates(Env::fromRuntime());
$e->installProbes();
eq(array($e->patchState('dd-vp-test-0140')['state'], $e->patchState('dd-vp-test-0141')['state']), array('pending', 'pending'),
    'package change: anchor decisions reset to pending');
eq($e->patch('dd-vp-test-0140')->anchorState, array(), 'package change: anchor cache reset');
t14_fn();
eq($e->patchState('dd-vp-test-0140')['state'], 'active', 'decided again at the next hit');
eq($e->patch('dd-vp-test-0140')->state['hit'], 3, 'handler ran (2nd decided hit + earlier hit)');
$e->endRequest();

// class_load markers: decided when the class loads, no hit needed
$e = engine(array(P('dd-vp-test-0144', array(array('target' => 't14_fn', 'phase' => 'pre', 'handler' => 'return;')),
    array('applies_when' => array('all_of' => array(array('php_version' => '>=7.0'),
        array('markers' => array(array('method_missing' => 'T14Cls::fixedHelper', 'evaluation' => 'class_load')))))))), Env::fromRuntime());
eq($e->patchState('dd-vp-test-0144')['state'], 'pending', 'class_load: pending while the class is not loaded');
eval('class T14Cls { function m() {} }');
$e->sweep();
eq($e->patchState('dd-vp-test-0144')['state'], 'active', 'class_load: decided after the class loads');
$e->endRequest();

// class_load marker whose class loaded without a sweep (no autoload): decided
// at the next hit, and the handler runs on that deciding hit
$e = engine(array(P('dd-vp-test-0145', array(array('target' => 't14_fn', 'phase' => 'pre', 'handler' => '$patch->state["hit"] = 1;')),
    array('applies_when' => array('all_of' => array(array('php_version' => '>=7.0'),
        array('markers' => array(array('method_missing' => 'T14Cls2::fixedHelper', 'evaluation' => 'class_load')))))))), Env::fromRuntime());
eq($e->patchState('dd-vp-test-0145')['state'], 'pending', 'class_load at hit: pending before the class loads');
eval('class T14Cls2 { function m() {} }');
t14_fn();
eq($e->patchState('dd-vp-test-0145')['state'], 'active', 'class_load at hit: decided at the hit');
eq(isset($e->patch('dd-vp-test-0145')->state['hit']), true, 'class_load at hit: handler runs on the deciding hit');
$e->endRequest();

// ---------------------------------------------------------------------------
section('modify/argRef');
function t15_fn(array &$opts, $x)
{
    return isset($opts['pin']) ? $opts['pin'] : 'none';
}
$e = engine(array(P('dd-vp-test-0150', array(array('target' => 't15_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$opts = $call->arg(0);
if (isset($opts['pin'])) {
    return;
}
$call->modify(function () use ($call) {
    $o = &$call->argRef(0);
    $o['pin'] = 'PINNED';
}, 'pin');
$patch->report('anomaly', []);
PHP
)), array('mitigates' => 'harden'))));
$o = array();
eq(t15_fn($o, 1), 'none', 'monitor modify: no change');
eq($o, array(), 'monitor modify: caller variable untouched');
eq(reportOf($e, 'dd-vp-test-0150')['outcome'], 'would_modify', 'monitor modify outcome');
$e->endRequest();
$e->setMode('enforce');
$o = array();
eq(t15_fn($o, 1), 'PINNED', 'enforce modify via argRef: callee sees it');
eq($o, array('pin' => 'PINNED'), 'enforce modify via argRef: caller variable changed');
eq(types($e->actionLog()), array('modify+'), 'modify applied');
eq(reportOf($e, 'dd-vp-test-0150')['outcome'], 'modified', 'enforce modify outcome');
$e->endRequest();

// ---------------------------------------------------------------------------
section('setIni');
function t16_fn($name)
{
    return ini_get($name); // what the callee sees
}
if (!function_exists('DDTrace\\VirtualPatches\\ini_set_internal')) {
    echo "note: setIni tests skipped (no C ini_set_internal)\n";
} else {
    $prec = ini_get('precision');
    $fopen = ini_get('allow_url_fopen');
    $e = engine(array(P('dd-vp-test-0160', array(array('target' => 't16_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$n = $call->arg(0);
if ($n === 'precision') {
    $call->setIni('precision', '5', true);
} elseif ($n === 'allow_url_fopen') {
    $call->setIni('allow_url_fopen', false); // SYSTEM entry; bool -> "0"
} elseif ($n === 'session.upload_progress.enabled') {
    $call->setIni('session.upload_progress.enabled', '0', true); // PERDIR entry
} elseif ($n === 'no.such.entry') {
    $call->setIni('no.such.entry', '1');
} elseif ($n === 'error') {
    $call->setIni('precision', '3');
    throw new \RuntimeException('handler bug after setIni');
} else {
    return;
}
$patch->report('anomaly', ['ini' => $n]);
PHP
)), array('mitigates' => 'correct'))));
    // monitor: recorded, nothing changes, no pin
    eq(t16_fn('precision'), $prec, 'monitor: callee sees the original value');
    eq(ini_get('precision'), $prec, 'monitor: value unchanged after the call');
    eq(types($e->actionLog()), array('setIni-'), 'monitor: setIni recorded, not applied');
    eq($e->actionLog()[0]['ini'], 'precision', 'action log names the entry');
    eq(reportOf($e, 'dd-vp-test-0160')['outcome'], 'would_modify', 'monitor outcome');
    eq(reportOf($e, 'dd-vp-test-0160')['actions'][0]['type'], 'setIni', 'report lists the action');
    eq(ini_set('precision', '7'), $prec, 'monitor: not pinned (ini_set works)');
    ini_restore('precision');
    $e->endRequest();

    // enforce: applied when the handler completes (the callee already sees it), pinned
    $e->setMode('enforce');
    eq(t16_fn('precision'), '5', 'enforce: callee sees the new value');
    eq(ini_get('precision'), '5', 'enforce: value set for the rest of the request');
    eq(types($e->actionLog()), array('setIni+'), 'enforce: setIni applied');
    eq(reportOf($e, 'dd-vp-test-0160')['outcome'], 'modified', 'enforce outcome');
    eq(ini_set('precision', '9'), false, 'pin: ini_set refused');
    eq(ini_alter('precision', '9'), false, 'pin: ini_alter refused');
    ini_restore('precision');
    eq(ini_get('precision'), '5', 'pin: ini_restore refused');
    t16_fn('precision'); // a second setIni of a pinned entry goes through and keeps the pin
    eq(types($e->actionLog()), array('setIni+', 'setIni+'), 'enforce: second setIni of a pinned entry applied');
    eq(ini_set('precision', '9'), false, 'pin kept after a second setIni');
    $e->endRequest();
    eq(ini_get('precision'), $prec, 'endRequest: value restored');
    eq(ini_set('precision', '8'), $prec, 'endRequest: pin lifted');
    ini_restore('precision');

    // restored to the application's own earlier value
    ini_set('precision', '10');
    t16_fn('precision');
    eq(ini_get('precision'), '5', 'set over an application ini_set');
    $e->endRequest();
    eq(ini_get('precision'), '10', 'endRequest: back to the value the application had set');
    ini_restore('precision');
    eq(ini_get('precision'), $prec, 'application ini_restore after our restore');

    // SYSTEM entry (not changeable at runtime by the application)
    eq(t16_fn('allow_url_fopen'), '0', 'SYSTEM entry set (callee sees it)');
    eq(ini_get('allow_url_fopen'), '0', 'SYSTEM entry: ini_get');
    eq(ini_set('allow_url_fopen', '1'), false, 'SYSTEM entry: application ini_set still refused');
    $e->endRequest();
    eq(ini_get('allow_url_fopen'), $fopen, 'SYSTEM entry restored at endRequest');

    // PERDIR entry
    if (extension_loaded('session')) {
        $up = ini_get('session.upload_progress.enabled');
        eq(t16_fn('session.upload_progress.enabled'), '0', 'PERDIR entry set');
        eq(ini_set('session.upload_progress.enabled', '1'), false, 'PERDIR entry: application ini_set refused');
        $e->endRequest();
        eq(ini_get('session.upload_progress.enabled'), $up, 'PERDIR entry restored at endRequest');
    }

    // an entry that does not exist: recorded, not applied
    t16_fn('no.such.entry');
    $log = $e->actionLog();
    eq(types($log), array('setIni-'), 'unknown entry: not applied');
    check(isset($log[0]['note']) && strpos($log[0]['note'], 'could not be set') !== false, 'unknown entry: note');
    eq(reportOf($e, 'dd-vp-test-0160')['outcome'], 'detected', 'unknown entry: outcome detected (nothing changed)');
    $e->endRequest();

    // discard semantics: a handler error discards its setIni
    $prevLog = ini_set('error_log', sys_get_temp_dir() . '/vp-engine-test-errors.log');
    t16_fn('error');
    eq(ini_get('precision'), $prec, 'handler error: setIni discarded');
    eq($e->actionLog(), array(), 'handler error: no action logged');
    $e->endRequest();
    ini_set('error_log', $prevLog === false ? '' : $prevLog);

    // native set_ini() action records (vp_native.c hands them to the sink as level 'action')
    $e->vpNativeReport('dd-vp-test-0160', 'action', array('type' => 'setIni', 'name' => 'precision', 'applied' => '1'));
    $e->vpNativeReport('dd-vp-test-0160', 'anomaly', array('reason' => 'native'));
    eq(types($e->actionLog()), array('setIni+'), 'native action record logged');
    eq(reportOf($e, 'dd-vp-test-0160')['outcome'], 'modified', 'native applied set_ini: outcome modified');
    $e->endRequest();
    $e->vpNativeReport('dd-vp-test-0160', 'action', array('type' => 'setIni', 'name' => 'precision', 'applied' => '0'));
    $e->vpNativeReport('dd-vp-test-0160', 'anomaly', array('reason' => 'native'));
    $e->setMode('monitor');
    eq(reportOf($e, 'dd-vp-test-0160')['outcome'], 'would_modify', 'native monitor set_ini: outcome would_modify');
    $e->endRequest();
    Engine::reset();
}

// ---------------------------------------------------------------------------
section('native report actions');
// native report() with DD_VP_ACTION_BLOCK / MODIFY; vp_native.c hands the action to the
// sink as level 'action' (applied = what report() returned) before the report itself
function t17_fn()
{
    return 1;
}
$e = engine(array(P('dd-vp-test-0161', array(array('target' => 't17_fn', 'phase' => 'pre', 'handler' => 'return;')),
    array('mitigates' => 'block'))));
$nat = function ($mode, array $actions, $level = 'attack') use ($e) {
    $e->setMode($mode);
    foreach ($actions as $a) {
        $e->vpNativeReport('dd-vp-test-0161', 'action', $a);
    }
    $e->vpNativeReport('dd-vp-test-0161', $level, array('reason' => 'native'));
    $r = reportOf($e, 'dd-vp-test-0161');
    $e->endRequest();
    return $r;
};
$blk = function ($applied) { return array('type' => 'block', 'applied' => $applied, 'terminating' => '1'); };
$mod = function ($applied) { return array('type' => 'modify', 'applied' => $applied, 'terminating' => '0'); };
eq($nat('enforce', array())['outcome'], 'detected', 'native ACTION_NONE: detected');
eq($nat('monitor', array())['outcome'], 'detected', 'native ACTION_NONE (monitor): detected');
eq($nat('monitor', array($blk('0')))['outcome'], 'would_block', 'native BLOCK monitor: would_block');
$r = $nat('enforce', array($blk('1')));
eq($r['outcome'], 'blocked', 'native BLOCK enforce (acted): blocked');
eq($r['actions'], array(array('type' => 'block', 'phase' => 'native', 'target' => 'native:block', 'applied' => true)), 'native BLOCK listed in the report');
eq($nat('enforce', array($blk('0')))['outcome'], 'detected', 'native BLOCK enforce, not acted (e.g. patch inactive): detected');
eq($nat('monitor', array($mod('0')))['outcome'], 'would_modify', 'native MODIFY monitor: would_modify');
eq($nat('enforce', array($mod('1')))['outcome'], 'modified', 'native MODIFY enforce: modified');
eq($nat('enforce', array(array('type' => 'discard_stream', 'applied' => '1', 'terminating' => '1')))['outcome'], 'blocked',
    'native discard_stream enforce: blocked');
eq($nat('monitor', array($mod('0'), $blk('0')))['outcome'], 'would_block', 'native BLOCK + MODIFY monitor: would_block');
// merging: one event per patch per request, the highest level wins; an action of an earlier report counts
$e->setMode('enforce');
$e->vpNativeReport('dd-vp-test-0161', 'anomaly', array('reason' => 'first'));
$e->vpNativeReport('dd-vp-test-0161', 'action', $blk('1'));
$e->vpNativeReport('dd-vp-test-0161', 'attack', array('reason' => 'second'));
$e->vpNativeReport('dd-vp-test-0161', 'anomaly', array('reason' => 'third'));
$r = reportOf($e, 'dd-vp-test-0161');
eq(array($r['level'], $r['details']['reason'], $r['outcome']), array('attack', 'second', 'blocked'), 'native reports merged: attack wins, blocked');
eq(count($e->reports()), 1, 'native reports merged: one event');
$e->endRequest();
Engine::reset();

// ---------------------------------------------------------------------------
section('fromRequest');
$e = engine(array(P('dd-vp-test-0160', array(array('target' => 't13_fn', 'phase' => 'pre', 'handler' => 'return;')))));
RequestInputs::inject(array('q' => 'evil-payload-123', 'nested' => array('k' => array('deep-value-xyz')), 'short' => 'abc',
    'enc' => 'a%20b%20c%20d%20e'));
$p = $e->patch('dd-vp-test-0160');
eq($p->fromRequest('SELECT evil-payload-123 FROM x'), true, 'substring match');
eq($p->fromRequest('deep-value-xyz'), true, 'nested input');
eq($p->fromRequest('abc abc abc'), false, 'inputs shorter than 8 ignored');
eq($p->fromRequest('x a b c d e y'), true, 'URL-decoded variant');
eq($p->fromRequest(array('x' => array('zz evil-payload-123'))), true, 'array value');
eq($p->fromRequest('nothing here'), false, 'no match');
eq($p->fromRequest(12345678), false, 'scalar without match');
RequestInputs::inject(null);

// ---------------------------------------------------------------------------
section('unsupported/compile errors');
$e = engine(array(
    P('dd-vp-test-0170', array(array('target' => 't13_fn', 'phase' => 'pre', 'handler' => 'if ( {'))),
    P('dd-vp-test-0171', array(array('target' => array('weird_form' => 'X::m'), 'phase' => 'pre', 'handler' => 'return;'))),
    P('dd-vp-test-0172', array(array('target' => array('php_engine' => 'request_shutdown'), 'phase' => 'pre', 'handler' => 'return;'))),
    P('dd-vp-test-0173', array(array('target' => array('got' => array('symbol' => 'recv', 'in_any_of' => array('php-fpm'))), 'handler' => array('native' => 'sym'))),
        array('native' => array('builds' => array(array('platform' => array('arch' => 'sparc'), 'build_status' => 'built', 'so' => 'AA==', 'sha256' => 'x'))))),
    P('dd-vp-test-0174', array(array('target' => array('php_engine' => 'compile_file'), 'phase' => 'pre', 'handler' => 'return;'))),
    P('dd-vp-test-0175', array(array('target' => array('got' => array('symbol' => 'recv', 'in' => array('php-fpm'))), 'handler' => array('native' => 'sym')))),
    P('dd-vp-test-0176', array(array('target' => array('got' => array('symbol' => 'recv', 'in_any_of' => array('php-fpm'),
        'in_all_of' => array('php-fpm'))), 'handler' => array('native' => 'sym')))),
    P('dd-vp-test-0177', array(array('target' => array('got' => array('symbol' => 'recv', 'in_all_of' => array())), 'handler' => array('native' => 'sym')))),
));
eq($e->patchState('dd-vp-test-0170')['state'], 'inactive', 'parse error: inactive');
check(strpos((string) $e->patchState('dd-vp-test-0170')['reason'], 'handler_parse_error:') === 0, 'parse error reason');
eq($e->patchState('dd-vp-test-0171')['reason'], 'unsupported_target_form:weird_form', 'unsupported target form');
eq($e->patchState('dd-vp-test-0172')['reason'], 'php_handler_on_native_only_point:request_shutdown', 'php handler on native point');
$st = $e->patchState('dd-vp-test-0173');
eq($st['state'], 'inactive', 'native: inactive without a matching build or C support');
check(in_array($st['reason'], array('native_build_missing', 'target_failed:no_c_support'), true), 'native reason: ' . $st['reason']);
eq($e->patchState('dd-vp-test-0175')['reason'], 'unsupported_target:got has no `in` key, use in_any_of or in_all_of', 'got `in` rejected');
eq($e->patchState('dd-vp-test-0176')['reason'], 'unsupported_target:got needs symbol and one of in_any_of / in_all_of', 'got: both lists rejected');
eq($e->patchState('dd-vp-test-0177')['reason'], 'unsupported_target:got needs symbol and one of in_any_of / in_all_of', 'got: empty list rejected');
if (!function_exists('DDTrace\\VirtualPatches\\engine_hook')) {
    eq($e->patchState('dd-vp-test-0174')['reason'], 'target_failed:no_c_support', 'engine hook without C support');
}

// ---------------------------------------------------------------------------
section('internal');
$e = engine(array(P('dd-vp-test-0180', array(
    array('target' => 'str_pad', 'phase' => 'pre', 'handler' => <<<'PHP'
if ($call->arg(0) === 'rej') { $patch->report('attack', []); $call->reject(function () { return 'REJ'; }); }
if ($call->arg(0) === 'set') { $call->setArg(2, '*'); }
$patch->state['pad'] = $call->arg(2);
PHP
    ),
    array('target' => 'str_pad', 'phase' => 'post', 'handler' => 'if ($call->arg(0) === "ret") { $call->setReturn("R:" . $call->ret()); }'),
))));
if (!function_exists('DDTrace\\VirtualPatches\\wrap_internal')) {
    eq($e->patchState('dd-vp-test-0180')['targets'], array('str_pad' => 'failed:no_c_support'), 'internal without C support');
    eq($e->patchState('dd-vp-test-0180')['state'], 'inactive', 'internal without C support: inactive');
} else {
    eq($e->patchState('dd-vp-test-0180')['targets'], array('str_pad' => 'hooked'), 'internal hooked');
    $f = 'str_pad';
    eq($f('abc', 5), 'abc  ', 'internal monitor: no condition');
    eq($e->patch('dd-vp-test-0180')->state['pad'], ' ', 'internal: default of omitted parameter');
    eq($f('rej', 5), 'rej  ', 'internal monitor: unchanged');
    eq(reportOf($e, 'dd-vp-test-0180')['outcome'], 'would_block', 'internal monitor outcome');
    $e->endRequest();
    $e->setMode('enforce');
    eq($f('rej', 5), 'REJ', 'internal enforce reject');
    eq($f('set', 5), 'set**', 'internal enforce setArg');
    eq($f('ret', 5), 'R:ret  ', 'internal enforce setReturn');
    $e->endRequest();
}

// ---------------------------------------------------------------------------
section('engine hooks');
if (function_exists('DDTrace\\VirtualPatches\\engine_fire')) {
    $e = engine(array(
        P('dd-vp-test-0200', array(array('target' => array('php_engine' => 'compile_file'), 'phase' => 'pre', 'handler' => <<<'PHP'
if (strpos((string) $call->arg(0), 'evil') === false) {
    return;
}
$patch->report('attack', ['path' => $call->arg(0)]);
if (strpos($call->arg(0), 'throw') !== false) {
    $call->throw(\RuntimeException::class, 'compile refused');
}
$call->reject(function () { return null; });
PHP
        ))),
        P('dd-vp-test-0201', array(array('target' => array('php_engine' => array('stream_open' => 'https')), 'phase' => 'pre',
            'handler' => <<<'PHP'
if (strpos($call->arg(0), 'HTTPS://') !== 0) {
    return;
}
$patch->report("anomaly", []);
$call->setArg(0, "https://fixed");
$patch->state['own'] = $call->arg(0);
if ($call->arg(1) === 'bad') {
    $call->setArg(2, 'not an int');
}
PHP
        ))),
        P('dd-vp-test-0202', array(array('target' => array('php_engine' => array('stream_open' => 'https')), 'phase' => 'pre',
            'handler' => '$patch->state["seen"] = $call->arg(0);'))),
    ));
    eq($e->patchState('dd-vp-test-0200')['targets'], array('php_engine:compile_file' => 'hooked'), 'compile_file hooked');
    $fire = 'DDTrace\\VirtualPatches\\engine_fire';
    eq($fire('compile_file', array('/app/ok.php')), false, 'compile_file: no condition');
    eq($fire('compile_file', array('/app/evil.php')), false, 'compile_file monitor: not rejected');
    eq(reportOf($e, 'dd-vp-test-0200')['outcome'], 'would_block', 'compile_file monitor outcome');
    $e->endRequest();
    $e->setMode('enforce');
    eq($fire('compile_file', array('/app/evil.php')), true, 'compile_file enforce: rejected');
    $ex = null;
    try {
        $fire('compile_file', array('/app/evil-throw.php'));
    } catch (\Exception $x) {
        $ex = $x;
    }
    eq($ex ? $ex->getMessage() : null, 'compile refused', 'compile_file enforce: throw propagates');
    $e->endRequest();
    // setArg at stream_open: replacement arguments handed to the opener in enforce (C engine_hook_caps), recorded
    // only in monitor; older C builds cannot apply it (recorded with applied=false)
    $canSet = function_exists('DDTrace\\VirtualPatches\\engine_hook_caps');
    $fire = function ($point, array $args, &$out) use ($canSet) {
        if ($canSet) { // engine_fire() has the $out parameter
            return \DDTrace\VirtualPatches\engine_fire($point, $args, $out);
        }
        $out = $args;
        return \DDTrace\VirtualPatches\engine_fire($point, $args);
    };
    $e->setMode('monitor');
    $out = null;
    eq($fire('stream_open', array('HTTPS://x', 'r', 0), $out), false, 'stream_open monitor setArg: not a rejection');
    eq($out, array('HTTPS://x', 'r', 0), 'stream_open monitor setArg: arguments unchanged');
    eq(types($e->actionLog(), 'dd-vp-test-0201'), array('setArg-'), 'stream_open monitor setArg: recorded only');
    eq($e->patch('dd-vp-test-0201')->state['own'], 'HTTPS://x', 'monitor: own read after setArg unchanged');
    eq($e->patch('dd-vp-test-0202')->state['seen'], 'HTTPS://x', 'monitor: next patch sees the original');
    $e->endRequest();
    $e->setMode('enforce');
    $out = null;
    eq($fire('stream_open', array('HTTPS://x', 'r', 0), $out), false, 'stream_open enforce setArg: not a rejection');
    eq($e->patch('dd-vp-test-0201')->state['own'], 'https://fixed', 'enforce: own read after setArg sees new value');
    if ($canSet) {
        eq($out, array('https://fixed', 'r', 0), 'stream_open enforce setArg: opener gets the new path');
        eq(types($e->actionLog(), 'dd-vp-test-0201'), array('setArg+'), 'stream_open enforce setArg: applied');
        eq($e->patch('dd-vp-test-0202')->state['seen'], 'https://fixed', 'enforce: next patch sees the new value');
    } else {
        eq($out, array('HTTPS://x', 'r', 0), 'stream_open setArg without C support: unchanged');
        eq(types($e->actionLog(), 'dd-vp-test-0201'), array('setArg-'), 'setArg without C support: not applied');
    }
    $e->endRequest();
    if ($canSet) {
        $fire('stream_open', array('HTTPS://x', 'bad', 0), $out);
        eq($out, array('https://fixed', 'bad', 0), 'enforce: badly typed setArg not handed on');
        eq(types($e->actionLog(), 'dd-vp-test-0201'), array('setArg+', 'setArg-'), 'enforce: badly typed setArg not applied');
        $e->endRequest();
    }
    $e->setMode(null);
}

// The PHP side of setArg at engine points, without the C hook: Engine::vpEngineHook() returns the replacement
// arguments in enforce when the point supports them (C engine_hook_caps(), simulated here), else false.
$e = engine(array(P('dd-vp-test-0203', array(array('target' => array('php_engine' => array('stream_open' => 'https')),
    'phase' => 'pre', 'handler' => '$call->setArg(0, strtolower($call->arg(0)));')))));
$caps = new \ReflectionProperty('DDTrace\\VirtualPatches\\Engine', 'engineArgTypes');
$caps->setAccessible(true);
$savedCaps = $caps->getValue();
$hookName = 'engine:stream_open:https';
if ($e->patchState('dd-vp-test-0203')['targets'] === array('php_engine:stream_open:https' => 'hooked')) {
    $caps->setValue(null, array('stream_open' => array(0 => 'string', 1 => 'string', 2 => 'integer')));
    eq($e->vpEngineHook($hookName, array('HTTPS://y', 'r', 0)), false, 'vpEngineHook monitor: no replacement');
    $e->endRequest();
    $e->setMode('enforce');
    eq($e->vpEngineHook($hookName, array('HTTPS://y', 'r', 0)), array('https://y', 'r', 0), 'vpEngineHook enforce: replacement');
    eq($e->vpEngineHook($hookName, array('https://y', 'r', 0)), array('https://y', 'r', 0), 'vpEngineHook enforce: same value');
    $e->endRequest();
    $caps->setValue(null, array());
    eq($e->vpEngineHook($hookName, array('HTTPS://y', 'r', 0)), false, 'vpEngineHook enforce, no C support: no replacement');
    eq(types($e->actionLog(), 'dd-vp-test-0203'), array('setArg-'), 'vpEngineHook no C support: not applied');
    $e->endRequest();
    $e->setMode(null);
} else {
    echo "note: vpEngineHook replacement test skipped (no C engine_hook)\n";
}
$caps->setValue(null, $savedCaps);
Engine::reset();

// ---------------------------------------------------------------------------
section('native');
$bundleFile = dirname(dirname(dirname(__DIR__))) . '/mitigation-analysis/patch-model/bundle/patches.json';
$nativeDef = null;
if (function_exists('DDTrace\\VirtualPatches\\native_fire') && is_file($bundleFile)) {
    $b = json_decode(file_get_contents($bundleFile), true);
    foreach ($b['patches'] as $def) {
        if ($def['id'] === 'dd-vp-2026-109619') {
            $nativeDef = $def;
        }
    }
}
if ($nativeDef !== null && \DDTrace\VirtualPatches\Targets::selectBuild($nativeDef['native']['builds']) !== null) {
    $nativeDef['applies_when'] = array('all_of' => array(array('php_version' => '>=7.0')));
    $nativeDef['mode'] = 'monitor';
    $e = engine(array($nativeDef), Env::fromRuntime());
    $st = $e->patchState('dd-vp-2026-109619');
    eq($st['state'] . ' ' . json_encode($st['targets']), 'active {"php_engine:request_shutdown":"hooked"}', 'native request_shutdown installed');
    check(\DDTrace\VirtualPatches\native_fire('request_shutdown') >= 1, 'native handler fired');

    // boot() without a Composer loader: installProbes(true) loads the natives
    // provisionally (patch 'unloaded'); decideNativeOnly() must evaluate the
    // gate and activate a native-only patch (no PHP probe hit ever decides it).
    Engine::reset();
    $e = Engine::instance();
    $e->loadBundle(array('patches' => array($nativeDef)));
    $e->installProbes(true);
    eq($e->patchState('dd-vp-2026-109619')['state'], 'unloaded', 'no Composer: native-only patch undecided before decideNativeOnly');
    try {
        \Closure::bind(function () { $this->decideNativeOnly(); }, $e, Engine::class)();
    } catch (\Throwable $t) {
        check(false, 'decideNativeOnly threw: ' . $t->getMessage());
    }
    $st = $e->patchState('dd-vp-2026-109619');
    eq($st['state'] . ' ' . json_encode($st['targets']), 'active {"php_engine:request_shutdown":"hooked"}', 'no Composer: decideNativeOnly activates the native-only patch');
    check(\DDTrace\VirtualPatches\native_fire('request_shutdown') >= 1, 'no Composer: native handler fired after decideNativeOnly');
    Engine::reset();
} else {
    echo "note: native install test skipped (no C support or no build for this platform)\n";
}

// got module lists, with the real dd-vp-2026-126714 build (pwrite|pwrite64; its handler only acts on
// sess_* files): the CLI binary (php) imports pwrite through its GOT, libc.so.6 defines it (no slot)
$gotDef = null;
if (function_exists('DDTrace\\VirtualPatches\\native_install') && is_file($bundleFile) && basename(PHP_BINARY) === 'php') {
    $b = json_decode(file_get_contents($bundleFile), true);
    foreach ($b['patches'] as $def) {
        if ($def['id'] === 'dd-vp-2026-126714' && \DDTrace\VirtualPatches\Targets::selectBuild($def['native']['builds']) !== null) {
            $gotDef = $def;
        }
    }
}
if ($gotDef !== null) {
    $mk = function ($id, $form, array $mods) use ($gotDef) {
        $d = $gotDef;
        $d['id'] = $id;
        $d['applies_when'] = array('all_of' => array(array('php_version' => '>=7.0')));
        $d['mode'] = 'monitor';
        $d['probes'][0]['target']['got'] = array('symbol' => $d['probes'][0]['target']['got']['symbol'], $form => $mods);
        return $d;
    };
    $e = engine(array(
        $mk('dd-vp-test-0190a', 'in_any_of', array('php', 'libnot_loaded_here.so')),
        $mk('dd-vp-test-0190b', 'in_any_of', array('libc.so.6', 'libnot_loaded_here.so')),
        $mk('dd-vp-test-0190c', 'in_all_of', array('libc.so.6', 'libnot_loaded_here.so')),
    ), Env::fromRuntime());
    $k = 'got:pwrite|pwrite64';
    $st = $e->patchState('dd-vp-test-0190a');
    eq(array($st['state'], $st['targets'][$k], $st['target_modules'][$k]), array('active', 'hooked', array('patched' => array('php'), 'skipped' => array())),
        'in_any_of: installed in php, the other not loaded');
    $st = $e->patchState('dd-vp-test-0190b');
    eq(array($st['state'], $st['targets'][$k], $st['target_modules'][$k]),
        array('active', 'pending', array('patched' => array(), 'skipped' => array('libc.so.6 (no_slot)'))),
        'in_any_of: only a module without a slot loaded, the other not yet: pending, skip listed, patch active');
    $st = $e->patchState('dd-vp-test-0190c');
    eq(array($st['state'], $st['targets'][$k], $st['reason'], $st['target_modules'][$k]['skipped']),
        array('inactive', 'failed:symbol_not_in_got', 'target_failed:symbol_not_in_got', array('libc.so.6 (no_slot)')),
        'in_all_of: a loaded listed module without a slot: failed, patch inactive');
    Engine::reset();
} else {
    echo "note: got module list test skipped (no C support, no 126714 build or not the php CLI)\n";
}

// ---------------------------------------------------------------------------
section('request phases');
function t20_fn($a)
{
    return 'ORIGINAL';
}
RequestInputs::inject(array('q' => 'evil-payload-123'));
$e = engine(array(
    P('dd-vp-test-0200a', array(array('target' => 't20_fn', 'phase' => 'pre', 'handler' => <<<'PHP'
$patch->state['n'] = (isset($patch->state['n']) ? $patch->state['n'] : 0) + 1;
$GLOBALS['t20'][] = array($patch->requestPhase(), $patch->state['n'], $patch->fromRequest('x evil-payload-123 y'));
$patch->report('attack', array('arg' => $call->arg(0)));
if ($call->arg(0) === 'block') { $call->block(); }
if ($call->arg(0) === 'rej') { $call->reject(function () { return 'REJ'; }); }
PHP
    )), array('applies_when' => array('all_of' => array(array('php_version' => '>=7.0'))))),
    P('dd-vp-test-0200b', array(array('target' => 't20_fn', 'phase' => 'pre', 'handler' => '$GLOBALS["t20b"] = true;')),
        array('applies_when' => array('all_of' => array(array('php_version' => '>=7.0'), array('markers' => array(
            array('constant' => array('name' => 'T20_BOOT', 'defined' => true), 'evaluation' => 'probe_hit_anchor'),
        )))))),
), Env::fromRuntime());
define('T20_BOOT', 1);
eq($e->requestPhase(), 'active', 'default phase while the script runs');
$e->setMode('enforce');
$e->patch('dd-vp-test-0200a')->state = array('keep' => 1);
$e->setRequestPhase('none');
$GLOBALS['t20'] = array();
eq(t20_fn('rej'), 'REJ', 'none: handlers run outside a request (actions apply)');
t20_fn('x');
eq($GLOBALS['t20'], array(array('none', 1, false), array('none', 1, false)), 'none: fresh state per invocation, fromRequest false');
eq($e->patch('dd-vp-test-0200a')->state, array('keep' => 1), 'none: request state untouched');
eq($e->reports(), array(), 'none: report() does not create the request event');
$tel = $e->telemetry();
eq(count($tel), 2, 'none: reports go to telemetry');
eq($tel[0]['phase'] . '/' . $tel[0]['outcome'] . '/' . var_export($tel[0]['request_id'], true), 'none/blocked/NULL', 'telemetry record: phase, outcome of the invocation');
check(strpos((string) file_get_contents($reportFile), '"phase":"none"') !== false, 'telemetry written to the JSONL file');
eq($e->patchState('dd-vp-test-0200b')['state'], 'pending', 'none: pending patch not decided');
check(empty($GLOBALS['t20b']), 'none: handler of a pending patch not called');
foreach (array('starting', 'ending') as $ph) {
    $e->setRequestPhase($ph);
    t20_fn('x');
    $tel = $e->telemetry();
    $last = end($tel);
    eq($last['phase'], $ph, "$ph: report goes to telemetry");
    eq($e->reports(), array(), "$ph: no request event");
    eq($e->patchState('dd-vp-test-0200b')['state'], 'pending', "$ph: pending patch not decided");
}
$GLOBALS['t20'] = array();
eq(t20_fn('block'), 'ORIGINAL', 'block outside active: rejected, call proceeds');
eq($e->patchState('dd-vp-test-0200a')['errors'], 1, 'block outside active: counted as a handler error');
eq(types($e->actionLog(), 'dd-vp-test-0200a'), array('reject+'), 'block outside active: no action applied');
t20_fn('block');
t20_fn('block');
eq($e->patchState('dd-vp-test-0200a')['disabled'], true, 'block outside active: 3 errors disable the patch');
$e->setRequestPhase(null);
$e->endRequest();
eq($e->requestPhase(), 'active', 'manual endRequest: next simulated request is active');
$GLOBALS['t20'] = array();
t20_fn('x');
eq($GLOBALS['t20'], array(array('active', 1, true)), 'active: request state, fromRequest');
eq(count($e->reports()), 1, 'active: report is the request event');
eq($e->patchState('dd-vp-test-0200b')['state'], 'active', 'active: pending patch decided at the hit');
check(!empty($GLOBALS['t20b']), 'active: handler runs on the deciding hit');
$ex = null;
try {
    t20_fn('block');
} catch (\Exception $x) {
    $ex = $x;
}
check($ex instanceof \DDTrace\VirtualPatches\BlockedException, 'active: block allowed');
$n = count($e->telemetry());
$e->vpShutdown();
eq($e->requestPhase(), 'ending', 'shutdown function: phase ending');
t20_fn('x');
eq(count($e->telemetry()), $n + 1, 'ending: report after the flush goes to telemetry');
RequestInputs::inject(null);
Engine::reset();

// ---------------------------------------------------------------------------
section('reentrancy');
function t19_inner()
{
    return 'INNER';
}
function t19_outer()
{
    return 'OUTER';
}
$e = engine(array(
    P('dd-vp-test-0190', array(array('target' => 't19_outer', 'phase' => 'pre', 'handler' => '$patch->state["inner"] = t19_inner(); $call->reject(function () { return t19_outer() . "+" . t19_inner(); });'))),
    P('dd-vp-test-0191', array(array('target' => 't19_inner', 'phase' => 'pre', 'handler' => '$call->reject(function () { return "HOOKED"; });'))),
));
$e->setMode('enforce');
eq(t19_inner(), 'HOOKED', 'inner hooked from app code');
eq(t19_outer(), 'OUTER+INNER', 'calls from reject fn pass through hooks');
eq($e->patch('dd-vp-test-0190')->state['inner'], 'INNER', 'calls from handlers pass through hooks');
$e->endRequest();

// A lazily compiled patch hooking the filesystem functions the compiler itself
// calls (is_dir/mkdir/is_file in Compiler::write()): compiling it on the first
// hit must not dispatch to the patch again (that compiled and required its
// handler file twice: fatal "Cannot redeclare function" for its helpers).
if (function_exists('DDTrace\\VirtualPatches\\wrap_internal')) {
    Engine::reset();
    $e = Engine::instance();
    $e->loadBundle(array('patches' => array(P('dd-vp-test-0192',
        array(array('target' => array('is_dir', 'mkdir', 'is_file'), 'phase' => 'pre',
            'handler' => '$patch->state["seen"][] = t19_helper($call->arg(0));')),
        array('applies_when' => array('php_version' => '>=5.0'), 'helpers' => "function t19_helper(\$p) { return (string) \$p; }\n")))));
    $e->installProbes(true); // provisional: compiled on the first hit
    $e->setRequestPhase('active');
    $f = 'is_dir';
    eq($f('/nonexistent-vp-t19'), false, 'lazy compile from a hooked fs call: call passes through');
    eq($e->patchState('dd-vp-test-0192')['state'], 'active', 'lazy compile from a hooked fs call: active');
    eq($e->patch('dd-vp-test-0192')->state['seen'], array('/nonexistent-vp-t19'),
        'lazy compile from a hooked fs call: only the app call reaches the handler');
    $e->setRequestPhase(null);
    $e->endRequest();
}

// ---------------------------------------------------------------------------
Engine::reset();
@unlink($reportFile);
echo "engine tests: {$GLOBALS['vp_pass']} passed, {$GLOBALS['vp_fail']} failed (PHP " . PHP_VERSION . ")\n";

if (!getenv('VP_SKIP_BUNDLE')) {
    require __DIR__ . '/compile_bundle.php';
}
exit($GLOBALS['vp_fail'] ? 1 : 0);
