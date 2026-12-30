#ifndef DD_EXCEPTION_REPLAY_H
#define DD_EXCEPTION_REPLAY_H
#include "serializer.h"
#include <components-rs/datadog.h>

enum dd_exception {
    DD_EXCEPTION_THROWN,
    DD_EXCEPTION_CAUGHT,
    DD_EXCEPTION_UNCAUGHT,
};

void ddtrace_exception_to_attributes(zend_object *exception, zend_string *service_name, uint64_t time, ddog_SpanBytes *span, enum dd_exception exception_state);
void ddtrace_create_capture_value(zval *zv, struct ddog_CaptureValue *value, const ddog_CaptureConfiguration *config, int remaining_nesting);

// Reading the properties of a lazy object must not run its initializer.
static inline HashTable *ddtrace_get_properties_no_lazy_init(const zval *zv) {
#if PHP_VERSION_ID >= 80400
    return zend_get_properties_no_lazy_init(Z_OBJ_P(zv));
#else
    return Z_OBJPROP_P(zv);
#endif
}

#endif // DD_EXCEPTION_REPLAY_H
