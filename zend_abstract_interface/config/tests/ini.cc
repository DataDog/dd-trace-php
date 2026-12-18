extern "C" {
#include "config_test_helpers.h"

#include "config/config.h"
#include "ext_zai_config.h"
}

#include "zai_tests_common.hpp"
#include <thread>

typedef enum {
    EXT_CFG_INI_FOO_BOOL,
    EXT_CFG_INI_FOO_DOUBLE,
    EXT_CFG_INI_FOO_INT,
    EXT_CFG_INI_FOO_MAP,
    EXT_CFG_INI_FOO_STRING,
    EXT_CFG_INI_BAR_ALIASED_INT,
    EXT_CFG_INI_BAR_ALIASED_STRING,
    EXT_CFG_INI_BAZ_MAP_EMPTY,
} ext_ini_cfg_id;

static void ext_ini_env_to_ini_name(zai_str env_name, zai_config_name *ini_name) {
    int len = snprintf(ini_name->ptr, ZAI_CONFIG_NAME_BUFSIZ, "zai_config.%s", env_name.ptr);
    ini_name->len = (len > 0 && len < ZAI_CONFIG_NAME_BUFSIZ) ? (size_t)len : 0;
}

static PHP_MINIT_FUNCTION(zai_config_ini) {
    zai_str aliases_int[] = {ZAI_STRL("INI_BAR_ALIASED_INT_OLD")};
    zai_str aliases_string[] = {ZAI_STRL("INI_BAR_ALIASED_STRING_OLD"), ZAI_STRL("INI_BAR_ALIASED_STRING_OLDER")};
    zai_config_entry entries[] = {
        EXT_CFG_ENTRY(INI_FOO_BOOL, BOOL, "1"),
        EXT_CFG_ENTRY(INI_FOO_DOUBLE, DOUBLE, "0.5"),
        EXT_CFG_ENTRY(INI_FOO_INT, INT, "42"),
        EXT_CFG_ENTRY(INI_FOO_MAP, MAP, "one:1,two:2"),
        EXT_CFG_ENTRY(INI_FOO_STRING, STRING, "foo string"),
        EXT_CFG_ALIASED_ENTRY(INI_BAR_ALIASED_INT, INT, "0", aliases_int),
        EXT_CFG_ALIASED_ENTRY(INI_BAR_ALIASED_STRING, STRING, "0", aliases_string),
        EXT_CFG_ENTRY(INI_BAZ_MAP_EMPTY, MAP, ""),
    };
    if (!zai_config_minit(entries, (sizeof entries / sizeof entries[0]), ext_ini_env_to_ini_name, module_number)) {
        return FAILURE;
    }
    return SUCCESS;
}

#undef TEST_BODY
#define TEST_BODY(ini, ...)    \
{                              \
    REQUIRE(tea_sapi_sinit()); \
    ext_zai_config_ctor(PHP_MINIT(zai_config_ini)); \
    { ini }                    \
    REQUIRE(tea_sapi_minit()); \
    { __VA_ARGS__ }            \
    tea_sapi_mshutdown();      \
    tea_sapi_sshutdown();      \
}

#define TEST_INI(description, ini, ...) TEA_TEST_CASE_BARE("config/ini", description, TEST_BODY(ini, __VA_ARGS__))

/********************* zai_config_get_value() (from INI) **********************/

static bool zai_config_set_runtime_ini(const char *name, size_t name_len, const char *value, size_t value_len, int stage) {
    zend_string *zs_name = zend_string_init(name, name_len, /* persistent */ 0);
    zend_string *zs_value = zend_string_init(value, value_len, /* persistent */ 0);
    bool ret = zend_alter_ini_entry_ex(zs_name, zs_value, PHP_INI_USER, stage, /* force_change */ 0) == SUCCESS;
    zend_string_release(zs_name);
    zend_string_release(zs_value);
    return ret;
}

static void zai_config_restore_runtime_ini(const char *name, size_t name_len) {
    zend_string *zs_name = zend_string_init(name, name_len, /* persistent */ 0);
    zend_restore_ini_entry(zs_name, ZEND_INI_STAGE_RUNTIME);
    zend_string_release(zs_name);
}

static const char *zai_config_ini_string(const char *name, size_t name_len) {
    return zend_ini_string((char *) name, name_len, 0);
}

#define REQUIRE_SET_INI_PERDIR(name, val) REQUIRE(zai_config_set_runtime_ini(ZEND_STRL(name), ZEND_STRL(val), PHP_INI_STAGE_ACTIVATE))
#define REQUIRE_SET_INI_PERDIR_FAILURE(name, val) REQUIRE(!zai_config_set_runtime_ini(ZEND_STRL(name), ZEND_STRL(val), PHP_INI_STAGE_RUNTIME))
#define REQUIRE_SET_INI(name, val) REQUIRE(zai_config_set_runtime_ini(ZEND_STRL(name), ZEND_STRL(val), PHP_INI_STAGE_RUNTIME))
#define REQUIRE_SET_INI_FAILURE(name, val) REQUIRE(!zai_config_set_runtime_ini(ZEND_STRL(name), ZEND_STRL(val), PHP_INI_STAGE_RUNTIME))

TEST_INI("bool INI: default value", {}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_BOOL);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_TRUE);

    REQUEST_END()
})

TEST_INI("bool INI: system value", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_BOOL", "0"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_BOOL);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_FALSE);

    REQUEST_END()
})

TEST_INI("bool INI: user value", {}, {
    REQUEST_BEGIN()

    REQUIRE_SET_INI("zai_config.INI_FOO_BOOL", "0");

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_BOOL);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_FALSE);

    REQUEST_END()
})

TEST_INI("double INI: default value", {}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_DOUBLE);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_DOUBLE);
    REQUIRE(Z_DVAL_P(value) == 0.5);

    REQUEST_END()
})

TEST_INI("double INI: system value", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_DOUBLE", "4.2"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_DOUBLE);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_DOUBLE);
    REQUIRE(Z_DVAL_P(value) == 4.2);

    REQUEST_END()
})

TEST_INI("double INI: user value", {}, {
    REQUEST_BEGIN()

    REQUIRE_SET_INI("zai_config.INI_FOO_DOUBLE", "0");

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_DOUBLE);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_DOUBLE);
    REQUIRE(Z_DVAL_P(value) == 0.0);

    REQUEST_END()
})

TEST_INI("int INI: default value", {}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_LONG);
    REQUIRE(Z_LVAL_P(value) == 42);

    REQUEST_END()
})

TEST_INI("int INI: system value", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_INT", "1337"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_LONG);
    REQUIRE(Z_LVAL_P(value) == 1337);

    REQUEST_END()
})

TEST_INI("int INI: user value", {}, {
    REQUEST_BEGIN()

    REQUIRE_SET_INI("zai_config.INI_FOO_INT", "0");

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_LONG);
    REQUIRE(Z_LVAL_P(value) == 0);

    REQUEST_END()
})

TEST_INI("map INI: default value", {}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_MAP);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_ARRAY);
    REQUIRE(zend_hash_num_elements(Z_ARRVAL_P(value)) == 2);
    REQUIRE_MAP_VALUE_EQ(value, "one", "1");
    REQUIRE_MAP_VALUE_EQ(value, "two", "2");

    REQUEST_END()
})

TEST_INI("map INI: system value", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_MAP", "type:system"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_MAP);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_ARRAY);
    REQUIRE(zend_hash_num_elements(Z_ARRVAL_P(value)) == 1);
    REQUIRE_MAP_VALUE_EQ(value, "type", "system");

    REQUEST_END()
})

TEST_INI("map INI: user value", {}, {
    REQUEST_BEGIN()

    REQUIRE_SET_INI("zai_config.INI_FOO_MAP", "type:user");

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_MAP);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_ARRAY);
    REQUIRE(zend_hash_num_elements(Z_ARRVAL_P(value)) == 1);
    REQUIRE_MAP_VALUE_EQ(value, "type", "user");

    REQUEST_END()
})

TEST_INI("string INI: default value", {}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_STRING);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_STRING);
    REQUIRE(zval_string_equals(value, "foo string"));

    REQUEST_END()
})

TEST_INI("string INI: system value", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_STRING", "system string"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_STRING);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_STRING);
    REQUIRE(zval_string_equals(value, "system string"));

    REQUEST_END()
})

TEST_INI("string INI: user value", {}, {
    REQUEST_BEGIN()

    REQUIRE_SET_INI("zai_config.INI_FOO_STRING", "user string");

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_STRING);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_STRING);
    REQUIRE(zval_string_equals(value, "user string"));

    REQUEST_END()
})

TEST_INI("INI: invalid user value", {}, {
    REQUEST_BEGIN()

    REQUIRE_SET_INI_FAILURE("zai_config.INI_FOO_INT", "user string");

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_LONG);
    REQUIRE(Z_LVAL_P(value) == 42);

    REQUEST_END()
})

void ini_perdir_set_invalid_int() {
    REQUIRE_SET_INI_PERDIR_FAILURE("zai_config.INI_FOO_INT", "user string");
}

TEST_INI("INI: invalid perdir value", {}, {
    ext_zai_config_pre_rinit = ini_perdir_set_invalid_int;

    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_LONG);
    REQUIRE(Z_LVAL_P(value) == 42);

    REQUEST_END()
})


/********************* zai_config_get_value() (ini aliases + env precendence) **********************/

TEST_INI("env overrides system INI", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_BAR_ALIASED_STRING", "system string"));
}, {
    REQUIRE_SETENV("INI_BAR_ALIASED_STRING_OLD", "1");

    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);

    REQUIRE(value != NULL);
    REQUIRE(zval_string_equals(value, "1"));

    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == '1');

    zai_config_restore_runtime_ini(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING"));

    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == '1');

    REQUEST_END()
})

TEST_INI("system INI reflected in all aliases", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_BAR_ALIASED_STRING", "system string"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);

    REQUIRE(value != NULL);
    REQUIRE(zval_string_equals(value, "system string"));

    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == 's');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == 's');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER")) == 's');

    zai_config_restore_runtime_ini(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD"));

    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == 's');

    REQUEST_END()
})

TEST_INI("runtime INI update reflected in all aliases", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_BAR_ALIASED_STRING", "system string"));
}, {
    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);

    REQUIRE(value != NULL);
    REQUIRE(zval_string_equals(value, "system string"));

    REQUIRE_SET_INI("zai_config.INI_BAR_ALIASED_STRING", "Updated");

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);
    REQUIRE(zval_string_equals(value, "Updated"));
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == 'U');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == 'U');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER")) == 'U');

    REQUIRE_SET_INI("zai_config.INI_BAR_ALIASED_STRING_OLDER", "Modified");

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);
    REQUIRE(zval_string_equals(value, "Modified"));
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == 'M');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == 'M');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER")) == 'M');

    zai_config_restore_runtime_ini(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD"));

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);
    REQUIRE(zval_string_equals(value, "system string"));
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == 's');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == 's');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER")) == 's');

    REQUEST_END()
})

TEST_INI("env followed by ini_restore", { }, {
    REQUIRE_SETENV("INI_BAR_ALIASED_STRING_OLD", "1");

    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);

    REQUIRE(value != NULL);
    REQUIRE(zval_string_equals(value, "1"));

    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == '1');

    REQUIRE_SET_INI("zai_config.INI_BAR_ALIASED_STRING", "Updated");

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_STRING);
    REQUIRE(zval_string_equals(value, "Updated"));
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == 'U');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == 'U');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER")) == 'U');

    zai_config_restore_runtime_ini(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER"));

    REQUIRE(zval_string_equals(value, "1"));
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING")) == '1');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLD")) == '1');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_STRING_OLDER")) == '1');

    REQUEST_END()
})

void ini_perdir_set_int_alias() {
    REQUIRE_SET_INI_PERDIR("zai_config.INI_BAR_ALIASED_INT_OLD", "1");
}

TEST_INI("perdir INI setting reflected in all aliases", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_BAR_ALIASED_INT", "0"));
}, {
    ext_zai_config_pre_rinit = ini_perdir_set_int_alias;

    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_LVAL_P(value) == 1);
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT")) == '1');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD")) == '1');

    REQUIRE_SET_INI("zai_config.INI_BAR_ALIASED_INT_OLD", "2");

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_INT);
    REQUIRE(Z_LVAL_P(value) == 2);
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT")) == '2');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD")) == '2');

    zai_config_restore_runtime_ini(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD"));

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_INT);
    REQUIRE(Z_LVAL_P(value) == 0);
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT")) == '0');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD")) == '0');

    REQUEST_END()
})

void ini_perdir_set_invalid_int_alias() {
    REQUIRE_SET_INI_PERDIR_FAILURE("zai_config.INI_BAR_ALIASED_INT_OLD", "abc");
}

TEST_INI("invalid perdir INI setting ignored", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_BAR_ALIASED_INT", "0"));
}, {
    ext_zai_config_pre_rinit = ini_perdir_set_invalid_int_alias;

    REQUEST_BEGIN()

    zval *value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_INT);

    REQUIRE(value != NULL);
    REQUIRE(Z_LVAL_P(value) == 0);
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT")) == '0');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD")) == '0');

    zai_config_restore_runtime_ini(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD"));

    value = zai_config_get_value(EXT_CFG_INI_BAR_ALIASED_INT);
    REQUIRE(Z_LVAL_P(value) == 0);
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT")) == '0');
    REQUIRE(*zai_config_ini_string(ZEND_STRL("zai_config.INI_BAR_ALIASED_INT_OLD")) == '0');

    REQUEST_END()
})

TEST_INI("change before request startup", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_INT", "1"));
}, {
    zval *value;

    REQUIRE(zai_config_set_runtime_ini(
            ZEND_STRL("zai_config.INI_FOO_INT"),
            ZEND_STRL("2"),
            PHP_INI_STAGE_ACTIVATE));

    REQUEST_BEGIN();

    value = zai_config_get_value(EXT_CFG_INI_FOO_INT);

    REQUIRE(Z_LVAL_P(value) == 2);
    REQUEST_END();

    REQUIRE(zai_config_set_runtime_ini(
            ZEND_STRL("zai_config.INI_FOO_INT"),
            ZEND_STRL("3"),
            PHP_INI_STAGE_ACTIVATE));

    REQUEST_BEGIN();

    value = zai_config_get_value(EXT_CFG_INI_FOO_INT);
    REQUIRE(Z_LVAL_P(value) == 3);
    REQUEST_END();
})

static ZEND_INI_MH(dummy) {
    return SUCCESS;
}
TEST_INI("setting perdir INI setting for multiple ZAI config users", {
    REQUIRE(tea_sapi_append_system_ini_entry("zai_config.INI_FOO_STRING", "another"));
}, {
    zai_config_memoized_entry *entry = &zai_config_memoized_entries[EXT_CFG_INI_FOO_STRING];
    entry->original_on_modify = dummy;

    REQUEST_BEGIN();

    zval *value = zai_config_get_value(EXT_CFG_INI_FOO_STRING);

    REQUIRE(value != NULL);
    REQUIRE(Z_TYPE_P(value) == IS_STRING);
    REQUIRE(zval_string_equals(value, "another"));

    REQUEST_END();
})


static int second_consumer_sapi_phase;

#if PHP_VERSION_ID >= 80000
static char *second_consumer_sapi_getenv(const char *name, size_t name_len) {
#else
static char *second_consumer_sapi_getenv(char *name, size_t name_len) {
#endif
    (void)name_len;
    // The SAPI keeps ownership of the returned string; sapi_getenv() copies it.
    if (second_consumer_sapi_phase == 0) {
        if (strcmp(name, "INI_FOO_STRING") == 0) return (char *)"sapi_val";
        if (strcmp(name, "INI_FOO_INT") == 0) return (char *)"2";
    } else if (second_consumer_sapi_phase == 1) {
        if (strcmp(name, "INI_FOO_INT") == 0) return (char *)"3";
    }
    return NULL;
}

static PHP_MINIT_FUNCTION(zai_config_ini_after_second_consumer) {
    zend_module_entry *second_consumer = (zend_module_entry *)zend_hash_str_find_ptr(&module_registry, ZEND_STRL("second_consumer"));
    if (!second_consumer || zend_startup_module_ex(second_consumer) == FAILURE) {
        return FAILURE;
    }
    return PHP_MINIT(zai_config_ini)(INIT_FUNC_ARGS_PASSTHRU);
}

// Verify three properties when a second extension has registered the same INI name (causing
// original_on_modify to be set on INI_FOO_STRING):
//   1. SAPI is consulted on every rinit, including the first; sys env cache (set at minit) is the
//      fallback when SAPI returns NULL — consulting SAPI on first rinit is required for backwards
//      compatibility with health metrics
//   2. SAPI env takes priority over sys env for ALL entries, including those with original_on_modify —
//      the presence of a second consumer does not affect SAPI precedence
//   3. Sys env changes between requests are NOT reflected — the cache is immutable after minit (request 3)
TEA_TEST_CASE_BARE("config/ini", "second consumer extension causes original_on_modify to be set", {
    REQUIRE(tea_sapi_sinit());
    tea_sapi_module.getenv = second_consumer_sapi_getenv;
    // second consumer must be started first so its zai_config_minit registers INI entries
    // before the first consumer's zai_config_minit runs; zai_config_add_ini_entry will
    // then find the pre-existing entries and set original_on_modify.
    // PHP loads the .so via extension= INI during php_module_startup.
    REQUIRE(tea_sapi_append_system_ini_entry("extension", SECOND_CONSUMER_SO_PATH));
    ext_zai_config_ctor(PHP_MINIT(zai_config_ini_after_second_consumer));
    REQUIRE_SETENV("INI_FOO_STRING", "sys_val");
    REQUIRE_SETENV("INI_FOO_INT", "1");
    second_consumer_sapi_phase = 0;
    REQUIRE(tea_sapi_minit());

    // extension= load failures only warn; assert the module actually loaded.
    REQUIRE(zend_hash_str_exists(&module_registry, ZEND_STRL("second_consumer")));
    REQUIRE(zai_config_memoized_entries[EXT_CFG_INI_FOO_STRING].original_on_modify != NULL);
    REQUIRE(zai_config_memoized_entries[EXT_CFG_INI_FOO_INT].original_on_modify != NULL);

    // With original_on_modify set, the first consumer skips its own env reads
    // for these entries (the !memoized->original_on_modify guard in
    // config_ini.c), so the checks in the requests below see what the second
    // consumer writes through the shared INI table.

    // --- Request 1: SAPI consulted on first rinit; "sapi_val"/"2" win over sys cache "sys_val"/"1" ---
    REQUEST_BEGIN()

    zval *str_val = zai_config_get_value(EXT_CFG_INI_FOO_STRING);
    REQUIRE(str_val != NULL);
    REQUIRE(Z_TYPE_P(str_val) == IS_STRING);
    INFO("str_val = " << Z_STRVAL_P(str_val));
    REQUIRE(zval_string_equals(str_val, "sapi_val"));  // SAPI "sapi_val" overrides sys cache "sys_val"

    zval *int_val = zai_config_get_value(EXT_CFG_INI_FOO_INT);
    REQUIRE(int_val != NULL);
    REQUIRE(Z_TYPE_P(int_val) == IS_LONG);
    REQUIRE(Z_LVAL_P(int_val) == 2);  // SAPI "2" overrides sys cache "1"

    REQUEST_END()

    // Change sys env between requests — cache is immutable after minit, this is ignored.
    REQUIRE_SETENV("INI_FOO_INT", "99");
    // SAPI phase 1: INI_FOO_INT → "3", INI_FOO_STRING → NULL
    second_consumer_sapi_phase = 1;

    // --- Request 2: SAPI returns NULL for INI_FOO_STRING → sys cache used; SAPI "3" for INI_FOO_INT ---
    REQUEST_BEGIN()

    zval *str_val = zai_config_get_value(EXT_CFG_INI_FOO_STRING);
    REQUIRE(str_val != NULL);
    REQUIRE(Z_TYPE_P(str_val) == IS_STRING);
    INFO("str_val = " << Z_STRVAL_P(str_val));
    REQUIRE(zval_string_equals(str_val, "sys_val"));  // SAPI returned NULL; sys cache "sys_val" used

    zval *int_val = zai_config_get_value(EXT_CFG_INI_FOO_INT);
    REQUIRE(int_val != NULL);
    REQUIRE(Z_TYPE_P(int_val) == IS_LONG);
    REQUIRE(Z_LVAL_P(int_val) == 3);  // SAPI changed to "3"

    REQUEST_END()

    // SAPI phase 2: nothing from SAPI
    second_consumer_sapi_phase = 2;

    // --- Request 3: SAPI NULL; sys change ("99") ignored; cache ("1") used ---
    REQUEST_BEGIN()

    zval *int_val = zai_config_get_value(EXT_CFG_INI_FOO_INT);
    REQUIRE(int_val != NULL);
    REQUIRE(Z_TYPE_P(int_val) == IS_LONG);
    REQUIRE(Z_LVAL_P(int_val) == 1);  // SAPI NULL; cache has "1" (set at minit), not live sys "99"

    REQUEST_END()

    tea_sapi_mshutdown();
    tea_sapi_sshutdown();
})

TEA_TEST_CASE_BARE("config/ini", "reloading across mshutdown resets runtime and first-rinit state", {
    // Run each SAPI lifecycle on a fresh OS thread: FrankenPHP spawns a new php-main thread on
    // reload, and PHP 7.0/7.1 ZTS does not clear libphp7's hidden _tsrm_ls_cache in tsrm_shutdown().
    for (int round = 0; round < 2; round++) {
        bool sinit_ok = false;
        bool ini_ok = true;
        bool minit_ok = false;
        bool pre_req_uninit = false;
        bool pre_req_no_first_rinit = false;
        bool rinit_ok = false;
        bool in_req_init = false;
        bool in_req_first_rinit = false;
        int value_type = IS_UNDEF;
        bool post_req_uninit = false;
        bool post_mshutdown_no_first_rinit = false;

        std::thread lifecycle([&]() {
            sinit_ok = ::tea_sapi_sinit();
            if (!sinit_ok) return;

            ext_zai_config_ctor(PHP_MINIT(zai_config_ini));
            if (round == 0) {
                ini_ok = ::tea_sapi_append_system_ini_entry("zai_config.INI_FOO_BOOL", "0");
            }
            minit_ok = ::tea_sapi_minit();
            if (!minit_ok) return;

            pre_req_uninit = !zai_config_is_initialized();
            pre_req_no_first_rinit = !zai_config_first_rinit_done;

            rinit_ok = ::tea_sapi_rinit();
            if (rinit_ok) {
                in_req_init = zai_config_is_initialized();
                in_req_first_rinit = zai_config_first_rinit_done;
                zval *value = zai_config_get_value(EXT_CFG_INI_FOO_BOOL);
                if (value != NULL) {
                    value_type = Z_TYPE_P(value);
                }
                ::tea_sapi_rshutdown();
            }

            post_req_uninit = !zai_config_is_initialized();
            ::tea_sapi_mshutdown();
            post_mshutdown_no_first_rinit = !zai_config_first_rinit_done;
            ::tea_sapi_sshutdown();
        });
        lifecycle.join();

        REQUIRE(sinit_ok);
        REQUIRE(ini_ok);
        REQUIRE(minit_ok);
        REQUIRE(pre_req_uninit);
        REQUIRE(pre_req_no_first_rinit);
        REQUIRE(rinit_ok);
        REQUIRE(in_req_init);
        REQUIRE(in_req_first_rinit);
        REQUIRE(value_type == (round == 0 ? IS_FALSE : IS_TRUE));
        REQUIRE(post_req_uninit);
        REQUIRE(post_mshutdown_no_first_rinit);
    }
})
