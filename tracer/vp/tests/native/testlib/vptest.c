/* the "vulnerable" library: its exported function is what the GOT probe reroutes */
int vp_testlib_add(int a, int b) { return a + b; }

/* any_of tests: an alias of the same function (one address), and a distinct function */
int vp_testlib_add2(int a, int b) __attribute__((alias("vp_testlib_add")));
int __attribute__((noinline)) vp_testlib_add3(int a, int b) { return b + a; }
