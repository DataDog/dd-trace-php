/* a second, different definition of vp_testlib_add (loaded RTLD_GLOBAL by the DEEPBIND
 * ambiguity test: a DEEPBIND consumer binds to its own dependency, not to this one) */
int vp_testlib_add(int a, int b) { return a * b; }
