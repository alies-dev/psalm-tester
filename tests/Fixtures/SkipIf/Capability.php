<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Fixtures\SkipIf;

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use PhpCsFixer\Console\Application;

/**
 * --SKIPIF-- helpers in the shapes psalm-plugin-laravel uses, read by migrate, never run by it.
 */
final class Capability
{
    public const PACKAGE = 'vimeo/psalm';

    public static function skipBelow(string $version): void
    {
        if (\version_compare(Application::VERSION, $version, '<')) {
            echo 'skip needs php-cs-fixer >= ' . $version;
        }
    }

    public static function skipUnlessInstalled(): bool
    {
        if (self::enabled() && \class_exists(\Psalm\Config::class)) {
            return false;
        }

        echo 'skip needs psalm';

        return true;
    }

    public static function skipIfConfig(): void
    {
        if (\class_exists(\Psalm\Config::class)) {
            echo 'skip has psalm';
        }
    }

    private static function enabled(): bool
    {
        if (!InstalledVersions::isInstalled(self::PACKAGE)) {
            return false;
        }

        return InstalledVersions::satisfies(new VersionParser(), self::PACKAGE, '>=1.0 <99');
    }
}
