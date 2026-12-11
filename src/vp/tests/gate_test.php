<?php
// Plain assert-style runner: php src/vp/tests/gate_test.php  (exit 1 on failure)

namespace DDTrace\VirtualPatches\Tests;

use DDTrace\VirtualPatches\Env;
use DDTrace\VirtualPatches\Gate;
use DDTrace\VirtualPatches\Range;

require_once __DIR__ . '/../Range.php';
require_once __DIR__ . '/../Env.php';
require_once __DIR__ . '/../Gate.php';

$GLOBALS['__t'] = array('pass' => 0, 'fail' => 0);

function check($cond, $name)
{
    if ($cond) {
        $GLOBALS['__t']['pass']++;
    } else {
        $GLOBALS['__t']['fail']++;
        echo "FAIL: $name\n";
    }
}

function eq($actual, $expected, $name)
{
    check($actual === $expected, $name . ' (got ' . var_export($actual, true) . ', want ' . var_export($expected, true) . ')');
}

function sat($v, $r, $expected)
{
    eq(Range::satisfies($v, $r), $expected, "satisfies($v, '$r')");
}

function badRange($r)
{
    try {
        Range::parse($r);
        check(false, "range '$r' should be rejected");
    } catch (\InvalidArgumentException $e) {
        check(true, '');
    }
}

function g(array $when, array $facts, array $opts = array())
{
    return Gate::evaluate($when, Env::synthetic($facts), $opts);
}

function res(array $when, array $facts, $expected, $name, array $opts = array())
{
    $r = g($when, $facts, $opts);
    eq($r['result'], $expected, $name);
    return $r;
}

// ---- Range ------------------------------------------------------------
sat('1.2.3', '<1.2.4', true);
sat('1.2.3', '<1.2.3', false);
sat('1.2.3', '<=1.2.3', true);
sat('1.2.3', '>=1.2.3 <2', true);
sat('2.0.0', '>=1.2.3 <2', false);
sat('1.2.3', '=1.2.3', true);
sat('1.2.3', '= 1.2.3', true);
sat('1.2', '=1.2.0', true);
sat('1.2.0.0', '=1.2', true);
sat('1.2', '<=1.2', true);
sat('v1.2.3', '>=1.2.3', true);
sat('1.2.3', '>=v1.2.3', true);
sat('6.1.0', '>=6.0 <6.4.50 || >=7.0 <7.4.23', true);
sat('6.4.50', '>=6.0 <6.4.50 || >=7.0 <7.4.23', false);
sat('6.9.0', '>=6.0 <6.4.50 || >=7.0 <7.4.23', false);
sat('7.4.22', '>=6.0 <6.4.50 || >=7.0 <7.4.23', true);
sat('7.4.23', '>=6.0 <6.4.50 || >=7.0 <7.4.23', false);
sat('5.4.55', '<5.4.56 || >=6.0 <6.4.50', true);
sat('1.2.3-beta1', '<1.2.3', true);
sat('1.2.3-beta1', '>=1.2.3', false);
sat('1.2.3-RC1', '<1.2.3', true);
sat('1.2.3-rc2', '>1.2.3-rc1', true);
sat('1.2.3-dev', '<1.2.3', true);
sat('8.3.12-dev', '<8.3.12', true);
sat('8.3.12-dev', '>=8.3.0 <8.3.13', true);
sat('8.1.2-1ubuntu2.14', '=8.1.2', true);
sat('8.1.2-1ubuntu2.14', '<8.1.2', false);
sat('8.2.7-1+ubuntu22.04.1+deb.sury.org+1', '>=8.2.7 <8.2.8', true);
sat('1.2.3+build5', '=1.2.3', true);
sat('1.2.x-dev', '<1.2.5', false);
sat('1.2.x-dev', '>=1.2.0 <1.3', false);
sat('2.4.x-dev', '<3', false);
sat('2.4.x-dev', '>=0', false);
sat('2.4.x-dev', '=2.4.x-dev', true);
sat('2.4.x-dev', '=2.4.x', false);
sat('2.4.x-dev', '=2.5.x-dev', false);
sat('dev-master', '=dev-master', true);
sat('dev-master', '=dev-main', false);
sat('dev-master', '= dev-master', true);
sat('dev-master', '>=1.0 || =dev-master', true);
sat('dev-master', '=dev-master || <1', true);
sat('dev-master', '=dev-master >=1', false);
sat('dev-master', '=dev-master =dev-master', true);
sat('2.4.x-dev', '=2.4.x-dev <3', false);
sat('1.0.0', '=2.4.x-dev', false);
sat('1.0.0', '<2 || =2.4.x-dev', true);
sat('1.2.3-dev', '<1.2.3', true);
sat('2.4.9999999-dev', '<3', true);
sat('1.2.3-p1', '>1.2.3', true);
sat('10.0.0', '>9.9.9', true);
sat('1.10.0', '>1.9.0', true);
sat('dev-master', '<9999', false);
sat('dev-master', '>=0', false);
sat('', '>=0', false);
sat(null, '>=0', false);
sat(5, '>=4', true);
sat('4.6.02', '<4.6.10', true);
badRange('');
badRange('   ');
badRange('1.2.3');
badRange('^1.2');
badRange('~1.2');
badRange('1.2.*');
badRange('>=1.2.*');
badRange('!=1.2');
badRange('==1.2');
badRange('<>1.2');
badRange('>=1.0, <2.0');
badRange('>=1.0 | <2.0');
badRange('>=1.0 ||');
badRange('|| >=1.0');
badRange('>=');
badRange('<dev-master');
badRange('>=2.4.x-dev');
badRange('<=dev-main');
badRange('=dev-');
badRange('>=1.0 foo');
try {
    Range::parse(array('<1'));
    check(false, 'non-string range');
} catch (\InvalidArgumentException $e) {
    check(true, '');
}

// ---- Gate: runtime leaves -----------------------------------------------
$base = array(
    'deps' => array('vendor/pkg' => '1.2.3', 'Other/Name' => '2.0.0'),
    'php_version' => '8.3.12',
    'extensions' => array('mongodb' => '1.20.0', 'gmp' => 'absent', 'dom' => '20031129'),
    'ini' => array('session.upload_progress.enabled' => '1', 'memory_limit' => '128M'),
    'sapi' => 'fpm-fcgi',
);
$when = function (array $leaf) {
    return array('all_of' => array($leaf));
};
res($when(array('deps' => array('vendor/pkg' => '<1.2.4'))), $base, true, 'deps true');
res($when(array('deps' => array('vendor/pkg' => '>=1.2.4'))), $base, false, 'deps false');
res($when(array('deps' => array('other/name' => '=2.0.0'))), $base, true, 'deps pkg name case-insensitive');
res($when(array('deps' => array('not/installed' => '>=0'))), $base, false, 'deps absent package is false');
res($when(array('deps' => array('vendor/pkg' => '<2', 'other/name' => '<2'))), $base, false, 'deps multi-key is AND (one false)');
res($when(array('deps' => array('vendor/pkg' => '<2', 'other/name' => '<3'))), $base, true, 'deps multi-key is AND (all true)');
res($when(array('php_version' => '>=8.3 <8.3.13')), $base, true, 'php_version true');
res($when(array('php_version' => '<8.3')), $base, false, 'php_version false');
res(array('php_version' => '>=8.3'), $base, true, 'top-level leaf without all_of');
res($when(array('php_sapi' => array('cli', 'fpm-fcgi'))), $base, true, 'php_sapi list match');
res($when(array('php_sapi' => array('cli'))), $base, false, 'php_sapi list miss');
res($when(array('php_sapi' => 'fpm-fcgi')), $base, true, 'php_sapi bare string');
res($when(array('php_extension' => array('mongodb' => '<1.21'))), $base, true, 'php_extension range true');
res($when(array('php_extension' => array('mongodb' => '>=2.0'))), $base, false, 'php_extension range false');
res($when(array('php_extension' => array('gmp' => 'absent'))), $base, true, 'php_extension absent true');
res($when(array('php_extension' => array('dom' => 'absent'))), $base, false, 'php_extension absent false');
res($when(array('php_extension' => array('dom' => 'present'))), $base, true, 'php_extension present true');
res($when(array('php_extension' => array('gmp' => 'present'))), $base, false, 'php_extension present false');
res($when(array('php_extension' => array('gmp' => '<9'))), $base, false, 'php_extension range on absent ext is false');
res($when(array('php_extension' => array('dom' => 'present', 'gmp' => 'absent'))), $base, true, 'php_extension multi-key AND');
res($when(array('php_ini' => array('session.upload_progress.enabled' => '1'))), $base, true, 'php_ini exact true');
res($when(array('php_ini' => array('session.upload_progress.enabled' => '0'))), $base, false, 'php_ini exact false');
res($when(array('php_ini' => array('memory_limit' => '128'))), $base, false, 'php_ini is exact string');
res($when(array('php_ini' => array('no.such' => '1'))), $base, false, 'php_ini unknown directive false');

// ---- three-valued logic -------------------------------------------------
$T = array('php_version' => '>=8');
$F = array('php_version' => '<8');
$U = array('markers' => array(array('method_exists' => 'A::m'))); // undecided with A unloaded
$f3 = array('php_version' => '8.3.0', 'unloaded' => array('A'));
res(array('all_of' => array($T, $U)), $f3, null, 'all_of(true, undecided) = undecided');
res(array('all_of' => array($F, $U)), $f3, false, 'all_of(false, undecided) = false');
res(array('all_of' => array($U, $F)), $f3, false, 'all_of(undecided, false) = false');
res(array('any_of' => array($T, $U)), $f3, true, 'any_of(true, undecided) = true');
res(array('any_of' => array($U, $T)), $f3, true, 'any_of(undecided, true) = true');
res(array('any_of' => array($F, $U)), $f3, null, 'any_of(false, undecided) = undecided');
res(array('any_of' => array($F, $F)), $f3, false, 'any_of(false, false) = false');
res(array('any_of' => array($T, $F)), $f3, true, 'any_of(true, false) = true');
res(array('all_of' => array($T, $T)), $f3, true, 'all_of(true, true) = true');
res(array('all_of' => array(array('any_of' => array($F, $U)), $T)), $f3, null, 'nested undecided');
res(array('all_of' => array(array('any_of' => array($F, $U)), $F)), $f3, false, 'nested false wins');
res(array('all_of' => array()), $f3, true, 'empty all_of is true');
res(array('any_of' => array()), $f3, false, 'empty any_of is false');
res(array('php_version' => '>=8', 'markers' => array(array('method_exists' => 'A::m'))), $f3, null, 'implicit all_of of sibling keys');
$r = g(array('all_of' => array($F, $U)), $f3);
eq(count($r['pending']), 0, 'short-circuit: later leaf not evaluated, nothing pending');
$r = g(array('all_of' => array($T, $U)), $f3);
eq(count($r['pending']), 1, 'pending lists the undecided leaf');
check(strpos($r['pending'][0], 'method_exists A::m') !== false, 'pending mentions the leaf');
check(count($r['trace']) >= 2, 'trace has entries');
// markers inside any_of
res(array('any_of' => array(
    array('markers' => array(array('class_exists' => 'A'), array('class_exists' => 'B'))),
    array('deps' => array('vendor/pkg' => '<2')),
)), array('classes' => array('A'), 'deps' => array('vendor/pkg' => '1.0')), true, 'markers inside any_of, second alt true');

// ---- markers ---------------------------------------------------------------
$m = function (array $marker) {
    return array('all_of' => array(array('markers' => array($marker))));
};
$mf = array(
    'classes' => array('Vendor\\Feature', 'Vendor\\Other'),
    'functions' => array('vendor_fn', 'NS\\fn2'),
    'methods' => array('Vendor\\Feature::run'),
    'constants' => array('APP_VERSION' => '4.5.0', 'FLAG' => true, 'LABEL' => 'beta', 'NUM' => 7),
    'globals' => array('app_config' => array('version' => '4.5.0', 'nested' => array('x' => 1)), 'plain' => 'v'),
    'sources' => array('Vendor\\Feature::run' => 'function run() { return trim($x); }', 'NS\\fn2' => 'function fn2() {}'),
);
res($m(array('class_exists' => 'Vendor\\Feature')), $mf, true, 'class_exists findable');
res($m(array('class_exists' => '\\vendor\\feature')), $mf, true, 'class_exists leading backslash/case');
res($m(array('class_exists' => 'Vendor\\Fixed')), $mf, false, 'class_exists not found');
res($m(array('class_missing' => 'Vendor\\Fixed')), $mf, true, 'class_missing true');
res($m(array('class_missing' => 'Vendor\\Feature')), $mf, false, 'class_missing false');
$ul = array('unknown_loader' => true) + $mf;
$r = res($m(array('class_exists' => 'Vendor\\Fixed')), $ul, null, 'class_exists with no lookup is undecided (after_packages)');
eq(count($r['no_lookup']), 1, 'no_lookup recorded');
res($m(array('class_missing' => 'Vendor\\Fixed')), $ul, null, 'class_missing with no lookup is undecided');
res($m(array('class_missing' => 'Vendor\\Fixed')), $ul, null, 'no automatic fallback at the anchor phase for after_packages', array('phase' => 'anchor'));
res($m(array('class_missing' => 'Vendor\\Fixed', 'evaluation' => 'after_anchor')), $ul, true, 'class_missing after_anchor decides by loaded state (no anchors => first hit)', array('phase' => 'anchor'));
res($m(array('class_exists' => 'Vendor\\Fixed', 'evaluation' => 'after_anchor')), array('loaded' => array('Vendor\\Fixed')) + $ul, true, 'class_exists after_anchor, loaded', array('phase' => 'anchor'));
res($m(array('class_exists' => 'Vendor\\Feature')), $ul, true, 'findable class is true even if other loaders exist');
res($m(array('method_exists' => 'Vendor\\Feature::run')), $mf, true, 'method_exists true');
res($m(array('method_exists' => 'Vendor\\Feature::RUN')), $mf, true, 'method_exists case-insensitive');
res($m(array('method_exists' => 'Vendor\\Feature::nope')), $mf, false, 'method_exists false');
res($m(array('method_missing' => 'Vendor\\Feature::nope')), $mf, true, 'method_missing true');
res($m(array('method_missing' => 'Vendor\\Feature::run')), $mf, false, 'method_missing false');
res($m(array('method_exists' => 'Vendor\\Feature::run')), array('unloaded' => array('Vendor\\Feature')) + $mf, null, 'method_exists on unloaded class undecided');
res($m(array('method_missing' => 'Vendor\\Feature::run')), array('unloaded' => array('Vendor\\Feature')) + $mf, null, 'method_missing on unloaded class undecided');
res($m(array('function_exists' => 'vendor_fn')), $mf, true, 'function_exists true');
res($m(array('function_exists' => '\\NS\\fn2')), $mf, true, 'function_exists namespaced');
res($m(array('function_exists' => 'nope')), $mf, false, 'function_exists false');
res($m(array('function_missing' => 'nope')), $mf, true, 'function_missing true');
res($m(array('function_missing' => 'vendor_fn')), $mf, false, 'function_missing false');
// constant
res($m(array('constant' => array('name' => 'APP_VERSION', 'lt' => '4.6.0'))), $mf, true, 'constant lt version');
res($m(array('constant' => array('name' => 'APP_VERSION', 'lt' => '4.5.0'))), $mf, false, 'constant lt equal is false');
res($m(array('constant' => array('name' => 'APP_VERSION', 'le' => '4.5.0'))), $mf, true, 'constant le');
res($m(array('constant' => array('name' => 'APP_VERSION', 'gt' => '4.4.9'))), $mf, true, 'constant gt');
res($m(array('constant' => array('name' => 'APP_VERSION', 'ge' => '4.5.1'))), $mf, false, 'constant ge');
res($m(array('constant' => array('name' => 'APP_VERSION', 'eq' => '4.5'))), $mf, true, 'constant eq versions (4.5 == 4.5.0)');
res($m(array('constant' => array('name' => 'APP_VERSION', 'lt' => '4.10.0'))), $mf, true, 'constant compared as versions not strings (4.5 < 4.10)');
res($m(array('constant' => array('name' => 'LABEL', 'eq' => 'beta'))), $mf, true, 'constant string eq');
res($m(array('constant' => array('name' => 'LABEL', 'lt' => 'gamma'))), $mf, true, 'constant string lt');
res($m(array('constant' => array('name' => 'NUM', 'gt' => 5))), $mf, true, 'constant int gt');
res($m(array('constant' => array('name' => 'FLAG', 'defined' => true))), $mf, true, 'constant defined true');
res($m(array('constant' => array('name' => 'FLAG'))), $mf, true, 'constant defined default true');
res($m(array('constant' => array('name' => 'NOPE'))), $mf, false, 'constant undefined, default wants defined');
res($m(array('constant' => array('name' => 'NOPE', 'defined' => false))), $mf, true, 'constant defined:false, undefined');
res($m(array('constant' => array('name' => 'FLAG', 'defined' => false))), $mf, false, 'constant defined:false but defined');
res($m(array('constant' => array('name' => 'NOPE', 'lt' => '4'))), $mf, false, 'constant comparison on undefined is false');
// global
res($m(array('global' => array('path' => 'app_config.version', 'lt' => '4.6.0'))), $mf, true, 'global dotted path lt');
res($m(array('global' => array('path' => 'app_config.nested.x', 'eq' => 1))), $mf, true, 'global deep path');
res($m(array('global' => array('path' => 'app_config.nope'))), $mf, false, 'global missing key');
res($m(array('global' => array('path' => 'app_config.nope', 'defined' => false))), $mf, true, 'global defined:false');
res($m(array('global' => array('path' => 'plain', 'eq' => 'v'))), $mf, true, 'global simple');
res($m(array('global' => array('path' => 'plain.sub'))), $mf, false, 'global path into scalar');
// source_contains
res($m(array('source_contains' => array('symbol' => 'Vendor\\Feature::run', 'text' => 'trim('))), $mf, true, 'source_contains found');
res($m(array('source_contains' => array('symbol' => 'Vendor\\Feature::run', 'text' => 'nope('))), $mf, false, 'source_contains not found');
res($m(array('source_contains' => array('symbol' => 'Vendor\\Feature::run', 'text' => 'nope(', 'negate' => true))), $mf, true, 'source_contains negate, absent');
res($m(array('source_contains' => array('symbol' => 'Vendor\\Feature::run', 'text' => 'trim(', 'negate' => true))), $mf, false, 'source_contains negate, present');
res($m(array('source_contains' => array('symbol' => 'NS\\fn2', 'text' => 'fn2'))), $mf, true, 'source_contains on a function');
res($m(array('source_contains' => array('symbol' => 'Vendor\\Feature::run', 'text' => 'trim('))), array('unloaded' => array('Vendor\\Feature')) + $mf, null, 'source_contains on unloaded class undecided');
foreach (array(false, true) as $negate) {
    $r = res($m(array('source_contains' => array('symbol' => 'Vendor\\Feature::gone', 'text' => 'x', 'negate' => $negate))), $mf, false, 'source_contains unreadable is false (negate=' . var_export($negate, true) . ')');
    check(isset($r['reasons'][0]) && strpos($r['reasons'][0], 'source_unreadable') === 0, 'source_unreadable reason recorded');
}

// ---- anchors / evaluation modes --------------------------------------------
$fh = array('all_of' => array(
    array('deps' => array('vendor/pkg' => '<2')),
    array('markers' => array(
        array('constant' => array('name' => 'APP_BOOTSTRAPPED'), 'evaluation' => 'probe_hit_anchor'),
        array('constant' => array('name' => 'APP_VERSION', 'lt' => '4.6.0'), 'evaluation' => 'after_anchor'),
        array('global' => array('path' => 'app_config.version', 'lt' => '4.6.0'), 'evaluation' => 'after_anchor'),
    )),
));
$ffacts = array('deps' => array('vendor/pkg' => '1.0.0'), 'constants' => array('APP_VERSION' => '4.5.0'), 'globals' => array('app_config' => array('version' => '4.5.0')));
$withAnchor = $ffacts;
$withAnchor['constants']['APP_BOOTSTRAPPED'] = 1;
$ANCH = 'applies_when.all_of[1].markers[0].constant';
$r = res($fh, $withAnchor, null, 'packages phase: anchors and after_anchor are undecided even if defined');
eq(count($r['pending']), 3, 'packages phase: three pending');
eq($r['anchors'], array(array('id' => $ANCH, 'kind' => 'constant', 'name' => 'APP_BOOTSTRAPPED')), 'anchors descriptor');
eq($r['anchors_satisfied'], false, 'packages phase: anchors not satisfied');
eq($r['needs_anchor'], false, 'has an anchor => no needs_anchor');
res($fh, $ffacts, null, 'anchor phase, anchor not defined: undecided', array('phase' => 'anchor'));
$r = g($fh, $ffacts, array('phase' => 'anchor'));
eq($r['anchors_satisfied'], false, 'anchor phase unsatisfied');
check(count($r['pending']) >= 1 && strpos($r['pending'][0], $ANCH) === 0, 'pending lists the unsatisfied anchor');
eq($r['anchor_results'], array($ANCH => false), 'anchor_results false');
$r = res($fh, $withAnchor, true, 'anchor phase, anchor defined: decides true', array('phase' => 'anchor'));
eq($r['anchors_satisfied'], true, 'anchor phase satisfied');
eq($r['anchor_results'], array($ANCH => true), 'anchor_results true');
res($fh, $ffacts, true, 'anchor_state (map) says satisfied, env no longer defines it', array('phase' => 'anchor', 'anchor_state' => array($ANCH => true)));
res($fh, $ffacts, true, 'anchor_state (list) says satisfied', array('phase' => 'anchor', 'anchor_state' => array($ANCH)));
$bad = $withAnchor;
$bad['constants']['APP_VERSION'] = '4.7.0';
res($fh, $bad, false, 'after_anchor decides false (fixed app)', array('phase' => 'anchor'));
// anchor satisfied at hit N: stateless engine loop
$hits = array(
    array('constants' => array()),
    array('constants' => array()),
    array('constants' => array('APP_BOOTSTRAPPED' => 1, 'APP_VERSION' => '4.5.0')),
);
$state = array();
$decided = array();
foreach ($hits as $n => $h) {
    $r = Gate::evaluate($fh, Env::synthetic($h + $ffacts), array('phase' => 'anchor', 'anchor_state' => $state));
    foreach ($r['anchor_results'] as $id => $ok) {
        if ($ok) {
            $state[$id] = true;
        }
    }
    $decided[] = $r['result'];
}
eq($decided, array(null, null, true), 'anchor satisfied at hit 3 decides at that hit');
// several anchors are ANDed
$two = array('markers' => array(
    array('constant' => array('name' => 'A1'), 'evaluation' => 'probe_hit_anchor'),
    array('function_exists' => 'a2_fn', 'evaluation' => 'probe_hit_anchor'),
    array('class_exists' => 'A3', 'evaluation' => 'probe_hit_anchor'),
    array('constant' => array('name' => 'V', 'eq' => '1'), 'evaluation' => 'after_anchor'),
));
$tf = array('constants' => array('V' => '1'));
eq(count(Gate::collectAnchors($two)), 3, 'collectAnchors finds three');
res($two, $tf + array('constants' => array('V' => '1', 'A1' => 1)), null, 'one of three anchors: undecided', array('phase' => 'anchor'));
res($two, array('constants' => array('V' => '1', 'A1' => 1), 'functions' => array('a2_fn')), null, 'two of three anchors: undecided', array('phase' => 'anchor'));
res($two, array('constants' => array('V' => '1', 'A1' => 1), 'functions' => array('a2_fn'), 'classes' => array('A3')), null, 'class anchor: findable is not enough', array('phase' => 'anchor'));
res($two, array('constants' => array('V' => '1', 'A1' => 1), 'functions' => array('a2_fn'), 'loaded' => array('A3')), true, 'all three anchors: decided', array('phase' => 'anchor'));
res($two, array('constants' => array('V' => '2', 'A1' => 1), 'functions' => array('a2_fn'), 'loaded' => array('A3')), false, 'all three anchors, after_anchor false', array('phase' => 'anchor'));
// anchor with short-circuit: another branch decides
res(array('any_of' => array(array('php_version' => '>=8'), $two)), array('php_version' => '8.3.0'), true, 'any_of true beats pending anchors');
res(array('all_of' => array(array('php_version' => '<8'), $two)), array('php_version' => '8.3.0'), false, 'all_of false beats pending anchors');
// after_anchor without anchor
$na = array('markers' => array(array('constant' => array('name' => 'V', 'eq' => '1'), 'evaluation' => 'after_anchor')));
$r = res($na, $tf, null, 'after_anchor without anchor: packages phase undecided');
eq($r['needs_anchor'], true, 'needs_anchor flagged');
eq($r['unsupported'], array(), 'needs_anchor is not unsupported');
$r = res($na, $tf, true, 'after_anchor without anchor: decided at first in-request hit', array('phase' => 'anchor'));
eq($r['anchors_satisfied'], true, 'no anchors => satisfied vacuously');
eq(Gate::validate($na), array('unsupported' => array(), 'needs_anchor' => true), 'validate needs_anchor');
// anchor in a patch with after_packages markers still runs those first
res(array('all_of' => array(array('markers' => array(array('class_exists' => 'Nope'))), $two)), array('constants' => array('V' => '1', 'A1' => 1)), false, 'after_packages false drops the patch before anchors');
// anchors are never false: undecided only
res(array('markers' => array(array('function_exists' => 'late', 'evaluation' => 'probe_hit_anchor'))), array(), null, 'anchor missing is undecided, never false', array('phase' => 'anchor'));
// class_load timing
$cl = array('markers' => array(array('method_exists' => 'A::m', 'evaluation' => 'class_load')));
res($cl, array('unloaded' => array('A')), null, 'class_load: undecided until class loads');
res($cl, array('methods' => array('A::m')), true, 'class_load: decided once loaded');
res(array('markers' => array(array('method_exists' => 'A::m'))), array('methods' => array('A::m')), true, 'method_exists defaults to class_load');
res(array('markers' => array(array('source_contains' => array('symbol' => 'A::m', 'text' => 'x'), 'evaluation' => 'class_load'))), array('unloaded' => array('A')), null, 'source_contains class_load undecided');
// after_packages is the default and explicit form
res($m(array('function_exists' => 'vendor_fn', 'evaluation' => 'after_packages')), $mf, true, 'explicit after_packages');

// ---- unsupported ------------------------------------------------------------
foreach (array(
    'unknown leaf' => array('all_of' => array(array('php_unknown' => 1))),
    'unknown marker' => array('markers' => array(array('bytecode_contains' => 'x'))),
    'leaf used as marker' => array('markers' => array(array('deps' => array('a/b' => '<1')))),
    'marker used as leaf' => array('class_exists' => 'A'),
    'bad range' => array('deps' => array('a/b' => '^1.0')),
    'bad php_version' => array('php_version' => 'latest'),
    'two comparisons' => array('markers' => array(array('constant' => array('name' => 'X', 'lt' => '1', 'gt' => '0')))),
    'anchor: marker' => array('markers' => array(array('anchor' => array('constant' => 'A')))),
    'when: first_hit' => array('markers' => array(array('constant' => array('name' => 'X', 'when' => 'first_hit')))),
    'when: gate' => array('markers' => array(array('global' => array('path' => 'x', 'when' => 'gate')))),
    'unknown evaluation' => array('markers' => array(array('class_exists' => 'A', 'evaluation' => 'later'))),
    'class_load on class_exists' => array('markers' => array(array('class_exists' => 'A', 'evaluation' => 'class_load'))),
    'anchor evaluation on method_exists' => array('markers' => array(array('method_exists' => 'A::m', 'evaluation' => 'after_anchor'))),
    'after_packages on source_contains' => array('markers' => array(array('source_contains' => array('symbol' => 'A::m', 'text' => 'x'), 'evaluation' => 'after_packages'))),
    'anchor on class_missing' => array('markers' => array(array('class_missing' => 'A', 'evaluation' => 'probe_hit_anchor'))),
    'anchor on function_missing' => array('markers' => array(array('function_missing' => 'f', 'evaluation' => 'probe_hit_anchor'))),
    'anchor on constant defined:false' => array('markers' => array(array('constant' => array('name' => 'X', 'defined' => false), 'evaluation' => 'probe_hit_anchor'))),
    'anchor on constant comparison' => array('markers' => array(array('constant' => array('name' => 'X', 'lt' => '2'), 'evaluation' => 'probe_hit_anchor'))),
    'anchor on global' => array('markers' => array(array('global' => array('path' => 'x'), 'evaluation' => 'probe_hit_anchor'))),
    'evaluation without marker' => array('markers' => array(array('evaluation' => 'after_packages'))),
    'bad method form' => array('markers' => array(array('method_exists' => 'nomethod'))),
    'source_contains w/o text' => array('markers' => array(array('source_contains' => array('symbol' => 'A::b')))),
    'bad php_extension value' => array('php_extension' => array('x' => 'maybe')),
    'list where mapping expected' => array('all_of' => array(array(array('php_version' => '>=8')))),
    'empty' => array(),
) as $name => $w) {
    $r = g($w, array('php_version' => '8.3.0'));
    eq($r['result'], false, "unsupported: $name => false");
    check(count($r['unsupported']) > 0, "unsupported: $name populated");
}
$r = g(array('all_of' => array(array('php_version' => '<1'), array('php_weird' => 1))), array('php_version' => '8.3.0'));
eq($r['result'], false, 'unsupported even after a false sibling');
check(count($r['unsupported']) === 1 && strpos($r['unsupported'][0], 'php_weird') !== false && strpos($r['unsupported'][0], 'all_of[1]') !== false, 'unsupported names the leaf and where');
$r = g(array('php_version' => '>=8'), array(), array('phase' => 'bogus'));
eq($r['result'], false, 'unknown phase rejected');
eq(Gate::validate(array('php_version' => '>=8')), array('unsupported' => array(), 'needs_anchor' => false), 'validate ok');
check(count(Gate::validate(array('zzz' => 1))['unsupported']) === 1, 'validate reports unknown');

// ---- runtime Env (this process) ----------------------------------------------
$rt = Env::fromRuntime();
eq($rt->phpVersion(), PHP_VERSION, 'runtime php_version');
eq($rt->sapi(), PHP_SAPI, 'runtime sapi');
check($rt->extensionVersion('json') !== null || !extension_loaded('json'), 'runtime extension json');
eq($rt->extensionVersion('definitely_not_an_extension'), null, 'runtime absent extension');
check($rt->iniValue('memory_limit') !== null, 'runtime ini master value');
eq($rt->iniValue('no.such.directive'), null, 'runtime unknown ini');
eq($rt->functionExists('strlen'), true, 'runtime function');
eq($rt->constantValue('PHP_VERSION'), array(true, PHP_VERSION), 'runtime constant');
eq($rt->constantValue('NO_SUCH_CONST_X'), array(false, null), 'runtime missing constant');
$GLOBALS['vp_test_cfg'] = array('version' => '1.2.3');
eq($rt->globalValue('vp_test_cfg.version'), array(true, '1.2.3'), 'runtime global path');
eq($rt->globalValue('vp_test_cfg.zzz'), array(false, null), 'runtime global missing');
eq($rt->classFindable('stdClass'), true, 'runtime loaded class findable');
eq($rt->classLoaded('DDTrace\\VirtualPatches\\Gate'), true, 'classLoaded');
eq($rt->methodExists('DDTrace\\VirtualPatches\\Gate', 'evaluate'), true, 'runtime method_exists on loaded class');
eq($rt->methodExists('NotLoaded\\Zzz', 'x'), null, 'runtime method_exists on unloaded class undecided');

// class findability with a fake Composer ClassLoader that is NOT allowed to load
final class FakeClassLoader
{
    public $loadCalls = 0;
    public function loadClass($c)
    {
        $this->loadCalls++;
    }
    public function findFile($c)
    {
        return $c === 'Fake\\Findable' ? __FILE__ : false;
    }
}
$loader = new FakeClassLoader();
spl_autoload_register(array($loader, 'loadClass'));
eq($rt->classFindable('Fake\\Findable'), true, 'runtime findFile hit');
eq($rt->classFindable('Fake\\Missing'), false, 'runtime findFile miss (only composer loaders)');
eq($loader->loadCalls, 0, 'loadClass never called');
check(!class_exists('Fake\\Findable', false), 'class not loaded as a side effect');
spl_autoload_register($other = function ($c) {
});
eq($rt->classFindable('Fake\\Missing'), null, 'runtime with a non-composer autoloader and a miss is undecided');
eq($rt->classFindable('Fake\\Findable'), true, 'runtime still true on hit with other autoloaders');
spl_autoload_unregister($other);
spl_autoload_unregister(array($loader, 'loadClass'));

// deps from a vendor/composer/installed.json (walk from cwd), then installed.php
$tmp = sys_get_temp_dir() . '/vp_gate_test_' . getmypid();
@mkdir($tmp . '/vendor/composer', 0777, true);
file_put_contents($tmp . '/vendor/composer/installed.json', json_encode(array('packages' => array(
    array('name' => 'Acme/Lib', 'version' => 'v2.3.4', 'version_normalized' => '2.3.4.0'),
    array('name' => 'acme/dev', 'version' => 'dev-main', 'version_normalized' => 'dev-main'),
    array('name' => 'acme/alias', 'version' => 'dev-main', 'version_normalized' => '1.5.9999999.9999999-dev'),
))));
$old = getcwd();
chdir($tmp);
$_SERVER['SCRIPT_FILENAME'] = $tmp . '/index.php';
$e = Env::fromRuntime();
eq($e->depVersion('acme/lib'), 'v2.3.4', 'installed.json dep');
eq($e->depVersion('acme/nope'), null, 'installed.json missing dep');
eq(Range::satisfies($e->depVersion('acme/lib'), '<2.4'), true, 'installed.json version v-prefixed satisfies');
eq(Range::satisfies($e->depVersion('acme/dev'), '>=0'), false, 'dev-main never satisfies');
eq(Range::satisfies($e->depVersion('acme/alias'), '<1.6'), false, 'dev branch satisfies no comparison');
eq(Range::satisfies($e->depVersion('acme/alias'), '=dev-main'), true, 'dev branch matches explicit = with exact string');
eq(Gate::evaluate(array('deps' => array('acme/alias' => '<1.6 || =dev-main')), $e)['result'], true, 'gate deps leaf: =dev-main alternative');
eq(Gate::evaluate(array('deps' => array('acme/alias' => '<1.6')), $e)['result'], false, 'gate deps leaf false for dev branch');
$whenDeps = array('deps' => array('acme/lib' => '>=2.0 <2.4'));
eq(Gate::evaluate($whenDeps, $e)['result'], true, 'gate over runtime deps');
unlink($tmp . '/vendor/composer/installed.json');
file_put_contents($tmp . '/vendor/composer/installed.php', '<?php return ' . var_export(array('root' => array(), 'versions' => array(
    'acme/lib' => array('pretty_version' => '1.0.1', 'version' => '1.0.1.0'),
    'acme/replaced' => array('replaced' => array('1.0.1')),
)), true) . ';');
$e = Env::fromRuntime();
eq($e->depVersion('acme/lib'), '1.0.1', 'installed.php dep');
eq($e->depVersion('acme/replaced'), null, 'installed.php replaced-only entry has no version');
chdir($old);
unlink($tmp . '/vendor/composer/installed.php');
rmdir($tmp . '/vendor/composer');
rmdir($tmp . '/vendor');
rmdir($tmp);

// source_contains at runtime on a real function in this file
function vp_target_fn($x)
{
    return strtoupper($x); // marker-comment-xyz
}
$e = Env::fromRuntime();
eq(Gate::evaluate(array('markers' => array(array('source_contains' => array('symbol' => __NAMESPACE__ . '\\vp_target_fn', 'text' => 'marker-comment-xyz')))), $e)['result'], true, 'runtime source_contains on function');
eq(Gate::evaluate(array('markers' => array(array('source_contains' => array('symbol' => __NAMESPACE__ . '\\vp_target_fn', 'text' => 'not here', 'negate' => true)))), $e)['result'], true, 'runtime source_contains negate');
eq(Gate::evaluate(array('markers' => array(array('source_contains' => array('symbol' => 'DDTrace\\VirtualPatches\\Range::compare', 'text' => 'version_compare')))), $e)['result'], true, 'runtime source_contains on method');
eq(Gate::evaluate(array('markers' => array(array('source_contains' => array('symbol' => 'NotLoaded\\Zzz::m', 'text' => 'x')))), $e)['result'], null, 'runtime source_contains on unloaded class undecided');
$r = Gate::evaluate(array('markers' => array(array('source_contains' => array('symbol' => 'strlen', 'text' => 'x')))), $e);
eq($r['result'], false, 'runtime source_contains on internal function is unreadable => false');
check(isset($r['reasons'][0]) && strpos($r['reasons'][0], 'source_unreadable') === 0, 'runtime source_unreadable reason');
$ev = eval('function vp_evald_fn() { return 1; } return 1;');
$r = Gate::evaluate(array('markers' => array(array('source_contains' => array('symbol' => 'vp_evald_fn', 'text' => 'return')))), $e);
eq($r['result'], false, 'runtime source_contains on eval()d code unreadable => false');

$t = $GLOBALS['__t'];
echo "php " . PHP_VERSION . ": {$t['pass']} passed, {$t['fail']} failed\n";
exit($t['fail'] ? 1 : 0);
