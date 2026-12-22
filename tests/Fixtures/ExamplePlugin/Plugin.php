<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin;

use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

/**
 * The plugin under test of the example suites: example_answer() returns 42, a call to
 * example_forbidden() is an ExampleForbiddenCall error, and a call to example_crash() crashes Psalm.
 */
final class Plugin implements PluginEntryPointInterface
{
    #[\Override]
    public function __invoke(RegistrationInterface $registration, ?\SimpleXMLElement $config = null): void
    {
        // Psalm registers only hook classes that are already loaded.
        require_once __DIR__ . '/Hooks.php';
        $registration->registerHooksFromClass(Hooks::class);
    }
}
