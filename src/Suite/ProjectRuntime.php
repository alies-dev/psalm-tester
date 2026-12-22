<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use Composer\Autoload\ClassLoader;

/**
 * The Composer installation the analysing Psalm belongs to, read as data: its packages
 * (vendor/composer/installed.php) and its class map, to find a class's file without loading it.
 * Requirements are evaluated against it in a child process (Requirements), never in psalm-tester's
 * own process.
 *
 * @internal
 * @psalm-type Installed = array{versions: array<string, array{pretty_version?: string, install_path?: string}>}
 */
final readonly class ProjectRuntime
{
    /**
     * @param Installed $installed
     */
    private function __construct(
        public string $vendor,
        private array $installed,
        private ClassLoader $loader,
    ) {}

    /**
     * The vendor directory of vendor/bin/psalm (Composer's proxy) or vendor/vimeo/psalm/psalm, read
     * from the path as given and from its real path. Only one of them may be a Composer vendor
     * directory (a vimeo/psalm symlinked from a path repository resolves out of it); two different
     * ones, such as a bin/psalm symlinked to another installation's proxy, leave it undecided.
     *
     * @throws \RuntimeException naming why the Psalm binary has no project to answer for
     */
    public static function ofPsalm(string $psalm): self
    {
        $real = \realpath($psalm);
        $vendors = [];

        foreach ([$psalm, $real === false ? $psalm : $real] as $path) {
            $directory = \dirname($path);
            $vendor = \basename($directory) === 'bin' ? \dirname($directory) : \dirname($directory, 2);

            if (\is_file($vendor . '/composer/installed.php') && \is_file($vendor . '/autoload.php')) {
                $vendors[(string) \realpath($vendor)] = true;
            }
        }

        if (\count($vendors) > 1) {
            throw new \RuntimeException(\sprintf('%s and its real path belong to different Composer vendor directories (%s), so `requires` cannot be answered.', $psalm, \implode(', ', \array_keys($vendors))));
        }

        if ($vendors === []) {
            throw new \RuntimeException(\sprintf('%s is not in a Composer vendor directory, so `requires` cannot be answered for the project it analyses.', $psalm));
        }

        return self::read(\array_key_first($vendors));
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

    /**
     * @throws \RuntimeException
     */
    private static function read(string $vendor): self
    {
        /**
         * @var mixed $data Composer's own data file
         * @psalm-suppress UnresolvableInclude
         */
        $data = require $vendor . '/composer/installed.php';

        if (!\is_array($data) || !\is_array($data['versions'] ?? null)) {
            throw new \RuntimeException(\sprintf('%s/composer/installed.php is not Composer installation data.', $vendor));
        }

        // Composer's generated maps, a loader that is never registered
        $loader = new ClassLoader($vendor);
        $maps = ['autoload_namespaces.php' => 'set', 'autoload_psr4.php' => 'setPsr4'];

        foreach ($maps as $file => $method) {
            /**
             * @var mixed $map
             * @psalm-suppress UnresolvableInclude
             */
            $map = \is_file($vendor . '/composer/' . $file) ? require $vendor . '/composer/' . $file : [];

            /** @var mixed $paths */
            foreach (\is_array($map) ? $map : [] as $prefix => $paths) {
                if (\is_string($prefix) && (\is_string($paths) || \is_array($paths))) {
                    /** @var list<string>|string $paths */
                    $method === 'set' ? $loader->set($prefix, $paths) : $loader->setPsr4($prefix, $paths);
                }
            }
        }

        /**
         * @var mixed $classMap
         * @psalm-suppress UnresolvableInclude
         */
        $classMap = \is_file($vendor . '/composer/autoload_classmap.php') ? require $vendor . '/composer/autoload_classmap.php' : [];

        if (\is_array($classMap)) {
            /** @var array<string, string> $classMap */
            $loader->addClassMap($classMap);
        }

        /** @var Installed $data */
        return new self($vendor, $data, $loader);
    }
}
