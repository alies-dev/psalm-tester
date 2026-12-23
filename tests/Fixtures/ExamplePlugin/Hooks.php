<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin;

use Psalm\CodeLocation;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

final class Hooks implements FunctionReturnTypeProviderInterface, AfterFunctionCallAnalysisInterface
{
    #[\Override]
    public static function getFunctionIds(): array
    {
        return ['example_answer'];
    }

    #[\Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        return Type::getInt(false, 42);
    }

    #[\Override]
    public static function afterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
    {
        if ($event->getFunctionId() === 'example_crash') {
            throw new \RuntimeException('The example plugin crashes on example_crash().');
        }

        $message = match ($event->getFunctionId()) {
            'example_forbidden' => 'example_forbidden() must not be called',
            // a message that is "0", which is falsy in PHP
            'example_zero' => '0',
            // a message over several lines, as Psalm reports an argument whose array offset is wrong; a
            // blank line and a trailing space are its bytes too
            'example_forbidden_lines' => "example_forbidden_lines() must not be called\n\n  not even once ",
            default => null,
        };

        if ($message === null) {
            return;
        }

        $source = $event->getStatementsSource();
        IssueBuffer::maybeAdd(
            new ExampleForbiddenCall($message, new CodeLocation($source, $event->getExpr())),
            $source->getSuppressedIssues(),
        );
    }
}
