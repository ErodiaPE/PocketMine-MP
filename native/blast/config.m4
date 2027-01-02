PHP_ARG_ENABLE([blast], [whether to enable blast],
  [AS_HELP_STRING([--enable-blast], [Build native explosions])], [no])

if test "$PHP_BLAST" != "no"; then
  PHP_NEW_EXTENSION([blast], [blast.c], [$ext_shared])
fi
