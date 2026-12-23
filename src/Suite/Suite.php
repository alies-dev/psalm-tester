<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\Polyfill\VerifyPlugin;

/**
 * A suite directory: psalm.xml, fixtures/ (one test per file) and the optional support/. The
 * inventory comes from disk, independent of what Psalm visits.
 *
 * @internal
 */
final readonly class Suite
{
    /**
     * @param list<string> $pluginClasses <pluginClass> entries of psalm.xml
     * @param list<string> $fixtures real paths, sorted
     * @param list<string> $support real paths, sorted
     * @param bool $handlesCarrier psalm.xml has an issue handler for the polyfill's PsalmTesterWitness
     * @param bool $reportsInfo false when psalm.xml sets reportInfo to anything but true
     * @param ?array{paths: list<string>, total: int, others: list<string>} $scope a scoped run: the selected
     *     fixtures and directories inside fixtures/ ($fixtures holds what they select), how many fixtures
     *     the suite has and the ones left out, as they were when the suite was loaded; null for the whole suite
     */
    private function __construct(
        public string $directory,
        public string $config,
        public array $pluginClasses,
        public array $fixtures,
        public array $support,
        public bool $handlesCarrier,
        public bool $reportsInfo,
        public ?array $scope = null,
    ) {}

    /**
     * @throws \InvalidArgumentException when $directory is not a suite
     */
    public static function load(string $directory): self
    {
        $real = \realpath($directory);

        if ($real === false || !self::isSuite($real)) {
            throw new \InvalidArgumentException(\sprintf('%s is not a suite: it needs psalm.xml and fixtures/.', $directory));
        }

        [$plugins, $handlesCarrier, $reportsInfo] = self::readConfig($real . '/psalm.xml');

        return new self(
            $real,
            $real . '/psalm.xml',
            $plugins,
            self::phpFiles($real . '/fixtures'),
            self::phpFiles($real . '/support'),
            $handlesCarrier,
            $reportsInfo,
        );
    }

    /**
     * The suite holding $path (a suite directory, its psalm.xml, a fixture or a directory inside
     * fixtures/), found by walking up to the directory with psalm.xml and fixtures/.
     *
     * @throws \InvalidArgumentException
     */
    public static function containing(string $path): self
    {
        $real = \realpath($path);

        if ($real === false) {
            throw new \InvalidArgumentException(\sprintf('%s does not exist.', $path));
        }

        for ($dir = \is_dir($real) ? $real : \dirname($real); ; $dir = \dirname($dir)) {
            if (self::isSuite($dir)) {
                return self::load($dir);
            }

            if (\dirname($dir) === $dir) {
                throw new \InvalidArgumentException(\sprintf('%s is not inside a suite (a directory with psalm.xml and fixtures/).', $path));
            }
        }
    }

    /**
     * The suite narrowed to the fixtures $paths select (real paths of fixtures or directories inside
     * fixtures/): Psalm analyses them and support/ only.
     *
     * @param list<string> $paths
     */
    public function scoped(array $paths): self
    {
        $selected = \array_values(\array_filter($this->fixtures, static function (string $fixture) use ($paths): bool {
            foreach ($paths as $path) {
                if ($fixture === $path || \str_starts_with($fixture, $path . \DIRECTORY_SEPARATOR)) {
                    return true;
                }
            }

            return false;
        }));

        return new self($this->directory, $this->config, $this->pluginClasses, $selected, $this->support, $this->handlesCarrier, $this->reportsInfo, ['paths' => $paths, 'total' => \count($this->fixtures), 'others' => \array_values(\array_diff($this->fixtures, $selected))]);
    }

    /**
     * The bytes of every inventoried file and of psalm.xml, read now: the revision a run is about.
     *
     * @return array<string, string> real path => contents
     */
    public function snapshot(): array
    {
        $snapshot = [];

        foreach ([$this->config, ...$this->fixtures, ...$this->support] as $file) {
            $contents = @\file_get_contents($file);

            if ($contents === false) {
                throw new \RuntimeException(\sprintf('Failed to read %s.', $file));
            }

            $snapshot[$file] = $contents;
        }

        return $snapshot;
    }

    public function contains(string $file): bool
    {
        return \in_array($file, $this->fixtures, true) || \in_array($file, $this->support, true);
    }

    private static function isSuite(string $dir): bool
    {
        return \is_file($dir . '/psalm.xml') && \is_dir($dir . '/fixtures');
    }

    /**
     * What the runner needs from psalm.xml: the plugin entry points, whether it handles the
     * polyfill's issue type, and whether it reports infos (Psalm reads a boolean attribute as true only
     * for "true" and "1").
     *
     * @return array{list<string>, bool, bool}
     */
    private static function readConfig(string $config): array
    {
        $dom = new \DOMDocument();

        if (!@$dom->load($config)) {
            return [[], false, true];
        }

        // an include that does not expand leaves the run unchecked (ConfigCopy)
        @$dom->xinclude();
        $classes = [];
        $handlesCarrier = false;
        $root = $dom->documentElement;

        foreach ($dom->getElementsByTagName('pluginClass') as $element) {
            $classes[] = \ltrim($element->getAttribute('class'), '\\');
        }

        // Only a handler Psalm reads: a child of the root's <issueHandlers>, not plugin configuration.
        foreach ($root === null ? [] : $root->childNodes as $section) {
            if (!$section instanceof \DOMElement || $section->localName !== 'issueHandlers') {
                continue;
            }

            foreach ($section->childNodes as $handler) {
                if ($handler instanceof \DOMElement) {
                    $name = $handler->localName === 'PluginIssue' ? $handler->getAttribute('name') : $handler->localName;
                    $handlesCarrier = $handlesCarrier || $name === VerifyPlugin::CARRIER;
                }
            }
        }

        $reportsInfo = $root === null || !$root->hasAttribute('reportInfo') || \in_array($root->getAttribute('reportInfo'), ['true', '1'], true);

        return [$classes, $handlesCarrier, $reportsInfo];
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $dir): array
    {
        if (!\is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && \strtolower($file->getExtension()) === 'php') {
                $files[] = (string) $file->getRealPath();
            }
        }

        \sort($files, \SORT_STRING);

        return $files;
    }
}
