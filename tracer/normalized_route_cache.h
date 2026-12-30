#ifndef DDTRACE_NORMALIZED_ROUTE_CACHE_H
#define DDTRACE_NORMALIZED_ROUTE_CACHE_H

#include <php.h>

#include "components-rs/shm_generational_cache.h"

/* A string -> string map for computed normalized routes (see
 * src/DDTrace/Util/RouteNormalizer.php, the output of normalizeElements and
 * its callers). It lives as long as the process and is shared through
 * MAP_SHARED|MAP_ANONYMOUS with every FPM pool worker and ZTS thread the
 * master forks after MINIT; Windows has no fork, so there the mapping is
 * private to the process. Entries are never invalidated by the tracer, only
 * evicted by the approximate-LRU generational policy of
 * shm_generational_cache when an arena reaches
 * DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY or fills its record area.
 *
 * Only values that are fully determined by their key may be stored here (no
 * per-request derived data), and each caller prefixes its keys with an
 * integration tag so that two integrations cannot collide on the same key.
 * Integrations that cache intermediate route data (Symfony route generator
 * entries, WordPress rule-safety flags) use tracer/routing_cache instead:
 * that cache is process-local and the exposed types are simpler. */

/* Rotation target entries per arena. There are three arenas; lookups probe
 * the current and the previous one, so the reachable budget is at most
 * 2 * DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY entries at any time. */
#define DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY 500

/* Stored key size. Fixed, not a maximum: the PHP-visible key may be any
 * length but is hashed to 8 bytes with FNV-1a 64 before being passed to
 * shm_generational_cache, so every record reserves exactly 8 bytes for the
 * key. With ~500 reachable entries at a time the birthday bound for a 64-bit
 * hash collision is around 10^-14, small enough that two integration keys
 * colliding (which would serve one route's cached normalization for the
 * other) is treated as impossible for cache-correctness purposes. Must match
 * sizeof(uint64_t) in normalized_route_cache.c. */
#define DDTRACE_NORMALIZED_ROUTE_CACHE_KEY_SIZE 8

/* Longest value accepted by normalized_route_cache_set. Values above this are
 * silently not stored. Normalized routes well over 4 KiB are extreme. */
#define DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE 4096

/* Record bytes per arena. A record takes 24 bytes (header, lengths and the
 * 8-byte key) plus the value padded to 8 bytes. Normalized routes are short:
 * Laravel and Laminas store a route pattern and Symfony a path plus its
 * normalization, typically 64-160 B records; Symfony entries that also carry
 * the route's matcher regex reach ~480 B. Budgeting 512 B per entry fits
 * DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY of the largest of these in an
 * arena, so occupancy, not record space, drives rotation. Larger values (up
 * to DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE) are still stored; they
 * only make the arena rotate sooner. Replacing a key's entry also takes record
 * space but adds no occupancy, which is why normalized_route_cache_set skips
 * a value the key already holds: workers setting the same keys at once would
 * otherwise fill the area with copies. The shm_generational_cache default,
 * room for a max-size value in every bucket (1024 * 4120 B, ~4 MiB per arena,
 * ~12 MiB for the mapping), is zeroed at creation and so resident in every
 * process from MINIT on, although the cache never uses more than this
 * budget. */
#define DDTRACE_NORMALIZED_ROUTE_CACHE_RECORD_AREA_SIZE (DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY * 512)

/* Bytes a participant claims at once from an arena's record area. Every
 * record is at least 24 B, so 8 (the minimum) makes each insert claim exactly
 * its own record. The default chunk, five max-size records (20600 B), leaves a
 * mostly unused tail per inserting worker: a dozen workers inserting once
 * would exhaust the record area above. Inserts only happen on misses, so the
 * shared reservation update that batching avoids costs nothing here. */
#define DDTRACE_NORMALIZED_ROUTE_CACHE_RESERVATION_CHUNK_SIZE 8

/* Process-wide init (before fork) and teardown. */
bool ddtrace_normalized_route_cache_minit(void);
void ddtrace_normalized_route_cache_mshutdown(void);

/* Per-thread handle lifecycle. The participant is registered lazily on the
 * first normalized_route_cache_get/set call on this thread, so ginit only
 * zeroes the field; gshutdown releases the slot if one was taken. */
void ddtrace_normalized_route_cache_ginit(struct ddog_sgc_Participant **participant);
void ddtrace_normalized_route_cache_gshutdown(struct ddog_sgc_Participant **participant);

PHP_FUNCTION(DDTrace_normalized_route_cache_get);
PHP_FUNCTION(DDTrace_normalized_route_cache_set);

#endif /* DDTRACE_NORMALIZED_ROUTE_CACHE_H */
