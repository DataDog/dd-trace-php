/* A native library without the dd_vp_native_api_version export (its init expects another API
 * table, with report(level, n, keys, values)): the tracer must refuse it without calling
 * dd_vp_native_init (whose table it would misuse). */
#include <stdint.h>
#include <stdlib.h>

#define EXPORT __attribute__((visibility("default")))

EXPORT int dd_vp_native_init(const void *api) {
    (void)api;
    abort(); /* never called by a version 2 tracer */
}

EXPORT void vp_h_startup(void *unused) { (void)unused; }
