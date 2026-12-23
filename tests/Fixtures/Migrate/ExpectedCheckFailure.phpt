--FILE--
<?php

$x = example_answer();
/** @psalm-check-type-exact $x = 43 */
--EXPECT--
CheckType on line 5: Checked variable $x = 43 does not match $x = 42
