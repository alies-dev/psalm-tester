<?php

declare(strict_types=1);

/*
 * Answers `requires` directives in a child process that loads only the selected project's
 * autoloader (argv[1]), so psalm-tester's own classes and packages never answer for the project.
 * Reads a JSON list of requirements on stdin. Prints, last, the nonce (argv[2]), a JSON list with a
 * reason per requirement (null: met) and the nonce again. Anything that throws is no answer: the
 * list is not printed.
 */

/**
 * The vendor/autoload.php psalm-tester passes: its own child process, not input from someone else.
 *
 * @psalm-taint-escape include
 */
$autoload = $argv[1] ?? '';
$nonce = $argv[2] ?? '';

/** @var mixed $requirements */
$requirements = json_decode((string) stream_get_contents(STDIN), true);
$answers = [];

try {
    /** @psalm-suppress UnresolvableInclude the selected project's autoloader */
    require $autoload;

    if (!is_array($requirements)) {
        throw new RuntimeException('no requirements to answer');
    }

    $platform = require __DIR__ . '/requirements-platform.php';

    /** @var mixed $requirement */
    foreach ($requirements as $requirement) {
        /** @var mixed $kind */
        $kind = is_array($requirement) ? $requirement['kind'] ?? null : null;
        /** @var mixed $name */
        $name = is_array($requirement) ? $requirement['name'] ?? null : null;
        /** @var mixed $constraint */
        $constraint = is_array($requirement) ? $requirement['constraint'] ?? null : null;

        if (!is_string($kind) || !is_string($name) || ($constraint !== null && !is_string($constraint))) {
            throw new RuntimeException('a requirement the probe cannot read');
        }

        if ($kind === 'php') {
            $answers[] = Composer\Semver\Semver::satisfies($platform['version'](PHP_VERSION), (string) $constraint) ? null : sprintf('requires php %s, running: %s', (string) $constraint, PHP_VERSION);

            continue;
        }

        if ($kind === 'extension') {
            $loaded = $platform['extension']($name);
            $version = $loaded === null ? false : phpversion($loaded);

            if ($loaded === null) {
                $answers[] = sprintf('requires ext-%s%s, which is not loaded', $name, $constraint === null ? '' : ' ' . $constraint);
            } elseif ($constraint !== null && ($version === false || !Composer\Semver\Semver::satisfies($platform['version']($version), $constraint))) {
                $answers[] = sprintf('requires ext-%s %s, loaded: %s', $name, $constraint, $version === false ? 'no version' : $version);
            } else {
                $answers[] = null;
            }

            continue;
        }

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
    }
    fwrite(STDOUT, "\n" . $nonce . json_encode($answers, JSON_THROW_ON_ERROR) . $nonce . "\n");
} catch (Throwable $e) {
    // a probe that throws says nothing about the requirement: no answers
    fwrite(STDERR, sprintf('%s: %s', $e::class, $e->getMessage()));
}
