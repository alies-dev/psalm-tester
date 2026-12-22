<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use PhpParser\Comment\Doc;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * Rewrites `@psalm-check-type` and `@psalm-check-type-exact $var = T` docblocks into
 * `\Psalm\Testing\assertType('T', $var);` after the statement the docblock belongs to: Psalm checks
 * the tag once that statement is analysed. The docblock is blanked and the calls go on the line
 * the statement ends on, so no line moves. Whether a conversion keeps the verdict is for the caller
 * to prove with a run.
 *
 * @internal
 * @psalm-type Check = array{line: int, var: string, type: string, exact: bool}
 */
final class CheckTypeConversion
{
    public const TAG = '@psalm-check-type';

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
            $statements = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        } catch (Error $e) {
            throw new \DomainException('the --FILE-- code does not parse: ' . $e->getRawMessage());
        }

        $visitor = new class extends NodeVisitorAbstract {
            /** @var list<array{int, int, string, list<array{line: int, var: string, type: string, exact: bool}>}> docblock offset, insertion offset, docblock, checks */
            public array $found = [];
            public ?string $problem = null;

            #[\Override]
            public function enterNode(Node $node): null
            {
                if (!$node instanceof Node\Stmt) {
                    return null;
                }

                foreach ($node->getComments() as $comment) {
                    if (!$comment instanceof Doc || !\str_contains($comment->getText(), CheckTypeConversion::TAG)) {
                        continue;
                    }

                    if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Property
                        || $node instanceof Node\Stmt\ClassConst || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\TraitUse) {
                        $this->problem ??= '@psalm-check-type on a declaration, where Psalm ignores it';

                        continue;
                    }

                    $checks = CheckTypeConversion::parse($comment->getText(), $node->getStartLine());

                    if (\is_string($checks)) {
                        $this->problem ??= $checks;

                        continue;
                    }

                    // Nothing runs between a docblock and the end of a block or a closing tag, and nothing after a
                    // return or throw: check right at the docblock (the run proves the verdict is the same).
                    $atDocblock = $node instanceof Node\Stmt\Nop || $node instanceof Node\Stmt\InlineHTML || $node instanceof Node\Stmt\Return_
                        || ($node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\Throw_);
                    $after = $atDocblock ? $comment->getEndFilePos() + 1 : $node->getEndFilePos() + 1;
                    $this->found[] = [$comment->getStartFilePos(), $after, $comment->getText(), $checks];
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($statements);

        if ($visitor->problem !== null) {
            throw new \DomainException($visitor->problem);
        }

        $edits = [];
        $checks = [];
        \usort($visitor->found, static fn(array $a, array $b): int => $a[1] <=> $b[1]);

        foreach ($visitor->found as [$docOffset, $after, $doc, $found]) {
            $edits[] = [$docOffset, \strlen($doc), (string) \preg_replace('/[^\n]/', ' ', $doc)];
            $calls = '';

            foreach ($found as $check) {
                $calls .= \sprintf(" \\Psalm\\Testing\\assertType('%s', %s);", \addcslashes($check['type'], "'\\"), $check['var']);
                $checks[] = $check;
            }

            $edits[] = [$after, 0, $calls];
        }

        \usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        foreach ($edits as [$offset, $length, $replacement]) {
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

            if (\preg_match('/^\$[A-Za-z_]\w*(?:->\w+|\[\'[^\']*\'\]|\[\d+\])*$/', $match[2]) !== 1) {
                return \sprintf('@psalm-check-type of %s, which is not a variable or a fetch assertType() can take', $match[2]);
            }

            $checks[] = ['line' => $line, 'var' => $match[2], 'type' => \trim($match[3]), 'exact' => $match[1] !== ''];
        }

        return $checks;
    }
}
