<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Evaluates `requires` directives for the project the analysing Psalm belongs to, in one child PHP
 * process that loads only that project's vendor/autoload.php: its Composer packages (Composer's
 * InstalledVersions, composer/semver for constraints) and its classes, interfaces, traits and enums
 * as `class_exists()` and its kin answer with autoloading. Answers are kept, so each requirement is
 * asked once.
 *
 * @internal
 * @psalm-import-type Requirement from SourceIndex
 * @psalm-type Skip = array{reason: string, line: int}
 */
final class Requirements
{
    /** @var array<string, ?string> requirement key => reason, null when met */
    private array $answers = [];

    /**
     * @param string $cwd the project root, where Psalm runs too
     */
    public function __construct(
        public readonly ProjectRuntime $runtime,
        private readonly string $cwd,
    ) {}

    /**
     * The fixtures of a suite whose requirements do not hold, with the first one that does not, and
     * whether a fixture a scoped run leaves out is a positive control: it has an expectation and its
     * requirements hold, both read from one revision before the run. Or, when requirements cannot be
     * answered, why. One process answers them all.
     *
     * @param array<string, string> $sources real path => contents, as the run reads them
     * @return array{skipped: array<string, Skip>, control: bool}|string
     */
    public static function evaluate(Suite $suite, array $sources, string $psalm, string $cwd): array|string
    {
        $byFixture = [];

        foreach ($suite->fixtures as $fixture) {
            $requirements = SourceIndex::fromContents($sources[$fixture] ?? '')->requirements;

            if ($requirements !== []) {
                $byFixture[$fixture] = $requirements;
            }
        }

        $candidates = [];

        foreach ($suite->scope['others'] ?? [] as $fixture) {
            $index = SourceIndex::fromContents((string) @\file_get_contents($fixture));

            if ($index->hasExpectations()) {
                $candidates[$fixture] = $index->requirements;
            }
        }

        // a candidate without requirements is a control whatever the project has
        $control = \in_array([], $candidates, true);

        if ($byFixture === [] && ($control || $candidates === [])) {
            return ['skipped' => [], 'control' => $control];
        }

        try {
            $self = new self(ProjectRuntime::ofPsalm($psalm), $cwd);
            $self->ask(\array_merge(...\array_values($byFixture), ...($control ? [] : \array_values($candidates))));
            $skipped = [];

            foreach ($byFixture as $fixture => $requirements) {
                $unmet = $self->firstUnmet($requirements);

                if ($unmet !== null) {
                    $skipped[$fixture] = $unmet;
                }
            }

            foreach ($control ? [] : $candidates as $requirements) {
                if ($self->firstUnmet($requirements) === null) {
                    $control = true;

                    break;
                }
            }

            return ['skipped' => $skipped, 'control' => $control];
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @param list<Requirement> $requirements
     * @return ?string why the first unmet requirement is not met, null when all hold
     * @throws \RuntimeException when the child process gives no answer
     */
    public function unmet(array $requirements): ?string
    {
        return $this->firstUnmet($requirements)['reason'] ?? null;
    }

    /**
     * @param list<Requirement> $requirements
     * @return ?Skip the first unmet requirement: why, and the line of its directive
     * @throws \RuntimeException when the child process gives no answer
     */
    private function firstUnmet(array $requirements): ?array
    {
        $this->ask($requirements);

        foreach ($requirements as $requirement) {
            $reason = $this->answers[self::key($requirement)] ?? null;

            if ($reason !== null) {
                return ['reason' => $reason, 'line' => $requirement['line']];
            }
        }

        return null;
    }

    /**
     * Asks the child process about the requirements not answered yet.
     *
     * @param list<Requirement> $requirements
     * @throws \RuntimeException
     */
    private function ask(array $requirements): void
    {
        $questions = [];

        foreach ($requirements as $requirement) {
            if (!\array_key_exists(self::key($requirement), $this->answers)) {
                $questions[self::key($requirement)] = ['kind' => $requirement['kind'], 'name' => $requirement['name'], 'constraint' => $requirement['constraint']];
            }
        }

        if ($questions === []) {
            return;
        }

        // files, not pipes: nothing the project prints can block either side
        $input = \tmpfile();
        $stdout = \tmpfile();
        $stderr = \tmpfile();

        if ($input === false || $stdout === false || $stderr === false) {
            throw new \RuntimeException('Failed to create temporary files for the process that answers `requires` directives.');
        }

        \fwrite($input, \json_encode(\array_values($questions), \JSON_THROW_ON_ERROR));
        \rewind($input);
        $nonce = \bin2hex(\random_bytes(16));
        $pipes = [];
        $process = \proc_open(
            [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/requirements-probe.php', $this->runtime->vendor . '/autoload.php', $nonce],
            [0 => $input, 1 => $stdout, 2 => $stderr],
            $pipes,
            $this->cwd,
        );

        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start the process that answers `requires` directives.');
        }

        $exitCode = \proc_close($process);
        \rewind($stdout);
        \rewind($stderr);
        $output = (string) \stream_get_contents($stdout);
        $error = (string) \stream_get_contents($stderr);
        $answers = self::answers($output, $nonce, \count($questions));

        if ($exitCode !== 0 || $answers === null) {
            throw new \RuntimeException(\sprintf(
                "`requires` directives could not be answered with %s/autoload.php (exit code %d).\n%s",
                $this->runtime->vendor,
                $exitCode,
                \trim($error . "\n" . $output) === '' ? '(no output)' : \trim($error . "\n" . $output),
            ));
        }

        foreach (\array_keys($questions) as $i => $key) {
            $this->answers[$key] = $answers[$i];
        }
    }

    /**
     * The answers of this invocation: printed last between its nonce, a list of exactly $count
     * reasons or nulls; null for anything else.
     *
     * @return ?list<?string>
     */
    private static function answers(string $output, string $nonce, int $count): ?array
    {
        $output = \rtrim($output, "\n");

        if (!\str_ends_with($output, $nonce)) {
            return null;
        }

        $start = \strrpos(\substr($output, 0, -\strlen($nonce)), $nonce);

        if ($start === false) {
            return null;
        }

        /** @var mixed $answers */
        $answers = \json_decode(\substr($output, $start + \strlen($nonce), -\strlen($nonce)), true);

        if (!\is_array($answers) || !\array_is_list($answers) || \count($answers) !== $count) {
            return null;
        }

        $valid = [];

        /** @var mixed $answer */
        foreach ($answers as $answer) {
            if ($answer !== null && !\is_string($answer)) {
                return null;
            }

            $valid[] = $answer;
        }

        return $valid;
    }

    /**
     * @param Requirement $requirement
     */
    private static function key(array $requirement): string
    {
        return $requirement['kind'] . "\0" . $requirement['name'] . "\0" . (string) $requirement['constraint'];
    }
}
