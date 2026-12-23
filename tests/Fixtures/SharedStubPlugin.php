<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Fixtures;

use Psalm\Config;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

/**
 * Generates a stub of shared_value() returning the configured `<type value="..."/>` in Psalm's
 * global cache directory (the temporary directory with --no-cache) under a fixed name, then takes
 * a moment to boot, as plugins that generate stubs do: suites sharing that directory race.
 */
final class SharedStubPlugin implements PluginEntryPointInterface
{
    #[\Override]
    public function __invoke(RegistrationInterface $registration, ?\SimpleXMLElement $config = null): void
    {
        $type = (string) ($config?->type['value'] ?? 'int');
        $directory = Config::getInstance()->getGlobalCacheDirectory() ?? \sys_get_temp_dir();
        @\mkdir($directory, 0777, true);
        $stub = $directory . '/psalm-tester-shared-stub.phpstub';
        \file_put_contents($stub, \sprintf("<?php\n\n/** @return %s */\nfunction shared_value() {}\n", $type));
        /** @psalm-suppress ForbiddenCode the boot time of a real plugin */
        \usleep(400_000);
        $registration->addStubFile($stub);
    }
}
