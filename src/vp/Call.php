<?php

namespace DDTrace\VirtualPatches;

/**
 * Terminating exception raised at the call site by block()/respond() in
 * enforce mode (PATCH_MODEL.md "Handler API"). There is no appsec in the
 * prototype: the exception stands in for appsec's blocking response.
 */
class BlockedException extends \Exception
{
    /** @var string */
    public $patchId;
    /** @var int */
    public $status;
    /** @var array */
    public $headers;
    /** @var string */
    public $body;

    public function __construct($patchId, $status = 403, $headers = array(), $body = '')
    {
        parent::__construct('Request blocked by virtual patch ' . $patchId);
        $this->patchId = (string) $patchId;
        $this->status = (int) $status;
        $this->headers = is_array($headers) ? $headers : array();
        $this->body = (string) $body;
    }
}

/**
 * The `$call` object handed to handlers. One instance per intercepted call,
 * shared by every patch's pre and post handlers on that call.
 *
 * Action semantics (PATCH_MODEL.md "Handler API", "Modes and capabilities"):
 * actions are collected while a handler runs and applied by the engine in
 * order when it returns without error (Call::applyActions()); in monitor they
 * are recorded with applied=false and never change anything. A terminating
 * action does not end the handler: it is queued like the others; at
 * application the first terminating action wins and every later action of
 * the same handler is recorded as not applied.
 */
final class Call
{
    const KIND_USER = 'user';
    const KIND_INTERNAL = 'internal';
    const KIND_ENGINE = 'engine';

    /** @var string target as hooked (function, Class::method, engine:<point>) */
    public $target;
    /** @var string user|internal|engine */
    public $kind;
    /** @var string pre|post */
    public $phase = 'pre';

    /** @var bool an applied reject/throw in pre: body skipped, remaining pre handlers skipped */
    public $terminated = false;
    /** @var bool an applied block/respond: nothing else runs */
    public $aborted = false;
    /** @var bool an applied terminating action in post (first one wins) */
    public $postTerminated = false;
    /** @var bool effective arguments differ from what the callee would see */
    public $argsChanged = false;
    /** @var bool return value / exception replaced in post */
    public $outcomeChanged = false;
    /** @var bool the outcome (ret/exception) is known (post phase or pre termination) */
    public $hasOutcome = false;
    /** @var bool the original call threw (post) */
    public $origThrew = false;
    /** @var array patch id => true: that patch's pre requested a terminating action */
    public $termRequested = array();
    /**
     * @var array|null engine hook point: replaceable argument index => PHP
     * type (gettype()) when the C engine_hook can hand replacements to the
     * intercepted operation; null = setArg not supported at this point
     */
    public $engineArgTypes = null;

    /** @var array effective arguments (after applied setArg) */
    private $args;
    /** @var int number of passed arguments */
    private $passed;
    /** @var object|null */
    private $instance;
    /** @var mixed */
    private $ret = null;
    /** @var \Throwable|null */
    private $exception = null;
    /** @var object|null \DDTrace\HookData of a user hook, for argRef() */
    private $hook;
    /** @var array arguments as handed by C (internal/engine), elements may be references */
    private $rawArgs;
    /** @var array|null array(class|null, function) for default lookup */
    private $fn;
    /** @var array|null cached defaults: index => array(bool available, value) */
    private $defaults = null;

    /** @var array|null per-handler context */
    private $cur = null;

    /** @var array function key => defaults (process cache) */
    private static $defaultsCache = array();

    /**
     * @param string      $target
     * @param string      $kind
     * @param array       $args
     * @param object|null $instance
     * @param array|null  $fn array(class|null, name) used to find parameter defaults
     * @param object|null $hook
     */
    public function __construct($target, $kind, array $args, $instance = null, $fn = null, $hook = null)
    {
        $this->target = $target;
        $this->kind = $kind;
        $this->args = array_values($args);
        $this->rawArgs = $args;
        $this->passed = count($args);
        $this->instance = is_object($instance) ? $instance : null;
        $this->fn = $fn;
        $this->hook = $hook;
    }

    // ----- inspection -----------------------------------------------------

    /**
     * Argument at 0-based position $i; the default of an omitted optional
     * parameter when it can be determined, else null. In enforce, sees this
     * handler's own setArg().
     *
     * @param int $i
     * @return mixed
     */
    public function arg($i)
    {
        $i = (int) $i;
        if ($this->cur !== null && $this->cur['enforce'] && array_key_exists($i, $this->cur['args'])) {
            return $this->cur['args'][$i];
        }
        if (array_key_exists($i, $this->args)) {
            return $this->args[$i];
        }
        $d = $this->defaultOf($i);
        return $d[0] ? $d[1] : null;
    }

    /** @return array all arguments, including determinable defaults */
    public function args()
    {
        $out = $this->args;
        $n = count($out);
        while (true) {
            $d = $this->defaultOf($n);
            if (!$d[0]) {
                break;
            }
            $out[$n] = $d[1];
            $n++;
        }
        if ($this->cur !== null && $this->cur['enforce']) {
            foreach ($this->cur['args'] as $i => $v) {
                $out[$i] = $v;
            }
            ksort($out);
        }
        return $out;
    }

    /**
     * @param int $i
     * @return bool whether argument $i was passed (not defaulted)
     */
    public function argPassed($i)
    {
        return (int) $i < $this->passed;
    }

    /** @return object|null receiver; null for functions and static methods */
    public function this()
    {
        return $this->instance;
    }

    /** @return mixed return value (post) */
    public function ret()
    {
        if ($this->cur !== null && $this->cur['enforce'] && $this->cur['ret'] !== null) {
            return $this->cur['ret'][0];
        }
        return $this->ret;
    }

    /** @return \Throwable|null exception (post) */
    public function exception()
    {
        if ($this->cur !== null && $this->cur['enforce']) {
            if ($this->cur['exc'] !== null) {
                return $this->cur['exc'][0];
            }
            if ($this->cur['ret'] !== null) {
                return null;
            }
        }
        return $this->exception;
    }

    /** @return bool this patch's pre handler requested a terminating action on this call */
    public function terminationRequested()
    {
        return $this->cur !== null && isset($this->termRequested[$this->cur['patch']->id]);
    }

    /**
     * Reference to the caller's variable of a by-reference parameter (only
     * meaningful inside modify()).
     *
     * @param int $i
     * @return mixed
     */
    public function &argRef($i)
    {
        $i = (int) $i;
        if ($this->hook !== null) {
            $ref = &$this->hook->args[$i];
            return $ref;
        }
        $ref = &$this->rawArgs[$i];
        return $ref;
    }

    // ----- actions --------------------------------------------------------

    /**
     * @param string|\Throwable $classOrEx
     * @param string|null       $msg
     */
    public function throw($classOrEx, $msg = null)
    {
        $this->terminating('throw', array('ex' => $classOrEx, 'msg' => $msg));
    }

    public function block()
    {
        $this->terminating('block', array());
    }

    /**
     * @param int    $status
     * @param array  $headers
     * @param string $body
     */
    public function respond($status, $headers = array(), $body = '')
    {
        $this->terminating('respond', array('status' => $status, 'headers' => $headers, 'body' => $body));
    }

    /** @param callable $fn its result is the call's result (enforce only) */
    public function reject($fn)
    {
        $this->terminating('reject', array('fn' => $fn));
    }

    /**
     * @param int   $i
     * @param mixed $v
     */
    public function setArg($i, $v)
    {
        $this->record('setArg', array('i' => (int) $i, 'v' => $v));
        if ($this->cur['enforce']) {
            $this->cur['args'][(int) $i] = $v;
        }
    }

    /** @param mixed $v */
    public function setReturn($v)
    {
        $this->record('setReturn', array('v' => $v));
        if ($this->cur['enforce']) {
            $this->cur['ret'] = array($v);
            $this->cur['exc'] = null;
        }
    }

    /** @param \Throwable|null $e */
    public function setException($e)
    {
        $this->record('setException', array('e' => $e));
        if ($this->cur['enforce']) {
            $this->cur['exc'] = array($e);
            $this->cur['ret'] = null;
        }
    }

    /**
     * Set an INI entry for the rest of the current request (restored at request end), including
     * entries not changeable at runtime (PERDIR / SYSTEM). With $pin, later changes by the
     * application (ini_set, ini_alter, ini_restore, set_include_path, ...) are refused for the
     * rest of the request. Queued: applied in enforce when the handler completes (C
     * ini_set_internal); recorded with applied=false in monitor or when the entry could not be
     * set (unknown entry, value refused by the entry's own validation).
     *
     * @param string $name
     * @param string $value
     * @param bool   $pin
     */
    public function setIni($name, $value, $pin = false)
    {
        $this->record('setIni', array('name' => (string) $name, 'value' => self::iniString($value), 'pin' => (bool) $pin));
    }

    /**
     * @param callable $fn   runs when the handler completes, in enforce only
     * @param string   $desc
     */
    public function modify($fn, $desc = '')
    {
        $this->record('modify', array('fn' => $fn, 'desc' => (string) $desc));
    }

    // ----- engine side (not part of the handler API) -----------------------

    /**
     * @internal
     * @param Patch  $patch
     * @param bool   $enforce
     * @param string $phase
     */
    public function vpBegin(Patch $patch, $enforce, $phase)
    {
        $this->phase = $phase;
        $this->cur = array(
            'patch' => $patch, 'enforce' => (bool) $enforce, 'actions' => array(),
            'args' => array(), 'ret' => null, 'exc' => null,
        );
    }

    /**
     * @internal
     * @return array the actions recorded by the handler that just ran
     */
    public function vpEnd()
    {
        $actions = $this->cur === null ? array() : $this->cur['actions'];
        $this->cur = null;
        return $actions;
    }

    /** @internal set the real outcome (post phase) */
    public function vpSetOutcome($ret, $exception)
    {
        $this->ret = $ret;
        $this->exception = $exception;
        $this->origThrew = $exception !== null;
        $this->hasOutcome = true;
    }

    /**
     * install_hook cannot turn a thrown exception into a return value: the
     * caller's result is never written (tracer limitation, see DEVIATIONS.md).
     */
    private function cannotRecover()
    {
        return $this->kind === self::KIND_USER && $this->phase === 'post' && $this->origThrew;
    }

    /** @internal @return array effective arguments, defaults filled up to the highest set index */
    public function vpEffectiveArgs()
    {
        return $this->args;
    }

    /** @internal @return mixed */
    public function vpRet()
    {
        return $this->ret;
    }

    /** @internal @return \Throwable|null */
    public function vpException()
    {
        return $this->exception;
    }

    /**
     * @internal Apply a completed handler's actions (enforce) or mark them
     * not applied (monitor). Returns the action log entries.
     *
     * @param Patch  $patch
     * @param bool   $enforce
     * @param array  $actions
     * @param Engine $engine
     * @return array
     */
    public function vpApply(Patch $patch, $enforce, array $actions, Engine $engine)
    {
        $log = array();
        $stopped = false;
        foreach ($actions as $a) {
            $applied = false;
            $note = null;
            if ($enforce && $stopped) {
                $note = 'after a terminating action of the same handler';
            } elseif ($enforce) {
                list($applied, $note) = $this->applyOne($a, $patch, $engine);
            }
            if ($a['terminating']) {
                $stopped = true;
            }
            $entry = array(
                'type' => $a['type'], 'phase' => $this->phase, 'target' => $this->target,
                'patch_id' => $patch->id, 'applied' => $applied, 'terminating' => $a['terminating'],
            );
            if (isset($a['desc']) && $a['desc'] !== '') {
                $entry['desc'] = $a['desc'];
            }
            if ($a['type'] === 'setIni') {
                $entry['ini'] = $a['name'];
            }
            if ($note !== null) {
                $entry['note'] = $note;
            }
            $log[] = $entry;
        }
        return $log;
    }

    private function applyOne(array $a, Patch $patch, Engine $engine)
    {
        $pre = $this->phase === 'pre';
        if ($a['terminating'] && ($this->aborted || ($pre && $this->terminated) || (!$pre && $this->postTerminated))) {
            return array(false, 'another patch terminated the call first');
        }
        switch ($a['type']) {
            case 'setArg':
                if (!$pre) {
                    return array(false, 'setArg in post');
                }
                $i = $a['i'];
                if ($this->kind === self::KIND_ENGINE) {
                    if ($this->engineArgTypes === null) {
                        return array(false, 'setArg not supported at this engine hook point');
                    }
                    // the C hook ignores other positions / types (C strings: no NUL byte)
                    if (!isset($this->engineArgTypes[$i]) || gettype($a['v']) !== $this->engineArgTypes[$i]
                        || (is_string($a['v']) && strpos($a['v'], "\0") !== false)) {
                        return array(false, 'setArg: argument ' . $i . ' cannot take this value at this engine hook point');
                    }
                }
                for ($k = count($this->args); $k < $i; $k++) {
                    $d = $this->defaultOf($k);
                    $this->args[$k] = $d[1];
                }
                $this->args[$i] = $a['v'];
                $this->argsChanged = true;
                return array(true, null);
            case 'setReturn':
                if ($pre) {
                    return array(false, 'setReturn in pre (use reject)');
                }
                if ($this->cannotRecover()) {
                    return array(false, 'cannot replace an exception by a return value (install_hook limitation)');
                }
                $this->ret = $a['v'];
                $this->exception = null;
                $this->outcomeChanged = true;
                return array(true, null);
            case 'setException':
                if ($pre) {
                    return array(false, 'setException in pre (use reject)');
                }
                if ($a['e'] !== null && !($a['e'] instanceof \Throwable)) {
                    return array(false, 'not a Throwable');
                }
                if ($a['e'] === null && $this->cannotRecover()) {
                    return array(false, 'cannot clear an exception (install_hook limitation)');
                }
                $this->exception = $a['e'];
                $this->outcomeChanged = true;
                return array(true, null);
            case 'setIni':
                if (!function_exists(Engine::NS . 'ini_set_internal')) {
                    return array(false, 'setIni: ini_set_internal not available');
                }
                if (!\DDTrace\VirtualPatches\ini_set_internal($a['name'], $a['value'], $a['pin'])) {
                    return array(false, 'setIni: ' . $a['name'] . ' could not be set');
                }
                return array(true, null);
            case 'modify':
                try {
                    call_user_func($a['fn']);
                } catch (\Exception $e) {
                    $engine->vpHandlerError($patch, $this->target, $e, 'modify fn');
                    return array(false, 'modify fn threw ' . get_class($e));
                } catch (\Throwable $e) {
                    $engine->vpHandlerError($patch, $this->target, $e, 'modify fn');
                    return array(false, 'modify fn threw ' . get_class($e));
                }
                return array(true, null);
            case 'reject':
                $ret = null;
                $ex = null;
                try {
                    $ret = call_user_func($a['fn']);
                } catch (\Exception $e) {
                    $ex = $e;
                } catch (\Throwable $e) {
                    $ex = $e;
                }
                if ($ex === null && $this->cannotRecover()) {
                    return array(false, 'cannot replace an exception by a return value (install_hook limitation)');
                }
                $this->terminate($ret, $ex);
                return array(true, null);
            case 'throw':
                $this->terminate(null, self::makeException($a['ex'], $a['msg']));
                return array(true, null);
            case 'block':
            case 'respond':
                $status = $a['type'] === 'respond' ? (int) $a['status'] : 403;
                $headers = $a['type'] === 'respond' && is_array($a['headers']) ? $a['headers'] : array();
                $body = $a['type'] === 'respond' ? (string) $a['body'] : '';
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    http_response_code($status);
                    foreach ($headers as $k => $v) {
                        header(is_int($k) ? (string) $v : $k . ': ' . $v);
                    }
                }
                $this->terminate(null, new BlockedException($patch->id, $status, $headers, $body));
                $this->aborted = true;
                return array(true, null);
        }
        return array(false, 'unknown action');
    }

    private function terminate($ret, $ex)
    {
        $this->ret = $ret;
        $this->exception = $ex;
        $this->hasOutcome = true;
        if ($this->phase === 'pre') {
            $this->terminated = true;
        } else {
            $this->postTerminated = true;
            $this->outcomeChanged = true;
        }
    }

    /** INI value as ini_set() takes it: bools as "1" / "0", null as "" */
    private static function iniString($v)
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        return $v === null ? '' : (string) $v;
    }

    private static function makeException($classOrEx, $msg)
    {
        if ($classOrEx instanceof \Throwable) {
            return $classOrEx;
        }
        $msg = $msg === null ? '' : (string) $msg;
        $class = is_string($classOrEx) ? ltrim($classOrEx, '\\') : '';
        try {
            if ($class !== '' && class_exists($class) && is_subclass_of($class, 'Throwable')) {
                return new $class($msg);
            }
        } catch (\Exception $e) {
        } catch (\Throwable $e) {
        }
        error_log('[vp] throw(): cannot instantiate ' . var_export($classOrEx, true) . ', using RuntimeException');
        return new \RuntimeException($msg);
    }

    private function record($type, array $data)
    {
        if ($this->cur === null) {
            throw new \LogicException('call actions can only be taken inside a handler');
        }
        $data['type'] = $type;
        $data['terminating'] = false;
        $this->cur['actions'][] = $data;
    }

    private function terminating($type, array $data)
    {
        if ($this->cur === null) {
            throw new \LogicException('call actions can only be taken inside a handler');
        }
        if (($type === 'block' || $type === 'respond') && ($ph = Engine::currentPhase()) !== 'active') {
            // needs a request: a handler error (logged, counted, none of the handler's actions apply)
            throw new \LogicException("$type() rejected outside a request (request phase: $ph)");
        }
        $data['type'] = $type;
        $data['terminating'] = true;
        $this->cur['actions'][] = $data;
        if ($this->phase === 'pre') {
            $this->termRequested[$this->cur['patch']->id] = true;
        }
    }

    /**
     * Default of parameter $i of the called function: array(available, value).
     */
    private function defaultOf($i)
    {
        if ($this->fn === null) {
            return array(false, null);
        }
        if ($this->defaults === null) {
            $key = strtolower(($this->fn[0] === null ? '' : $this->fn[0] . '::') . $this->fn[1]);
            if (!isset(self::$defaultsCache[$key])) {
                self::$defaultsCache[$key] = self::reflectDefaults($this->fn[0], $this->fn[1]);
            }
            $this->defaults = self::$defaultsCache[$key];
        }
        return isset($this->defaults[$i]) ? $this->defaults[$i] : array(false, null);
    }

    private static function reflectDefaults($class, $name)
    {
        $out = array();
        try {
            $r = $class === null ? new \ReflectionFunction($name) : new \ReflectionMethod($class, $name);
            foreach ($r->getParameters() as $p) {
                $avail = false;
                $value = null;
                try {
                    if ($p->isDefaultValueAvailable()) {
                        $value = $p->getDefaultValue();
                        $avail = true;
                    } elseif ($p->isOptional() && !$p->isVariadic() && $p->allowsNull()) {
                        $avail = true; // internal functions without reflectable defaults (PHP 7): null
                    }
                } catch (\Exception $e) {
                } catch (\Throwable $e) {
                }
                $out[$p->getPosition()] = array($avail, $value);
            }
        } catch (\Exception $e) {
        } catch (\Throwable $e) {
        }
        return $out;
    }
}
