<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Fixtures;

use AliesDev\PsalmTester\Polyfill\EntryPoint;

// Another name for the polyfill's entry point, which a suite may list as its only plugin class.
\class_alias(EntryPoint::class, PolyfillAlias::class);
