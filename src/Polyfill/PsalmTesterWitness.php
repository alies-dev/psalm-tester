<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Polyfill;

use Psalm\Issue\PluginIssue;

/**
 * Carries one witness found in a recording pass, so it survives exactly when an issue on that call
 * would (the final pass of a loop, not the discarded ones). It is info level, so it never counts as
 * an error or throws; VerifyPlugin takes every carrier out of the buffer after each file.
 *
 * @internal
 */
final class PsalmTesterWitness extends PluginIssue {}
