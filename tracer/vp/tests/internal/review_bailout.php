<?php
// R8: a bailout (fatal error) inside the wrapper must not leave the target permanently passed-through: shutdown
// functions still see the wrapper. Expected output ends with "shutdown: W".
use function DDTrace\VirtualPatches\wrap_internal;
error_reporting(E_ALL & ~E_DEPRECATED);
wrap_internal('strrev', function ($a, $t, $orig) {
    if ($a[0] === 'die') trigger_error('fatal in wrapper', E_USER_ERROR);
    return 'W';
});
register_shutdown_function(function () { $f = 'strrev'; echo 'shutdown: ', $f('ab'), "\n"; });
$f = 'strrev';
$f('die');
