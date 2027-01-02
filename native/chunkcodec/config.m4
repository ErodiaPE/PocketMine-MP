PHP_ARG_ENABLE([chunkcodec], [whether to enable chunkcodec],
  [AS_HELP_STRING([--enable-chunkcodec], [Build Erodia terrain encoder])], [no])

if test "$PHP_CHUNKCODEC" != "no"; then
  PHP_NEW_EXTENSION([chunkcodec], [chunkcodec.c], [$ext_shared])
fi
