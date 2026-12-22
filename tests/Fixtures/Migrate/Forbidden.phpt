--FILE--
<?php

$_ = example_forbidden();
$_ = example_forbidden(); $_ = example_forbidden(); // two calls
$answer = example_answer();
/** @psalm-check-type-exact $answer = 42 */
--EXPECTF--
ExampleForbiddenCall on line 4: example_forbidden() must %s called
ExampleForbiddenCall on line 5: example_forbidden() must not be called
ExampleForbiddenCall on line 5: example_forbidden() must not be called
