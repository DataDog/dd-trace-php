--TEST--
v0.4 native span_links and legacy events JSON carry typed floats and objects as property maps
--SKIPIF--
<?php
if (strncasecmp(PHP_OS, "WIN", 3) == 0) die('skip: the in-process sender is not available on Windows');
if (PHP_VERSION_ID < 70100) die('skip: serialize_precision=-1 requires PHP 7.1');
include __DIR__ . '/../includes/skipif_no_dev_env.inc';
// Clear before seeding, not in FILE: /clear-dumped-data also deletes the /info seed.
@file_get_contents("http://request-replayer/clear-dumped-data", false, stream_context_create(['http' => [
    'header' => "X-Datadog-Test-Session-Token: span_link_event_attributes_v04_wire",
]]));
// Pre-seed a non-v1 /info without span_events so the in-process sender downgrades to v0.4 with JSON events.
$ctx = stream_context_create(['http' => [
    'method' => 'PUT',
    'header' => ["Content-Type: application/json", "X-Datadog-Test-Session-Token: span_link_event_attributes_v04_wire"],
    'content' => json_encode(["endpoints" => ["/v0.4/traces", "/v0.6/stats", "/v0.7/config"], "client_drop_p0s" => false, "version" => "7.66.0"]),
]]);
if (@file_get_contents("http://request-replayer/set-agent-info", false, $ctx) === false) {
    die("skip: request-replayer not reachable");
}
?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_AGENT_FLUSH_INTERVAL=333
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_INSTRUMENTATION_TELEMETRY_ENABLED=0
DD_TRACE_SIDECAR_TRACE_SENDER=0
--INI--
datadog.trace.agent_test_session_token=span_link_event_attributes_v04_wire
serialize_precision=-1
--FILE--
<?php
include __DIR__ . '/../includes/request_replayer.inc';
$rr = new RequestReplayer();
dd_trace_internal_fn('await_agent_info');

class Pub { public $a = 1; protected $prot = 'p'; private $priv = 'x'; }

$floats = [1e20, 1e-5, 0.1, 1.5, 1e17, 123456789012345678.0, -0.0, 3.0];
$s = \DDTrace\start_span();
$s->name = "root";
$link = new \DDTrace\SpanLink();
$link->traceId = str_repeat('0', 31) . '1';
$link->spanId = str_repeat('0', 15) . '2';
$link->attributes = ['floats' => $floats];
$s->links[] = $link;
$s->events[] = new \DDTrace\SpanEvent('evt', ['f' => 1e20, 'floats' => $floats, 'obj' => new Pub, 'nested' => ['k' => [1e-5]]], 1);
\DDTrace\close_span();
dd_trace_internal_fn("synchronous_flush");

$req = $rr->waitForRequest(function ($r) { return strpos($r["uri"], "traces") !== false; });
$span = json_decode($req["body"], true)[0][0];
$meta = $span["meta"];
// Native links carry nested values as a JSON string, events as raw JSON: both decode to the floats.
var_dump(!isset($meta["_dd.span_links"]) && json_decode($span["span_links"][0]["attributes"]["floats"], true) == $floats);
$attrs = json_decode($meta["events"], true)[0]["attributes"];
var_dump($attrs["floats"] == $floats, $attrs["f"] == 1e20);
var_dump($attrs["obj"], $attrs["nested"]);
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
array(1) {
  ["a"]=>
  int(1)
}
array(1) {
  ["k"]=>
  array(1) {
    [0]=>
    float(1.0E-5)
  }
}
