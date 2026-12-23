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
     * @param ?\Closure(\DOMElement, \Closure(string): \DOMElement): ?string $edit a further change to
     *        the root, given a factory for elements in its namespace; returns why it cannot be made
     * @return self|string the copy, or why there is none
     */
    public static function write(string $config, ?\Closure $edit = null): self|string
    {
        $source = \realpath($config);
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = true;
        $internalErrors = \libxml_use_internal_errors(true);
        \libxml_clear_errors();

        try {
            $root = $source !== false && $dom->load($source, \LIBXML_NONET) ? $dom->documentElement : null;

            if ($root === null || $source === false) {
                return 'psalm.xml does not load, so the polyfill plugin cannot be added to it.';
            }

            // elements with an xml:base of their own, held so that their wrappers keep their ids
            $based = [];

            foreach ($dom->getElementsByTagName('*') as $element) {
                if ($element->hasAttributeNS(self::XML, 'base')) {
                    $based[\spl_object_id($element)] = $element;
                }
            }

            if ($dom->getElementsByTagNameNS(self::XINCLUDE, 'include')->length > 0 && ($dom->xinclude(\LIBXML_NONET) === false || \libxml_get_errors() !== [])) {
                $error = \libxml_get_errors()[0] ?? null;

                return \sprintf('The XIncludes of psalm.xml do not expand%s, so the polyfill plugin cannot be added to it.', $error === null ? '' : ': ' . \trim($error->message));
            }
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($internalErrors);
        }

        /** @var array<int, \DOMElement> $added the elements the copy adds, by object id */
        $added = [];
        $namespace = $root->namespaceURI;
        $element = static function (string $name) use ($dom, $namespace, &$added): \DOMElement {
            $created = $namespace === null ? $dom->createElement($name) : $dom->createElementNS($namespace, $name);
            $added[\spl_object_id($created)] = $created;

            return $created;
        };
        $plugins = null;

        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'plugins') {
                $plugins = $child;

                break;
            }
        }

        if ($plugins === null) {
            $plugins = $element('plugins');
            $root->appendChild($plugins);
        }

        $entry = $element('pluginClass');
        $entry->setAttribute('class', EntryPoint::class);
        $plugins->appendChild($entry);
        $problem = $edit === null ? null : $edit($root, $element);

        if ($problem !== null) {
            return $problem;
        }

        $origins = [];

        foreach ($dom->getElementsByTagName('*') as $node) {
            $origins[] = isset($added[\spl_object_id($node)]) ? null : [self::file($node->baseURI ?? '', $source), $node->getLineNo()];

            // the base the expansion recorded; Psalm reads paths from the config's directory either way
            if (!isset($based[\spl_object_id($node)]) && $node->hasAttributeNS(self::XML, 'base')) {
                $node->removeAttributeNS(self::XML, 'base');
            }
        }

        $xml = (string) $dom->saveXML();

        // DOMDocument writes a declaration the original may not have
        if (!\str_starts_with(\ltrim((string) \file_get_contents($source), "\u{FEFF}"), '<?xml')) {
            $xml = \substr($xml, (int) \strpos($xml, "\n") + 1);
        }

        $path = \dirname($source) . '/.psalm-tester-' . \bin2hex(\random_bytes(6)) . '.xml';

        if (@\file_put_contents($path, $xml) !== \strlen($xml)) {
            @\unlink($path);

            return 'Failed to write a copy of psalm.xml beside it.';
        }

        $copy = new \DOMDocument();
        $copy->loadXML($xml);
        $lines = [];
        $index = 0;

        foreach ($copy->getElementsByTagName('*') as $node) {
            $origin = $origins[$index++] ?? null;

            if ($origin !== null) {
                $lines[] = [$node->getLineNo(), ...$origin];
            }
        }

        return new self($path, $source, $lines);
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

    public function remove(): void
    {
        @\unlink($this->path);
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
