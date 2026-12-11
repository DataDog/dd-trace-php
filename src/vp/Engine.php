<?php

namespace DDTrace\VirtualPatches;

/**
 * Virtual patch engine (singleton). Implements PATCH_MODEL.md "Targets",
 * "Handlers", "Handler API", "Modes and capabilities" on top of
 * \DDTrace\install_hook (user code) and the C API of tracer/vp
 * (wrap_internal, engine_hook, native_*), see DESIGN.md.
 *
 * Steps: loadBundle() -> evaluateGates() -> installProbes(); at the end of
 * each request endRequest() flushes the reports. Engine::boot() wires these
 * to the request (bootstrap.php).
 *
 * One hook per concrete target, shared by all patches: hooks dispatch to
 * handler lists (one per direct target string or hierarchy form); the merged
 * list is ordered by patch id (pre ascending, post descending). Handlers of
 * patches that are not active are not called. Gates: phase 'packages' when
 * the package list is known (false: dropped, never hooked; undecided:
 * hooked, pending); a pending patch is re-evaluated (phase 'anchor', with
 * its cached anchor results) at each in-request probe hit, and its
 * class_load markers after each autoload sweep.
 */
final class Engine
{
    const NS = 'DDTrace\\VirtualPatches\\';
    const MAX_HANDLER_ERRORS = 3;

    /** @var Engine|null */
    private static $instance = null;

    /** @var Patch[] id => Patch, sorted by id */
    private $patches = array();
    /** @var array list key => array('pre' => [[id, probe idx]...], 'post' => [...]) */
    private $lists = array();
    /** @var array hook key => array('kind','name','lists'=>[L=>true],'pre','post','id','status','patches'=>[id=>true]) */
    private $hooks = array();
    /** @var array list key => hierarchy watcher */
    private $watchers = array();
    /** @var bool */
    private $sweepHooked = false;
    /** @var bool */
    private $reportSinkSet = false;
    /** @var Env|null */
    private $env = null;
    /** @var bool */
    private $gatesEvaluated = false;
    /** @var string|null */
    private $depsHash = null;
    /** @var array id|'*' => mode (setMode) */
    private $modeOverride = array();
    /** @var string|null DD_VIRTUAL_PATCHES_MODE */
    private $envMode = null;
    /** @var array */
    private $paramsOverride = array();
    /** @var int >0 while a handler (or its reject/modify fn) runs */
    private $depth = 0;
    /** @var string */
    private $requestId;
    /** @var array */
    private $actionLog = array();
    /** @var array records flushed by the last endRequest() */
    private $lastFlushed = array();
    /** @var string|null */
    private $reportFile = null;
    /** @var bool */
    private $shutdownRegistered = false;
    /** @var string request phase of the simulated request lifecycle: active | ending */
    private $phaseBase = 'active';
    /** @var array temporary phases (starting during bootstrap / package-list evaluation) */
    private $phaseStack = array();
    /** @var string|null forced phase (setRequestPhase) */
    private $phaseOverride = null;
    /** @var string|null last phase passed to native_set_phase */
    private $phaseNotified = null;
    /** @var array telemetry records written so far */
    private $telemetry = array();
    /** @var array telemetry reports raised by the running handler, written when it completes */
    private $telemetryQueue = array();
    /** @var bool bootEarly() loaded the bundle in this request; boot() continues from there */
    private $earlyBooted = false;

    private static $PHASES = array('none' => 0, 'starting' => 1, 'active' => 2, 'ending' => 3);

    /** @return Engine */
    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new Engine();
        }
        return self::$instance;
    }

    /**
     * Tests: drop the singleton, removing its hooks.
     */
    public static function reset()
    {
        if (self::$instance !== null) {
            self::$instance->uninstallAll();
            self::$instance = null;
        }
    }

    /**
     * Request wiring (called by bootstrap.php when DD_VIRTUAL_PATCHES_FILE is
     * set): load the bundle, flush reports at shutdown, evaluate the gates
     * once the Composer autoloader registers (or right away when it already
     * is), re-evaluating when a different dependency set registers. Until
     * then the probes of every patch are provisionally hooked, and the first
     * hit of any probe evaluates the gates (apps without Composer).
     */
    public static function boot()
    {
        if (!function_exists('DDTrace\\install_hook')) {
            return;
        }
        $e = self::instance();
        if ($e->earlyBooted) {
            $e->earlyBooted = false; // bundle loaded, early points hooked: keep them
            $e->phaseBase = 'active';
        } elseif (($file = self::bundleFile()) === '' || !$e->loadBundle($file)) {
            return;
        }
        $e->registerShutdown();
        $e->pushPhase('starting');
        \DDTrace\install_hook('Composer\\Autoload\\ClassLoader::register', null, static function () use ($e) {
            $e->onDependencies();
        });
        if (Targets::composerLoaders()) {
            $e->onDependencies();
        } else {
            $e->installProbes(true);
            $e->decideNativeOnly();
        }
        $e->popPhase();
    }

    /**
     * Early boot (called by bootstrap.php when engine_early_boot() is true):
     * the request body is being parsed before RINIT and the C side armed
     * the early points (engine_hook_caps()['early_points']). Load the bundle
     * and hook only the probes on those points, for patches whose gate is
     * already true from the runtime facts (phase 'packages'; a patch
     * undecided there cannot run outside an active request anyway). Phase
     * 'starting' (appsec request not open): reports go to telemetry. No
     * install_hook, shutdown function or native call: the modules' RINIT
     * has not run yet. boot() at RINIT continues from this state.
     */
    public static function bootEarly()
    {
        $caps = function_exists(self::NS . 'engine_hook_caps') ? \DDTrace\VirtualPatches\engine_hook_caps() : array();
        $points = isset($caps['early_points']) && is_array($caps['early_points']) ? $caps['early_points'] : array();
        $e = self::instance();
        $file = self::bundleFile();
        if (!$points || $file === '' || $e->earlyBooted || $e->patches || !$e->loadBundle($file)) {
            return;
        }
        $e->earlyBooted = true;
        $e->phaseBase = 'starting'; // set directly: no native_set_phase before RINIT
        $env = null;
        foreach ($e->patches as $p) {
            $specs = array();
            foreach ($p->def['probes'] as $idx => $probe) {
                if (!isset($probe['handler']) || !is_string($probe['handler'])) {
                    continue;
                }
                $x = Targets::expand($probe['target']);
                foreach ($x['specs'] as $s) {
                    if ($s['kind'] === 'engine' && in_array($s['point'], $points, true)) {
                        $specs[] = array($s, $idx);
                    }
                }
            }
            if (!$specs || $p->status !== 'unloaded') {
                continue;
            }
            $env = $env !== null ? $env : Env::fromRuntime();
            $r = $e->evalGate($p->def['applies_when'], $env, array('phase' => 'packages'));
            if ($r['result'] !== true || $r['unsupported'] || !$e->ensureCompiled($p)) {
                continue; // decided again by boot()
            }
            $p->gate = $r;
            $p->status = 'active';
            foreach ($specs as $si) {
                $e->attachEngine($p, $si[0], $si[1]);
            }
        }
    }

    private static function bundleFile()
    {
        $file = getenv('DD_VIRTUAL_PATCHES_FILE');
        if (!is_string($file) || $file === '') {
            $file = (string) ini_get('datadog.virtual_patches_file');
        }
        return $file;
    }

    /**
     * Without Composer the gates are evaluated at the first PHP probe hit
     * (runnable()); a patch with native probes only has no such hit, and its
     * natives stay inactive while the patch is undecided. Decide those patches
     * now from the runtime facts (a deps leaf stays undecided: pending).
     */
    private function decideNativeOnly()
    {
        $env = Env::fromRuntime();
        foreach ($this->patches as $p) {
            if ($p->status !== 'unloaded' || !$p->nativeLoaded) {
                continue;
            }
            $phpProbes = false;
            foreach ($p->def['probes'] as $probe) {
                $phpProbes = $phpProbes || (isset($probe['handler']) && is_string($probe['handler']));
            }
            if ($phpProbes) {
                continue;
            }
            $r = $this->evalGate($p->def['applies_when'], $env, array('phase' => 'packages'));
            $p->gate = $r;
            if ($r['unsupported']) {
                $p->status = 'inactive';
                $p->reason = 'unsupported_gate:' . implode('; ', $r['unsupported']);
            } elseif ($r['result'] === false) {
                $p->status = 'dropped';
                $p->reason = 'gate_false';
            } else {
                $p->status = $r['result'] ? 'active' : 'pending';
                $p->reason = $r['result'] ? null : self::pendingReason($r);
                foreach ($p->targets as $t => $st) {
                    if (strncmp($st, 'failed', 6) === 0) {
                        $p->status = 'inactive';
                        $p->reason = 'target_' . $st . ':' . $t;
                        break;
                    }
                }
            }
            $this->syncNative($p);
        }
    }

    private function __construct()
    {
        $m = getenv('DD_VIRTUAL_PATCHES_MODE');
        $this->envMode = ($m === 'monitor' || $m === 'enforce') ? $m : null;
        $p = getenv('DD_VIRTUAL_PATCHES_PARAMS');
        if (is_string($p) && $p !== '') {
            $d = json_decode($p, true);
            if (is_array($d)) {
                $this->paramsOverride = $d;
            } else {
                error_log('[vp] DD_VIRTUAL_PATCHES_PARAMS is not a JSON object; ignored');
            }
        }
        $f = getenv('DD_VIRTUAL_PATCHES_REPORT_FILE');
        $this->reportFile = is_string($f) && $f !== '' ? $f : null;
        $this->requestId = self::newRequestId();
    }

    // ===== loading ==========================================================

    /**
     * Load patches from a bundle file, a decoded bundle array, or a list of
     * patch objects. DD_VIRTUAL_PATCHES_ONLY
     * (or $onlyIds) restricts the ids. Unsupported elements make a patch
     * inactive with a reason.
     *
     * @param string|array    $pathOrArray
     * @param array|null      $onlyIds
     * @return int number of patches loaded
     */
    public function loadBundle($pathOrArray, $onlyIds = null)
    {
        $bundle = $pathOrArray;
        if (is_string($pathOrArray)) {
            $json = @file_get_contents($pathOrArray);
            $bundle = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($bundle)) {
                error_log('[vp] cannot read bundle ' . $pathOrArray);
                return 0;
            }
        }
        if (!is_array($bundle)) {
            return 0;
        }
        $list = isset($bundle['patches']) && is_array($bundle['patches']) ? $bundle['patches'] : $bundle;
        if ($onlyIds === null) {
            $only = getenv('DD_VIRTUAL_PATCHES_ONLY');
            if (is_string($only) && trim($only) !== '') {
                $onlyIds = array_map('trim', explode(',', $only));
            }
        }
        $n = 0;
        foreach ($list as $def) {
            if (!is_array($def) || !isset($def['id'])) {
                continue;
            }
            if ($onlyIds !== null && !in_array($def['id'], $onlyIds, true)) {
                continue;
            }
            $p = new Patch($def);
            $p->params = $this->resolveParams($def);
            $why = $this->validate($def);
            if ($why !== null) {
                $p->status = 'inactive';
                $p->reason = $why;
            }
            if (isset($this->patches[$p->id])) {
                $this->uninstallPatch($this->patches[$p->id]);
            }
            $this->patches[$p->id] = $p;
            $n++;
        }
        ksort($this->patches, SORT_STRING);
        return $n;
    }

    private function validate(array $def)
    {
        if (!isset($def['runtime']) || $def['runtime'] !== 'php') {
            return 'unsupported:runtime';
        }
        if (!isset($def['applies_when']) || !is_array($def['applies_when'])) {
            return 'unsupported:applies_when missing';
        }
        $v = Gate::validate($def['applies_when']);
        if ($v['unsupported']) {
            return 'unsupported_gate:' . implode('; ', $v['unsupported']);
        }
        if (!isset($def['probes']) || !is_array($def['probes']) || !$def['probes']) {
            return 'unsupported:no probes';
        }
        foreach ($def['probes'] as $i => $probe) {
            $x = Targets::expand(isset($probe['target']) ? $probe['target'] : null);
            if ($x['error'] !== null) {
                return $x['error'];
            }
            $phase = isset($probe['phase']) ? $probe['phase'] : 'pre';
            if ($phase !== 'pre' && $phase !== 'post') {
                return "unsupported_phase:$phase";
            }
            $h = isset($probe['handler']) ? $probe['handler'] : null;
            $native = is_array($h) && isset($h['native']) && is_string($h['native']);
            if (!is_string($h) && !$native) {
                return "unsupported_handler:probe $i";
            }
            foreach ($x['specs'] as $s) {
                if ($s['kind'] === 'engine') {
                    if (in_array($s['point'], Targets::$NATIVE_POINTS, true)) {
                        if (!$native) {
                            return 'php_handler_on_native_only_point:' . $s['point'];
                        }
                    } elseif (isset(Targets::$PHP_POINTS[$s['point']])) {
                        // native handlers: only stream_open (pre and post), see vp_native.c
                        if ($native && $s['point'] !== 'stream_open') {
                            return 'native_handler_on_php_point:' . $s['point'];
                        }
                        if (Targets::$PHP_POINTS[$s['point']] !== ($s['arg'] !== null)) {
                            return 'unsupported_engine_point_arg:' . $s['point'];
                        }
                        if ($phase !== 'pre' && !$native) {
                            return 'unsupported_engine_phase:' . $s['point'] . ':' . $phase;
                        }
                    } else {
                        return 'unsupported_engine_point:' . $s['point'];
                    }
                } elseif ($s['kind'] === 'got') {
                    if (!$native) {
                        return 'php_handler_on_got_target';
                    }
                } elseif ($native) {
                    return 'native_handler_on_php_target:' . $s['name'];
                }
            }
        }
        return null;
    }

    private function resolveParams(array $def)
    {
        $out = array();
        $decl = isset($def['params']) && is_array($def['params']) ? $def['params'] : array();
        $over = isset($this->paramsOverride[$def['id']]) && is_array($this->paramsOverride[$def['id']])
            ? $this->paramsOverride[$def['id']] : array();
        foreach ($decl as $name => $spec) {
            $type = is_array($spec) && isset($spec['type']) ? $spec['type'] : 'string';
            $out[$name] = is_array($spec) && array_key_exists('default', $spec) ? $spec['default'] : null;
            if (array_key_exists($name, $over)) {
                $v = self::validParam($type, $over[$name]);
                if ($v[0]) {
                    $out[$name] = $v[1];
                } else {
                    error_log("[vp] {$def['id']}: param $name: invalid value for type $type; ignored");
                }
            }
        }
        foreach ($over as $name => $v) {
            if (!array_key_exists($name, $decl)) {
                error_log("[vp] {$def['id']}: undeclared param $name ignored");
            }
        }
        return $out;
    }

    private static function validParam($type, $v)
    {
        if (is_string($type) && substr($type, 0, 5) === 'list<' && substr($type, -1) === '>') {
            if (!is_array($v)) {
                return array(false, null);
            }
            $out = array();
            foreach (array_values($v) as $item) {
                $r = self::validParam(substr($type, 5, -1), $item);
                if (!$r[0]) {
                    return array(false, null);
                }
                $out[] = $r[1];
            }
            return array(true, $out);
        }
        switch ($type) {
            case 'int':
                return is_int($v) ? array(true, $v) : array(false, null);
            case 'bool':
                return is_bool($v) ? array(true, $v) : array(false, null);
            case 'string':
                return is_string($v) ? array(true, $v) : array(false, null);
            case 'list':
                return is_array($v) ? array(true, array_values($v)) : array(false, null);
        }
        return array(false, null);
    }

    // ===== gates ==========================================================

    /**
     * Evaluate every loaded patch's gate (once per app; again when the
     * dependency set changes). true -> active, null -> pending, false ->
     * dropped (its hooks, if provisionally installed, are removed).
     *
     * @param Env|null $env
     */
    public function evaluateGates($env = null)
    {
        $this->env = $env instanceof Env ? $env : Env::fromRuntime();
        $this->gatesEvaluated = true;
        foreach ($this->patches as $p) {
            if ($p->status === 'inactive') {
                continue;
            }
            $r = $this->evalGate($p->def['applies_when'], $this->env, array('phase' => 'packages'));
            $p->gate = $r;
            $p->anchorState = array(); // a new package set resets decisions taken at anchors
            if ($r['unsupported']) {
                $p->status = 'inactive';
                $p->reason = 'unsupported_gate:' . implode('; ', $r['unsupported']);
                $this->uninstallPatch($p);
            } elseif ($r['result'] === true || $r['result'] === null) {
                $p->status = $r['result'] ? 'active' : 'pending';
                $p->reason = $r['result'] ? null : self::pendingReason($r);
                foreach ($p->targets as $t => $st) { // provisionally installed with a failed target
                    if (strncmp($st, 'failed', 6) === 0) {
                        $p->status = 'inactive';
                        $p->reason = 'target_' . $st . ':' . $t;
                        break;
                    }
                }
            } else {
                $p->status = 'dropped';
                $p->reason = 'gate_false';
                $this->uninstallPatch($p);
            }
            $this->syncNative($p);
        }
    }

    private static function pendingReason(array $r)
    {
        if ($r['anchors'] || $r['needs_anchor']) {
            return 'pending_anchor' . ($r['pending'] ? ':' . implode('; ', $r['pending']) : '');
        }
        return 'pending:' . implode('; ', $r['pending']);
    }

    /** @internal Composer ClassLoader::register post hook */
    public function onDependencies()
    {
        $h = Targets::depsHash();
        if ($this->gatesEvaluated && $h === $this->depsHash) {
            return;
        }
        $this->depsHash = $h;
        $this->pushPhase('starting');
        if ($this->gatesEvaluated) {
            foreach ($this->patches as $p) { // re-evaluation: start from scratch
                if ($p->status !== 'inactive' || $p->failLater !== null) {
                    $this->uninstallPatch($p);
                    $p->status = 'unloaded';
                }
            }
        }
        $this->evaluateGates(Env::fromRuntime());
        $this->installProbes();
        $this->popPhase();
    }

    // ===== installation =====================================================

    /**
     * Hook the targets of active and pending patches (gate true or
     * undecided). With $provisional, also patches whose gate is not evaluated
     * yet (their handlers wait for the evaluation). A failed target makes the
     * patch inactive; pending targets are fine.
     *
     * @param bool $provisional
     */
    public function installProbes($provisional = false)
    {
        foreach ($this->patches as $p) {
            $ok = $p->status === 'active' || $p->status === 'pending' || ($provisional && $p->status === 'unloaded');
            if (!$ok || $p->installed) {
                continue;
            }
            $this->installPatch($p, $p->status === 'unloaded');
        }
        $pending = false;
        foreach ($this->patches as $p) {
            $pending = $pending || $p->status === 'pending';
        }
        if ($pending) {
            $this->ensureSweepHook(); // class_load markers are decided after autoloads
        }
        if ($this->watchers) {
            $this->sweep();
        }
    }

    private function installPatch(Patch $p, $provisional)
    {
        if (!$provisional && !$this->ensureCompiled($p)) {
            return;
        }
        $p->installed = true;
        $failed = null;
        foreach ($p->def['probes'] as $idx => $probe) {
            if (!is_string($probe['handler'])) {
                continue; // native probe: installNative()
            }
            $phase = isset($probe['phase']) ? $probe['phase'] : 'pre';
            $x = Targets::expand($probe['target']);
            foreach ($x['specs'] as $s) {
                switch ($s['kind']) {
                    case 'callable':
                        $st = $this->attach($p, $s['name'], $s['name'], $idx, $phase);
                        $p->targets[$s['name']] = $st;
                        break;
                    case 'hierarchy':
                        $L = $s['form'] . ':' . $s['name'];
                        $st = $this->attach($p, $s['name'], $L, $idx, $phase);
                        $p->targets[$L] = $st;
                        $this->watch($L, $s, $p);
                        break;
                    case 'engine':
                        $st = $this->attachEngine($p, $s, $idx);
                        $p->targets['php_engine:' . $s['point'] . ($s['arg'] === null ? '' : ':' . $s['arg'])] = $st;
                        break;
                    default: // got
                        $st = 'deferred';
                }
                if ($failed === null && strncmp($st, 'failed', 6) === 0) {
                    $failed = $st;
                }
            }
        }
        if ($failed === null && $this->hasNative($p)) {
            $st = $this->installNative($p);
            if ($st !== null) {
                $failed = $st;
            }
        }
        if ($failed !== null && !$provisional) {
            $p->status = 'inactive';
            if ($p->reason === null || strncmp($p->reason, 'native_build_missing', 20) !== 0) {
                $p->reason = 'target_' . $failed;
            }
        }
    }

    /**
     * Gate::evaluate() as engine-internal work: marker lookups (Composer
     * findFile, file reads, reflection) must not dispatch to patch handlers.
     */
    private function evalGate($when, $env, array $opts)
    {
        $this->depth++;
        try {
            return Gate::evaluate($when, $env, $opts);
        } finally {
            $this->depth--;
        }
    }

    private function ensureCompiled(Patch $p)
    {
        if ($p->handlers || empty($p->def['probes'])) {
            return true;
        }
        $hasPhp = false;
        foreach ($p->def['probes'] as $probe) {
            $hasPhp = $hasPhp || (isset($probe['handler']) && is_string($probe['handler']));
        }
        if (!$hasPhp) {
            return true;
        }
        // engine-internal work: the compiler's own calls (is_dir/mkdir/is_file/require) must not
        // dispatch to patch handlers, which would compile this patch again from inside its compile
        $this->depth++;
        try {
            $c = Compiler::compile($p->def);
        } finally {
            $this->depth--;
        }
        if ($c['error'] !== null) {
            $p->status = 'inactive';
            $p->reason = $c['error'];
            error_log('[vp] ' . $p->id . ': ' . $c['error']);
            return false;
        }
        $p->handlers = $c['handlers'];
        return true;
    }

    /**
     * Register handler ($p, $idx) in list $L and make sure hook $H dispatches
     * to $L. Returns the target status.
     */
    private function attach(Patch $p, $H, $L, $idx, $phase)
    {
        if (!isset($this->lists[$L])) {
            $this->lists[$L] = array('pre' => array(), 'post' => array());
        }
        $this->lists[$L][$phase][] = array($p->id, $idx);
        $st = $this->ensureHook($H, $L);
        $this->hooks[$H]['patches'][$p->id] = true;
        return $st;
    }

    private function ensureHook($H, $L)
    {
        if (!isset($this->hooks[$H])) {
            $this->hooks[$H] = array('kind' => null, 'name' => $H, 'lists' => array(), 'pre' => null, 'post' => null,
                'id' => null, 'status' => null, 'patches' => array());
            $this->installHook($H);
        }
        $this->hooks[$H]['lists'][$L] = true;
        $this->hooks[$H]['pre'] = null; // merged lists are rebuilt lazily
        $this->hooks[$H]['post'] = null;
        return $this->hooks[$H]['status'];
    }

    private function installHook($H)
    {
        $engine = $this;
        if (Targets::isInternal($H)) {
            $this->hooks[$H]['kind'] = Call::KIND_INTERNAL;
            if (!function_exists(self::NS . 'wrap_internal')) {
                $this->hooks[$H]['status'] = 'failed:no_c_support';
                return;
            }
            $ok = \DDTrace\VirtualPatches\wrap_internal($H, static function ($args, $self, $callOriginal) use ($engine, $H) {
                return $engine->vpInternal($H, $args, $self, $callOriginal);
            });
            $this->hooks[$H]['status'] = $ok ? 'hooked' : 'failed:wrap_internal';
            return;
        }
        $this->hooks[$H]['kind'] = Call::KIND_USER;
        // A hook on a trait method does not reach copies that already ran (their cached observer
        // state is not refreshed); a temporary hook on each existing copy, installed first and
        // removed right after, refreshes it. See DEVIATIONS.md.
        $nudges = array();
        $parts = Targets::split($H);
        if ($parts[0] !== null && trait_exists($parts[0], false)) {
            foreach (get_declared_classes() as $c) {
                if (Targets::isTraitCopy($c, $parts[0], $parts[1])) {
                    $nudges[] = \DDTrace\install_hook($c . '::' . $parts[1], static function () {
                    });
                }
            }
        }
        $this->hooks[$H]['id'] = \DDTrace\install_hook($H, static function ($h) use ($engine, $H) {
            $engine->vpUserPre($H, $h);
        }, static function ($h) use ($engine, $H) {
            $engine->vpUserPost($H, $h);
        });
        foreach ($nudges as $id) {
            \DDTrace\remove_hook($id);
        }
        $this->hooks[$H]['status'] = Targets::userStatus($H);
    }

    private function attachEngine(Patch $p, array $s, $idx)
    {
        $H = 'engine:' . $s['point'] . ($s['arg'] === null ? '' : ':' . strtolower($s['arg']));
        if (!isset($this->lists[$H])) {
            $this->lists[$H] = array('pre' => array(), 'post' => array());
        }
        if (!in_array(array($p->id, $idx), $this->lists[$H]['pre'], true)) { // already there from bootEarly()
            $this->lists[$H]['pre'][] = array($p->id, $idx);
        }
        if (!isset($this->hooks[$H])) {
            $this->hooks[$H] = array('kind' => Call::KIND_ENGINE, 'name' => $H, 'lists' => array($H => true), 'pre' => null,
                'post' => null, 'id' => null, 'status' => null, 'patches' => array(), 'point' => $s['point'], 'arg' => $s['arg']);
            if (!function_exists(self::NS . 'engine_hook')) {
                $this->hooks[$H]['status'] = 'failed:no_c_support';
            } else {
                $engine = $this;
                $ok = \DDTrace\VirtualPatches\engine_hook($s['point'], $s['arg'], static function ($args) use ($engine, $H) {
                    return $engine->vpEngineHook($H, $args);
                });
                $this->hooks[$H]['status'] = $ok ? 'hooked' : 'failed:engine_hook';
            }
        }
        $this->hooks[$H]['pre'] = null;
        $this->hooks[$H]['patches'][$p->id] = true;
        return $this->hooks[$H]['status'];
    }

    private function hasNative(Patch $p)
    {
        foreach ($p->def['probes'] as $probe) {
            if (isset($probe['handler']) && is_array($probe['handler'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Load the patch's native library (build for this platform) and install
     * its native probes (`got` targets, native-only engine points). Returns
     * null on success (targets hooked or pending), else the failed status.
     *
     * @param Patch $p
     * @return string|null
     */
    public function installNative(Patch $p)
    {
        $failed = null;
        foreach ($p->def['probes'] as $idx => $probe) {
            if (!isset($probe['handler']) || !is_array($probe['handler'])) {
                continue;
            }
            $key = isset($probe['target']['got'])
                ? 'got:' . Targets::gotSymbolLabel($probe['target']['got']['symbol'])
                : 'php_engine:' . (is_string($probe['target']['php_engine']) ? $probe['target']['php_engine'] : json_encode($probe['target']['php_engine']));
            $modules = null;
            $st = $this->installNativeProbe($p, $probe, $idx, $modules);
            $p->targets[$key] = $st;
            if (is_array($modules)) {
                $p->targetModules[$key] = $modules;
            }
            if ($failed === null && strncmp($st, 'failed', 6) === 0) {
                $failed = $st;
            }
        }
        $this->syncNative($p, $failed === null ? $p->status : 'inactive');
        return $failed;
    }

    /**
     * Native probes follow the patch state: in effect only while the patch is
     * active (pending, provisional and inactive patches: passed through, see
     * native_set_active); a dropped patch's native probes are removed.
     *
     * @param Patch $p
     * @param string|null $status default: $p->status
     */
    private function syncNative(Patch $p, $status = null)
    {
        if (!$p->nativeLoaded) {
            return;
        }
        $status = $status === null ? $p->status : $status;
        if ($status === 'dropped') {
            if (function_exists(self::NS . 'native_remove')) {
                \DDTrace\VirtualPatches\native_remove($p->id);
            }
            $p->nativeLoaded = false;
        } elseif (function_exists(self::NS . 'native_set_active')) {
            \DDTrace\VirtualPatches\native_set_active($p->id, $status === 'active');
        }
    }

    /**
     * @param int $idx the probe's index in the patch (what the native handler passes to original())
     * @param array|null $modules got targets: the loaded listed modules patched / skipped
     */
    private function installNativeProbe(Patch $p, array $probe, $idx, &$modules)
    {
        if (!function_exists(self::NS . 'native_install') || !function_exists(self::NS . 'native_load')) {
            return 'failed:no_c_support';
        }
        if (!$p->nativeLoaded) {
            $builds = isset($p->def['native']['builds']) && is_array($p->def['native']['builds']) ? $p->def['native']['builds'] : array();
            $b = Targets::selectBuild($builds);
            if ($b === null) {
                $p->reason = 'native_build_missing';
                return 'failed:native_build_missing';
            }
            $so = base64_decode($b['so'], true);
            if (!is_string($so) || !\DDTrace\VirtualPatches\native_load($p->id, $so, (string) $b['sha256'])) {
                return 'failed:native_load';
            }
            $p->nativeLoaded = true;
            if (function_exists(self::NS . 'native_set_mode')) {
                \DDTrace\VirtualPatches\native_set_mode($p->id, $this->modeOf($p) === 'enforce');
            }
            if (function_exists(self::NS . 'native_set_params')) {
                \DDTrace\VirtualPatches\native_set_params($p->id, $p->params);
            }
            if (!$this->reportSinkSet && function_exists(self::NS . 'native_set_report_sink')) {
                $engine = $this;
                \DDTrace\VirtualPatches\native_set_report_sink(static function ($id, $level, $kv) use ($engine) {
                    $engine->vpNativeReport($id, $level, $kv);
                });
                $this->reportSinkSet = true;
            }
        }
        $phase = isset($probe['phase']) ? (string) $probe['phase'] : 'pre';
        $r = (string) \DDTrace\VirtualPatches\native_install($p->id, $probe['handler']['native'], $probe['target'], $phase, (int) $idx, $modules);
        if ($r === 'installed') {
            return 'hooked';
        }
        if ($r === 'pending' || strncmp($r, 'failed', 6) === 0) {
            return $r;
        }
        return 'failed:' . $r;
    }

    /**
     * @internal report from a native handler; level 'action': an action record of a native
     * handler (kv: type block|modify|setIni|discard_stream, name (setIni), applied '0'|'1',
     * terminating '0'|'1'), which feeds the report outcome as a PHP handler's actions do
     */
    public function vpNativeReport($id, $level, $kv)
    {
        if (!isset($this->patches[$id])) {
            return;
        }
        $p = $this->patches[$id];
        if ($level === 'action') {
            $type = isset($kv['type']) ? (string) $kv['type'] : 'setIni';
            $entry = array(
                'type' => $type, 'phase' => 'native',
                'target' => 'native:' . ($type === 'setIni' ? 'set_ini' : $type) . (isset($kv['name']) ? ':' . $kv['name'] : ''),
                'patch_id' => $id, 'applied' => isset($kv['applied']) && $kv['applied'] === '1',
                'terminating' => isset($kv['terminating']) && $kv['terminating'] === '1',
            );
            $this->actionLog[] = $entry;
            if ($this->requestPhase() === 'active') {
                $p->actions[] = $entry;
            }
            return;
        }
        $p->report($level, is_array($kv) ? $kv : array());
    }

    // ===== hierarchy forms ====================================================

    private function watch($L, array $s, Patch $p)
    {
        if (!isset($this->watchers[$L])) {
            $interface = interface_exists($s['class'], false);
            $abstract = $interface;
            if (!$interface && Targets::classLoaded($s['class']) && method_exists($s['class'], $s['method'])) {
                $rm = new \ReflectionMethod($s['class'], $s['method']);
                $abstract = $rm->isAbstract();
            }
            $this->watchers[$L] = array('form' => $s['form'], 'class' => $s['class'], 'method' => $s['method'],
                'interface' => $interface, 'abstract' => $abstract, 'swept' => 0, 'members' => array(),
                'patches' => array(), 'known' => Targets::classLoaded($s['class']));
        }
        $this->watchers[$L]['patches'][$p->id] = true;
        foreach ($this->watchers[$L]['members'] as $m => $st) {
            $p->targets[$m] = $st;
        }
        $this->ensureSweepHook();
    }

    private function ensureSweepHook()
    {
        if (!$this->sweepHooked) {
            $this->sweepHooked = true;
            $engine = $this;
            \DDTrace\install_hook('Composer\\Autoload\\ClassLoader::loadClass', null, static function () use ($engine) {
                $engine->sweep();
            });
        }
    }

    /**
     * Find classes declared since the last sweep that are members of a
     * hierarchy form, hook those the base hook does not already reach, and
     * refresh pending target statuses. Called after each Composer autoload,
     * at installation, and by tests.
     */
    public function sweep()
    {
        $classes = null;
        foreach ($this->watchers as $L => $w) {
            if (!$w['known'] && Targets::classLoaded($w['class'])) { // base declared after installation
                $interface = interface_exists($w['class'], false);
                $abstract = $interface;
                if (!$interface && method_exists($w['class'], $w['method'])) {
                    $rm = new \ReflectionMethod($w['class'], $w['method']);
                    $abstract = $rm->isAbstract();
                }
                $this->watchers[$L]['interface'] = $w['interface'] = $interface;
                $this->watchers[$L]['abstract'] = $w['abstract'] = $abstract;
                $this->watchers[$L]['known'] = $w['known'] = true;
            }
            if (!$w['known']) {
                continue; // members can only be declared after the base
            }
            if ($classes === null) {
                $classes = get_declared_classes();
            }
            $n = count($classes);
            if ($w['swept'] >= $n) {
                continue;
            }
            for ($i = $w['swept']; $i < $n; $i++) {
                $kind = Targets::memberKind($w, $classes[$i]);
                if ($kind === null) {
                    continue;
                }
                $name = $classes[$i] . '::' . $w['method'];
                $st = 'hooked';
                if ($kind === 'own') {
                    $st = $this->ensureHook($name, $L);
                }
                $this->watchers[$L]['members'][$name] = $st;
                foreach ($w['patches'] as $id => $_) {
                    $this->patches[$id]->targets[$name] = $st;
                }
            }
            $this->watchers[$L]['swept'] = $n;
        }
        $this->refreshPending();
        $this->decideClassLoad();
    }

    private function refreshPending()
    {
        foreach ($this->hooks as $H => $hook) {
            if ($hook['status'] === 'pending' && $hook['kind'] === Call::KIND_USER) {
                $st = Targets::userStatus($H);
                if ($st !== 'pending') {
                    $this->setHookStatus($H, $st);
                }
            }
        }
    }

    private function setHookStatus($H, $st)
    {
        $this->hooks[$H]['status'] = $st;
        foreach ($this->hooks[$H]['patches'] as $id => $_) {
            $p = $this->patches[$id];
            foreach ($p->targets as $t => $old) {
                if ($old === 'pending' && ($t === $H || substr($t, -strlen($H) - 1) === ':' . $H)) {
                    $p->targets[$t] = $st;
                }
            }
            if (strncmp($st, 'failed', 6) === 0 && $p->failLater === null
                && ($p->status === 'active' || $p->status === 'pending')
            ) {
                // no request runs half a patch: inactive from the end of this request
                $p->failLater = 'target_' . $st . ':' . $H;
                error_log('[vp] ' . $id . ': target ' . $H . ' ' . $st . '; patch inactive at the end of the request');
            }
        }
    }

    // ===== removal ============================================================

    private function uninstallPatch(Patch $p)
    {
        if (!$p->installed) {
            return;
        }
        $p->installed = false;
        foreach ($this->lists as $L => $list) {
            foreach (array('pre', 'post') as $ph) {
                foreach ($list[$ph] as $k => $e) {
                    if ($e[0] === $p->id) {
                        unset($this->lists[$L][$ph][$k]);
                    }
                }
                $this->lists[$L][$ph] = array_values($this->lists[$L][$ph]);
            }
        }
        foreach ($this->watchers as $L => $w) {
            unset($this->watchers[$L]['patches'][$p->id]);
        }
        foreach ($this->hooks as $H => $hook) {
            unset($this->hooks[$H]['patches'][$p->id]);
            $this->hooks[$H]['pre'] = $this->hooks[$H]['post'] = null;
            $empty = true;
            foreach ($hook['lists'] as $L => $_) {
                if (!empty($this->lists[$L]['pre']) || !empty($this->lists[$L]['post'])) {
                    $empty = false;
                }
            }
            if ($empty) {
                $this->removeHook($H);
            }
        }
        if ($p->nativeLoaded && function_exists(self::NS . 'native_remove')) {
            \DDTrace\VirtualPatches\native_remove($p->id);
            $p->nativeLoaded = false;
        }
        $p->targets = array();
        $p->targetModules = array();
    }

    private function removeHook($H)
    {
        $hook = $this->hooks[$H];
        if ($hook['kind'] === Call::KIND_USER && $hook['id']) {
            \DDTrace\remove_hook($hook['id']);
        } elseif ($hook['kind'] === Call::KIND_INTERNAL && $hook['status'] === 'hooked'
            && function_exists(self::NS . 'unwrap_internal')
        ) {
            \DDTrace\VirtualPatches\unwrap_internal($H);
        }
        // engine hooks: the C side has no per-point removal; the callback passes through
        if ($hook['kind'] !== Call::KIND_ENGINE) {
            unset($this->hooks[$H]);
        }
    }

    private function uninstallAll()
    {
        foreach ($this->patches as $p) {
            $this->uninstallPatch($p);
        }
        foreach (array_keys($this->hooks) as $H) {
            if (isset($this->hooks[$H])) {
                $this->removeHook($H);
            }
        }
        if (function_exists(self::NS . 'engine_unhook_all')) {
            \DDTrace\VirtualPatches\engine_unhook_all();
        }
        $this->hooks = array();
        $this->lists = array();
        $this->watchers = array();
    }

    // ===== dispatch ===========================================================

    /** @internal install_hook begin callback */
    public function vpUserPre($H, $h)
    {
        if ($this->depth > 0 || !isset($this->hooks[$H])) {
            $h->data = false;
            return;
        }
        if ($this->hooks[$H]['status'] === 'pending') {
            $this->setHookStatus($H, 'hooked');
        }
        $pre = $this->merged($H, 'pre');
        if (!$this->anyRunnable($pre) && !$this->anyRunnable($this->merged($H, 'post'))) {
            $h->data = false;
            return;
        }
        $call = $this->userCall($H, $h);
        $h->data = $call;
        $this->runHandlers($call, $pre, 'pre');
        if ($call->terminated || $call->aborted) {
            $h->disableJitInlining();
            $h->suppressCall();
        } elseif ($call->argsChanged) {
            $h->overrideArguments($call->vpEffectiveArgs());
        }
    }

    /** @internal install_hook end callback */
    public function vpUserPost($H, $h)
    {
        $call = $h->data;
        if ($call === false || !isset($this->hooks[$H])) {
            return;
        }
        if (!($call instanceof Call)) { // no begin callback for this call (hook joined a running call)
            if ($this->depth > 0 || !$this->anyRunnable($this->merged($H, 'post'))) {
                return;
            }
            $call = $this->userCall($H, $h);
        }
        $origEx = isset($h->exception) ? $h->exception : null;
        if (!$call->terminated && !$call->aborted) {
            $call->vpSetOutcome(isset($h->returned) ? $h->returned : null, $origEx);
        }
        if (!$call->aborted) {
            $this->runHandlers($call, $this->merged($H, 'post'), 'post');
        }
        if ($call->terminated || $call->aborted || $call->outcomeChanged) {
            $ex = $call->vpException();
            if ($ex !== null) {
                $h->overrideException($ex);
            } else {
                if ($origEx !== null) {
                    $h->overrideException(null);
                }
                $h->overrideReturnValue($call->vpRet());
            }
        }
    }

    private function userCall($H, $h)
    {
        $instance = isset($h->instance) ? $h->instance : null;
        $parts = Targets::split($H);
        if ($parts[0] !== null && $instance !== null) {
            $fn = array(get_class($instance), $parts[1]);
        } else {
            $fn = $parts;
        }
        // copy element by element: HookData::$args is built with a non-power-of-two table size, and
        // growing a copy of it trips a zend_hash assertion on debug builds (PHP 8.3)
        $args = array();
        if (is_array($h->args)) {
            foreach ($h->args as $v) {
                $args[] = $v;
            }
        }
        return new Call($H, Call::KIND_USER, $args, $instance, $fn, $h);
    }

    /** @internal wrap_internal wrapper */
    public function vpInternal($H, $args, $self, $callOriginal)
    {
        if ($this->depth > 0 || !isset($this->hooks[$H])
            || (!$this->anyRunnable($this->merged($H, 'pre')) && !$this->anyRunnable($this->merged($H, 'post')))
        ) {
            return $callOriginal($args);
        }
        $parts = Targets::split($H);
        $call = new Call($H, Call::KIND_INTERNAL, $args, $self, $parts);
        $this->runHandlers($call, $this->merged($H, 'pre'), 'pre');
        if (!$call->terminated && !$call->aborted) {
            $ret = null;
            $ex = null;
            try {
                $ret = $callOriginal($call->argsChanged ? $call->vpEffectiveArgs() : $args);
            } catch (\Exception $e) {
                $ex = $e;
            } catch (\Throwable $e) {
                $ex = $e;
            }
            $call->vpSetOutcome($ret, $ex);
        }
        if (!$call->aborted) {
            $this->runHandlers($call, $this->merged($H, 'post'), 'post');
        }
        if ($call->vpException() !== null) {
            throw $call->vpException();
        }
        return $call->vpRet();
    }

    /**
     * @internal engine_hook callback: true = reject; an array = replacement
     * arguments (applied setArg, enforce), see engineArgTypes()
     */
    public function vpEngineHook($H, $args)
    {
        if ($this->depth > 0 || !isset($this->hooks[$H]) || !$this->anyRunnable($this->merged($H, 'pre'))) {
            return false;
        }
        $call = new Call($H, Call::KIND_ENGINE, is_array($args) ? $args : array());
        $call->engineArgTypes = self::engineArgTypes($this->hooks[$H]['point']);
        $this->runHandlers($call, $this->merged($H, 'pre'), 'pre');
        if ($call->terminated || $call->aborted) {
            if ($call->vpException() !== null) {
                throw $call->vpException();
            }
            return true;
        }
        return $call->argsChanged ? $call->vpEffectiveArgs() : false;
    }

    /** @var array|null point => replaceable argument types (null: not supported), from engine_hook_caps() */
    private static $engineArgTypes = null;

    /**
     * Replaceable arguments of an engine hook point (index => gettype()),
     * or null when this build of the C engine_hook cannot replace them
     * (older builds have no engine_hook_caps() and only reject).
     *
     * @param string $point
     * @return array|null
     */
    private static function engineArgTypes($point)
    {
        if (self::$engineArgTypes === null) {
            self::$engineArgTypes = array();
            $caps = function_exists(self::NS . 'engine_hook_caps') ? \DDTrace\VirtualPatches\engine_hook_caps() : array();
            $types = array(
                'stream_open' => array(0 => 'string', 1 => 'string', 2 => 'integer'),
                'compile_file' => array(0 => 'string'),
            );
            if (isset($caps['set_args']) && is_array($caps['set_args'])) {
                foreach ($caps['set_args'] as $p) {
                    if (isset($types[$p])) {
                        self::$engineArgTypes[$p] = $types[$p];
                    }
                }
            }
        }
        return isset(self::$engineArgTypes[$point]) ? self::$engineArgTypes[$point] : null;
    }

    private function merged($H, $phase)
    {
        if ($this->hooks[$H][$phase] === null) {
            $all = array();
            foreach ($this->hooks[$H]['lists'] as $L => $_) {
                if (isset($this->lists[$L])) {
                    foreach ($this->lists[$L][$phase] as $e) {
                        $all[] = $e;
                    }
                }
            }
            $desc = $phase === 'post';
            usort($all, static function ($a, $b) use ($desc) {
                $c = strcmp($a[0], $b[0]);
                if ($c !== 0) {
                    return $desc ? -$c : $c;
                }
                return $a[1] - $b[1];
            });
            $this->hooks[$H][$phase] = $all;
        }
        return $this->hooks[$H][$phase];
    }

    private function anyRunnable(array $entries)
    {
        foreach ($entries as $e) {
            $p = $this->patches[$e[0]];
            if (!$p->disabled && ($p->status === 'active' || $p->status === 'pending' || $p->status === 'unloaded')) {
                return true;
            }
        }
        return false;
    }

    private function runHandlers(Call $call, array $entries, $phase)
    {
        foreach ($entries as $e) {
            if ($call->aborted || ($phase === 'pre' && $call->terminated)) {
                break;
            }
            $p = $this->patches[$e[0]];
            if (!$this->runnable($p)) {
                continue;
            }
            $this->invoke($p, $e[1], $call, $phase);
        }
    }

    /**
     * Whether the patch's handlers may run now; decides a pending gate
     * (decideAtHit()) and evaluates the gates on the first hit when they were
     * never evaluated (no Composer).
     */
    private function runnable(Patch $p)
    {
        if ($p->disabled) {
            return false;
        }
        if ($p->status === 'unloaded') {
            if ($this->gatesEvaluated || $this->requestPhase() !== 'active') {
                return false; // only hits in an active request decide
            }
            $this->pushPhase('starting');
            $this->evaluateGates();
            $this->installProbes();
            $this->popPhase();
        }
        if ($p->status === 'active') {
            return $this->ensureCompiled($p) && $p->status === 'active';
        }
        if ($p->status !== 'pending' || $this->requestPhase() !== 'active') {
            return false; // pending: only hits in an active request check anchors and decide
        }
        return $this->decideAtHit($p);
    }

    /**
     * In-request probe hit of a pending patch: phase 'anchor' with the
     * cached anchor results (anchors that held stay held); when all anchors
     * hold the after_anchor markers are evaluated and the decision cached.
     * Patches with after_anchor markers but no anchor decide on the first
     * hit; patches pending on class_load markers only are decided as soon
     * as the class is loaded.
     */
    private function decideAtHit(Patch $p)
    {
        $env = $this->env !== null ? $this->env : Env::fromRuntime();
        $r = $this->evalGate($p->def['applies_when'], $env, array('phase' => 'anchor', 'anchor_state' => $p->anchorState));
        foreach ($r['anchor_results'] as $id => $ok) {
            if ($ok) {
                $p->anchorState[$id] = true;
            }
        }
        $p->gate = $r;
        if ($r['result'] === true) {
            $p->status = 'active';
            $p->reason = null;
            $ok = $this->ensureCompiled($p) && $p->status === 'active';
            $this->syncNative($p);
            return $ok;
        }
        if ($r['result'] === false) {
            $p->status = 'dropped';
            $p->reason = 'gate_false_at_anchor';
            $this->syncNative($p);
        } else {
            $p->reason = self::pendingReason($r);
        }
        return false;
    }

    /**
     * class_load markers: after an autoload sweep, re-evaluate pending
     * patches (phase 'packages'); a decided result is final until the
     * package set changes.
     */
    private function decideClassLoad()
    {
        if ($this->env === null) {
            return;
        }
        foreach ($this->patches as $p) {
            if ($p->status !== 'pending') {
                continue;
            }
            $r = $this->evalGate($p->def['applies_when'], $this->env, array('phase' => 'packages'));
            if ($r['result'] === true) {
                $p->gate = $r;
                $p->status = 'active';
                $p->reason = null;
                $this->syncNative($p);
            } elseif ($r['result'] === false) {
                $p->gate = $r;
                $p->status = 'dropped';
                $p->reason = 'gate_false_at_class_load';
                $this->syncNative($p);
            }
        }
    }

    private function invoke(Patch $p, $idx, Call $call, $phase)
    {
        if (!isset($p->handlers[$idx])) {
            return;
        }
        $fn = $p->handlers[$idx];
        $enforce = $this->modeOf($p) === 'enforce';
        $p->calls++;
        $this->depth++;
        $none = $this->requestPhase() === 'none';
        $savedState = $p->state;
        if ($none) {
            $p->state = array(); // no request: a fresh map per invocation
        }
        $entries = array();
        try {
            $call->vpBegin($p, $enforce, $phase);
            $id = $p->id;
            set_error_handler(static function ($no, $str, $file = '', $line = 0) use ($id) {
                error_log("[vp] $id: handler PHP error $no: $str at $file:$line");
                return true;
            });
            $err = null;
            try {
                $fn($call, $p);
            } catch (\Exception $e) {
                $err = $e;
            } catch (\Throwable $e) {
                $err = $e;
            }
            restore_error_handler();
            $actions = $call->vpEnd();
            if ($err === null) {
                foreach ($call->vpApply($p, $enforce, $actions, $this) as $entry) {
                    $entries[] = $entry;
                    $this->actionLog[] = $entry;
                    if ($this->requestPhase() === 'active') {
                        $p->actions[] = $entry;
                    }
                }
            } else {
                $this->vpHandlerError($p, $call->target, $err, $phase . ' handler');
            }
        } finally {
            $this->depth--;
            if ($none) {
                $p->state = $savedState;
            }
            $queue = $this->telemetryQueue;
            $this->telemetryQueue = array();
            foreach ($queue as $t) {
                $this->writeTelemetry($t[0], $t[1], $t[2], $t[3], $entries);
            }
        }
    }

    /** @internal fail open: log, count, disable the patch for the request after MAX_HANDLER_ERRORS */
    public function vpHandlerError(Patch $p, $target, $e, $what)
    {
        $p->errors++;
        error_log(sprintf('[vp] %s: %s error on %s: %s: %s at %s:%d', $p->id, $what, $target, get_class($e),
            $e->getMessage(), $e->getFile(), $e->getLine()));
        if ($p->errors >= self::MAX_HANDLER_ERRORS && !$p->disabled) {
            $p->disabled = true;
            error_log('[vp] ' . $p->id . ': disabled for the rest of the request after ' . $p->errors . ' handler errors');
        }
    }

    // ===== modes ==============================================================

    /**
     * Override the mode of one patch, or of all patches ($id null). Pass
     * $mode null to clear the override.
     *
     * @param string|null $mode monitor|enforce|null
     * @param string|null $id
     */
    public function setMode($mode, $id = null)
    {
        if ($mode !== null && $mode !== 'monitor' && $mode !== 'enforce') {
            throw new \InvalidArgumentException('mode must be monitor or enforce');
        }
        $key = $id === null ? '*' : (string) $id;
        if ($mode === null) {
            unset($this->modeOverride[$key]);
        } else {
            $this->modeOverride[$key] = $mode;
        }
        if (function_exists(self::NS . 'native_set_mode')) {
            foreach ($this->patches as $p) {
                if ($p->nativeLoaded && ($id === null || $p->id === $id)) {
                    \DDTrace\VirtualPatches\native_set_mode($p->id, $this->modeOf($p) === 'enforce');
                }
            }
        }
    }

    /**
     * Effective mode: setMode() per patch, setMode() global,
     * DD_VIRTUAL_PATCHES_MODE_<id>, DD_VIRTUAL_PATCHES_MODE, the patch's mode.
     *
     * @param Patch $p
     * @return string
     */
    public function modeOf(Patch $p)
    {
        if (isset($this->modeOverride[$p->id])) {
            return $this->modeOverride[$p->id];
        }
        if (isset($this->modeOverride['*'])) {
            return $this->modeOverride['*'];
        }
        if ($p->envMode === null) {
            $m = getenv('DD_VIRTUAL_PATCHES_MODE_' . str_replace('-', '_', $p->id));
            if ($m === false) {
                $m = getenv('DD_VIRTUAL_PATCHES_MODE_' . strtoupper(str_replace('-', '_', $p->id)));
            }
            $p->envMode = ($m === 'monitor' || $m === 'enforce') ? $m : '';
        }
        if ($p->envMode !== '') {
            return $p->envMode;
        }
        if ($this->envMode !== null) {
            return $this->envMode;
        }
        return isset($p->def['mode']) && $p->def['mode'] === 'enforce' ? 'enforce' : 'monitor';
    }

    // ===== reports and request lifecycle ========================================

    private function registerShutdown()
    {
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(array($this, 'vpShutdown'));
        }
    }

    /** @internal shutdown function: the request ends; the phase stays 'ending' */
    public function vpShutdown()
    {
        $this->endRequest(true);
    }

    // ===== request phase ========================================================

    /**
     * The request phase handlers see ($patch->requestPhase()): none | starting
     * | active | ending. Prototype mapping (no appsec): 'starting' while the
     * engine boots and evaluates the package list, 'active' while the script
     * runs (the CLI counts as a request), 'ending' from the shutdown
     * function (and during an endRequest() flush) on; 'none' only when forced
     * with setRequestPhase() (the engine never runs between requests: it is
     * loaded per request).
     *
     * @return string
     */
    public function requestPhase()
    {
        if ($this->phaseOverride !== null) {
            return $this->phaseOverride;
        }
        return $this->phaseStack ? end($this->phaseStack) : $this->phaseBase;
    }

    /** @return string phase of the engine instance (active when none exists) */
    public static function currentPhase()
    {
        return self::$instance === null ? 'active' : self::$instance->requestPhase();
    }

    /**
     * Tests: force the request phase (null: back to the computed one).
     *
     * @param string|null $phase
     */
    public function setRequestPhase($phase)
    {
        if ($phase !== null && !isset(self::$PHASES[$phase])) {
            throw new \InvalidArgumentException('phase must be none, starting, active or ending');
        }
        $this->phaseOverride = $phase;
        $this->notifyPhase();
    }

    /** @internal */
    public function pushPhase($phase)
    {
        $this->phaseStack[] = $phase;
        $this->notifyPhase();
    }

    /** @internal */
    public function popPhase()
    {
        array_pop($this->phaseStack);
        $this->notifyPhase();
    }

    private function setPhaseBase($phase)
    {
        $this->phaseBase = $phase;
        $this->notifyPhase();
    }

    private function notifyPhase()
    {
        $ph = $this->requestPhase();
        if ($ph !== $this->phaseNotified) {
            $this->phaseNotified = $ph;
            if (function_exists(self::NS . 'native_set_phase')) {
                \DDTrace\VirtualPatches\native_set_phase(self::$PHASES[$ph]);
            }
        }
    }

    /**
     * @internal report() outside the active phase: telemetry (a JSONL record
     * with `phase`, no span tag, not merged into the request's event). Raised
     * inside a handler, it is written when the handler completes, with the
     * outcome of that invocation's actions.
     */
    public function vpTelemetry(Patch $p, $level, array $details, $phase)
    {
        if ($this->depth > 0) {
            $this->telemetryQueue[] = array($p, $level, $details, $phase);
            return;
        }
        $this->writeTelemetry($p, $level, $details, $phase, array());
    }

    private function writeTelemetry(Patch $p, $level, array $details, $phase, array $actions)
    {
        $rec = Report::telemetry($p, $level, $details, $actions, $this->modeOf($p), $phase, $this->requestId);
        $this->telemetry[] = $rec;
        Report::emit(array($rec), $this->reportFile, false);
    }

    /** @return array telemetry records written in this process (tests) */
    public function telemetry()
    {
        return $this->telemetry;
    }

    /**
     * Report records of this request so far (not yet flushed).
     *
     * @return array
     */
    public function reports()
    {
        $out = array();
        foreach ($this->patches as $p) {
            if ($p->report !== null) {
                $out[] = Report::build($p, $this->modeOf($p), $this->requestId);
            }
        }
        return $out;
    }

    /** @return array records flushed by the last endRequest() */
    public function lastFlushed()
    {
        return $this->lastFlushed;
    }

    /** @return array every action of this request: type, phase, target, patch_id, applied, terminating */
    public function actionLog()
    {
        return $this->actionLog;
    }

    /**
     * End of request: write reports (JSONL + root span tags), then reset the
     * per-request state ($patch->state, report slots, action logs, handler
     * error counts) and apply deferred deactivations.
     *
     * @return array the flushed records
     */
    public function endRequest($final = false)
    {
        // reports queued by native handlers in this request (e.g. a GOT handler reached from
        // plain PHP code) reach vpNativeReport() now, before the flush
        if (function_exists(self::NS . 'native_drain')) {
            \DDTrace\VirtualPatches\native_drain();
        }
        $this->setPhaseBase('ending');
        $records = $this->reports();
        Report::emit($records, $this->reportFile);
        $this->lastFlushed = $records;
        foreach ($this->patches as $p) {
            $p->state = array();
            $p->report = null;
            $p->actions = array();
            $p->errors = 0;
            $p->disabled = false;
            if ($p->failLater !== null) {
                $p->status = 'inactive';
                $p->reason = $p->failLater;
                $p->failLater = null;
            }
        }
        $this->actionLog = array();
        RequestInputs::reset();
        $this->requestId = self::newRequestId();
        if (!$final) {
            // setIni of this simulated request ends with it (a real request: the C deactivate hook
            // lifts the pins and the engine restores the values, after every module's RSHUTDOWN)
            if (function_exists(self::NS . 'ini_restore_all')) {
                \DDTrace\VirtualPatches\ini_restore_all();
            }
            $this->setPhaseBase('active'); // manual call (tests, harness): the next simulated request starts
        }
        return $records;
    }

    // ===== introspection ========================================================

    /**
     * @param string $id
     * @return array|null array('state','reason','targets','target_modules','gate','mode','errors','disabled')
     *   target_modules: got target => array('patched' => [...], 'skipped' => ['<module> (no_slot)'])
     */
    public function patchState($id)
    {
        if (!isset($this->patches[$id])) {
            return null;
        }
        $p = $this->patches[$id];
        return array(
            'state' => $p->status,
            'reason' => $p->reason,
            'targets' => $p->targets,
            'target_modules' => $p->targetModules,
            'gate' => $p->gate,
            'mode' => $this->modeOf($p),
            'errors' => $p->errors,
            'disabled' => $p->disabled,
        );
    }

    /** Alias of patchState() (DESIGN.md name). */
    public function patchStatus($id)
    {
        return $this->patchState($id);
    }

    /**
     * @param string $id
     * @return int handler invocations of the patch (process lifetime)
     */
    public function callCount($id)
    {
        return isset($this->patches[$id]) ? $this->patches[$id]->calls : 0;
    }

    /** @return Patch|null */
    public function patch($id)
    {
        return isset($this->patches[$id]) ? $this->patches[$id] : null;
    }

    /** @return string[] loaded patch ids */
    public function patchIds()
    {
        return array_keys($this->patches);
    }

    /** @return string */
    public function requestId()
    {
        return $this->requestId;
    }

    private static function newRequestId()
    {
        if (function_exists('random_bytes')) {
            try {
                return bin2hex(random_bytes(8));
            } catch (\Exception $e) {
            }
        }
        return uniqid('', true);
    }
}
