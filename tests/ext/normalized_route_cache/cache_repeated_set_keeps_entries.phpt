--TEST--
DDTrace\normalized_route_cache_set of a value the key already holds writes nothing
--DESCRIPTION--
Workers that miss the same route at once each set the same value. Every insert
takes new record space, even when it only replaces the key's entry, so if
those sets were written they would fill the record area
(DDTRACE_NORMALIZED_ROUTE_CACHE_RECORD_AREA_SIZE) and force rotations that
evict other entries. A thousand sets of the same max-size value would rotate
past every arena many times; skipped, they leave the entry stored before them
reachable.
--FILE--
<?php

const MAX_VALUE = 4096;

DDTrace\normalized_route_cache_set('repeat:earlier', 'earlier-value');

$value = str_repeat('r', MAX_VALUE);
for ($i = 0; $i < 1000; $i++) {
    DDTrace\normalized_route_cache_set('repeat:hot', $value);
}

var_dump(DDTrace\normalized_route_cache_get('repeat:earlier'));
var_dump(DDTrace\normalized_route_cache_get('repeat:hot') === $value);

?>
--EXPECT--
string(13) "earlier-value"
bool(true)
