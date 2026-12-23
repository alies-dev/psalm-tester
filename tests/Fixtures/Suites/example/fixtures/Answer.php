<?php

declare(strict_types=1);

use function Psalm\Testing\assertType;

assertType('42', example_answer());
