<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use Composer\Autoload\ClassLoader;
use Composer\Semver\VersionParser;

/**
 * The Composer installation the analysing Psalm belongs to: its packages (from its
 * vendor/composer/installed.php, as Composer's InstalledVersions reads them) and its autoloader,
 * which must be registered in this process (psalm-tester installed in that project). Requirements
 * are answered here, so they describe what that Psalm analyses with, never psalm-tester's own
 * installation.
 *
 * @internal
 * @psalm-type Installed = array{versions: array<string, array{pretty_version?: string, version?: string, reference?: ?string, install_path?: string, dev_requirement?: bool, aliases?: list<string>, replaced?: list<string>, provided?: list<string>}>}
 */
final readonly class ProjectRuntime
{
    /**
     * @param Installed $installed
     */
    private function __construct(
        private array $installed,
        private ClassLoader $loader,
    ) {}

    /**
     * @throws \RuntimeException naming why the Psalm binary has no project to answer for
     */
    public static function ofPsalm(string $psalm): self
    {
        $real = \realpath($psalm);
        $directory = $real === false ? \dirname($psalm) : \dirname($real);
        // vendor/bin/psalm (Composer's proxy) or vendor/vimeo/psalm/psalm
        $vendor = \basename($directory) === 'bin' ? \dirname($directory) : \dirname($directory, 2);
        $installed = $vendor . '/composer/installed.php';

        if (!\is_file($installed)) {
            throw new \RuntimeException(\sprintf('%s is not in a Composer vendor directory, so `requires` cannot be answered for the project it analyses.', $psalm));
        }

        /** @var mixed $data Composer's own data file */
        $data = require $installed;

        if (!\is_array($data) || !\is_array($data['versions'] ?? null)) {
            throw new \RuntimeException(\sprintf('%s is not Composer installation data.', $installed));
        }

        $loader = null;

        foreach (ClassLoader::getRegisteredLoaders() as $directory => $registered) {
            if (\realpath($directory) === \realpath($vendor)) {
                $loader = $registered;
            }
        }

        if ($loader === null) {
            throw new \RuntimeException(\sprintf('The autoloader of %s is not loaded in psalm-tester\'s process (install psalm-tester in that project), so `requires` cannot be answered for it.', $vendor));
        }

        /** @var Installed $data */
        return new self($data, $loader);
    }

    public function isInstalled(string $package): bool
    {
        return isset($this->installed['versions'][$package]);
    }

    /**
     * @throws \UnexpectedValueException for a constraint Composer cannot read
     */
    public function satisfies(string $package, string $constraint): bool
    {
        $entry = $this->installed['versions'][$package] ?? null;

        if ($entry === null) {
            return false;
        }

        $ranges = [...(isset($entry['version']) ? [$entry['version']] : []), ...$entry['aliases'] ?? [], ...$entry['replaced'] ?? [], ...$entry['provided'] ?? []];
        $parser = new VersionParser();

        return $ranges !== [] && $parser->parseConstraints($constraint)->matches($parser->parseConstraints(\implode(' || ', $ranges)));
    }

    public function prettyVersion(string $package): ?string
    {
        return $this->installed['versions'][$package]['pretty_version'] ?? null;
    }

    /**
     * The file the project's autoloader maps $class to, without loading it.
     */
    public function fileOf(string $class): ?string
    {
        $file = $this->loader->findFile($class);

        if (!\is_string($file)) {
            return null;
        }

        $real = \realpath($file);

        return $real === false ? $file : $real;
    }

    /**
     * The package a file of the vendor directory belongs to: the deepest install path that holds it
     * (the root package's holds vendor/ too).
     */
    public function packageOf(string $file): ?string
    {
        $owner = null;
        $longest = 0;

        foreach ($this->installed['versions'] as $package => $entry) {
            $path = isset($entry['install_path']) ? \realpath($entry['install_path']) : false;

            if ($path !== false && \str_starts_with($file, $path . '/') && \strlen($path) > $longest) {
                $owner = $package;
                $longest = \strlen($path);
            }
        }

        return $owner;
    }
}
