<?php

// Buffered output is compressed by ob_gzhandler while the request shuts
// down, which allocates without a PHP frame on the stack.
ob_start('ob_gzhandler');

function main()
{
    $a = str_repeat('a', 8 * 1024 * 1024);
    echo strlen($a), "\n";
    echo str_repeat("compress me\n", 100_000);
}
main();
