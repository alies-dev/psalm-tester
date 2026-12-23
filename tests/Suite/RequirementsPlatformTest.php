<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequirementsPlatformTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function versions(): iterable
    {
        yield 'a release' => ['8.4.12', '8.4.12'];
        yield 'a development build' => ['8.5.0-dev', '8.5.0-dev'];
        yield 'a Debian build' => ['8.2.7-1+deb12u1', '8.2.7'];
        yield 'an Ubuntu build' => ['8.3.6-0ubuntu0.24.04.5', '8.3.6'];
    }

    #[DataProvider('versions')]
    public function testAVersionIsOneComposerReads(string $version, string $read): void
    {
        self::assertSame($read, self::platform()['version']($version));
    }

    public function testAnExtensionIsFoundByItsComposerName(): void
    {
        foreach (\get_loaded_extensions() as $loaded) {
            self::assertSame($loaded, self::platform()['extension'](\strtolower(\str_replace(' ', '-', $loaded))));
        }

        self::assertNull(self::platform()['extension']('psalm-tester-none'));
    }

    /**
     * @return array{version: \Closure(string): string, extension: \Closure(string): ?string}
     */
    private static function platform(): array
    {
        /** @var array{version: \Closure(string): string, extension: \Closure(string): ?string} */
        return require \dirname(__DIR__, 2) . '/src/Suite/requirements-platform.php';
    }
}
