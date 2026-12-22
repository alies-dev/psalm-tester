<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Evaluates `requires` directives for the project the analysing Psalm belongs to: its Composer
 * packages and its classes (see ProjectRuntime).
 *
 * @internal
 * @psalm-import-type Requirement from SourceIndex
 */
final class Requirements
{
    /**
     * The fixtures of a suite whose requirements do not hold, with the first one that does not; or,
     * when fixtures have requirements and there is no project to answer them, why.
     *
     * @param array<string, string> $sources real path => contents, as the run reads them
     * @return array<string, string>|string real path => reason, or why nothing can be answered
     */
    public static function skipped(Suite $suite, array $sources, string $psalm): array|string
    {
        $skipped = [];
        $runtime = null;

        foreach ($suite->fixtures as $fixture) {
            $requirements = SourceIndex::fromContents($sources[$fixture] ?? '')->requirements;

            if ($requirements === []) {
                continue;
            }

            try {
                $runtime ??= ProjectRuntime::ofPsalm($psalm);
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }

            $reason = self::unmet($requirements, $runtime);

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
    public static function unmet(array $requirements, ProjectRuntime $runtime): ?string
    {
        foreach ($requirements as $requirement) {
            $reason = $requirement['kind'] === 'package'
                ? self::packageMissing($requirement['name'], $requirement['constraint'], $runtime)
                : self::symbolMissing($requirement['kind'], $requirement['name'], $runtime);

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * As PHP's class_exists(), interface_exists(), trait_exists() and enum_exists() answer it, for a
     * symbol already declared or one the project's autoloader maps; never through another project's.
     */
    private static function symbolMissing(string $kind, string $name, ProjectRuntime $runtime): ?string
    {
        $missing = \sprintf('requires %s %s, which does not exist here', $kind, $name);

        try {
            // mapped by the project's autoloader, or already declared (PHP, an extension, a loaded class)
            if ($runtime->fileOf($name) === null && !\class_exists($name, false) && !\interface_exists($name, false) && !\trait_exists($name, false)) {
                return $missing;
            }

            $exists = match ($kind) {
                'interface' => \interface_exists($name),
                'trait' => \trait_exists($name),
                'enum' => \enum_exists($name),
                default => \class_exists($name),
            };
        } catch (\Throwable $e) {
            return \sprintf('requires %s %s, which fails to load: %s', $kind, $name, $e->getMessage());
        }

        return $exists ? null : $missing;
    }

    private static function packageMissing(string $name, ?string $constraint, ProjectRuntime $runtime): ?string
    {
        if (!$runtime->isInstalled($name)) {
            return \sprintf('requires %s%s, which is not installed', $name, $constraint === null ? '' : ' ' . $constraint);
        }

        if ($constraint === null || $runtime->satisfies($name, $constraint)) {
            return null;
        }

        return \sprintf('requires %s %s, installed: %s', $name, $constraint, (string) $runtime->prettyVersion($name));
    }
}
