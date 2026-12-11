<?php
// VPMINI_PRE_RINIT_PIN=precision=3 (vpmini.c): a pin set before RINIT survives RINIT
$ok = ini_get('precision') === '3' && ini_set('precision', '9') === false && ini_get('precision') === '3';
echo $ok ? "PRE-RINIT OK\n" : 'PRE-RINIT FAIL ' . ini_get('precision') . "\n";
