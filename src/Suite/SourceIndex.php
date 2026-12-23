<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use Composer\Semver\VersionParser;

/**
 * The expectations of one file, read from PHP tokens: `// error:` markers (comment tokens only;
 * `// error: A, B "text"` lists several, each taking its own issue)
 * and the calls that name Psalm\Testing\assertType(), keyed by the byte offset of the call. Names
 * resolve like PHP resolves them: namespace, `use function` (aliases included) and `use` imports for
 * qualified names, so another namespace's assertType() is not a site.
 *
 * A trailing marker applies to its own line; a marker on a line of its own applies to the next
 * line of code, so stacked marker lines all apply to that line.
 *
 * Directives, `// psalm-tester: requires vendor/package [constraint]` and
 * `// psalm-tester: requires class|interface|trait|enum Name`, are `//` or `#` comment lines before
 * the first statement (`declare(...);` may come first); anywhere else, or in a block comment, they
 * are malformed.
 *
 * @internal
 * @psalm-type Requirement = array{line: int, kind: 'package'|'php'|'extension'|'class'|'interface'|'trait'|'enum', name: string, constraint: ?string}
 * @psalm-type Marker = array{line: int, type: string, text: ?string, offset: int, comment: string}
 * @psalm-type Site = array{offset: int, line: int, placeholder: ?int}
 * @psalm-type Malformed = array{line: int, comment: string, problem: string}
 * @psalm-type Token = array{id: ?int, text: string, offset: int, line: int}
 */
final readonly class SourceIndex
{
    public const PLACEHOLDER = '?';
    /** A Composer package name, vendor/package, as Composer validates it */
    public const PACKAGE = '[a-z0-9](?:[_.-]?[a-z0-9]+)*/[a-z0-9](?:(?:[_.]|-{1,2})?[a-z0-9]+)*';
    private const FUNCTION = 'psalm\\testing\\asserttype';

    /**
     * @param list<Marker> $markers type '?' is a placeholder
     * @param list<Site> $sites placeholder: offset of an `'?'` $expected argument
     * @param list<Malformed> $malformed
     * @param list<int> $strings lines naming Psalm\Testing\assertType in a string, a call Psalm may not analyse
     * @param list<Requirement> $requirements
     */
    private function __construct(
        public string $contents,
        public array $markers,
        public array $sites,
        public array $malformed,
        public array $strings,
        public array $requirements,
    ) {}

    public static function fromContents(string $contents): self
    {
        $tokens = [];
        $offset = 0;
        $line = 1;

        foreach (\token_get_all($contents) as $token) {
            $text = \is_array($token) ? $token[1] : $token;
            $tokens[] = ['id' => \is_array($token) ? $token[0] : null, 'text' => $text, 'offset' => $offset, 'line' => $line];
            $offset += \strlen($text);
            $line += \substr_count($text, "\n");
        }

        /** @var list<Marker> $markers */
        $markers = [];
        $sites = [];
        $malformed = [];
        $strings = [];
        /** @var list<array{int, array{type: string, text: ?string, offset: int, comment: string}}> $pending own line, marker without its target line */
        $pending = [];
        $lastLine = 0;
        $previous = null;
        $depth = 0;
        $useDepth = 0;
        $namespace = '';
        /** @var array{function: array<string, string>, class: array<string, string>} $imports lowercase alias => lowercase name */
        $imports = ['function' => [], 'class' => []];
        $requirements = [];
        $statements = false;
        // 0: not in a declare, 1: in its header, 2: after its `)`
        $declare = 0;
        $parentheses = 0;

        foreach ($tokens as $i => $token) {
            $id = $token['id'];

            if ($id === \T_WHITESPACE) {
                continue;
            }

            // Only punctuation tokens: a brace inside inline HTML or a string is text.
            if (($id === null && $token['text'] === '{') || $id === \T_CURLY_OPEN || $id === \T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            } elseif ($id === null && $token['text'] === '}') {
                --$depth;
            } elseif ($id === \T_NAMESPACE && ($next = self::nextSignificant($tokens, $i)) !== null && \in_array($tokens[$next]['id'], [\T_STRING, \T_NAME_QUALIFIED, null], true)) {
                $namespace = $tokens[$next]['id'] === null ? '' : \strtolower($tokens[$next]['text']);
                $after = $tokens[self::nextSignificant($tokens, $next) ?? $next];
                $braced = ($tokens[$next]['id'] === null && $tokens[$next]['text'] === '{') || ($after['id'] === null && $after['text'] === '{');
                $useDepth = $braced ? $depth + 1 : $depth;
                $imports = ['function' => [], 'class' => []];
            } elseif ($id === \T_USE && $depth === $useDepth && ($tokens[self::nextSignificant($tokens, $i) ?? $i]['text'] ?? '') !== '(') {
                $imports = self::imports($tokens, $i, $imports);
            }

            if ($id === \T_COMMENT && \preg_match('/^(?:\/\/|#(?!\[))\s*psalm-tester:(.*)$/s', $token['text'], $match) === 1) {
                $requirement = $statements || $declare !== 0 ? 'a directive goes before the first statement (after `declare(...);` if there is one)' : self::parseRequirement(\trim($match[1]), $token['line']);

                if (\is_string($requirement)) {
                    $malformed[] = ['line' => $token['line'], 'comment' => $token['text'], 'problem' => $requirement];
                } else {
                    $requirements[] = $requirement;
                }
            }

            if (($id === \T_COMMENT || $id === \T_DOC_COMMENT) && \preg_match('/^\/\*\*?\s*psalm-tester:/', $token['text']) === 1) {
                $malformed[] = ['line' => $token['line'], 'comment' => $token['text'], 'problem' => 'a directive is a `//` or `#` comment line, not a block comment'];
            }

            // Only `declare(...);` keeps the directives' window open: the header ends at its matching `)`,
            // and anything but `;` after it (a `{` or `:` block) starts the code.
            if (\in_array($id, [\T_COMMENT, \T_DOC_COMMENT, \T_OPEN_TAG], true)) {
                // neither code nor part of a declare
            } elseif ($id === \T_DECLARE && !$statements && $declare === 0) {
                $declare = 1;
                $parentheses = 0;
            } elseif ($declare === 1) {
                $parentheses += $token['text'] === '(' ? 1 : ($token['text'] === ')' ? -1 : 0);
                $declare = $token['text'] === ')' && $parentheses === 0 ? 2 : 1;
            } elseif ($declare === 2) {
                $declare = 0;
                $statements = $token['text'] !== ';';
            } else {
                $statements = true;
            }

            if ($id === \T_COMMENT && \preg_match('/^(?:\/\/|#(?!\[))\s*error:(.*)$/s', $token['text'], $match) === 1) {
                $parsed = self::parseMarker(\trim($match[1]));

                if (\is_string($parsed)) {
                    $malformed[] = ['line' => $token['line'], 'comment' => $token['text'], 'problem' => $parsed];
                } else {
                    foreach ($parsed as $item) {
                        $marker = ['type' => $item['type'], 'text' => $item['text'], 'offset' => $token['offset'], 'comment' => $token['text']];

                        if ($lastLine === $token['line']) {
                            $markers[] = ['line' => $token['line']] + $marker;
                        } else {
                            $pending[] = [$token['line'], $marker];
                        }
                    }
                }

                $lastLine = $token['line'];

                continue;
            }

            $lastLine = $token['line'] + \substr_count(\rtrim($token['text'], "\r\n"), "\n");

            if (\in_array($id, [\T_COMMENT, \T_DOC_COMMENT, \T_OPEN_TAG, \T_INLINE_HTML], true)) {
                continue;
            }

            foreach ($pending as [, $marker]) {
                $markers[] = ['line' => $token['line']] + $marker;
            }

            $pending = [];

            if ($id === \T_CONSTANT_ENCAPSED_STRING && \strtolower(\ltrim(\str_replace('\\\\', '\\', \substr($token['text'], 1, -1)), '\\')) === self::FUNCTION) {
                $strings[] = $token['line'];
            }

            if (self::isAssertTypeCall($tokens, $i, $previous, $namespace, $imports)) {
                $sites[] = ['offset' => $token['offset'], 'line' => $token['line'], 'placeholder' => self::placeholderOffset($tokens, $i)];
            }

            $previous = $id ?? $token['text'];
        }

        foreach ($pending as [$line, $marker]) {
            $malformed[] = ['line' => $line, 'comment' => $marker['comment'], 'problem' => 'no line of code follows this marker'];
        }

        return new self($contents, $markers, $sites, $malformed, $strings, $requirements);
    }

    public function hasExpectations(): bool
    {
        return $this->markers !== [] || $this->sites !== [];
    }

    /**
     * The longest part of $message a `//` comment can hold: no line break, no `?>`, which would
     * end the comment.
     */
    public static function markerText(string $message): string
    {
        // CR and LF only: a byte-mode \R also matches 0x85, which is inside UTF-8 characters (Å is C3 85)
        $parts = \preg_split('/\r\n|\r|\n|\?>/', $message) ?: [];
        \usort($parts, static fn(string $a, string $b): int => \strlen(\trim($b)) <=> \strlen(\trim($a)));

        return \trim($parts[0] ?? '');
    }

    /**
     * @return Requirement|string the requirement or what is wrong with the directive
     */
    private static function parseRequirement(string $directive, int $line): array|string
    {
        if (\preg_match('//u', $directive) !== 1) {
            return 'a directive that is not valid UTF-8';
        }

        if (\preg_match('/^requires\s+(class|interface|trait|enum)\s+\\\\?([A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*)$/', $directive, $match) === 1) {
            /** @var 'class'|'interface'|'trait'|'enum' $kind */
            $kind = $match[1];

            return ['line' => $line, 'kind' => $kind, 'name' => $match[2], 'constraint' => null];
        }

        // the running PHP and its extensions, by Composer's platform names: php, ext-<name>
        if (\preg_match('/^requires\s+(php|ext-([A-Za-z0-9_]+(?:-[A-Za-z0-9_]+)*))(?:\s+(.+))?$/', $directive, $platform) === 1) {
            $kind = $platform[1] === 'php' ? 'php' : 'extension';
            $constraint = isset($platform[3]) ? \trim($platform[3]) : null;

            if ($kind === 'php' && $constraint === null) {
                return 'expected `psalm-tester: requires php <constraint>`';
            }
        } elseif (\preg_match('~^requires\s+(' . self::PACKAGE . ')(?:\s+(.+))?$~', $directive, $match) === 1) {
            $kind = 'package';
            $constraint = isset($match[2]) ? \trim($match[2]) : null;
        } else {
            return 'expected `psalm-tester: requires vendor/package [constraint]`, `requires php <constraint>`, `requires ext-<name> [constraint]` or `requires class|interface|trait|enum Name`';
        }


        try {
            $constraint === null || (new VersionParser())->parseConstraints($constraint);
        } catch (\UnexpectedValueException $e) {
            return 'not a Composer version constraint: ' . $e->getMessage();
        }

        return ['line' => $line, 'kind' => $kind, 'name' => $kind === 'package' ? $match[1] : ($kind === 'php' ? 'php' : $platform[2]), 'constraint' => $constraint];
    }

    /**
     * The text of a marker for issues: `Type`, `Type "text"`, or a list of them separated by commas;
     * a text ends at the quote that a comma or the end of the marker follows, so it may hold commas.
     *
     * @param list<array{string, ?string}> $items issue type, text
     */
    public static function markerList(array $items): string
    {
        return \implode(', ', \array_map(static fn(array $item): string => $item[0] . ($item[1] === null ? '' : ' "' . $item[1] . '"'), $items));
    }

    /**
     * @return list<array{type: string, text: ?string}>|string the listed expectations or what is wrong
     */
    private static function parseMarker(string $marker): array|string
    {
        if ($marker === self::PLACEHOLDER) {
            return [['type' => self::PLACEHOLDER, 'text' => null]];
        }

        $items = [];

        if (\preg_match_all('/\G\s*([A-Za-z_][A-Za-z0-9_]*)(?:\s+"((?:(?!"\s*(?:,|$)).)+)")?\s*(,|$)/s', $marker, $matches, \PREG_SET_ORDER) === 0) {
            return 'expected `error: IssueType`, `error: IssueType "literal text"` or a list of them separated by commas';
        }

        $length = 0;
        $last = '';

        foreach ($matches as $match) {
            $items[] = ['type' => $match[1], 'text' => ($match[2] ?? '') === '' ? null : $match[2]];
            $length += \strlen($match[0]);
            $last = $match[3];
        }

        if ($length !== \strlen($marker) || $last === ',') {
            return 'expected `error: IssueType`, `error: IssueType "literal text"` or a list of them separated by commas';
        }

        return $items;
    }

    /**
     * The imports of one `use` statement added to $imports: `use function A\b [as c]`, `use A\B [as C]`
     * and their group forms.
     *
     * @param list<Token> $tokens
     * @param array{function: array<string, string>, class: array<string, string>} $imports
     * @return array{function: array<string, string>, class: array<string, string>}
     */
    private static function imports(array $tokens, int $i, array $imports): array
    {
        $kind = 'class';
        $prefix = '';
        $name = null;
        $itemKind = null;

        for ($j = self::nextSignificant($tokens, $i); $j !== null; $j = self::nextSignificant($tokens, $j)) {
            $token = $tokens[$j];

            if ($token['id'] === \T_FUNCTION || $token['id'] === \T_CONST) {
                $name === null && $prefix === '' ? $kind = \strtolower($token['text']) : $itemKind = \strtolower($token['text']);
            } elseif (\in_array($token['id'], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true) && $name === null) {
                $name = \strtolower(\ltrim($token['text'], '\\'));
            } elseif ($token['id'] === \T_NS_SEPARATOR && $name !== null) {
                $prefix = $name . '\\';
                $name = null;
            } elseif ($token['id'] === \T_AS) {
                $alias = self::nextSignificant($tokens, $j);
                $imports = self::import($imports, $itemKind ?? $kind, $prefix . (string) $name, $alias === null ? '' : \strtolower($tokens[$alias]['text']));
                $name = null;
                $itemKind = null;
                $j = $alias ?? $j;
            } elseif (\in_array($token['text'], [',', '}', ';'], true)) {
                if ($name !== null) {
                    $imports = self::import($imports, $itemKind ?? $kind, $prefix . $name, \substr((string) \strrchr('\\' . $name, '\\'), 1));
                }

                $name = null;
                $itemKind = null;

                if ($token['text'] === ';') {
                    break;
                }
            }
        }

        return $imports;
    }

    /**
     * @param array{function: array<string, string>, class: array<string, string>} $imports
     * @return array{function: array<string, string>, class: array<string, string>}
     */
    private static function import(array $imports, string $kind, string $name, string $alias): array
    {
        if ($kind === 'function' || $kind === 'class') {
            $imports[$kind][$alias] = $name;
        }

        return $imports;
    }

    /**
     * @param list<Token> $tokens
     * @param array{function: array<string, string>, class: array<string, string>} $imports
     */
    private static function isAssertTypeCall(array $tokens, int $i, int|string|null $previous, string $namespace, array $imports): bool
    {
        $token = $tokens[$i];
        $name = \strtolower($token['text']);
        $qualify = static fn(string $relative): string => $namespace === '' ? $relative : $namespace . '\\' . $relative;
        $first = \strstr($name, '\\', true);
        $resolved = match ($token['id']) {
            \T_STRING => $imports['function'][$name] ?? $qualify($name),
            \T_NAME_FULLY_QUALIFIED => \substr($name, 1),
            \T_NAME_RELATIVE => $qualify(\substr($name, \strlen('namespace\\'))),
            \T_NAME_QUALIFIED => isset($imports['class'][(string) $first])
                ? $imports['class'][(string) $first] . \substr($name, \strlen((string) $first))
                : $qualify($name),
            default => null,
        };

        if ($resolved !== self::FUNCTION || \in_array($previous, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION, \T_NEW, \T_CONST], true)) {
            return false;
        }

        $next = self::nextSignificant($tokens, $i);

        return $next !== null && $tokens[$next]['text'] === '(';
    }

    /**
     * The offset of the `'?'` string bound to $expected, by name or as the first positional argument.
     *
     * @param list<Token> $tokens
     */
    private static function placeholderOffset(array $tokens, int $i): ?int
    {
        $open = self::nextSignificant($tokens, $i);
        $arguments = [];
        $current = [];
        $nesting = 0;

        for ($j = $open === null ? null : self::nextSignificant($tokens, $open); $j !== null; $j = self::nextSignificant($tokens, $j)) {
            $text = $tokens[$j]['id'] === null ? $tokens[$j]['text'] : '';

            if ($nesting === 0 && ($text === ',' || $text === ')')) {
                // A trailing comma ends the list without another argument.
                if ($current !== [] || $text === ',') {
                    $arguments[] = $current;
                }

                $current = [];

                if ($text === ')') {
                    break;
                }

                continue;
            }

            $nesting += \in_array($text, ['(', '[', '{'], true) || \in_array($tokens[$j]['id'], [\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES, \T_ATTRIBUTE], true) ? 1 : (\in_array($text, [')', ']', '}'], true) ? -1 : 0);
            $current[] = $j;
        }

        $expected = null;
        $position = 0;

        foreach ($arguments as $argument) {
            if ($argument === [] || $tokens[$argument[0]]['id'] === \T_ELLIPSIS) {
                return null;
            }

            $named = \count($argument) > 2 && $tokens[$argument[1]]['text'] === ':';
            $name = $named ? \strtolower($tokens[$argument[0]]['text']) : ($position < 2 ? ['expected', 'value'][$position] : null);
            $position += $named ? 0 : 1;

            if ($name === 'expected') {
                $expected = $named ? \array_slice($argument, 2) : $argument;
            }
        }

        if ($expected === null || \count($expected) !== 1) {
            return null;
        }

        $token = $tokens[$expected[0]];

        return $token['id'] === \T_CONSTANT_ENCAPSED_STRING && \in_array($token['text'], ["'?'", '"?"'], true) ? $token['offset'] : null;
    }

    /**
     * @param list<Token> $tokens
     */
    private static function nextSignificant(array $tokens, int $i): ?int
    {
        for ($j = $i + 1, $count = \count($tokens); $j < $count; ++$j) {
            if (!\in_array($tokens[$j]['id'], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                return $j;
            }
        }

        return null;
    }
}
