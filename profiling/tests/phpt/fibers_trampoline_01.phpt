--TEST--
[profiling] sampling inside a Fiber with a cleared function_handler does not crash
--DESCRIPTION--
On PHP 8.1-8.6, fiber->fci_cache.function_handler is cleared to NULL when
starting a __call/__callStatic trampoline callable and in
zend_fiber_release_callable() before destroying the callable object.
--SKIPIF--
<?php
if (!(extension_loaded('datadog-profiling') || ini_get('datadog.profiling.enabled') !== false))
    echo "skip: test requires Datadog Continuous Profiler\n";
if (PHP_VERSION_ID < 80100)
    echo "skip: PHP 8.1 or above is required for fibers\n";
?>
--ENV--
DD_PROFILING_ALLOCATION_SAMPLING_DISTANCE=1
--INI--
datadog.profiling.enabled=1
datadog.profiling.allocation_enabled=1
--FILE--
<?php
class Magic {
    public function __call(string $n, array $a): void { echo str_repeat($n, 2), "\n"; }
    public static function __callStatic(string $n, array $a): void { echo str_repeat($n, 2), "\n"; }
}

(new Fiber([new Magic(), 'a']))->start();
(new Fiber([Magic::class, 'b']))->start();
(new Fiber(new class {
    public function __invoke(): void {}
    public function __destruct() { echo str_repeat('c', 2), "\n"; }
}))->start();
?>
--EXPECT--
aa
bb
cc
