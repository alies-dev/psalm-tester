<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use PhpParser\Comment\Doc;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * Rewrites `@psalm-check-type` and `@psalm-check-type-exact $var = T` docblocks into
 * `assertType('T', $var);` where Psalm checks the tag: after the statement the docblock belongs to,
 * once that statement is analysed. Each call goes on a line of its own right after that statement,
 * at its indentation, and the lines the docblock held go; where code follows on the statement's line,
 * the call stays on it. The calls use `use function Psalm\Testing\assertType;`, added after the
 * file's `use` statements (or its namespace, declare or opening tag), unless a local assertType would
 * clash: then they name the function in full. Lines move, so the conversion gives where each line of
 * the code went. Every check-type docblock of the code is either converted or named in the exception;
 * whether a conversion keeps the verdict is for the caller to prove with a run.
 *
 * @internal
 * @psalm-type Check = array{line: int, var: string, type: string, exact: bool}
 */
final class CheckTypeConversion
{
    public const TAG = '@psalm-check-type';
    private const FUNCTION = 'Psalm\\Testing\\assertType';

    /**
     * Whether the code has a check-type docblock: a mention in a string or another comment is none.
     */
    public static function hasTag(string $code): bool
    {
        if (!\str_contains($code, self::TAG)) {
            return false;
        }

        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->id === \T_DOC_COMMENT && \str_contains($token->text, self::TAG)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{string, list<Check>, array<int, int>} the converted code, its checks in the order of
     *     the calls, and the line each line of the code is on now (a line the conversion removed has none)
     * @throws \DomainException naming what cannot be converted
     */
    public static function convert(string $code): array
    {
        if (SourceIndex::fromContents($code)->sites !== []) {
            throw new \DomainException('@psalm-check-type beside an existing assertType() call');
        }

        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (Error $e) {
            throw new \DomainException('the --FILE-- code does not parse: ' . $e->getRawMessage());
        }

        $visitor = new class ($code) extends NodeVisitorAbstract {
            /** @var array<int, array{indent: string, docblock: ?int, checks: list<array{line: int, var: string, type: string, exact: bool}>}> insertion offset => where the calls go and what they check */
            public array $insertions = [];
            /** @var array<int, string> docblock offset => docblock, every check-type docblock a statement owns */
            public array $claimed = [];
            public ?string $problem = null;
            /** @var list<Node> */
            private array $parents = [];

            public function __construct(private readonly string $code) {}

            #[\Override]
            public function enterNode(Node $node): null
            {
                $parent = $this->parents === [] ? null : $this->parents[\array_key_last($this->parents)];
                $this->parents[] = $node;

                if ($node instanceof Node\Stmt) {
                    foreach ($node->getComments() as $comment) {
                        if ($comment instanceof Doc && \str_contains($comment->getText(), CheckTypeConversion::TAG)) {
                            $this->claimed[$comment->getStartFilePos()] = $comment->getText();
                            $this->problem ??= $this->claim($node, $parent, $comment);
                        }
                    }
                }

                return null;
            }

            #[\Override]
            public function leaveNode(Node $node): null
            {
                \array_pop($this->parents);

                return null;
            }

            private function claim(Node\Stmt $node, ?Node $parent, Doc $comment): ?string
            {
                // Psalm checks tags of the statements it analyses one by one, those of a statement list; not
                // those of class members or of clauses such as else, elseif, case, catch and finally.
                if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Property
                    || $node instanceof Node\Stmt\ClassConst || $node instanceof Node\Stmt\TraitUse || $parent instanceof Node\Stmt\ClassLike
                    || ($parent !== null && !\in_array($node, (array) (\get_object_vars($parent)['stmts'] ?? []), true))) {
                    return '@psalm-check-type on a class member or a clause (else, elseif, case, catch, finally), where Psalm ignores it';
                }

                if ($node instanceof Node\Stmt\Namespace_) {
                    return '@psalm-check-type on a namespace declaration';
                }

                if ($this->unbraced($node, $parent)) {
                    return '@psalm-check-type in a control structure body without braces, where a second statement changes the control flow';
                }

                $transfer = $node instanceof Node\Stmt\Return_ ? $node->expr : ($node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\Throw_ ? $node->expr->expr : null);

                if ($transfer !== null && (new NodeFinder())->findFirst($transfer, static fn(Node $n): bool => $n instanceof Node\Expr\CallLike
                    || $n instanceof Node\Expr\Assign || $n instanceof Node\Expr\AssignOp || $n instanceof Node\Expr\AssignRef
                    || $n instanceof Node\Expr\PreInc || $n instanceof Node\Expr\PreDec || $n instanceof Node\Expr\PostInc || $n instanceof Node\Expr\PostDec
                    || $n instanceof Node\Expr\Include_ || $n instanceof Node\Expr\Eval_ || $n instanceof Node\Expr\Yield_ || $n instanceof Node\Expr\YieldFrom) !== null) {
                    return '@psalm-check-type before a return or throw whose expression can change it (an assignment, increment or call)';
                }

                $checks = CheckTypeConversion::parse($comment->getText(), $node->getStartLine());

                if (\is_string($checks)) {
                    return $checks;
                }

                // Nothing runs between a docblock and the end of a block or a closing tag, and a return or
                // throw without effects does not change the subject: check right at the docblock.
                $atDocblock = $node instanceof Node\Stmt\Nop || $node instanceof Node\Stmt\InlineHTML || $transfer !== null || $node instanceof Node\Stmt\Return_;
                $offset = $atDocblock ? $comment->getEndFilePos() + 1 : $node->getEndFilePos() + 1;
                $this->insertions[$offset] = [
                    'indent' => $this->indent($atDocblock ? $comment->getStartFilePos() : $node->getStartFilePos()),
                    'docblock' => $atDocblock ? $comment->getStartFilePos() : null,
                    'checks' => [...$this->insertions[$offset]['checks'] ?? [], ...$checks],
                ];

                return null;
            }

            /**
             * The whitespace the line of $offset starts with.
             */
            private function indent(int $offset): string
            {
                $start = \strrpos(\substr($this->code, 0, $offset), "\n");
                $line = \substr($this->code, $start === false ? 0 : $start + 1);

                return \substr($line, 0, \strspn($line, " \t"));
            }

            /**
             * A control structure body without braces holds one statement; a second one would run unconditionally.
             */
            private function unbraced(Node\Stmt $node, ?Node $parent): bool
            {
                if (!$parent instanceof Node\Stmt\If_ && !$parent instanceof Node\Stmt\ElseIf_ && !$parent instanceof Node\Stmt\Else_
                    && !$parent instanceof Node\Stmt\For_ && !$parent instanceof Node\Stmt\Foreach_ && !$parent instanceof Node\Stmt\While_
                    && !$parent instanceof Node\Stmt\Do_ && !$parent instanceof Node\Stmt\Declare_) {
                    return false;
                }

                if (!\in_array($node, $parent->stmts ?? [], true) || \count($parent->stmts ?? []) > 1) {
                    return false;
                }

                $start = $node->getStartFilePos();

                foreach ($node->getComments() as $comment) {
                    $start = \min($start, $comment->getStartFilePos());
                }

                $before = \rtrim(\substr($this->code, 0, $start));

                return !\str_ends_with($before, '{') && !\str_ends_with($before, ':');
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($statements);

        if ($visitor->problem !== null) {
            throw new \DomainException($visitor->problem);
        }

        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->id === \T_DOC_COMMENT && \str_contains($token->text, self::TAG) && !isset($visitor->claimed[$token->pos])) {
                throw new \DomainException('@psalm-check-type on an expression, a parameter or another node that is not a statement');
            }
        }

        [$function, $importAfter, $import] = self::import($statements, $code);
        // where code is: docblocks the conversion removes count as whitespace
        $masked = $code;

        foreach ($visitor->claimed as $offset => $doc) {
            $masked = \substr_replace($masked, (string) \preg_replace('/[^\n]/', ' ', $doc), $offset, \strlen($doc));
        }

        $lineOf = static fn(int $offset): int => \substr_count($code, "\n", 0, $offset) + 1;
        $edits = [];
        // line => the lines that go after it
        $after = $importAfter === null ? [] : [$importAfter => $import];
        $checks = [];
        \ksort($visitor->insertions);

        foreach ($visitor->insertions as $offset => $insertion) {
            $calls = [];

            foreach ($insertion['checks'] as $check) {
                $calls[] = \sprintf("%s('%s', %s);", $function, \addcslashes($check['type'], "'\\"), $check['var']);
                $checks[] = $check;
            }

            $end = \strpos($masked, "\n", $offset);
            $rest = \trim(\substr($masked, $offset, $end === false ? null : $end - $offset));

            if ($rest === '' || \str_starts_with($rest, '//') || (\str_starts_with($rest, '#') && !\str_starts_with($rest, '#['))) {
                $line = $lineOf($offset - 1);
                $after[$line] = [...$after[$line] ?? [], ...\array_map(static fn(string $call): string => $insertion['indent'] . $call, $calls)];
            } elseif ($insertion['docblock'] !== null) {
                // code follows the docblock on its line: the calls take its place
                $edits[$insertion['docblock']] = [0, \implode(' ', $calls) . ' '];
            } else {
                $edits[$offset] = [0, ' ' . \implode(' ', $calls)];
            }
        }

        foreach ($visitor->claimed as $offset => $doc) {
            $length = \strlen($doc);
            $end = \strpos($code, "\n", $offset + $length);
            $suffix = \substr($code, $offset + $length, $end === false ? null : $end - $offset - $length);
            $start = $offset;

            if (\trim($suffix) === '') {
                // nothing follows on its line: the whitespace before it goes too
                $start -= \strlen(\substr($code, 0, $offset)) - \strlen(\rtrim(\substr($code, 0, $offset), " \t"));
            } else {
                $length += \strspn($code, " \t", $offset + $length);
            }

            // the line breaks stay until the lines go below; calls inserted right there stay too, apart
            // from the code that follows
            $kept = $edits[$offset][1] ?? '';
            $kept .= $kept !== '' && \trim($suffix) !== '' && !\str_ends_with($kept, ' ') ? ' ' : '';
            $edits[$start] = [$offset + $length - $start, $kept . \str_repeat("\n", \substr_count($doc, "\n"))];

            if ($start !== $offset) {
                unset($edits[$offset]);
            }
        }

        \krsort($edits);
        $edited = $code;

        foreach ($edits as $offset => [$length, $replacement]) {
            $edited = \substr_replace($edited, $replacement, $offset, $length);
        }

        $lines = \explode("\n", $edited);
        $removed = [];

        // a line a docblock held, with nothing else on it now, goes
        foreach ($visitor->claimed as $offset => $doc) {
            for ($line = $lineOf($offset), $last = $lineOf($offset + \strlen($doc) - 1); $line <= $last; ++$line) {
                if (\trim($lines[$line - 1]) === '') {
                    $removed[$line] = true;
                }
            }
        }

        $out = [];
        $map = [];

        foreach ($lines as $i => $text) {
            if (!isset($removed[$i + 1])) {
                $out[] = $text;
                $map[$i + 1] = \count($out);
            }

            \array_push($out, ...$after[$i + 1] ?? []);
        }

        return [\implode("\n", $out), $checks, $map];
    }

    /**
     * How the calls name assertType, and the import they need: the line it goes after and its lines.
     *
     * @param array<Node\Stmt> $statements
     * @return array{string, ?int, list<string>}
     */
    private static function import(array $statements, string $code): array
    {
        $full = ['\\' . self::FUNCTION, null, []];
        $finder = new NodeFinder();

        foreach ($finder->findInstanceOf($statements, Node\Stmt\Function_::class) as $function) {
            if ($function->name->toLowerString() === 'asserttype') {
                return $full;
            }
        }

        $namespaces = \array_values(\array_filter($statements, static fn(Node\Stmt $statement): bool => $statement instanceof Node\Stmt\Namespace_));

        if (\count($namespaces) > 1) {
            return $full;
        }

        $lastUse = null;

        foreach ($namespaces === [] ? $statements : $namespaces[0]->stmts as $statement) {
            if (!$statement instanceof Node\Stmt\Use_ && !$statement instanceof Node\Stmt\GroupUse) {
                continue;
            }

            $lastUse = $statement;

            foreach ($statement->uses as $use) {
                if (($statement->type !== Node\Stmt\Use_::TYPE_UNKNOWN ? $statement->type : $use->type) !== Node\Stmt\Use_::TYPE_FUNCTION
                    || $use->getAlias()->toLowerString() !== 'asserttype') {
                    continue;
                }

                $name = $statement instanceof Node\Stmt\GroupUse ? Node\Name::concat($statement->prefix, $use->name) : $use->name;

                // imported already, or another function by that name
                return \strtolower((string) $name?->toString()) === \strtolower(self::FUNCTION) ? ['assertType', null, []] : $full;
            }
        }

        $use = 'use function ' . self::FUNCTION . ';';

        if ($lastUse !== null) {
            return ['assertType', $lastUse->getEndLine(), [$use]];
        }

        $tokens = \PhpToken::tokenize($code);
        $first = $statements[0] ?? null;
        $line = null;

        if ($namespaces !== []) {
            // the line of `namespace Name;` or `namespace Name {`
            foreach ($tokens as $token) {
                if ($token->pos >= $namespaces[0]->getStartFilePos() && ($token->text === ';' || $token->text === '{')) {
                    $line = $token->line;

                    break;
                }
            }
        } elseif ($first instanceof Node\Stmt\Declare_ && $first->stmts === null) {
            $line = $first->getEndLine();
        } elseif (($tokens[0] ?? null)?->id === \T_OPEN_TAG && \str_ends_with($tokens[0]->text, "\n")) {
            $lines = \explode("\n", $code);

            return ['assertType', 1, \trim($lines[1] ?? '') === '' ? [$use] : [$use, '']];
        }

        if ($line === null) {
            return $full;
        }

        $lines = \explode("\n", $code);

        return ['assertType', $line, \trim($lines[$line] ?? '') === '' ? ['', $use] : ['', $use, '']];
    }

    /**
     * @return list<Check>|string the checks of a docblock that holds nothing else, or why it cannot be converted
     */
    public static function parse(string $docblock, int $line): array|string
    {
        $checks = [];
        $body = (string) \preg_replace(['~^/\*\*~', '~\*/$~'], '', \trim($docblock));

        foreach (\explode("\n", $body) as $text) {
            $text = \trim(\ltrim(\trim($text), '*'));

            if ($text === '') {
                continue;
            }

            if (\preg_match('/^@psalm-check-type(-exact)?\s+(\$\S+?)\s*=\s*(.+)$/', $text, $match) !== 1) {
                return 'a docblock that holds more than @psalm-check-type tags';
            }

            if (\preg_match('/^\$[A-Za-z_]\w*(?:->\w+|\[\'[^\'\\\\]*\'\]|\[\d+\])*$/', $match[2]) !== 1) {
                return \sprintf('@psalm-check-type of %s, which is not a variable or a fetch assertType() can take', $match[2]);
            }

            $checks[] = ['line' => $line, 'var' => $match[2], 'type' => \trim($match[3]), 'exact' => $match[1] !== ''];
        }

        return $checks;
    }
}
