#include "normalized_route_cache.h"
#include "ddtrace.h"
#ifndef _WIN32
#include <sys/stat.h>
#include <sys/types.h>
#include <unistd.h>
#endif

ZEND_EXTERN_MODULE_GLOBALS(datadog);

/* Process-local handle for the shared mapping. ddog_sgc_cache_new installs the
 * mapping once in the master; every child inherits it along with this pointer. */
static struct ddog_sgc_Cache *ddtrace_normalized_route_cache = NULL;

/* Per-pool partition folded into every stored key (and so into every SGC
 * bucket pick), computed lazily on the first participant registration in
 * each process (not in MINIT: the FPM master runs MINIT before forking and
 * before pool workers drop to their configured uid/gid/chroot, so computing
 * it there would give every pool the master's identity and defeat the
 * partition). The PHP-visible get/set functions accept arbitrary bytes, so
 * without this a script in pool A could poison the entries pool B looks up
 * later -- integration prefixes like "laravel\0..." are predictable, and the
 * previous HashTable isolated them by the process fork boundary. Pools that
 * trust each other (same effective uid, gid and root mount) share the
 * partition and keep the cross-worker warm cache. */
static uint64_t ddtrace_normalized_route_cache_partition = 0;
static pid_t ddtrace_normalized_route_cache_partition_pid = 0;

/* FNV-1a 64 of the PHP key, then XOR with the pool partition. FNV-1a is
 * stable across architectures and across pool workers (unlike
 * zend_string_hash_val, which is zend_ulong-wide and differs between 32-
 * and 64-bit builds); the partition XOR gives each trust group its own
 * bucket layout without an extra hash pass. Weakness does not matter here:
 * shm_generational_cache uses the result to pick a bucket and compares
 * these 8 bytes on hit. */
static inline uint64_t ddtrace_normalized_route_cache_hash(const uint8_t *data, size_t len) {
    uint64_t h = 0xcbf29ce484222325ULL;
    for (size_t i = 0; i < len; i++) {
        h ^= data[i];
        h *= 0x100000001b3ULL;
    }
    return h ^ ddtrace_normalized_route_cache_partition;
}

/* Combine effective uid, gid, and the root mount's device + inode into one
 * 64-bit identity, mixed through FNV-1a so overlapping bit ranges do not
 * collapse. Different Unix users, groups or chroots give different
 * partitions; same-filesystem chroots differ on the root inode where st_dev
 * alone would conflate them. Pool workers that share all four see the same
 * partition and can share entries. On Windows the mapping is private to
 * the process anyway (no fork), so the partition stays zero. */
static uint64_t ddtrace_normalized_route_cache_compute_partition(void) {
#ifdef _WIN32
    return 0;
#else
    /* FNV-1a over the identity fields. Same hash primitive as the key hash,
     * so collisions would need a specific algebraic match across four
     * independent inputs -- effectively impossible for distinct pools. */
    uint64_t id = 0xcbf29ce484222325ULL;
    id ^= (uint64_t)geteuid(); id *= 0x100000001b3ULL;
    id ^= (uint64_t)getegid(); id *= 0x100000001b3ULL;
    struct stat root_stat;
    if (stat("/", &root_stat) == 0) {
        id ^= (uint64_t)root_stat.st_dev; id *= 0x100000001b3ULL;
        id ^= (uint64_t)root_stat.st_ino; id *= 0x100000001b3ULL;
    }
    return id;
#endif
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

    /* First call in this process (either the MINIT thread on its first use,
     * or any thread after pcntl_fork / FPM worker fork). The partition must
     * reflect the worker's identity, not the master's, so it is computed
     * here rather than in MINIT. ZTS threads of the same process race here,
     * all writing the same value; no lock needed. */
    if (ddtrace_normalized_route_cache_partition_pid != pid) {
        ddtrace_normalized_route_cache_partition = ddtrace_normalized_route_cache_compute_partition();
        ddtrace_normalized_route_cache_partition_pid = pid;
    }

    struct ddog_sgc_Participant **p = &DDTRACE_G(nrcache_participant);
    pid_t *recorded_pid = &DDTRACE_G(nrcache_participant_pid);

    if (*p) {
        if (*recorded_pid == pid) {
            return *p;
        }
        /* Inherited by pcntl_fork. The crate's unregister on an inherited
         * handle "only frees the handle" without touching the parent's slot.
         * Re-register below for the child's own slot. */
        ddog_sgc_participant_unregister(*p);
        *p = NULL;
    }

    struct ddog_sgc_Participant *registered = NULL;
    if (ddog_sgc_participant_register(ddtrace_normalized_route_cache, &registered) != DDOG_SGC_STATUS_OK) {
        return NULL;
    }
    *p = registered;
    *recorded_pid = pid;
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
        .record_area_size = 0,
        .max_occupancy = DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_OCCUPANCY,
        .reservation_chunk_size = 0,
        .always_exact_occupancy = false,
    };
    struct ddog_sgc_Cache *cache = NULL;
    if (ddog_sgc_cache_new(&config, &cache) != DDOG_SGC_STATUS_OK) {
        return false;
    }
    ddtrace_normalized_route_cache = cache;
    return true;
}

void ddtrace_normalized_route_cache_mshutdown(void) {
    if (ddtrace_normalized_route_cache) {
        ddog_sgc_cache_free(ddtrace_normalized_route_cache);
        ddtrace_normalized_route_cache = NULL;
    }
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
    }
    *participant = NULL;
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

    /* The PHP key is hashed to 8 bytes and those 8 bytes are both the SGC
     * `hash` (bucket pick) and the SGC `key` (compared on hit). Pool workers
     * are forks of the same binary on the same CPU, so we can pass the native
     * byte order; no explicit byte-swap. */
    uint64_t hash = ddtrace_normalized_route_cache_hash((const uint8_t *)ZSTR_VAL(key), ZSTR_LEN(key));

    /* Stack buffer sized to the configured max value; a hit never exceeds it
     * (CORRUPT otherwise), and every non-OK status is treated as a miss. The
     * buffer is uint64_t to satisfy ddog_sgc_lookup's 8-byte alignment. */
    uint64_t out_words[DDTRACE_NORMALIZED_ROUTE_CACHE_MAX_VALUE_SIZE / sizeof(uint64_t)];
    size_t value_len = 0;
    enum ddog_sgc_Status status = ddog_sgc_lookup(
        participant,
        hash,
        (const uint8_t *)&hash,
        sizeof(hash),
        out_words,
        sizeof(out_words),
        &value_len
    );
    if (status != DDOG_SGC_STATUS_OK) {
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

    struct ddog_sgc_Participant *participant = ddtrace_normalized_route_cache_participant();
    if (!participant) {
        return;
    }

    /* Same 8-byte hash in place of the key as the lookup path. */
    uint64_t hash = ddtrace_normalized_route_cache_hash((const uint8_t *)ZSTR_VAL(key), ZSTR_LEN(key));

    /* Oversized values are dropped; the cache is best-effort and a set never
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
