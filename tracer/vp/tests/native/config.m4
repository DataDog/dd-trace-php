dnl Standalone test extension for tracer/vp/vp_native.c (not part of the tracer build).
PHP_ARG_ENABLE(vpmini, whether to enable vpmini, [  --enable-vpmini  Enable vpmini], yes)
if test "$PHP_VPMINI" != "no"; then
  PHP_NEW_EXTENSION(vpmini, vpmini.c, $ext_shared)
  PHP_ADD_LIBRARY(dl, 1, VPMINI_SHARED_LIBADD)
  PHP_SUBST(VPMINI_SHARED_LIBADD)
fi
