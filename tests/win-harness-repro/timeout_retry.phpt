--TEST--
TEMP repro: a timed-out test gets retried
--ENV--
TEST_TIMEOUT=5
--FILE--
<?php
usleep(20000000);
echo "done\n";
?>
--EXPECT--
done
