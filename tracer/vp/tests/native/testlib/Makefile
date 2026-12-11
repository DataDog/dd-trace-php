# Test libraries for tracer/vp/tests/native (run: make)
CC ?= cc
CFLAGS = -O1 -g -fPIC -Wall
API_H = ../../../include/dd_vp_native.h
all: libvptest.so libvptest_alt.so libvpconsumer.so libvpconsumer_now.so libvpconsumer_deep.so libvpconsumer_noplt.so libvpconsumer_noplt_now.so libvpconsumer_mixed.so libvpconsumer_deep_mixed.so libvpconsumer_a2.so libvpconsumer_a3.so libvpconsumer_late_a.so libvpconsumer_late_b.so libvpconsumer_late_c.so vph.so vph_v1.so vph_v3.so vporder_a.so vporder_b.so

libvptest.so: vptest.c
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ $< -Wl,-soname,libvptest.so

libvptest_alt.so: vptest_alt.c
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ $< -Wl,-soname,libvptest_alt.so

# partial RELRO, lazy binding: .got.plt writable, slot unresolved until first call
libvpconsumer.so: consumer.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ consumer.c -pthread -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer.so

# same, loaded with RTLD_DEEPBIND by the ambiguous-original test
libvpconsumer_deep.so: consumer.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ consumer.c -pthread -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer_deep.so

# full RELRO, BIND_NOW: GOT read-only after relocation (exercises mprotect)
libvpconsumer_now.so: consumer.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ consumer.c -pthread -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,relro -Wl,-z,now -Wl,-soname,libvpconsumer_now.so

# -fno-plt: GLOB_DAT only (lazy and BIND_NOW/RELRO variants)
libvpconsumer_noplt.so: consumer.c consumer_noplt.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -fno-plt -shared -o $@ consumer.c consumer_noplt.c -pthread -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer_noplt.so

libvpconsumer_noplt_now.so: consumer.c consumer_noplt.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -fno-plt -shared -o $@ consumer.c consumer_noplt.c -pthread -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,relro -Wl,-z,now -Wl,-soname,libvpconsumer_noplt_now.so

# both: consumer.c through the PLT (JUMP_SLOT, lazily bound), consumer_noplt.c -fno-plt
# (GLOB_DAT, bound at load); the _deep_ copy is loaded with RTLD_DEEPBIND.
# GNU ld (bfd) gives both references of one symbol a single GLOB_DAT GOT slot (the PLT
# entry goes through .plt.got, no JUMP_SLOT), so there is nothing "mixed" to test; lld (the
# linker of the dd-trace-ci images) keeps both. Use it when the default linker is not lld.
MIXED_LD := $(shell echo 'int main(void){return 0;}' | $(CC) -x c - -fuse-ld=lld -o /dev/null 2>/dev/null && echo -fuse-ld=lld)
consumer_noplt.o: consumer_noplt.c
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -fno-plt -c -o $@ $<

libvpconsumer_mixed.so libvpconsumer_deep_mixed.so: libvpconsumer_%.so: consumer.c consumer_noplt.o libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ consumer.c consumer_noplt.o -pthread $(MIXED_LD) -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer_$*.so

# got symbol any_of: a module importing only the alias, one importing two different functions
libvpconsumer_a2.so: consumer_alias.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -DVP_A2 -shared -o $@ consumer_alias.c -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer_a2.so

libvpconsumer_a3.so: consumer_alias.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -DVP_A3 -shared -o $@ consumer_alias.c -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer_a3.so

# in_any_of / in_all_of: consumers dlopen'ed only after the target was installed
libvpconsumer_late_a.so libvpconsumer_late_b.so libvpconsumer_late_c.so: libvpconsumer_late_%.so: consumer.c libvptest.so
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -shared -o $@ consumer.c -pthread -L. -lvptest -Wl,-rpath,'$$ORIGIN' -Wl,-z,lazy -Wl,-soname,libvpconsumer_late_$*.so

vph.so: handler.c $(API_H)
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -std=gnu11 -fvisibility=hidden -I$(dir $(API_H)) -shared -o $@ $<

# requires api_version 3: refused by the tracer (version 2) before dd_vp_native_init
vph_v3.so: handler.c $(API_H)
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -std=gnu11 -fvisibility=hidden -I$(dir $(API_H)) -DDD_VP_REQUIRED_API_VERSION=3 -shared -o $@ $<

# a library without dd_vp_native_api_version: refused before dd_vp_native_init
vph_v1.so: handler_v1.c
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -std=gnu11 -fvisibility=hidden -shared -o $@ $<

# PHP extensions for the ordering test (order.php), loaded before / after vpmini; hidden
# visibility: PHP may dlopen with RTLD_GLOBAL, and both define vporder_module_entry
vporder_a.so vporder_b.so: vporder_%.so: vporder.c
	$(CC) $(CFLAGS) $(EXTRA_CFLAGS) -fvisibility=hidden -DVPORDER_NAME='"vporder_$*"' $(shell php-config --includes) -shared -o $@ $<

clean:
	rm -f *.so *.o
