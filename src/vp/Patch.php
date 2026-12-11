<?php

namespace DDTrace\VirtualPatches;

/**
 * The `$patch` object handed to handlers (report(), fromRequest(), state,
 * params) plus the engine's bookkeeping for one loaded patch.
 *
 * Status (engine view, PATCH_MODEL.md / DESIGN.md): unloaded (gate not
 * evaluated yet) | dropped (gate false) | active | pending (gate undecided)
 * | inactive (failed target, unsupported element, compile error, missing
 * native build, too many handler errors).
 */
final class Patch
{
    // ----- handler API --------------------------------------------------

    /** @var string */
    public $id;
    /** @var array per-request state map, mutable by handlers */
    public $state = array();
    /** @var array declared params (bundle defaults, overridden by DD_VIRTUAL_PATCHES_PARAMS) */
    public $params = array();

    // ----- engine bookkeeping ------------------------------------------

    /** @var array the bundle patch object */
    public $def;
    /** @var string */
    public $status = 'unloaded';
    /** @var string|null */
    public $reason = null;
    /** @var array target => hooked|pending|failed:<why> */
    public $targets = array();
    /** @var array got target => array('patched' => [modules], 'skipped' => ['<module> (no_slot)']) */
    public $targetModules = array();
    /** @var array|null last Gate result */
    public $gate = null;
    /** @var array probe index => Closure */
    public $handlers = array();
    /** @var int handler errors in this request */
    public $errors = 0;
    /** @var bool disabled for the rest of the request (handler errors) */
    public $disabled = false;
    /** @var string|null a target failed after activation: inactive at the end of the request */
    public $failLater = null;
    /** @var array|null this request's report slot: array(level, details) */
    public $report = null;
    /** @var array this request's action log entries */
    public $actions = array();
    /** @var int handler invocations (process lifetime) */
    public $calls = 0;
    /** @var array anchor id => true: probe_hit_anchor markers already satisfied (reset with the package set) */
    public $anchorState = array();
    /** @var bool probes installed */
    public $installed = false;
    /** @var string|null cached DD_VIRTUAL_PATCHES_MODE_<id> ('' when unset) */
    public $envMode = null;
    /** @var bool native library loaded */
    public $nativeLoaded = false;

    private static $LEVELS = array('anomaly' => 1, 'attack' => 2);

    public function __construct(array $def)
    {
        $this->def = $def;
        $this->id = (string) $def['id'];
    }

    /**
     * Security event: one per patch per request; the highest level wins and
     * its (first) details are kept. Outside the active request phase the
     * report goes to telemetry instead (Engine::vpTelemetry()).
     *
     * @param string $level attack|anomaly
     * @param array  $details
     */
    public function report($level, $details = array())
    {
        if (!isset(self::$LEVELS[$level])) {
            error_log('[vp] ' . $this->id . ': report level ' . var_export($level, true) . ' treated as anomaly');
            $level = 'anomaly';
        }
        $phase = Engine::currentPhase();
        if ($phase !== 'active') {
            Engine::instance()->vpTelemetry($this, $level, Report::sanitize(is_array($details) ? $details : array('value' => $details)), $phase);
            return;
        }
        if ($this->report !== null && self::$LEVELS[$this->report[0]] >= self::$LEVELS[$level]) {
            return;
        }
        $this->report = array($level, Report::sanitize(is_array($details) ? $details : array('value' => $details)));
    }

    /**
     * True when some request input (min length 8) appears within $value
     * (string, scalar, or nested array of those).
     *
     * @param mixed $value
     * @return bool
     */
    public function fromRequest($value)
    {
        return Engine::currentPhase() === 'active' && RequestInputs::matches($value);
    }

    /**
     * none | starting | active | ending (see Engine::requestPhase()).
     *
     * @return string
     */
    public function requestPhase()
    {
        return Engine::currentPhase();
    }
}
