--TEST--
Exception replay captures lazy objects without initializing them
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
<?php if (PHP_VERSION_ID < 80400) die('skip: lazy objects require PHP 8.4'); ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_EXCEPTION_REPLAY_ENABLED=1
DD_EXCEPTION_REPLAY_CAPTURE_INTERVAL_SECONDS=1
DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS=5000
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/exception-replay_lazy_objects
--INI--
zend.exception_ignore_args=0
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

class Entity {
    public int $id;
    public string $name;
}

$initialized = [];
$reflector = new ReflectionClass(Entity::class);

$ghost = $reflector->newLazyGhost(function (Entity $entity) use (&$initialized) {
    $initialized[] = "ghost";
    $entity->name = "ghost";
});
$reflector->getProperty("id")->setRawValueWithoutLazyInitialization($ghost, 1);

$proxy = $reflector->newLazyProxy(function () use (&$initialized) {
    $initialized[] = "proxy";
    $entity = new Entity;
    $entity->id = 2;
    $entity->name = "proxy";
    return $entity;
});

$real = $reflector->newLazyProxy(function () {
    $entity = new Entity;
    $entity->id = 3;
    $entity->name = "real";
    return $entity;
});
$reflector->initializeLazyObject($real);

// A name of its own: the exception hash must differ from other tests', or the rate limiter can drop this capture.
function capture_lazy_objects(Entity $ghost, Entity $proxy, Entity $real) {
    throw new Exception("test");
}

try {
    capture_lazy_objects($ghost, $proxy, $real);
} catch (Exception $e) {
    $span = \DDTrace\start_span();
    $span->exception = $e;
    \DDTrace\close_span();
}

function ksort_recursive(&$value) {
    if (is_array($value)) {
        ksort($value);
        foreach ($value as &$inner) {
            ksort_recursive($inner);
        }
    }
}

$dlr = new DebuggerLogReplayer;
$log = $dlr->waitForDebuggerDataAndReplay();
foreach (json_decode($log["body"], true) as $entry) {
    $snapshot = $entry["debugger"]["snapshot"];
    if (($snapshot["probe"]["location"]["method"] ?? null) === "capture_lazy_objects") {
        $args = $snapshot["captures"]["return"]["arguments"];
        ksort_recursive($args);
        foreach ($args as $name => $arg) {
            echo "$name: ", json_encode($arg), "\n";
        }
    }
}

var_dump($initialized);
var_dump($reflector->isUninitializedLazyObject($ghost));
var_dump($reflector->isUninitializedLazyObject($proxy));

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECT--
ghost: {"fields":{"id":{"type":"int","value":"1"},"name":{"isNull":true,"type":"null"}},"type":"Entity"}
proxy: {"fields":{"id":{"isNull":true,"type":"null"},"name":{"isNull":true,"type":"null"}},"type":"Entity"}
real: {"fields":{"id":{"type":"int","value":"3"},"name":{"type":"string","value":"real"}},"type":"Entity"}
array(0) {
}
bool(true)
bool(true)
