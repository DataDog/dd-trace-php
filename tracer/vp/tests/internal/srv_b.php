<?php
function rv($s) { return strrev($s); }
echo php_uname() !== 'WRAPPED' && rv('ab') === 'ba' && (new DateTime('2020-01-01'))->format('Y') === '2020' ? "ISOLATED\n" : "LEAK\n";
