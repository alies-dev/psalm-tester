--FILE--
<?php

/** @psalm-pure */
function answer(): int
{
    $x = example_answer();
    /** @psalm-check-type-exact $x = 42 */
    return $x;
}
--EXPECT--
