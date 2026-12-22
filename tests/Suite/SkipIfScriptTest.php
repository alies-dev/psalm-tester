<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\SkipIfScript;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SkipIfScriptTest extends TestCase
{
    private const HELPER = '\AliesDev\PsalmTester\Tests\Fixtures\SkipIf\Capability';

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function recognised(): iterable
    {
        yield 'a class' => ["<?php if (!class_exists(\\Psalm\\Config::class)) { echo 'skip'; }", ['requires class Psalm\Config']];
        yield 'a package, after the autoloader' => ["<?php require getcwd() . '/vendor/autoload.php';\nif (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm')) echo 'skip';", ['requires vimeo/psalm']];
        yield 'a helper comparing the version constant of a package' => ['<?php ' . self::HELPER . "::skipBelow('3.0.0');", ['requires friendsofphp/php-cs-fixer >=3.0.0']];
        yield 'a helper through a helper, then another' => ['<?php if (' . self::HELPER . '::skipUnlessInstalled()) { return; } ' . self::HELPER . "::skipBelow('3.1');", [
            'requires vimeo/psalm >=1.0 <99',
            'requires class Psalm\Config',
            'requires friendsofphp/php-cs-fixer >=3.1',
        ]];
    }

    /**
     * @param list<string> $directives
     */
    #[DataProvider('recognised')]
    public function testARecognisedScriptGivesItsRequirements(string $script, array $directives): void
    {
        self::assertSame($directives, SkipIfScript::directives($script));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unrecognised(): iterable
    {
        yield 'an absent class' => ['<?php ' . self::HELPER . '::skipIfConfig();', '--SKIPIF-- requires a class to be absent'];
        yield 'another function' => ["<?php if (getenv('X')) echo 'skip';", '--SKIPIF-- does something other than test for packages, versions and classes'];
        yield 'either of two' => ["<?php if (!class_exists('A') && !class_exists('B')) echo 'skip';", '--SKIPIF-- skips on a condition that is not a list of requirements'];
        yield 'an unknown helper' => ["<?php \\Acme\\Missing::skip();", '--SKIPIF-- uses Acme\Missing, whose source the project\'s autoloader does not map'];
    }

    #[DataProvider('unrecognised')]
    public function testAnythingElseIsNotRecognised(string $script, string $reason): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($reason);

        SkipIfScript::directives($script);
    }
}
