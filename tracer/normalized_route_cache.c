#include "normalized_route_cache.h"
#include "ddtrace.h"
#ifndef _WIN32
#include <stdatomic.h>
#include <unistd.h>
#else
#include <components/atomic_win32_polyfill.h>
#endif

ZEND_EXTERN_MODULE_GLOBALS(datadog);

/* Process-local handle for the shared mapping. ddog_sgc_cache_new installs the
 * mapping once in the master; every child inherits it along with this pointer. */
static struct ddog_sgc_Cache *ddtrace_normalized_route_cache = NULL;

/* Lifecycle, driven by participants instead of by PHP's MSHUTDOWN/GSHUTDOWN
 * ordering (which differs between the ZTS per-thread GSHUTDOWN path and the
 * main-thread one, and is easy to get wrong): count live participants, and
 * free the mapping only when the counter reaches zero after MSHUTDOWN has
 * flipped the flag. Whichever call -- the last gshutdown or MSHUTDOWN itself
 * when no participant is left -- is the one that frees. */
/* int64_t (not int) because the Windows polyfill maps atomic_fetch_add to
 * _InterlockedExchangeAdd64, which only accepts a 64-bit operand. */
static _Atomic(int64_t) ddtrace_normalized_route_cache_participants = 0;
static _Atomic(bool) ddtrace_normalized_route_cache_mshutdown_done = false;

/* FNV-1a 64. Stable across architectures and across pool workers (unlike
 * zend_string_hash_val, which is zend_ulong-wide and differs between 32-
 * and 64-bit builds). Weakness does not matter here: shm_generational_cache
 * uses the result both to pick a bucket and as the stored 8-byte key. */
static inline uint64_t ddtrace_normalized_route_cache_hash(const uint8_t *data, size_t len) {
    uint64_t h = 0xcbf29ce484222325ULL;
    for (size_t i = 0; i < len; i++) {
        h ^= data[i];
        h *= 0x100000001b3ULL;
    }
    return h;
}

static void ddtrace_normalized_route_cache_try_free(void) {
    if (!atomic_load(&ddtrace_normalized_route_cache_mshutdown_done)) {
        return;
    }
    if (atomic_load(&ddtrace_normalized_route_cache_participants) != 0) {
        return;
    }
    struct ddog_sgc_Cache *cache = ddtrace_normalized_route_cache;
    ddtrace_normalized_route_cache = NULL;
    if (cache) {
        ddog_sgc_cache_free(cache);
    }
}

static struct ddog_sgc_Participant *ddtrace_normalized_route_cache_participant(void) {
    if (!ddtrace_normalized_route_cache) {
        return NULL;
    }

    pid_t pid =
#ifdef _WIN32
        /* No fork; the participant is always valid for the life of the process. */
        1;
#else
        getpid();
#endif

    struct ddog_sgc_Participant **p = &DDTRACE_G(nrcache_participant);
    pid_t *recorded_pid = &DDTRACE_G(nrcache_participant_pid);

    if (*p) {
        if (*recorded_pid == pid) {
            return *p;
        }
        /* Inherited by pcntl_fork. The crate's unregister on an inherited
         * handle "only frees the handle" without touching the parent's slot,
         * and the child's participant count must not reflect the parent's,
         * so release without decrementing. Register below for the child's
         * own slot. */
        ddog_sgc_participant_unregister(*p);
        *p = NULL;
    }

    struct ddog_sgc_Participant *registered = NULL;
    if (ddog_sgc_participant_register(ddtrace_normalized_route_cache, &registered) != DDOG_SGC_STATUS_OK) {
        return NULL;
    }
    *p = registered;
    *recorded_pid = pid;
    atomic_fetch_add(&ddtrace_normalized_route_cache_participants, (int64_t)1);
    return registered;
}

bool ddtrace_normalized_route_cache_minit(void) {
    if (ddtrace_normalized_route_cache) {
        return true;
    }
    struct ddog_sgc_Config config = {
        /* One slot per thread or per pool worker that will touch the cache
         * from the master's descendants, sized for large FPM deployments
         * (several pools, each with hundreds of workers). SGC reaps dead
         * slots on a full registry, so idle live workers are the ceiling;
         * anything that overshoots stops registering and falls back to
         * "no cache" (every lookup misses, every insert is a no-op) --
         * never incorrect, just slower. */
        .participant_capacity = 1024,
        /* Power of two and a multiple of 8. 1024 buckets with a 70% rotation
         * target gives ~716 entries per arena at the default max_occupancy;
         * we lower max_occupancy below to keep the reachable budget close to
         * the previous per-process cache's 500. */
        .bucket_count = 1024,
        .max_key_size = DDTRACE_NORMALIZED_ROUTE_CACHE_KEY_SIZE,
        .max_value_size = DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE,
        .record_area_size = DDTRACE_NORMALIZED_ROUTE_CACHE_RECORD_AREA_SIZE,
        .max_occupancy = DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY,
        .reservation_chunk_size = DDTRACE_NORMALIZED_ROUTE_CACHE_RESERVATION_CHUNK_SIZE,
        .always_exact_occupancy = false,
    };
    struct ddog_sgc_Cache *cache = NULL;
    if (ddog_sgc_cache_new(&config, &cache) != DDOG_SGC_STATUS_OK) {
        return false;
    }
    ddtrace_normalized_route_cache = cache;
    atomic_store(&ddtrace_normalized_route_cache_participants, 0);
    atomic_store(&ddtrace_normalized_route_cache_mshutdown_done, false);
    return true;
}

void ddtrace_normalized_route_cache_mshutdown(void) {
    atomic_store(&ddtrace_normalized_route_cache_mshutdown_done, true);
    ddtrace_normalized_route_cache_try_free();
}

void ddtrace_normalized_route_cache_ginit(struct ddog_sgc_Participant **participant) {
    *participant = NULL;
}

void ddtrace_normalized_route_cache_gshutdown(struct ddog_sgc_Participant **participant) {
    if (*participant && ddtrace_normalized_route_cache) {
        /* The cache is still mapped. In a pcntl_fork child the handle is
         * inherited and unregister only frees the handle (the parent's slot
         * is left alone); in the registering thread it also releases the
         * slot, which is what we want. */
        ddog_sgc_participant_unregister(*participant);
        atomic_fetch_sub(&ddtrace_normalized_route_cache_participants, (int64_t)1);
    }
    *participant = NULL;
    ddtrace_normalized_route_cache_try_free();
}

/* Copies the value cached for `hash` into out_words, which holds
 * DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE bytes; false on a miss. The
 * 8 bytes of the hash are both the SGC `hash` (bucket pick) and the SGC `key`
 * (compared on hit). Pool workers are forks of the same binary on the same
 * CPU, so we can pass the native byte order; no explicit byte-swap. A hit
 * never exceeds the configured max value (CORRUPT otherwise), and every
 * non-OK status is treated as a miss. out_words is uint64_t to satisfy
 * ddog_sgc_lookup's 8-byte alignment. */
static bool ddtrace_normalized_route_cache_lookup(struct ddog_sgc_Participant *participant, uint64_t hash,
                                                  uint64_t *out_words, size_t *value_len) {
    return ddog_sgc_lookup(
        participant,
        hash,
        (const uint8_t *)&hash,
        sizeof(hash),
        out_words,
        DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE,
        value_len
    ) == DDOG_SGC_STATUS_OK;
}

/* DDTrace\normalized_route_cache_get(string $key): string|false */
PHP_FUNCTION(DDTrace_normalized_route_cache_get) {
    zend_string *key;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(key)
    ZEND_PARSE_PARAMETERS_END();

    struct ddog_sgc_Participant *participant = ddtrace_normalized_route_cache_participant();
    if (!participant) {
        RETURN_FALSE;
    }

    uint64_t hash = ddtrace_normalized_route_cache_hash((const uint8_t *)ZSTR_VAL(key), ZSTR_LEN(key));
    uint64_t out_words[DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE / sizeof(uint64_t)];
    size_t value_len = 0;
    if (!ddtrace_normalized_route_cache_lookup(participant, hash, out_words, &value_len)) {
        RETURN_FALSE;
    }
    RETURN_STRINGL((const char *)out_words, value_len);
}

/* DDTrace\normalized_route_cache_set(string $key, string $value): void */
PHP_FUNCTION(DDTrace_normalized_route_cache_set) {
    zend_string *key, *value;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(key)
        Z_PARAM_STR(value)
    ZEND_PARSE_PARAMETERS_END();

    /* Oversized values are dropped before the cache is touched: the lookup
     * below could promote the key's previous value, which can rotate an
     * arena. */
    if (ZSTR_LEN(value) > DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE) {
        return;
    }

    struct ddog_sgc_Participant *participant = ddtrace_normalized_route_cache_participant();
    if (!participant) {
        return;
    }

    /* Same 8-byte hash in place of the key as the lookup path. */
    uint64_t hash = ddtrace_normalized_route_cache_hash((const uint8_t *)ZSTR_VAL(key), ZSTR_LEN(key));

    /* Workers that miss the same key at once (a hot route after a restart or
     * a rotation) each build its value and set it. Every insert takes new
     * record space, also when it only replaces the key's entry, so without
     * this check the copies fill the record area, and the rotations they
     * force evict the entries that would have hit, making more workers miss
     * together. Skipping a value the key already holds leaves only the sets
     * that race within this lookup-to-insert window. The lookup does not say
     * which generation it hit, so a previous-generation hit it could not
     * promote is skipped too: the entry then lives as long as the racing set
     * made it, and later lookups promote it as they would any other entry. */
    uint64_t out_words[DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE / sizeof(uint64_t)];
    size_t cached_len = 0;
    if (ddtrace_normalized_route_cache_lookup(participant, hash, out_words, &cached_len)
        && cached_len == ZSTR_LEN(value)
        && memcmp(out_words, ZSTR_VAL(value), cached_len) == 0) {
        return;
    }

    /* The cache is best-effort: a failed insert is dropped and a set never
     * raises an exception. Keys are always 8 bytes. */
    (void)ddog_sgc_insert(
        participant,
        hash,
        (const uint8_t *)&hash,
        sizeof(hash),
        (const uint8_t *)ZSTR_VAL(value),
        ZSTR_LEN(value)
    );
}
