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
 * `\Psalm\Testing\assertType('T', $var);` where Psalm checks the tag: after the statement the
 * docblock belongs to, once that statement is analysed. The docblock is blanked and the calls go on
 * the line the statement ends on, so no line moves. Every check-type docblock of the code is either
 * converted or named in the exception; whether a conversion keeps the verdict is for the caller to
 * prove with a run.
 *
 * @internal
 * @psalm-type Check = array{line: int, var: string, type: string, exact: bool}
 */
final class CheckTypeConversion
{
    public const TAG = '@psalm-check-type';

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
     * @return array{string, list<Check>} the converted code and its checks, in the order of the calls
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
            /** @var array<int, list<array{line: int, var: string, type: string, exact: bool}>> insertion offset => checks */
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
                $this->insertions[$offset] = [...$this->insertions[$offset] ?? [], ...$checks];

                return null;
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

        $edits = [];
        $checks = [];

        foreach ($visitor->claimed as $offset => $doc) {
            $edits[$offset] = [\strlen($doc), (string) \preg_replace('/[^\n]/', ' ', $doc)];
        }

        \ksort($visitor->insertions);

        foreach ($visitor->insertions as $offset => $found) {
            $calls = '';

            foreach ($found as $check) {
                $calls .= \sprintf(" \\Psalm\\Testing\\assertType('%s', %s);", \addcslashes($check['type'], "'\\"), $check['var']);
                $checks[] = $check;
            }

            // a docblock blanked right where the calls go: keep both, the calls first
            $edits[$offset] = [$edits[$offset][0] ?? 0, $calls . ($edits[$offset][1] ?? '')];
        }

        \krsort($edits);

        foreach ($edits as $offset => [$length, $replacement]) {
            $code = \substr_replace($code, $replacement, $offset, $length);
        }

        return [$code, $checks];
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
