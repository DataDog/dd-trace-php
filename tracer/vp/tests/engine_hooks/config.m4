PHP_ARG_ENABLE([vpmini], [for vpmini], [AS_HELP_STRING([--enable-vpmini], [Enable the vp engine hooks test extension])])
if test "$PHP_VPMINI" != "no"; then
  PHP_NEW_EXTENSION(vpmini, vpmini.c, $ext_shared,, -Wall -Wno-unused-function)
  PHP_ADD_INCLUDE([$ext_srcdir/../..])
fi
