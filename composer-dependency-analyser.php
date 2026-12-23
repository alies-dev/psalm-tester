<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// command: composer dependency-analyser

$config = (new Configuration())
    // Psalm knows it only through the polyfill plugin: a declaration would change the issues
    // Psalm reports for the fixtures (purity checks of the call).
    ->ignoreUnknownFunctions(['Psalm\\Testing\\assertType'])
    // Optional (suggested): with it an interrupted suite run removes its copy of psalm.xml; the code
    // checks function_exists() and the test that interrupts a run requires the extension.
    ->ignoreErrorsOnExtensionAndPaths('ext-pcntl', [__DIR__ . '/src/Suite/PolyfillProducer.php', __DIR__ . '/tests/Suite/RunTest.php'], [ErrorType::SHADOW_DEPENDENCY]);

// #[\Override] (PHP 8.3+) is only read via reflection, so the missing class is harmless on PHP
// 8.2; ignoring it unconditionally would itself become an unused-ignore error once run on PHP
// 8.3+, where \Override is a real class.
if (\PHP_VERSION_ID < 80300) {
    $config = $config->ignoreUnknownClasses(['Override']);
}

return $config;
