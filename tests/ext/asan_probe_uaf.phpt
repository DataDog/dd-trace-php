--TEST--
ASan probe (uaf), throwaway: must fail under ASAN
--FILE--
<?php
var_dump(dd_trace_internal_fn('asan_probe_uaf'));
echo "done\n";
?>
--EXPECTF--
%s
done
