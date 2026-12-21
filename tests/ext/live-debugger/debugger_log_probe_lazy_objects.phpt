--TEST--
Live debugger log probe expressions read lazy objects without initializing them
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
<?php if (PHP_VERSION_ID < 80400) die('skip: lazy objects require PHP 8.4'); ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_DYNAMIC_INSTRUMENTATION_ENABLED=1
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.1
DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS=5000
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/log_probe_lazy_objects
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

class Entity {
    public int $id;
    public string $name;
}

class BaseEntity {
    protected string $label = "base";
    protected string $unsetLabel;
}

class WideEntity extends BaseEntity {
    public string $label = "wide";
    public string $unsetLabel;
}

class PrivateBaseEntity {
    private string $tag = "parentTag";
}

class ShadowEntity extends PrivateBaseEntity {
    public string $tag = "childTag";
}

class Repository {
    function load(
        Entity $entity,
        Entity $proxy,
        Entity $real,
        Entity $plain,
        Entity $reset,
        Entity $resetInstance,
        Entity $reset2,
        WideEntity $wide,
        ShadowEntity $shadow,
        Entity $unsetLeft,
        Entity $unsetRight,
        string $key,
        array $listA,
        array $listB
    ) {
        return true;
    }
}

$initialized = [];
$reflector = new ReflectionClass(Entity::class);

$entity = $reflector->newLazyGhost(function (Entity $entity) use (&$initialized) {
    $initialized[] = "ghost";
    $entity->name = "ghost";
});
$reflector->getProperty("id")->setRawValueWithoutLazyInitialization($entity, 7);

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

$plain = new Entity;
$plain->id = 3;
$plain->name = "real";

// An initialized proxy whose real instance was reset to lazy since
$resetInstance = null;
$reset = $reflector->newLazyProxy(function () use (&$resetInstance) {
    $resetInstance = new Entity;
    $resetInstance->name = "reset";
    return $resetInstance;
});
$reflector->initializeLazyObject($reset);
$reflector->resetAsLazyGhost($resetInstance, function () use (&$initialized) {
    $initialized[] = "reset";
    throw new RuntimeException("initializer must not run");
});

// A second initialized proxy whose distinct real instance was also reset to lazy
$resetInstance2 = null;
$reset2 = $reflector->newLazyProxy(function () use (&$resetInstance2) {
    $resetInstance2 = new Entity;
    $resetInstance2->name = "reset2";
    return $resetInstance2;
});
$reflector->initializeLazyObject($reset2);
$reflector->resetAsLazyGhost($resetInstance2, function () use (&$initialized) {
    $initialized[] = "reset2";
    throw new RuntimeException("initializer must not run");
});

// An initialized proxy subclass that widens an inherited property's visibility
$wideReflector = new ReflectionClass(WideEntity::class);
$wide = $wideReflector->newLazyProxy(function () {
    return new BaseEntity;
});
$wideReflector->initializeLazyObject($wide);

// An initialized proxy subclass declaring a distinct public property with the same name as a parent private property
$shadowReflector = new ReflectionClass(ShadowEntity::class);
$shadow = $shadowReflector->newLazyProxy(function () {
    return new PrivateBaseEntity;
});
$shadowReflector->initializeLazyObject($shadow);

// Ordinary objects with an unset typed property on the left must not have their property table materialized
$unsetLeft = new Entity;
$unsetRight = new Entity;
$unsetRight->id = 1;
$unsetRight->name = "set";

await_probe_installation(function () {
    build_log_probe([
        "where" => ["typeName" => "Repository", "methodName" => "load"],
        "segments" => [
            ["str" => "entity="], ["json" => ["ref" => "entity"]],
            ["str" => " len="], ["json" => ["len" => ["ref" => "entity"]]],
            ["str" => " name="], ["json" => ["getmember" => [["ref" => "entity"], "name"]]],
            ["str" => " id="], ["json" => ["getmember" => [["ref" => "entity"], "id"]]],
            ["str" => " any="], ["json" => ["any" => [["ref" => "entity"], ["eq" => [["ref" => "@it"], 7]]]]],
            ["str" => " proxy="], ["json" => ["ref" => "proxy"]],
            ["str" => " proxy.id="], ["json" => ["getmember" => [["ref" => "proxy"], "id"]]],
            ["str" => " real="], ["json" => ["ref" => "real"]],
            ["str" => " real.name="], ["json" => ["getmember" => [["ref" => "real"], "name"]]],
            ["str" => " reset.name="], ["json" => ["getmember" => [["ref" => "reset"], "name"]]],
            ["str" => " wide.label="], ["json" => ["getmember" => [["ref" => "wide"], "label"]]],
            ["str" => " wide[key]="], ["json" => ["index" => [["ref" => "wide"], ["ref" => "key"]]]],
            ["str" => " wide.unset="], ["json" => ["getmember" => [["ref" => "wide"], "unsetLabel"]]],
            ["str" => " shadow.tag="], ["json" => ["getmember" => [["ref" => "shadow"], "tag"]]],
            ["str" => " same="], ["json" => ["eq" => [["ref" => "entity"], ["ref" => "entity"]]]],
            ["str" => " diff="], ["json" => ["eq" => [["ref" => "entity"], ["ref" => "proxy"]]]],
            ["str" => " realEq="], ["json" => ["eq" => [["ref" => "real"], ["ref" => "plain"]]]],
            ["str" => " resetEq="], ["json" => ["eq" => [["ref" => "reset"], ["ref" => "proxy"]]]],
            ["str" => " resetPairEq="], ["json" => ["eq" => [["ref" => "reset"], ["ref" => "reset2"]]]],
            ["str" => " resetSelfEq="], ["json" => ["eq" => [["ref" => "reset"], ["ref" => "resetInstance"]]]],
            ["str" => " unsetEq="], ["json" => ["eq" => [["ref" => "unsetLeft"], ["ref" => "unsetRight"]]]],
            ["str" => " listEq="], ["json" => ["eq" => [["ref" => "listA"], ["ref" => "listB"]]]],
        ],
    ]);

    \DDTrace\start_span(); // submit span data
});

var_dump((new Repository)->load($entity, $proxy, $real, $plain, $reset, $resetInstance, $reset2, $wide, $shadow, $unsetLeft, $unsetRight, "label", [$entity], [$proxy]));
var_dump($unsetLeft < $unsetRight);

$lines = [];
foreach (await_debugger_data(2)["snapshots"] as $logs) {
    foreach ($logs as $log) {
        $lines[] = $log["message"];
        foreach ($log["debugger"]["snapshot"]["evaluationErrors"] ?? [] as $error) {
            $lines[] = "error: {$error["expr"]}: {$error["message"]}";
        }
    }
}
sort($lines);
echo implode("\n", $lines), "\n";

var_dump($initialized);
var_dump($reflector->isUninitializedLazyObject($entity));
var_dump($reflector->isUninitializedLazyObject($proxy));
var_dump($reflector->isUninitializedLazyObject($resetInstance));
var_dump($reflector->isUninitializedLazyObject($resetInstance2));

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECT--
bool(true)
bool(false)
Evaluation errors for probe id 1
entity=(Entity){name: null, id: 7} len=1 name=UNDEFINED id=7 any=true proxy=(Entity){name: null, id: null} proxy.id=UNDEFINED real=(Entity){name: real, id: 3} real.name=real reset.name=UNDEFINED wide.label=base wide[key]=base wide.unset=UNDEFINED shadow.tag=UNDEFINED same=true diff=false realEq=true resetEq=false resetPairEq=false resetSelfEq=true unsetEq=false listEq=false
error: entity.name: Could not fetch property "name" on entity (evaluated to (Entity){name: null, id: 7})
error: proxy.id: Could not fetch property "id" on proxy (evaluated to (Entity){name: null, id: null})
error: reset.name: Could not fetch property "name" on reset (evaluated to (Entity){name: null, id: null})
error: shadow.tag: Could not fetch property "tag" on shadow (evaluated to (ShadowEntity){PrivateBaseEntity::tag: parentTag})
error: wide.unsetLabel: Could not fetch property "unsetLabel" on wide (evaluated to (WideEntity){unsetLabel: null, label: base})
array(0) {
}
bool(true)
bool(true)
bool(true)
bool(true)
