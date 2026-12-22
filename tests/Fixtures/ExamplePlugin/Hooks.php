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

        if ($event->getFunctionId() !== 'example_forbidden' && $event->getFunctionId() !== 'example_zero') {
            return;
        }

        $source = $event->getStatementsSource();
        IssueBuffer::maybeAdd(
            // a message that is "0", which is falsy in PHP
            new ExampleForbiddenCall($event->getFunctionId() === 'example_zero' ? '0' : 'example_forbidden() must not be called', new CodeLocation($source, $event->getExpr())),
            $source->getSuppressedIssues(),
        );
    }
}
