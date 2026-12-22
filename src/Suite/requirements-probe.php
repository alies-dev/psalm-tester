<?php

declare(strict_types=1);

/*
 * Answers `requires` directives in a child process that loads only the selected project's
 * autoloader (argv[1]), so psalm-tester's own classes and packages never answer for the project.
 * Reads a JSON list of requirements on stdin, writes a JSON list of reasons (null: met).
 */

/**
 * The vendor/autoload.php psalm-tester passes: its own child process, not input from someone else.
 *
 * @psalm-taint-escape include
 */
$autoload = $argv[1] ?? '';

/** @psalm-suppress UnresolvableInclude the selected project's autoloader */
require $autoload;

/** @var mixed $requirements */
$requirements = json_decode((string) stream_get_contents(STDIN), true);
$answers = [];

/** @var mixed $requirement */
foreach (is_array($requirements) ? $requirements : [] as $requirement) {
    /** @var mixed $kind */
    $kind = is_array($requirement) ? $requirement['kind'] ?? null : null;
    /** @var mixed $name */
    $name = is_array($requirement) ? $requirement['name'] ?? null : null;
    /** @var mixed $constraint */
    $constraint = is_array($requirement) ? $requirement['constraint'] ?? null : null;

    if (!is_string($kind) || !is_string($name) || ($constraint !== null && !is_string($constraint))) {
        $answers[] = 'a requirement the probe cannot read';

        continue;
    }


    try {
        if ($kind === 'package') {
            if (!Composer\InstalledVersions::isInstalled($name)) {
                $answers[] = sprintf('requires %s%s, which is not installed', $name, $constraint === null ? '' : ' ' . $constraint);
            } elseif ($constraint !== null && !Composer\InstalledVersions::satisfies(new Composer\Semver\VersionParser(), $name, $constraint)) {
                $answers[] = sprintf('requires %s %s, installed: %s', $name, $constraint, (string) Composer\InstalledVersions::getPrettyVersion($name));
            } else {
                $answers[] = null;
            }

            continue;
        }

        $exists = match ($kind) {
            'interface' => interface_exists($name),
            'trait' => trait_exists($name),
            'enum' => enum_exists($name),
            default => class_exists($name),
        };
        $answers[] = $exists ? null : sprintf('requires %s %s, which does not exist here', $kind, $name);
    } catch (Throwable $e) {
        $answers[] = sprintf('requires %s %s, which fails to load: %s', $kind, $name, $e->getMessage());
    }
}

fwrite(STDOUT, json_encode($answers, JSON_THROW_ON_ERROR));
