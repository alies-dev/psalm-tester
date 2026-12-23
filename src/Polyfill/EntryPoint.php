<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Polyfill;

use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

/**
 * Registers the polyfill, listed as a `<pluginClass>` in the copy of psalm.xml psalm-tester runs
 * Psalm with. A plugin class is autoloaded; a plugin given as a file (`--plugin=`) would be scanned
 * together with every class it names, Psalm's own source among them, which changes what Psalm
 * knows about the analysed code (vimeo/psalm: a dynamic class_alias() in Psalm's scanner makes
 * class constant flags unknown).
 *
 * @internal
 */
final class EntryPoint implements PluginEntryPointInterface
{
    #[\Override]
    public function __invoke(RegistrationInterface $registration, ?\SimpleXMLElement $config = null): void
    {
        // registration takes loaded classes only
        \class_exists(VerifyPlugin::class);
        \class_exists(PsalmTesterWitness::class);
        $registration->registerHooksFromClass(VerifyPlugin::class);
    }
}
