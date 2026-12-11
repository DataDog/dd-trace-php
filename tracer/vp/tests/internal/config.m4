PHP_ARG_ENABLE(vpmini, vpmini, [--enable-vpmini])
if test "$PHP_VPMINI" != "no"; then
  PHP_NEW_EXTENSION(vpmini, vpmini.c, $ext_shared,, -Wall -Wno-unused-function)
fi
