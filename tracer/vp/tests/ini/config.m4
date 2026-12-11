dnl Standalone test extension for tracer/vp/vp_ini.c (not part of the tracer build).
PHP_ARG_ENABLE(vpmini, vpmini, [--enable-vpmini])
if test "$PHP_VPMINI" != "no"; then
  PHP_NEW_EXTENSION(vpmini, vpmini.c, $ext_shared,, -Wall -Wextra -Wno-unused-parameter -Wno-missing-field-initializers)
fi
