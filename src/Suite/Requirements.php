<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;

/**
 * Evaluates `requires` directives against the project under test: its Composer packages, as
 * Composer's runtime API reports them for the autoloaders of this process (psalm-tester is
 * installed in that project), and its classes, through its autoloader.
 *
 * @internal
 * @psalm-import-type Requirement from SourceIndex
 */
final class Requirements
{
    /**
     * The fixtures of a suite whose requirements do not hold, with the first one that does not.
     *
     * @param array<string, string> $sources real path => contents, as the run reads them
     * @return array<string, string> real path => reason
     */
    public static function skipped(Suite $suite, array $sources): array
    {
        $skipped = [];

        foreach ($suite->fixtures as $fixture) {
            $reason = self::unmet(SourceIndex::fromContents($sources[$fixture] ?? '')->requirements);

            if ($reason !== null) {
                $skipped[$fixture] = $reason;
            }
        }

        return $skipped;
    }

    /**
     * @param list<Requirement> $requirements
     * @return ?string why the first unmet requirement is not met, null when all hold
     */
    public static function unmet(array $requirements): ?string
    {
        foreach ($requirements as $requirement) {
            $reason = $requirement['kind'] === 'class' ? self::classMissing($requirement['name']) : self::packageMissing($requirement['name'], $requirement['constraint']);

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    private static function classMissing(string $name): ?string
    {
        try {
            if (\class_exists($name) || \interface_exists($name) || \trait_exists($name) || \enum_exists($name)) {
                return null;
            }
        } catch (\Throwable $e) {
            return \sprintf('requires class %s, which fails to load: %s', $name, $e->getMessage());
        }

        return \sprintf('requires class %s, which does not exist here', $name);
    }

    private static function packageMissing(string $name, ?string $constraint): ?string
    {
        if (!InstalledVersions::isInstalled($name)) {
            return \sprintf('requires %s%s, which is not installed', $name, $constraint === null ? '' : ' ' . $constraint);
        }

        if ($constraint === null || InstalledVersions::satisfies(new VersionParser(), $name, $constraint)) {
            return null;
        }

        return \sprintf('requires %s %s, installed: %s', $name, $constraint, (string) InstalledVersions::getPrettyVersion($name));
    }
}
