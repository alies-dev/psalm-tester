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
    private const ROOT = __DIR__ . '/../..';

    private const BOOT = "<?php require getcwd() . '/vendor/autoload.php';\n";

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function recognised(): iterable
    {
        yield 'a class' => [self::BOOT . "if (!class_exists(\\Psalm\\Config::class)) { echo 'skip'; }", ['requires class Psalm\Config']];
        yield 'an interface, a trait and an enum keep their kind' => [
            self::BOOT . "if (!interface_exists('Countable') || !trait_exists('A\\\\T') || !enum_exists('A\\\\E')) { echo 'Skip: kinds'; exit; }",
            ['requires interface Countable', 'requires trait A\T', 'requires enum A\E'],
        ];
        yield 'a package, with a skip message of literals and a class constant' => [
            self::BOOT . "if (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm', true)) { print ' skip needs ' . \\PhpCsFixer\\Console\\Application::VERSION; }",
            ['requires vimeo/psalm'],
        ];
        yield 'a helper comparing the release constant of a package' => [self::BOOT . self::HELPER . "::skipBelow('3.0.0');", ['requires friendsofphp/php-cs-fixer >=3.0.0']];
        yield 'fewer numbers with < or >=' => [self::BOOT . self::HELPER . "::skipBelow('3');", ['requires friendsofphp/php-cs-fixer >=3']];
        yield 'a helper through a helper, then another' => [self::BOOT . 'if (' . self::HELPER . '::skipUnlessInstalled()) { return; } ' . self::HELPER . "::skipBelow('3.1.0');", [
            'requires vimeo/psalm >=1.0 <99',
            'requires class Psalm\Config',
            'requires friendsofphp/php-cs-fixer >=3.1.0',
        ]];
        yield 'named arguments of a PHP function bind by name' => [self::BOOT . "if (version_compare(version2: '3.0.0', operator: '<', version1: \\PhpCsFixer\\Console\\Application::VERSION)) echo 'skip';", ['requires friendsofphp/php-cs-fixer >=3.0.0']];
        yield 'satisfies() after isInstalled()' => [self::BOOT . "if (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm') || !\\Composer\\InstalledVersions::satisfies(new \\Composer\\Semver\\VersionParser(), 'vimeo/psalm', '>=6')) echo 'skip';", ['requires vimeo/psalm >=6']];
        yield 'a guard with its arguments named' => [self::BOOT . "if (!\\Composer\\InstalledVersions::isInstalled(includeDevRequirements: true, packageName: 'vimeo/psalm') || !\\Composer\\InstalledVersions::satisfies(new \\Composer\\Semver\\VersionParser(), 'vimeo/psalm', '>=6')) echo 'skip';", ['requires vimeo/psalm >=6']];
        yield 'named arguments bind by name' => [self::BOOT . self::HELPER . "::check(label: 'stdClass', required: 'Acme\\\\Missing');", ['requires class Acme\Missing']];
    }

    /**
     * @param list<string> $directives
     */
    #[DataProvider('recognised')]
    public function testARecognisedScriptGivesItsRequirements(string $script, array $directives): void
    {
        self::assertSame($directives, SkipIfScript::directives($script, self::runtime(), self::ROOT));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unrecognised(): iterable
    {
        yield 'an absent class' => [self::BOOT . self::HELPER . '::skipIfConfig();', '--SKIPIF-- requires a class Psalm\Config to be absent'];
        yield 'another function' => [self::BOOT . "if (getenv('X')) echo 'skip';", '--SKIPIF-- does something other than test for packages, versions and classes'];
        yield 'either of two' => [self::BOOT . "if (!class_exists('A') && !class_exists('B')) echo 'skip';", '--SKIPIF-- skips on a condition that is not a list of requirements'];
        yield 'an else branch' => [self::BOOT . "if (class_exists('A')) { } else { echo 'skip'; }", '--SKIPIF-- does something other than test for packages, versions and classes'];
        yield 'an unknown helper' => [self::BOOT . '\Acme\Missing::skip();', '--SKIPIF-- uses Acme\Missing, whose source the project\'s autoloader does not map'];
        yield 'no bootstrap before a project probe' => ["<?php if (!class_exists(\\Psalm\\Config::class)) { echo 'skip'; }", '--SKIPIF-- tests the project before it includes vendor/autoload.php'];
        yield 'the bootstrap after a probe' => ["<?php if (!class_exists('A')) { echo 'skip'; }\nrequire getcwd() . '/vendor/autoload.php';", '--SKIPIF-- tests the project before it includes vendor/autoload.php'];
        yield 'an include of another file' => ["<?php require __DIR__ . '/skip-unless-acme.inc';", '--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first'];
        yield 'the autoloader of another vendor' => ["<?php require getcwd() . '/var/lowest/vendor/autoload.php'; if (!class_exists('A')) echo 'skip';", '--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first'];
        yield 'a bootstrap in an unreachable branch' => ["<?php if (false) { require getcwd() . '/vendor/autoload.php'; } if (!class_exists(\\Psalm\\Config::class)) echo 'skip';", '--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first'];
        yield 'a __DIR__ bootstrap' => ["<?php require __DIR__ . '/../vendor/autoload.php'; if (!class_exists('A')) echo 'skip';", '--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first'];
        yield 'an include in a branch' => [self::BOOT . "if (!class_exists('A')) { require __DIR__ . '/skip.inc'; }", '--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first'];
        yield 'output that is not a skip' => [self::BOOT . "if (!class_exists('A')) echo 'warn optional class missing';", '--SKIPIF-- prints output that does not start with "skip"'];
        yield 'output that is not literal' => [self::BOOT . "if (!class_exists('A')) echo \$reason;", '--SKIPIF-- prints output that does not start with "skip"'];
        yield 'output with a call that prints first' => [self::BOOT . "if (!class_exists('A')) echo 'skip ' . print_r('note');", '--SKIPIF-- prints output that does not start with "skip"'];
        yield 'a constant that is not the release' => [self::BOOT . self::HELPER . "::skipBelowSyntax('8.0');", '--SKIPIF-- compares 8.5, which does not hold the installed release of friendsofphp/php-cs-fixer'];
        yield 'fewer numbers with another operator' => [self::BOOT . "if (version_compare(\\PhpCsFixer\\Console\\Application::VERSION, '3', '<=')) echo 'skip';", '--SKIPIF-- compares with <= 3, which a Composer constraint does not read the same way'];
        yield 'a dev package check' => [self::BOOT . "if (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm', false)) echo 'skip';", '--SKIPIF-- calls InstalledVersions::isInstalled() without development packages'];
        yield 'no autoloading' => [self::BOOT . "if (!class_exists('Psalm\\\\Config', false)) echo 'skip';", '--SKIPIF-- calls class_exists() without autoloading'];
        yield 'a named argument the helper does not take' => [self::BOOT . self::HELPER . "::check('A', nope: 'x');", '--SKIPIF-- calls a helper with arguments it does not take'];
        yield 'version_compare() with the constant second, by name' => [self::BOOT . "if (version_compare(version2: \\PhpCsFixer\\Console\\Application::VERSION, version1: '99.0.0', operator: '<')) echo 'skip';", '--SKIPIF-- calls version_compare() other than with a class constant, a version and an operator'];
        yield 'satisfies() without isInstalled() first' => [self::BOOT . "if (!\\Composer\\InstalledVersions::satisfies(new \\Composer\\Semver\\VersionParser(), 'acme/missing', '^1')) echo 'skip';", '--SKIPIF-- calls InstalledVersions::satisfies() for a package it has not found installed first'];
        yield 'satisfies() with another parser' => [self::BOOT . "if (!\\Composer\\InstalledVersions::isInstalled('vimeo/psalm') || !\\Composer\\InstalledVersions::satisfies(\\Acme\\parser(), 'vimeo/psalm', '>=6')) echo 'skip';", '--SKIPIF-- calls InstalledVersions::satisfies() other than with a new VersionParser()'];
        yield 'a platform package Composer lists' => [self::BOOT . "if (!\\Composer\\InstalledVersions::isInstalled('ext-json')) echo 'skip';", '--SKIPIF-- tests the Composer package ext-json, which a `requires` directive cannot name: it is no vendor/package'];
        yield 'another InstalledVersions method' => [self::BOOT . "if (\\Composer\\InstalledVersions::getVersionRanges('acme/x')) echo 'skip';", '--SKIPIF-- calls InstalledVersions::getVersionRanges(), which it cannot read'];
        yield 'a namespaced lookalike of a PHP function' => [self::BOOT . "if (!\\Acme\\class_exists('OptionalFeature')) echo 'skip';", '--SKIPIF-- calls Acme\\class_exists(), which may not be the PHP function of that name'];
        yield 'an unqualified call inside a namespace' => ["<?php namespace Acme; require getcwd() . '/vendor/autoload.php'; if (!class_exists('OptionalFeature')) echo 'skip';", '--SKIPIF-- does something other than test for packages, versions and classes'];
        yield 'a name that does not resolve' => ["<?php use A\\Guard; use B\\Guard; if (!Guard::ok()) echo 'skip';", '--SKIPIF-- script does not parse'];
    }

    #[DataProvider('unrecognised')]
    public function testAnythingElseIsNotRecognised(string $script, string $reason): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($reason);

        SkipIfScript::directives($script, self::runtime(), self::ROOT);
    }

    private static function runtime(): ProjectRuntime
    {
        return ProjectRuntime::ofPsalm(self::ROOT . '/vendor/bin/psalm');
    }
}
