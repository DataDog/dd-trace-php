/* any_of tests (-DVP_A2: imports only the alias vp_testlib_add2; -DVP_A3: imports
 * vp_testlib_add and the distinct vp_testlib_add3) */
int vp_testlib_add(int a, int b);
int vp_testlib_add2(int a, int b);
int vp_testlib_add3(int a, int b);
#ifdef VP_A2
int vp_consumer_call_a2(int a, int b) { return vp_testlib_add2(a, b); }
#else
int vp_consumer_call(int a, int b) { return vp_testlib_add(a, b); }
int vp_consumer_call_a3(int a, int b) { return vp_testlib_add3(a, b); }
#endif
