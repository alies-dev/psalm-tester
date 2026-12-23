<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\Polyfill\EntryPoint;

/**
 * The suite's psalm.xml as Psalm reads it, with the polyfill's entry point in the `<plugins>`
 * section Psalm consumes (the first), written beside the file psalm.xml resolves to: Psalm reads
 * relative paths from that directory. XIncludes are expanded first, since the section can come from
 * an included file. Nothing is added before the original content, so the lines stay where they were
 * unless an include was expanded; locate() maps any line of the copy back to where it was written.
 *
 * @internal
 */
final readonly class ConfigCopy
{
    private const XINCLUDE = 'http://www.w3.org/2001/XInclude';
    private const XML = 'http://www.w3.org/XML/1998/namespace';
    // libxml's XML_PARSE_NOBASEFIX, which PHP does not name: no xml:base on included elements
    private const NO_BASE_FIX = 1 << 18;

    /**
     * @param string $source the real path of the suite's psalm.xml
     * @param list<array{int, string, int}> $lines per element of the copy, in document order: its line, then the file and line it was written at
     */
    private function __construct(
        public string $path,
        public string $source,
        private array $lines,
    ) {}

    /**
     * A new path for a copy beside the file $config resolves to, or null when it does not exist.
     */
    public static function pathBeside(string $config): ?string
    {
        $source = \realpath($config);

        return $source === false ? null : \dirname($source) . \DIRECTORY_SEPARATOR . '.psalm-tester-' . \bin2hex(\random_bytes(6)) . '.xml';
    }

    /**
     * @param string $path from pathBeside(), written last
     * @param ?\Closure(\DOMElement, \Closure(string): \DOMElement): ?string $edit a further change to
     *        the root, given a factory for elements in its namespace; returns why it cannot be made
     * @return self|string the copy, or why there is none
     */
    public static function write(string $config, string $path, ?\Closure $edit = null): self|string
    {
        $source = \realpath($config);

        if ($source === false) {
            return 'psalm.xml does not load, so the polyfill plugin cannot be added to it.';
        }

        // The copy keeps the xml:base attributes the files have; the expansion that tells which file
        // an element comes from adds its own, so it is a second document.
        try {
            $dom = self::expand($source);
            $located = self::expand($source, true);
        } catch (\RuntimeException $e) {
            return \sprintf('psalm.xml %s, so the polyfill plugin cannot be added to it.', $e->getMessage());
        }

        $root = $dom->documentElement ?? throw new \LogicException('a loaded document has a root');
        /** @var array<int, array{\DOMElement, string, int}> $origins by object id: the element (so the id stays its own), file, line */
        $origins = [];
        /** @var array<int, array{\DOMElement, string}> $files the file of each element of $located, by object id */
        $files = [];
        $elements = $dom->getElementsByTagName('*');

        // before any change: an element whose xml:base only the expansion has starts an included file
        foreach ($located->getElementsByTagName('*') as $index => $node) {
            $element = $elements->item($index);

            if ($element === null) {
                continue;
            }

            $parent = $node->parentNode;
            $file = $node->hasAttributeNS(self::XML, 'base') && $node->getAttributeNS(self::XML, 'base') !== $element->getAttributeNS(self::XML, 'base')
                ? self::file($node->baseURI ?? '', $source)
                : ($parent instanceof \DOMElement ? $files[\spl_object_id($parent)][1] ?? $source : $source);
            $files[\spl_object_id($node)] = [$node, $file];
            $origins[\spl_object_id($element)] = [$element, $file, $node->getLineNo()];
        }

        $namespace = $root->namespaceURI;
        $create = static fn(string $name): \DOMElement => $namespace === null ? $dom->createElement($name) : $dom->createElementNS($namespace, $name);
        $plugins = null;

        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'plugins') {
                $plugins = $child;

                break;
            }
        }

        if ($plugins === null) {
            $plugins = $create('plugins');
            $root->appendChild($plugins);
        }

        $entry = $create('pluginClass');
        $entry->setAttribute('class', EntryPoint::class);
        $plugins->appendChild($entry);
        $problem = $edit === null ? null : $edit($root, $create);

        if ($problem !== null) {
            return $problem;
        }

        $xml = (string) $dom->saveXML();

        // DOMDocument writes a declaration the original may not have
        if (!\str_starts_with(\ltrim((string) \file_get_contents($source), "\u{FEFF}"), '<?xml')) {
            $xml = \substr($xml, (int) \strpos($xml, "\n") + 1);
        }

        $copy = new \DOMDocument();
        $copy->loadXML($xml);
        $copied = $copy->getElementsByTagName('*');
        $lines = [];

        foreach ($dom->getElementsByTagName('*') as $index => $element) {
            $origin = $origins[\spl_object_id($element)] ?? null;
            $line = $copied->item($index)?->getLineNo();

            if ($origin !== null && $line !== null) {
                $lines[] = [$line, $origin[1], $origin[2]];
            }
        }

        if (@\file_put_contents($path, $xml) !== \strlen($xml)) {
            @\unlink($path);

            return 'Failed to write a copy of psalm.xml beside it.';
        }

        // the spelling Psalm reports it by
        $real = \realpath($path);

        return new self($real === false ? $path : $real, $source, $lines);
    }

    /**
     * Rewrites what Psalm printed about the copy (its path, the line of a config error) as what it
     * says about psalm.xml or the included file the line comes from.
     */
    public function relocateText(string $text): string
    {
        if (!\str_contains($text, $this->path)) {
            return $text;
        }

        $text = (string) \preg_replace_callback('/Error on line (\d+)/', function (array $match): string {
            [$file, $line] = $this->locate($this->path, (int) $match[1]);

            return 'Error on line ' . $line . ($file === $this->source ? '' : ' of ' . $file);
        }, $text);

        return \str_replace($this->path, $this->source, $text);
    }

    /**
     * Where a position Psalm reported was written: positions in the copy map to the element that
     * starts on or before that line.
     *
     * @return array{string, int} file and line
     */
    public function locate(string $file, int $line): array
    {
        if ($file !== $this->path) {
            return [$file, $line];
        }

        $at = [$this->source, $line];

        foreach ($this->lines as [$copyLine, $origin, $originLine]) {
            if ($copyLine > $line) {
                break;
            }

            $at = [$origin, $originLine + $line - $copyLine];
        }

        return $at;
    }

    /**
     * The XML file with its XIncludes expanded as Psalm expands them: warnings (an include with a
     * fallback) pass, errors do not. Included elements get no xml:base unless $baseFix.
     *
     * @throws \RuntimeException why there is no document, to follow the file's name: "does not load"
     */
    public static function expand(string $source, bool $baseFix = false): \DOMDocument
    {
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = true;
        $internalErrors = \libxml_use_internal_errors(true);
        \libxml_clear_errors();

        try {
            if (!$dom->load($source, \LIBXML_NONET) || $dom->documentElement === null) {
                throw new \RuntimeException('does not load');
            }

            if ($dom->getElementsByTagNameNS(self::XINCLUDE, 'include')->length > 0) {
                $dom->xinclude(\LIBXML_NOWARNING | \LIBXML_NONET | ($baseFix ? 0 : self::NO_BASE_FIX));

                foreach (\libxml_get_errors() as $error) {
                    if ($error->level >= \LIBXML_ERR_ERROR) {
                        throw new \RuntimeException('has XIncludes that do not expand: ' . \trim($error->message));
                    }
                }
            }

            return $dom;
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($internalErrors);
        }
    }

    private static function file(string $uri, string $source): string
    {
        if ($uri === '') {
            return $source;
        }

        $path = \str_starts_with($uri, 'file://') ? \rawurldecode(\substr($uri, 7)) : $uri;

        $real = \realpath($path);

        return $real === false ? $path : $real;
    }
}
