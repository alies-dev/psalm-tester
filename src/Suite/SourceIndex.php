<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * The expectations of one file, read from PHP tokens: `// error:` markers (comment tokens only)
 * and assertType() call sites keyed by the byte offset of the call.
 *
 * A trailing marker applies to its own line; a marker on a line of its own applies to the next
 * line of code, so stacked marker lines all apply to that line.
 *
 * @internal
 * @psalm-type Marker = array{line: int, type: string, text: ?string, offset: int, comment: string}
 * @psalm-type Site = array{offset: int, line: int, placeholder: ?int}
 * @psalm-type Malformed = array{line: int, comment: string, problem: string}
 */
final readonly class SourceIndex
{
    public const PLACEHOLDER = '?';

    /**
     * @param list<Marker> $markers type '?' is a placeholder
     * @param list<Site> $sites placeholder: offset of an `'?'` first argument
     * @param list<Malformed> $malformed
     */
    private function __construct(
        public array $markers,
        public array $sites,
        public array $malformed,
    ) {}

    public static function fromFile(string $path): self
    {
        $contents = @\file_get_contents($path);

        if ($contents === false) {
            throw new \RuntimeException(\sprintf('Failed to read %s.', $path));
        }

        return self::fromContents($contents);
    }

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
        /** @var list<array{int, array{type: string, text: ?string, offset: int, comment: string}}> $pending own line, marker without its target line */
        $pending = [];
        $lastLine = 0;
        $previous = null;

        foreach ($tokens as $i => $token) {
            $id = $token['id'];

            if ($id === \T_WHITESPACE) {
                continue;
            }

            if ($id === \T_COMMENT && \preg_match('/^(?:\/\/|#(?!\[))\s*error:(.*)$/s', $token['text'], $match) === 1) {
                $parsed = self::parseDirective(\trim($match[1]));

                if (\is_string($parsed)) {
                    $malformed[] = ['line' => $token['line'], 'comment' => $token['text'], 'problem' => $parsed];
                } else {
                    $marker = ['type' => $parsed['type'], 'text' => $parsed['text'], 'offset' => $token['offset'], 'comment' => $token['text']];

                    if ($lastLine === $token['line']) {
                        $markers[] = ['line' => $token['line']] + $marker;
                    } else {
                        $pending[] = [$token['line'], $marker];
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

            if (self::isAssertTypeCall($tokens, $i, $previous)) {
                $sites[] = ['offset' => $token['offset'], 'line' => $token['line'], 'placeholder' => self::placeholderOffset($tokens, $i)];
            }

            $previous = $id ?? $token['text'];
        }

        foreach ($pending as [$line, $marker]) {
            $malformed[] = ['line' => $line, 'comment' => $marker['comment'], 'problem' => 'no line of code follows this marker'];
        }

        return new self($markers, $sites, $malformed);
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
        $parts = \preg_split('/\R|\?>/', $message) ?: [];
        \usort($parts, static fn(string $a, string $b): int => \strlen(\trim($b)) <=> \strlen(\trim($a)));

        return \trim($parts[0] ?? '');
    }

    /**
     * @return array{type: string, text: ?string}|string the parsed directive or what is wrong with it
     */
    private static function parseDirective(string $directive): array|string
    {
        if ($directive === self::PLACEHOLDER) {
            return ['type' => self::PLACEHOLDER, 'text' => null];
        }

        if (\preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\s+"(.+)")?$/', $directive, $match) !== 1) {
            return 'expected `error: IssueType` or `error: IssueType "literal text"`';
        }

        return ['type' => $match[1], 'text' => ($match[2] ?? '') === '' ? null : $match[2]];
    }

    /**
     * @param list<array{id: ?int, text: string, offset: int, line: int}> $tokens
     */
    private static function isAssertTypeCall(array $tokens, int $i, int|string|null $previous): bool
    {
        $token = $tokens[$i];
        $name = \strtolower($token['text']);
        $isName = match ($token['id']) {
            \T_STRING => $name === 'asserttype',
            \T_NAME_FULLY_QUALIFIED => $name === '\psalm\testing\asserttype',
            \T_NAME_QUALIFIED => \str_ends_with($name, '\asserttype'),
            default => false,
        };

        if (!$isName || \in_array($previous, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION, \T_NEW, \T_CONST], true)) {
            return false;
        }

        $next = self::nextSignificant($tokens, $i);

        return $next !== null && $tokens[$next]['text'] === '(';
    }

    /**
     * @param list<array{id: ?int, text: string, offset: int, line: int}> $tokens
     */
    private static function placeholderOffset(array $tokens, int $i): ?int
    {
        $open = self::nextSignificant($tokens, $i);
        $argument = $open === null ? null : self::nextSignificant($tokens, $open);

        if ($argument === null || $tokens[$argument]['id'] !== \T_CONSTANT_ENCAPSED_STRING || !\in_array($tokens[$argument]['text'], ["'?'", '"?"'], true)) {
            return null;
        }

        $comma = self::nextSignificant($tokens, $argument);

        return $comma !== null && $tokens[$comma]['text'] === ',' ? $tokens[$argument]['offset'] : null;
    }

    /**
     * @param list<array{id: ?int, text: string, offset: int, line: int}> $tokens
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
