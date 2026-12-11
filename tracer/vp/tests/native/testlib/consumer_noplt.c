/* compiled with -fno-plt: the call goes through the GOT via a GLOB_DAT relocation (no PLT,
 * no JUMP_SLOT), bound at load even when the library is lazily bound */
int vp_testlib_add(int a, int b);

int vp_consumer_call_noplt(int a, int b) { return vp_testlib_add(a, b); }
