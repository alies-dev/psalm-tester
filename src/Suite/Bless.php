<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Fills placeholders from a complete run: `assertType('?', $x)` from the witnessed type, and
 * `// error: ?` from the one issue on its line that no other marker takes. Writes nothing unless
 * every placeholder of the named fixtures can be filled, then reruns the suites.
 *
 * @internal
 */
final readonly class Bless
{
    /**
     * Variables CI providers set themselves (as ci-info and std-env detect them): bless refuses
     * under any of them. A bare `CI` is set by CI providers and agent harnesses alike.
     */
    public const CI_PROVIDERS = [
        'GITHUB_ACTIONS', 'GITLAB_CI', 'BUILDKITE', 'CIRCLECI', 'TF_BUILD', 'JENKINS_URL', 'TEAMCITY_VERSION', 'TRAVIS',
        'BITBUCKET_BUILD_NUMBER', 'APPVEYOR', 'CODEBUILD_BUILD_ID', 'DRONE', 'SEMAPHORE',
    ];

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private Cli $cli,
        private mixed $out,
        private mixed $err,
    ) {}

    /**
     * @param list<string> $paths
     * @param bool $local the user says the run is local, where CI is set by an agent harness or a shell
     * @throws \InvalidArgumentException
     */
    public function bless(string $psalm, array $paths, bool $local = false): int
    {
        foreach (self::CI_PROVIDERS as $variable) {
            if (\getenv($variable) !== false) {
                return $this->refuse(\sprintf('bless never runs in CI (%s is set): expectations come from a local, reviewed run.', $variable));
            }
        }

        if (!$local && \getenv('CI') !== false) {
            return $this->refuse('bless does not run where CI is set (CI services and agent harnesses set it): expectations come from a local, reviewed run. Pass --local if this run is one.');
        }

        if ($paths === []) {
            throw new \InvalidArgumentException('bless takes one or more fixture files.');
        }

        $named = [];

        foreach ($paths as $path) {
            $file = (string) \realpath($this->cli->absolute($path));

            if (!\in_array($file, Suite::containing($this->cli->absolute($path))->fixtures, true)) {
                throw new \InvalidArgumentException(\sprintf('%s is not a fixture of its suite.', $path));
            }

            $named[$file] = true;
        }

        $report = $this->cli->analyse($psalm, $this->cli->select($paths));
        $edits = [];
        $analysed = [];
        $problems = [];

        foreach ($report->results() as $result) {
            if (!$result->isComplete()) {
                $problems[] = \sprintf('the evidence for suite %s is incomplete (an unchecked fixture, a crash or no receipt)', $result->suite->directory);
            }

            foreach ($result->files as $file => $fileResult) {
                if (isset($named[$file]) && $fileResult->skipped !== null) {
                    $problems[] = \sprintf('%s is skipped (%s): bless needs it analysed', $this->cli->relative($file), $fileResult->skipped);
                } elseif (isset($named[$file])) {
                    $analysed[$file] = $fileResult->index->contents;
                    $edits[$file] = $this->edits($fileResult, $result->evidence->witnesses[$file] ?? [], $problems);
                }
            }
        }

        if ($problems !== []) {
            \fwrite($this->out, $report->text());

            return $this->refuse("bless writes nothing:\n  " . \implode("\n  ", $problems));
        }

        $edits = \array_filter($edits);

        if ($edits === []) {
            \fwrite($this->out, $report->text() . "No placeholders to fill.\n");

            return $report->exitCode();
        }

        foreach ($edits as $file => $fileEdits) {
            // The edits are offsets into the bytes Psalm analysed: check those are still on disk.
            $current = @\file_get_contents($file);

            if ($current === false || $current !== $analysed[$file]) {
                return $this->refuse(\sprintf('%s changed or became unreadable after the run: bless wrote nothing more.', $this->cli->relative($file)));
            }

            $after = $current;
            \krsort($fileEdits);

            foreach ($fileEdits as $offset => [$length, $replacement]) {
                $after = \substr_replace($after, $replacement, $offset, $length);
            }

            \fwrite($this->out, self::diff($this->cli->relative($file), $current, $after));

            if (@\file_put_contents($file, $after) !== \strlen($after)) {
                return $this->refuse(\sprintf('failed to write %s.', $this->cli->relative($file)));
            }
        }

        $rerun = $this->cli->analyse($psalm, $this->cli->select($paths));
        \fwrite($this->out, $rerun->text());

        return $rerun->exitCode();
    }

    /**
     * @param array<int, list<array{bless: ?string, actual: string, ...}>> $witnesses
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return array<int, array{int, string}> offset => [length, replacement]
     */
    private function edits(FileResult $result, array $witnesses, array &$problems): array
    {
        $edits = [];
        $at = fn(int $line): string => $this->cli->relative($result->file) . ':' . $line;

        foreach ($result->index->sites as $site) {
            if ($site['placeholder'] === null) {
                continue;
            }

            $types = \array_unique(\array_map(static fn(array $witness): ?string => $witness['bless'], $witnesses[$site['offset']] ?? []));

            if ($types === []) {
                $problems[] = $at($site['line']) . ': the placeholder was never analysed';
            } elseif (\in_array(null, $types, true)) {
                $problems[] = $at($site['line']) . ': the witnessed type is not concrete in this scope: ' . $witnesses[$site['offset']][0]['actual'];
            } elseif (\count($types) > 1) {
                $problems[] = $at($site['line']) . ': the placeholder was analysed with different types: ' . \implode(', ', $types);
            } else {
                $edits[$site['placeholder']] = [3, self::quote((string) \reset($types))];
            }
        }

        foreach ($result->index->markers as $marker) {
            if ($marker['type'] !== SourceIndex::PLACEHOLDER) {
                continue;
            }

            $sameLine = \array_filter($result->index->markers, static fn(array $other): bool => $other['type'] === SourceIndex::PLACEHOLDER && $other['line'] === $marker['line']);
            $candidates = \array_values(\array_filter($result->unmatched, static fn(ReportedIssue $issue): bool => $issue->line === $marker['line']));

            if (\count($sameLine) !== 1) {
                $problems[] = \sprintf('%s: %d `// error: ?` placeholders on one line cannot tell their issues apart', $at($marker['line']), \count($sameLine));

                continue;
            }

            if ($candidates === []) {
                $problems[] = \sprintf('%s: `// error: ?` has no candidate issue on its line', $at($marker['line']));

                continue;
            }

            // several issues on the line: one list, each item taking its own issue
            $items = \array_map(static function (ReportedIssue $issue): array {
                $text = SourceIndex::markerText($issue->message);

                // "0" is a message too
                return [$issue->type, $text === '' ? null : $text];
            }, $candidates);
            $comment = (\str_starts_with($marker['comment'], '#') ? '#' : '//') . ' error: ' . SourceIndex::markerList($items);
            $read = \array_map(static fn(array $item): array => [$item['type'], $item['text']], SourceIndex::fromContents("<?php\n0; " . $comment . "\n")->markers);

            if ($read !== $items) {
                $problems[] = \sprintf('%s: the issues on this line have texts a marker cannot hold: %s', $at($marker['line']), $comment);

                continue;
            }

            $edits[$marker['offset']] = [\strlen($marker['comment']), $comment];
        }

        return $edits;
    }

    private static function quote(string $type): string
    {
        return "'" . (string) \preg_replace("/\\\\(?=\\\\|'|$)|'/", '\\\\$0', $type) . "'";
    }

    private static function diff(string $path, string $before, string $after): string
    {
        $old = \explode("\n", $before);
        $new = \explode("\n", $after);
        $diff = \sprintf("--- %s\n+++ %s\n", $path, $path);

        foreach ($old as $i => $line) {
            if ($line !== $new[$i]) {
                $diff .= \sprintf("@@ -%d +%d @@\n-%s\n+%s\n", $i + 1, $i + 1, $line, $new[$i]);
            }
        }

        return $diff;
    }

    private function refuse(string $message): int
    {
        \fwrite($this->err, 'psalm-tester bless: ' . $message . "\n");

        return 1;
    }
}
