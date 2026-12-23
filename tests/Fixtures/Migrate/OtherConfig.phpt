--ARGS--
--no-progress --config=tests/Fixtures/Migrate/other.xml
--FILE--
<?php
$_ = example_forbidden();
--EXPECT--
ExampleForbiddenCall on line 5: example_forbidden() must not be called
