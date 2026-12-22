<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\ProjectRuntime;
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
        yield 'an interface, a trait and an enum keep their kind' => [
            "<?php if (!interface_exists('Countable') || !trait_exists('A\\\\T') || !enum_exists('A\\\\E')) { echo 'Skip: kinds'; }",
            ['requires interface Countable', 'requires trait A\T', 'requires enum A\E'],
        ];
        yield 'a package, after the autoloader, with a skip message built from a literal start' => [
            "<?php require getcwd() . '/vendor/autoload.php';\nif (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm', true)) echo ' skip needs ' . PHP_VERSION;",
            ['requires vimeo/psalm'],
        ];
        yield 'a helper comparing the release constant of a package' => ['<?php ' . self::HELPER . "::skipBelow('3.0.0');", ['requires friendsofphp/php-cs-fixer >=3.0.0']];
        yield 'fewer numbers with < or >=' => ['<?php ' . self::HELPER . "::skipBelow('3');", ['requires friendsofphp/php-cs-fixer >=3']];
        yield 'a helper through a helper, then another' => ['<?php if (' . self::HELPER . '::skipUnlessInstalled()) { return; } ' . self::HELPER . "::skipBelow('3.1.0');", [
            'requires vimeo/psalm >=1.0 <99',
            'requires class Psalm\Config',
            'requires friendsofphp/php-cs-fixer >=3.1.0',
        ]];
        yield 'named arguments bind by name' => ['<?php ' . self::HELPER . "::check(label: 'stdClass', required: 'Acme\\\\Missing');", ['requires class Acme\Missing']];
    }

    /**
     * @param list<string> $directives
     */
    #[DataProvider('recognised')]
    public function testARecognisedScriptGivesItsRequirements(string $script, array $directives): void
    {
        self::assertSame($directives, SkipIfScript::directives($script, self::runtime()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unrecognised(): iterable
    {
        yield 'an absent class' => ['<?php ' . self::HELPER . '::skipIfConfig();', '--SKIPIF-- requires a class Psalm\Config to be absent'];
        yield 'another function' => ["<?php if (getenv('X')) echo 'skip';", '--SKIPIF-- does something other than test for packages, versions and classes'];
        yield 'either of two' => ["<?php if (!class_exists('A') && !class_exists('B')) echo 'skip';", '--SKIPIF-- skips on a condition that is not a list of requirements'];
        yield 'an unknown helper' => ['<?php \Acme\Missing::skip();', '--SKIPIF-- uses Acme\Missing, whose source the project\'s autoloader does not map'];
        yield 'an include of another file' => ["<?php require __DIR__ . '/skip-unless-acme.inc';", '--SKIPIF-- includes a file other than vendor/autoload.php'];
        yield 'an include in a branch' => ["<?php if (!class_exists('A')) { require __DIR__ . '/skip.inc'; }", '--SKIPIF-- includes a file other than vendor/autoload.php'];
        yield 'output that is not a skip' => ["<?php if (!class_exists('A')) echo 'warn optional class missing';", '--SKIPIF-- prints output that does not provably start with "skip"'];
        yield 'output that is not literal' => ["<?php if (!class_exists('A')) echo \$reason;", '--SKIPIF-- prints output that does not provably start with "skip"'];
        yield 'a constant that is not the release' => ['<?php ' . self::HELPER . "::skipBelowSyntax('8.0');", '--SKIPIF-- compares 8.5, which does not hold the installed release of friendsofphp/php-cs-fixer'];
        yield 'fewer numbers with another operator' => ["<?php if (version_compare(\\PhpCsFixer\\Console\\Application::VERSION, '3', '<=')) echo 'skip';", '--SKIPIF-- compares with <= 3, which a Composer constraint does not read the same way'];
        yield 'a dev package check' => ["<?php if (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm', false)) echo 'skip';", '--SKIPIF-- calls InstalledVersions::isInstalled() without development packages'];
        yield 'no autoloading' => ["<?php if (!class_exists('Psalm\\\\Config', false)) echo 'skip';", '--SKIPIF-- calls class_exists() without autoloading'];
        yield 'a named argument the helper does not take' => ['<?php ' . self::HELPER . "::check('A', nope: 'x');", '--SKIPIF-- calls a helper with arguments it does not take'];
        yield 'a name that does not resolve' => ["<?php use A\\Guard; use B\\Guard; if (!Guard::ok()) echo 'skip';", '--SKIPIF-- script does not parse'];
    }

    #[DataProvider('unrecognised')]
    public function testAnythingElseIsNotRecognised(string $script, string $reason): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($reason);

        SkipIfScript::directives($script, self::runtime());
    }

    private static function runtime(): ProjectRuntime
    {
        return ProjectRuntime::ofPsalm(\dirname(__DIR__, 2) . '/vendor/bin/psalm');
    }
}
