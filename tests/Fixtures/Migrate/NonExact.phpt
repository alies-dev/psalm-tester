--FILE--
<?php

$x = example_answer();
/** @psalm-check-type $x = int */
--EXPECT--
