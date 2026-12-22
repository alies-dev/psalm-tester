<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Polyfill;

use Psalm\CodeLocation;
use Psalm\Config;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Issue\PluginIssue;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\FunctionExistenceProviderEvent;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionExistenceProviderInterface;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\StatementsSource;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * The polyfill producer's Psalm side, loaded with `psalm --plugin=<this file>`: Psalm registers the
 * hooks of the first class declared here. It knows Psalm\Testing\assertType() without a declaration,
 * records a witness for every analysed call and the files whose analysis completed, and writes them
 * as a receipt to PSALM_TESTER_RECEIPT once the analysis is over. Witnesses travel as
 * PsalmTesterWitness issues that are taken out of the buffer after each file, so the report holds
 * exactly the issues the user's configuration gives.
 *
 * Psalm parses $expected in the scope of the call: namespace, use imports, self, parent and the
 * template types of the enclosing function or class. Type aliases (@psalm-type) are not resolved.
 *
 * @internal
 * @psalm-type Witness = array{expected: string, actual: string, verdict: 'same'|'different'|'invalid'|'placeholder', reason: ?string, bless: ?string, line: int}
 * @psalm-suppress InternalClass, InternalMethod, InternalProperty
 */
final class VerifyPlugin implements
    FunctionExistenceProviderInterface,
    FunctionParamsProviderInterface,
    FunctionReturnTypeProviderInterface,
    AfterFileAnalysisInterface,
    AfterAnalysisInterface
{
    public const VERSION = '1.0';
    public const RECEIPT_ENV = 'PSALM_TESTER_RECEIPT';
    public const NONCE_ENV = 'PSALM_TESTER_NONCE';
    public const PLACEHOLDER = '?';

    /** @var array<string, true> */
    private static array $completed = [];

    /** @var array<string, array<int, list<Witness>>> file => start offset of the call => witnesses */
    private static array $witnesses = [];

    private const CARRIER = 'PsalmTesterWitness';

    /**
     * @return list<lowercase-string>
     */
    #[\Override]
    public static function getFunctionIds(): array
    {
        return ['psalm\testing\asserttype'];
    }

    #[\Override]
    public static function doesFunctionExist(FunctionExistenceProviderEvent $event): ?bool
    {
        return true;
    }

    #[\Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        return [
            new FunctionLikeParameter('expected', false, Type::getString(), Type::getString(), is_optional: false),
            new FunctionLikeParameter('value', false, Type::getMixed(), Type::getMixed(), is_optional: false),
        ];
    }

    #[\Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getStatementsSource();
        $call = $event->getStmt();
        $args = $event->getCallArgs();
        $actual = \count($args) === 2 ? $source->getNodeTypeProvider()->getType($args[1]->value) : null;
        $expectedType = \count($args) === 2 ? $source->getNodeTypeProvider()->getType($args[0]->value) : null;
        $expected = $expectedType !== null && $expectedType->isSingleStringLiteral() ? $expectedType->getSingleStringLiteral()->value : null;
        $witness = ['offset' => $call->getStartFilePos(), 'expected' => $expected ?? '', 'actual' => $actual?->getId() ?? '', 'verdict' => 'invalid', 'reason' => null, 'bless' => null, 'line' => $call->getStartLine()];

        if ($expected === null) {
            $witness['reason'] = 'assertType() takes a literal type string and a value';
        } elseif ($actual === null) {
            $witness['reason'] = 'Psalm inferred no type for the value';
        } else {
            $witness['bless'] = self::blessable($source, $actual);

            if ($expected === self::PLACEHOLDER) {
                $witness['verdict'] = 'placeholder';
            } else {
                try {
                    $witness['verdict'] = self::equivalent($source, self::parse($source, $expected), $actual) ? 'same' : 'different';
                } catch (\Throwable $e) {
                    $witness['reason'] = \sprintf('cannot parse "%s": %s', $expected, $e->getMessage());
                }
            }
        }

        IssueBuffer::maybeAdd(new PsalmTesterWitness(\json_encode($witness, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE), new CodeLocation($source, $call)));

        return Type::getVoid();
    }

    #[\Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        $file = $event->getStatementsSource()->getFilePath();
        self::$completed[$file] = true;

        foreach (IssueBuffer::getIssuesDataForFile($file) as $issue) {
            if ($issue->type !== self::CARRIER) {
                continue;
            }

            /** @var Witness&array{offset: int} $witness */
            $witness = \json_decode($issue->message, true, flags: \JSON_THROW_ON_ERROR);
            $offset = $witness['offset'];
            unset($witness['offset']);
            self::$witnesses[$file][$offset][] = $witness;
            IssueBuffer::remove($file, self::CARRIER, $issue->from);
        }
    }

    #[\Override]
    public static function afterAnalysis(AfterAnalysisEvent $event): void
    {
        $path = \getenv(self::RECEIPT_ENV);

        if ($path === false || $path === '') {
            return;
        }

        $plugins = [];

        foreach (Config::getInstance()->getPluginClasses() as $entry) {
            // initializePlugins() invoked every entry point class or failed the run before analysis.
            if (\is_a($entry['class'], PluginEntryPointInterface::class, true)) {
                $plugins[] = $entry['class'];
            }
        }

        \file_put_contents($path, \json_encode([
            'nonce' => (string) \getenv(self::NONCE_ENV),
            'psalm' => \defined('PSALM_VERSION') ? \constant('PSALM_VERSION') : '',
            'polyfill' => self::VERSION,
            'plugins' => $plugins,
            'completed' => \array_keys(self::$completed),
            'witnesses' => self::$witnesses,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function parse(StatementsSource $source, string $type): Union
    {
        $templates = $source->getTemplateTypeMap();
        $self = $source->getFQCLN();
        $tokens = TypeTokenizer::getFullyQualifiedTokens($type, $source->getAliases(), $templates, null, $self, $source->getParentFQCLN());
        $parsed = TypeParser::parseTokens($tokens, null, $templates ?? [], [], true);

        return TypeExpander::expandUnion($source->getCodebase(), $parsed, $self, $self, $source->getParentFQCLN(), throw_on_unresolvable_constant: true);
    }

    /**
     * Strict: mutual containment without int/float or interface leniency, and the same atomic ids,
     * so an unresolved template on either side never passes (vimeo/psalm#17666).
     */
    private static function equivalent(StatementsSource $source, Union $expected, Union $actual): bool
    {
        $codebase = $source->getCodebase();

        return UnionTypeComparator::isContainedBy($codebase, $actual, $expected, false, false, null, false, false)
            && UnionTypeComparator::isContainedBy($codebase, $expected, $actual, false, false, null, false, false)
            && self::normalizedId($expected) === self::normalizedId($actual);
    }

    private static function normalizedId(Union $type): string
    {
        $ids = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            $ids[] = $atomic->getId();
        }

        \sort($ids);

        return \implode('|', $ids);
    }

    /**
     * The actual type written the way the call's scope reads it, or null when it does not parse back
     * to an equivalent type there (an unresolved template, a closure-local class).
     */
    private static function blessable(StatementsSource $source, Union $actual): ?string
    {
        $text = $actual->toNamespacedString($source->getNamespace(), $source->getAliasedClassesFlipped(), null, false);

        try {
            return self::equivalent($source, self::parse($source, $text), $actual) ? $text : null;
        } catch (\Throwable) {
            return null;
        }
    }
}

/**
 * Carries one assertType() witness through Psalm's issue pipeline, so a witness survives exactly
 * when an issue on that call would (the final pass of a loop, not the discarded ones). VerifyPlugin
 * takes every carrier out of the buffer once its file is analysed; none reaches the report.
 *
 * Declared here, after the plugin class Psalm registers, so the plugin file needs no autoloader:
 * `--psalm` may point at a Psalm installed in another project.
 *
 * @internal
 */
final class PsalmTesterWitness extends PluginIssue {}
