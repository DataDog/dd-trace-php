<?php

class PreloadSamplerWorkerException extends Exception
{
}

$allocations = [];
for ($i = 0; $i < 512; ++$i) {
    $allocations[] = str_repeat('x', 256);
}
for ($i = 0; $i < 1000; ++$i) {
    try {
        throw new PreloadSamplerWorkerException();
    } catch (PreloadSamplerWorkerException $e) {
    }
}

echo ini_get('datadog.profiling.allocation_sampling_distance'), '/',
    ini_get('datadog.profiling.exception_sampling_distance');
