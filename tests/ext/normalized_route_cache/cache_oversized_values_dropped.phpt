--TEST--
DDTrace\normalized_route_cache silently drops values above the configured maximum; keys of any length round-trip
--DESCRIPTION--
shm_generational_cache returns VALUE_TOO_LARGE for inserts above the compile-time
value maximum. normalized_route_cache_set swallows that (best-effort cache: a
set never raises), and normalized_route_cache_get returns false (the entry is
not there). Sibling entries stored around the dropped one are unaffected.

Keys are hashed to 8 bytes (DDTRACE_NORMALIZED_ROUTE_CACHE_KEY_SIZE) before
reaching SGC, so a PHP-side key of any length is accepted; what SGC stores
is the hash, not the original key bytes. A key far above the old 2 KiB limit
must still round-trip.

The value maximum matches DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE in
tracer/normalized_route_cache.h.
--FILE--
<?php

const MAX_VALUE = 4096;

$long_php_key    = str_repeat('k', 16 * 1024); // far above the old 2 KiB key limit
$oversized_value = str_repeat('v', MAX_VALUE + 1);

// Insert and read a sentinel on either side of the oversized attempt, to
// pin that nothing adjacent is affected.
DDTrace\normalized_route_cache_set('oversize:before', 'ok-before');

DDTrace\normalized_route_cache_set('oversize:regular', $oversized_value);

DDTrace\normalized_route_cache_set('oversize:after', 'ok-after');

var_dump(DDTrace\normalized_route_cache_get('oversize:before'));
var_dump(DDTrace\normalized_route_cache_get('oversize:regular'));
var_dump(DDTrace\normalized_route_cache_get('oversize:after'));

// A value of exactly MAX_VALUE bytes is on the accepting side of the boundary
// and must round-trip.
$boundary_value = str_repeat('m', MAX_VALUE);
DDTrace\normalized_route_cache_set('oversize:boundary', $boundary_value);
var_dump(DDTrace\normalized_route_cache_get('oversize:boundary') === $boundary_value);

// A 16 KiB PHP-side key must round-trip: the stored key is the 8-byte hash.
DDTrace\normalized_route_cache_set($long_php_key, 'value-under-long-key');
var_dump(DDTrace\normalized_route_cache_get($long_php_key));

?>
--EXPECT--
string(9) "ok-before"
bool(false)
string(8) "ok-after"
bool(true)
string(20) "value-under-long-key"
