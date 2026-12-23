<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\Bless;
use AliesDev\PsalmTester\Suite\Cli;
use PHPUnit\Framework\TestCase;

/**
 * Runs the CLI in process from the project root, with the project's own Psalm, against copies of
 * tests/Fixtures/Suites/example in a scratch directory.
 */
abstract class SuiteTestCase extends TestCase
{
    protected const ROOT = __DIR__ . '/../..';
    protected const EXAMPLE = self::ROOT . '/tests/Fixtures/Suites/example';

    /** A do while body: Psalm analyses it once directly and again in a recorded loop pass. */
    protected const DO_WHILE = "<?php\n\nuse function Psalm\\Testing\\assertType;\n\n/** @psalm-pure */\nfunction do_last(int \$item, bool \$again): int\n{\n    \$last = null;\n\n    do {\n        assertType('%s', \$last);\n        \$last = \$item;\n    } while (\$again);\n\n    return \$last;\n}\n";

    /** @var list<string> */
    private array $scratchDirs = [];

    /** @var array<string, string|false> */
    private array $ci = [];

    #[\Override]
    protected function setUp(): void
    {
        // Bless refuses to run in CI; the tests that want that set the variables themselves.
        foreach (['CI', ...Bless::CI_PROVIDERS] as $variable) {
            $this->ci[$variable] = \getenv($variable);
            \putenv($variable);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        \putenv('TAMPER');
        foreach ($this->ci as $variable => $value) {
            \putenv($value === false ? $variable : $variable . '=' . $value);
        }

        foreach ($this->scratchDirs as $dir) {
            self::removeTree($dir);
        }

        $this->scratchDirs = [];
    }

    /**
     * @param array<string, string> $files suite-relative path => contents, written over the copy
     * @param string $name a directory inside the scratch directory to copy into, '' for none
     */
    protected function exampleCopy(array $files = [], string $name = ''): string
    {
        $dir = $this->scratchDir() . ($name === '' ? '' : '/' . $name);
        @\mkdir($dir);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::EXAMPLE, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            $target = $dir . \substr($item->getPathname(), \strlen(self::EXAMPLE));
            $item->isDir() ? \mkdir($target, 0777, true) : \copy($item->getPathname(), $target);
        }

        foreach ($files as $path => $contents) {
            @\mkdir(\dirname($dir . '/' . $path), 0777, true);
            \file_put_contents($dir . '/' . $path, $contents);
        }

        return $dir;
    }

    protected function scratchDir(): string
    {
        $dir = \sys_get_temp_dir() . '/psalm-tester-suite-' . \bin2hex(\random_bytes(6));
        \mkdir($dir);
        $this->scratchDirs[] = $dir;

        return (string) \realpath($dir);
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string} exit code, stdout, stderr
     */
    protected static function cli(array $args): array
    {
        $out = \fopen('php://memory', 'w+');
        $err = \fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $exitCode = (new Cli(self::ROOT, $out, $err, 'vendor/bin/psalm-tester'))->run($args);
        \rewind($out);
        \rewind($err);

        return [$exitCode, (string) \stream_get_contents($out), (string) \stream_get_contents($err)];
    }

    private static function removeTree(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? \rmdir($item->getPathname()) : \unlink($item->getPathname());
        }

        \rmdir($dir);
    }
}
