<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Polyfill;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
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
 * records a witness for every analysed call, the project files whose analysis completed as roots,
 * the issues Psalm held back from the report and the result of its policies, and writes them as a
 * receipt to PSALM_TESTER_RECEIPT once the analysis is over.
 *
 * A witness counts only when an issue on that call would: outside a recording pass it is taken as
 * is; inside one (a loop pass, a trial analysis) it is recorded as a PsalmTesterWitness info issue,
 * which Psalm keeps or drops with the pass and which is taken out of the buffer after each file.
 * It never goes through the issue acceptance hooks, the error count or throwExceptionOnError.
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
    public const SCHEMA = 3;
    public const RECEIPT_ENV = 'PSALM_TESTER_RECEIPT';
    public const NONCE_ENV = 'PSALM_TESTER_NONCE';
    public const PLACEHOLDER = '?';
    public const CARRIER = 'PsalmTesterWitness';

    /** @var array<string, true> */
    private static array $completed = [];

    /** @var array<string, array<int, list<Witness>>> file => start offset of the call => witnesses */
    private static array $witnesses = [];

    /** @var array<string, true> files with witnesses still in Psalm's issue buffer */
    private static array $carried = [];

    /** @var array<string, array<int, true>> calls analysed in a recording pass, by file and offset */
    private static array $recorded = [];

    /** @var array<string, array<int, true>> calls whose recorded witness Psalm kept */
    private static array $arrived = [];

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
        $types = $source->getNodeTypeProvider();
        $bound = ['expected' => null, 'value' => null];
        $problem = null;
        $position = 0;

        foreach ($event->getCallArgs() as $arg) {
            $name = $arg->name?->name ?? ($position < 2 ? ['expected', 'value'][$position] : null);
            $position += $arg->name === null ? 1 : 0;

            if ($arg->unpack || $name === null || !\array_key_exists($name, $bound) || $bound[$name] !== null) {
                $problem = 'assertType() takes $expected and $value, by position or by name, nothing unpacked';

                break;
            }

            $bound[$name] = $arg->value;
        }

        $expectedType = $bound['expected'] === null ? null : $types->getType($bound['expected']);
        $expected = $expectedType !== null && $expectedType->isSingleStringLiteral() ? $expectedType->getSingleStringLiteral()->value : null;
        $actual = $bound['value'] === null ? null : $types->getType($bound['value']);
        $witness = ['expected' => $expected ?? '', 'actual' => $actual?->getId() ?? '', 'verdict' => 'invalid', 'reason' => null, 'bless' => null, 'line' => $call->getStartLine()];

        if ($problem !== null || $bound['expected'] === null || $bound['value'] === null) {
            $witness['reason'] = $problem ?? 'assertType() takes $expected and $value, by position or by name, nothing unpacked';
        } elseif ($expected === null) {
            $witness['reason'] = 'assertType() takes a literal type string as $expected';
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

        $file = $source->getFilePath();

        if (IssueBuffer::isRecording()) {
            $config = Config::getInstance();

            // A handler the user configured stays; the runner then reports the suite unchecked.
            if (!isset($config->getIssueHandlers()[self::CARRIER])) {
                $config->setCustomErrorLevel(self::CARRIER, Config::REPORT_INFO);
            }

            self::$carried[$file] = true;
            self::$recorded[$file][$call->getStartFilePos()] = true;
            // Records the carrier in the current pass, like any issue Psalm finds there.
            IssueBuffer::isSuppressed(new PsalmTesterWitness(
                \json_encode(['offset' => $call->getStartFilePos()] + $witness, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE),
                new CodeLocation($source, $call),
            ));
        } else {
            self::$witnesses[$file][$call->getStartFilePos()][] = $witness;
        }

        return Type::getVoid();
    }

    #[\Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        $source = $event->getStatementsSource();
        $file = $source->getFilePath();

        // An included file is analysed again inside its includer; only a project file analysed on its
        // own proves that file.
        if ((!$source instanceof FileAnalyzer || $source->getParentFilePaths() === []) && $event->getCodebase()->config->isInProjectDirs($file)) {
            self::$completed[$file] = true;
        }

        foreach (\array_keys(self::$carried) as $carried) {
            foreach (IssueBuffer::getIssuesDataForFile($carried) as $issue) {
                if ($issue->type !== self::CARRIER) {
                    continue;
                }

                /** @var Witness&array{offset: int} $witness */
                $witness = \json_decode($issue->message, true, flags: \JSON_THROW_ON_ERROR);
                $offset = $witness['offset'];
                unset($witness['offset']);
                self::$witnesses[$carried][$offset][] = $witness;
                self::$arrived[$carried][$offset] = true;
                IssueBuffer::remove($carried, self::CARRIER, $issue->from);
            }
        }
    }

    #[\Override]
    public static function afterAnalysis(AfterAnalysisEvent $event): void
    {
        $path = \getenv(self::RECEIPT_ENV);

        if ($path === false || $path === '') {
            return;
        }

        $config = Config::getInstance();
        $plugins = [];

        foreach ($config->getPluginClasses() as $entry) {
            // initializePlugins() invoked every entry point class or failed the run before analysis.
            if (\is_a($entry['class'], PluginEntryPointInterface::class, true)) {
                $plugins[] = $entry['class'];
            }
        }

        \file_put_contents($path, \json_encode([
            'schema' => self::SCHEMA,
            'nonce' => (string) \getenv(self::NONCE_ENV),
            'psalm' => \defined('PSALM_VERSION') ? \constant('PSALM_VERSION') : '',
            'polyfill' => self::VERSION,
            'plugins' => $plugins,
            'completed' => \array_keys(self::$completed),
            'witnesses' => self::$witnesses,
            'held' => self::heldBack(),
            'unconfirmed' => self::unconfirmed(),
            'policy' => self::policy($config, $event->getCodebase()),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Calls analysed in a recording pass whose witness from such a pass never came back: Psalm dropped it
     * (reportInfo off, a handler for the carrier) or discarded every recorded pass, so a witness taken
     * outside a recording (a do while body analysed once more) cannot stand for them.
     *
     * @return array<string, list<int>>
     */
    private static function unconfirmed(): array
    {
        $unconfirmed = [];

        foreach (self::$recorded as $file => $offsets) {
            $missing = \array_keys(\array_diff_key($offsets, self::$arrived[$file] ?? []));

            if ($missing !== []) {
                $unconfirmed[$file] = $missing;
            }
        }

        return $unconfirmed;
    }

    /**
     * Occurrences Psalm keeps out of the report because an earlier one of their group is reported
     * (Psalm versions with issue groups); every occurrence has to match a marker.
     *
     * @return list<array{file: string, line: int, column: int, type: string, message: string, severity: string}>
     */
    private static function heldBack(): array
    {
        if (!\method_exists(IssueBuffer::class, 'getAllIssuesData')) {
            return [];
        }

        $reported = IssueBuffer::getIssuesData();
        $held = [];

        /** @var array<string, list<IssueData>> $all */
        $all = IssueBuffer::getAllIssuesData();

        foreach ($all as $file => $issues) {
            foreach ($issues as $issue) {
                if ($issue->type !== self::CARRIER && !\in_array($issue, $reported[$file] ?? [], true)) {
                    $held[] = ['file' => $issue->file_path, 'line' => $issue->line_from, 'column' => $issue->column_from, 'type' => $issue->type, 'message' => $issue->message, 'severity' => $issue->severity];
                }
            }
        }

        return $held;
    }

    /**
     * Policies that fail the run without an issue: minTypeCoverage (Psalm versions that have it),
     * computed the way Psalm does after this hook.
     *
     * @return list<string>
     */
    private static function policy(Config $config, Codebase $codebase): array
    {
        /**
         * @var mixed $minimum
         * @psalm-suppress UndefinedPropertyFetch the property exists on the Psalm versions that have the policy
         */
        $minimum = \property_exists($config, 'min_type_coverage') ? $config->min_type_coverage : null;

        if (!\is_float($minimum) && !\is_int($minimum)) {
            return [];
        }

        [$mixed, $nonMixed] = $codebase->analyzer->getTotalTypeCoverage($codebase);
        $total = $mixed + $nonMixed;
        $coverage = $total === 0 ? 10_000 : \intdiv(10_000 * $nonMixed, $total);
        $required = (int) \round((float) $minimum * 100.0);

        return $coverage >= $required ? [] : [\sprintf('Type coverage %.2f%% is below the minimum of %.2f%% (minTypeCoverage).', $coverage / 100, $required / 100)];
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
 * Carries one witness found in a recording pass, so it survives exactly when an issue on that call
 * would (the final pass of a loop, not the discarded ones). It is info level, so it never counts as
 * an error or throws; VerifyPlugin takes every carrier out of the buffer after each file.
 *
 * Declared here, after the plugin class Psalm registers, so the plugin file needs no autoloader:
 * `--psalm` may point at a Psalm installed in another project.
 *
 * @internal
 */
final class PsalmTesterWitness extends PluginIssue {}
