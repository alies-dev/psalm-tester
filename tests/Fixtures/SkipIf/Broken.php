<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Fixtures\SkipIf;

// Autoloading this class fails: a requirement on it cannot be answered either way.
throw new \RuntimeException('Broken fails to load.');
