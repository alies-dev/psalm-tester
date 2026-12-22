--ARGS--
--config=tests/Fixtures/Migrate/unused.xml
--FILE--
<?php

function unused(): void
{
    $x = example_answer();
    /** @psalm-check-type-exact $x = 42 */
    echo 'unused';
}
--EXPECT--
UnusedVariable on line 8: $x is never referenced or the value is not used
