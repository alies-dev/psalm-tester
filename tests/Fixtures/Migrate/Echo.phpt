--FILE--
<?php
$_ = 1;
?>
<?= example_forbidden() ?>
--EXPECT--
ExampleForbiddenCall on line 5: example_forbidden() must not be called
