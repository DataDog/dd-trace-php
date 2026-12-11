/* calls vp_testlib_add through its PLT/GOT */
int vp_testlib_add(int a, int b);

static int __attribute__((noinline)) vp_consumer_static_helper(int a) { return a * 2; }

int vp_consumer_call(int a, int b) { return vp_testlib_add(a, b); }

/* uses only a static function: nothing to reroute */
int vp_consumer_local(int a, int b) { return vp_consumer_static_helper(a) + b; }

/* concurrency check: a foreign (non-PHP) thread calls through the GOT slot in a loop while
 * PHP installs/removes the probe. Outside a request the handler runs in monitor mode, so
 * every call must return the original result. start=1 starts, start=0 stops and returns
 * -bad (if any call returned something else) or the iteration count (capped). */
#include <pthread.h>
static int spin_stop;
static long spin_iters, spin_bad;
static pthread_t spin_thread;

static void *spin(void *arg) {
    (void)arg;
    while (!__atomic_load_n(&spin_stop, __ATOMIC_ACQUIRE)) {
        if (vp_testlib_add(1, 2) != 3) {
            __atomic_add_fetch(&spin_bad, 1, __ATOMIC_RELAXED);
        }
        __atomic_add_fetch(&spin_iters, 1, __ATOMIC_RELAXED);
    }
    return NULL;
}

int vp_consumer_spin(int start, int unused) {
    (void)unused;
    if (start) {
        spin_stop = 0;
        spin_iters = spin_bad = 0;
        return pthread_create(&spin_thread, NULL, spin, NULL) == 0;
    }
    __atomic_store_n(&spin_stop, 1, __ATOMIC_RELEASE);
    pthread_join(spin_thread, NULL);
    if (spin_bad) {
        return -(int)(spin_bad > 0x7fffffff ? 0x7fffffff : spin_bad);
    }
    return (int)(spin_iters > 0x7fffffff ? 0x7fffffff : spin_iters);
}

/* one call from a new (foreign, non-PHP) thread; returns its result */
static void *call_once(void *arg) {
    int *r = arg;
    r[0] = vp_testlib_add(r[0], r[1]);
    return NULL;
}

int vp_consumer_call_thread(int a, int b) {
    int r[2] = {a, b};
    pthread_t t;
    if (pthread_create(&t, NULL, call_once, r) != 0) {
        return -1;
    }
    pthread_join(t, NULL);
    return r[0];
}
