<?php
use function DDTrace\VirtualPatches\wrap_internal;
// non-constant args: with opcache (built in on 8.5, enabled for cli-server) SCCP folds strrev('ab') at compile time
function rv($s) { return strrev($s); }
wrap_internal('php_uname', function () { return 'WRAPPED'; });
wrap_internal('strrev', function () { return 'W'; });
wrap_internal('DateTime::format', function ($a, $t, $o) { return 'W'; });
echo php_uname() === 'WRAPPED' && rv('ab') === 'W' && (new DateTime)->format('Y') === 'W' ? "wrapped\n" : "NOT-WRAPPED\n";
