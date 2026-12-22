<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Reads a 0.4 `--SKIPIF--` script as `requires` directives without running it. The script and the
 * static helper methods it calls (found through the project's Composer autoloaders, read, never
 * loaded) may test `class_exists()` and its kin, `InstalledVersions::isInstalled()` and
 * `::satisfies()`, and `version_compare()` of a class constant of a Composer package (such as
 * `Application::VERSION`), with literal strings and class constants. The script skips when it
 * echoes. The directives are the literals that hold in every case the script does not skip, and
 * only if they also imply that it does not skip; anything else is not recognised.
 *
 * @internal
 * @psalm-type Atom = array{kind: 'package'|'class', name: string, constraint: ?string, single: bool}
 * @psalm-type Formula = list<mixed> ['const', bool], ['atom', int], ['not', Formula] or ['and'|'or', Formula, Formula]
 */
final class SkipIfScript
{
    private const MAX_DEPTH = 6;
    private const VERSION_OPERATORS = ['<' => '<', 'lt' => '<', '<=' => '<=', 'le' => '<=', '>' => '>', 'gt' => '>', '>=' => '>=', 'ge' => '>=', '==' => '==', 'eq' => '==', '!=' => '!=', 'ne' => '!=', '<>' => '!='];
    private const NEGATED = ['<' => '>=', '<=' => '>', '>' => '<=', '>=' => '<', '==' => '!=', '!=' => '=='];

    /** @var list<Atom> */
    private array $atoms = [];

    /** @var array<string, list<Stmt>> */
    private array $classes = [];

    private function __construct() {}

    /**
     * @return list<string> the directive texts after `psalm-tester: `, such as `requires laravel/ai`
     * @throws \DomainException naming why the script is not recognised
     */
    public static function directives(string $script): array
    {
        $self = new self();
        $statements = $self->parse($script, 'the --SKIPIF-- script');
        [$skip] = $self->execute($statements, ['const', true], [], null, 0);

        return $self->requirements(['not', $skip]);
    }

    /**
     * @return list<Stmt>
     * @throws \DomainException
     */
    private function parse(string $code, string $what): array
    {
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (Error $e) {
            throw new \DomainException(\sprintf('%s does not parse', $what));
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        /** @var list<Stmt> */
        return $traverser->traverse($statements);
    }

    /**
     * Runs statements on formulas: the condition to reach them, whether they echo (skip), whether
     * they fall through, and what they return under which condition.
     *
     * @param list<Stmt> $statements
     * @param Formula $reach
     * @param array<string, string> $variables
     * @return array{Formula, Formula, list<array{Formula, Formula}>} skip, fall through, returns
     * @throws \DomainException
     */
    private function execute(array $statements, array $reach, array $variables, ?string $class, int $depth): array
    {
        $skip = ['const', false];
        $returns = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Nop || $statement instanceof Stmt\InlineHTML && \trim($statement->value) === '') {
                continue;
            }

            if ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Include_) {
                // the script's own `require .../vendor/autoload.php`
                continue;
            }

            if ($statement instanceof Stmt\Echo_ || ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Print_)) {
                $skip = self::or($skip, $reach);

                continue;
            }

            if ($statement instanceof Stmt\Expression) {
                [, $effect] = $this->evaluate($statement->expr, $variables, $class, $depth);
                $skip = self::or($skip, self::and($reach, $effect));

                continue;
            }

            if ($statement instanceof Stmt\Return_) {
                [$value, $effect] = $statement->expr === null ? [['const', false], ['const', false]] : $this->evaluate($statement->expr, $variables, $class, $depth);
                $skip = self::or($skip, self::and($reach, $effect));
                $returns[] = [$reach, $value];
                $reach = ['const', false];

                continue;
            }

            if ($statement instanceof Stmt\If_ && $statement->elseifs === []) {
                [$condition, $effect] = $this->evaluate($statement->cond, $variables, $class, $depth);
                $skip = self::or($skip, self::and($reach, $effect));
                [$thenSkip, $thenFall, $thenReturns] = $this->execute($statement->stmts, self::and($reach, $condition), $variables, $class, $depth);
                [$elseSkip, $elseFall, $elseReturns] = $this->execute($statement->else->stmts ?? [], self::and($reach, ['not', $condition]), $variables, $class, $depth);
                $skip = self::or($skip, self::or($thenSkip, $elseSkip));
                $returns = [...$returns, ...$thenReturns, ...$elseReturns];
                $reach = self::or($thenFall, $elseFall);

                continue;
            }

            throw new \DomainException('--SKIPIF-- does something other than test for packages, versions and classes');
        }

        return [$skip, $reach, $returns];
    }

    /**
     * @param array<string, string> $variables
     * @return array{Formula, Formula} the value as a condition, and when evaluating it echoes
     * @throws \DomainException
     */
    private function evaluate(Expr $expr, array $variables, ?string $class, int $depth): array
    {
        $none = ['const', false];

        if ($expr instanceof Expr\BooleanNot) {
            [$value, $effect] = $this->evaluate($expr->expr, $variables, $class, $depth);

            return [['not', $value], $effect];
        }

        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd || $expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr) {
            [$left, $leftEffect] = $this->evaluate($expr->left, $variables, $class, $depth);
            [$right, $rightEffect] = $this->evaluate($expr->right, $variables, $class, $depth);
            $and = $expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd;

            // the right side runs only when the left one does not decide
            return [
                $and ? self::and($left, $right) : self::or($left, $right),
                self::or($leftEffect, self::and($and ? $left : ['not', $left], $rightEffect)),
            ];
        }

        if ($expr instanceof Expr\ConstFetch && \in_array($expr->name->toLowerString(), ['true', 'false'], true)) {
            return [['const', $expr->name->toLowerString() === 'true'], $none];
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $function = \ltrim($expr->name->toLowerString(), '\\');
            $function = \substr((string) \strrchr('\\' . $function, '\\'), 1);
            $arguments = $expr->getArgs();

            if (\in_array($function, ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'], true) && $arguments !== []) {
                return [$this->atom(['kind' => 'class', 'name' => \ltrim($this->string($arguments[0]->value, $variables, $class, $depth), '\\'), 'constraint' => null, 'single' => false]), $none];
            }

            if ($function === 'version_compare' && \count($arguments) === 3 && $arguments[0]->value instanceof Expr\ClassConstFetch) {
                $package = $this->packageOf($this->className($arguments[0]->value->class, $class));
                $operator = self::VERSION_OPERATORS[$this->string($arguments[2]->value, $variables, $class, $depth)] ?? throw new \DomainException('--SKIPIF-- compares versions with an operator Composer has no constraint for');

                return [$this->atom(['kind' => 'package', 'name' => $package, 'constraint' => $operator . $this->string($arguments[1]->value, $variables, $class, $depth), 'single' => true]), $none];
            }
        }

        if ($expr instanceof Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $target = $this->className($expr->class, $class);
            $method = $expr->name->toLowerString();
            $arguments = $expr->getArgs();

            if ($target === InstalledVersions::class && $method === 'isinstalled' && $arguments !== []) {
                return [$this->atom(['kind' => 'package', 'name' => $this->string($arguments[0]->value, $variables, $class, $depth), 'constraint' => null, 'single' => false]), $none];
            }

            if ($target === InstalledVersions::class && $method === 'satisfies' && \count($arguments) === 3) {
                return [$this->atom([
                    'kind' => 'package',
                    'name' => $this->string($arguments[1]->value, $variables, $class, $depth),
                    'constraint' => $this->string($arguments[2]->value, $variables, $class, $depth),
                    'single' => false,
                ]), $none];
            }

            return $this->call($target, $method, \array_values($arguments), $variables, $class, $depth);
        }

        throw new \DomainException('--SKIPIF-- does something other than test for packages, versions and classes');
    }

    /**
     * A static helper method, read from its source with its parameters bound to literal arguments.
     *
     * @param list<Node\Arg> $arguments
     * @param array<string, string> $variables
     * @return array{Formula, Formula}
     * @throws \DomainException
     */
    private function call(string $target, string $method, array $arguments, array $variables, ?string $class, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new \DomainException('--SKIPIF-- calls helpers too deep to read');
        }

        foreach ($this->classStatements($target) as $member) {
            if (!$member instanceof Stmt\ClassMethod || $member->name->toLowerString() !== $method || !$member->isStatic()) {
                continue;
            }

            $bound = [];

            foreach (\array_values($member->params) as $i => $param) {
                if (!$param->var instanceof Expr\Variable || !\is_string($param->var->name)) {
                    throw new \DomainException('--SKIPIF-- calls a helper with parameters it cannot bind');
                }

                $argument = $arguments[$i] ?? null;
                $bound[$param->var->name] = $argument !== null
                    ? $this->string($argument->value, $variables, $class, $depth)
                    : ($param->default !== null ? $this->string($param->default, [], $target, $depth) : throw new \DomainException('--SKIPIF-- calls a helper without an argument it needs'));
            }

            [$skip, , $returns] = $this->execute(\array_values($member->stmts ?? []), ['const', true], $bound, $target, $depth + 1);
            $value = ['const', false];

            foreach ($returns as [$reach, $returned]) {
                $value = self::or($value, self::and($reach, $returned));
            }

            return [$value, $skip];
        }

        throw new \DomainException(\sprintf('--SKIPIF-- calls %s::%s(), which migrate cannot read', $target, $method));
    }

    /**
     * @param array<string, string> $variables
     * @throws \DomainException
     */
    private function string(Expr $expr, array $variables, ?string $class, int $depth): string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof Expr\Variable && \is_string($expr->name) && isset($variables[$expr->name])) {
            return $variables[$expr->name];
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            return $this->string($expr->left, $variables, $class, $depth) . $this->string($expr->right, $variables, $class, $depth);
        }

        if ($expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier) {
            $owner = $this->className($expr->class, $class);

            if ($expr->name->toLowerString() === 'class') {
                return $owner;
            }

            foreach ($this->classStatements($owner) as $member) {
                foreach ($member instanceof Stmt\ClassConst ? $member->consts : [] as $constant) {
                    if ($constant->name->toString() === $expr->name->toString()) {
                        return $this->string($constant->value, [], $owner, $depth);
                    }
                }
            }
        }

        throw new \DomainException('--SKIPIF-- passes a value migrate cannot read as a literal string');
    }

    /**
     * @throws \DomainException
     */
    private function className(Node $name, ?string $class): string
    {
        if (!$name instanceof Node\Name) {
            throw new \DomainException('--SKIPIF-- calls a method on a dynamic class');
        }

        if (\in_array($name->toLowerString(), ['self', 'static'], true)) {
            return $class ?? throw new \DomainException('--SKIPIF-- uses self:: outside a class');
        }

        return \ltrim($name->toString(), '\\');
    }

    /**
     * @return list<Stmt> the members of a class, read from the file its project's autoloader maps it to
     * @throws \DomainException
     */
    private function classStatements(string $class): array
    {
        if (isset($this->classes[$class])) {
            return $this->classes[$class];
        }

        $file = self::fileOf($class);
        $source = $file === null ? false : @\file_get_contents($file);

        if ($source === false) {
            throw new \DomainException(\sprintf('--SKIPIF-- uses %s, whose source the project\'s autoloader does not map', $class));
        }

        $found = (new NodeFinder())->findFirst($this->parse($source, $class), static fn(Node $node): bool => $node instanceof Stmt\ClassLike
            && $node->namespacedName !== null && $node->namespacedName->toString() === $class);

        if (!$found instanceof Stmt\ClassLike) {
            throw new \DomainException(\sprintf('--SKIPIF-- uses %s, which its file does not declare', $class));
        }

        return $this->classes[$class] = \array_values($found->stmts);
    }

    private static function fileOf(string $class): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);

            if (\is_string($file)) {
                $real = \realpath($file);

                return $real === false ? $file : $real;
            }
        }

        return null;
    }

    /**
     * @throws \DomainException
     */
    private function packageOf(string $class): string
    {
        $file = self::fileOf($class) ?? throw new \DomainException(\sprintf('--SKIPIF-- compares the version of %s, which the project\'s autoloader does not map', $class));

        $owner = null;
        $longest = 0;

        // the deepest install path: the root package's holds vendor/ too
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $path = InstalledVersions::getInstallPath($package);
            $path = $path === null ? false : \realpath($path);

            if ($path !== false && \str_starts_with($file, $path . '/') && \strlen($path) > $longest) {
                $owner = $package;
                $longest = \strlen($path);
            }
        }

        return $owner ?? throw new \DomainException(\sprintf('--SKIPIF-- compares the version of %s, which is in no installed package', $class));
    }

    /**
     * @param Atom $atom
     * @return Formula
     */
    private function atom(array $atom): array
    {
        $index = \array_search($atom, $this->atoms, true);

        if ($index === false) {
            $index = \count($this->atoms);
            $this->atoms[] = $atom;
        }

        return ['atom', $index];
    }

    /**
     * The literals true in every assignment that satisfies $runs, when they also imply it.
     *
     * @param Formula $runs
     * @return list<string>
     * @throws \DomainException
     */
    private function requirements(array $runs): array
    {
        $count = \count($this->atoms);

        if ($count > 12) {
            throw new \DomainException('--SKIPIF-- tests too many things to read');
        }

        $always = null;

        for ($assignment = 0; $assignment < 1 << $count; ++$assignment) {
            if (self::holds($runs, $assignment)) {
                $always = $always === null ? [$assignment, ~$assignment] : [$always[0] & $assignment, $always[1] & ~$assignment];
            }
        }

        if ($always === null) {
            throw new \DomainException('--SKIPIF-- always skips');
        }

        [$true, $false] = $always;

        for ($assignment = 0; $assignment < 1 << $count; ++$assignment) {
            if (($assignment & $true) === $true && ($assignment & $false) === 0 && !self::holds($runs, $assignment)) {
                throw new \DomainException('--SKIPIF-- skips on a condition that is not a list of requirements');
            }
        }

        $directives = [];

        foreach ($this->atoms as $i => $atom) {
            $positive = ($true >> $i & 1) === 1;

            if (!$positive && ($false >> $i & 1) === 0) {
                continue;
            }

            if ($atom['kind'] === 'class') {
                $directives[] = $positive ? 'requires class ' . $atom['name'] : throw new \DomainException('--SKIPIF-- requires a class to be absent');

                continue;
            }

            $constraint = $atom['constraint'];

            if (!$positive) {
                $operator = $atom['single'] && \preg_match('/^(<=|>=|<|>|==|!=)(.+)$/', (string) $constraint, $match) === 1 ? $match : throw new \DomainException('--SKIPIF-- requires a package to be absent or outside a constraint');
                $constraint = self::NEGATED[$operator[1]] . $operator[2];
            }

            $directives[] = 'requires ' . $atom['name'] . ($constraint === null ? '' : ' ' . $constraint);
        }

        // a package with a constraint needs no bare `requires` of its own
        return \array_values(\array_unique(\array_filter($directives, static function (string $directive) use ($directives): bool {
            return \substr_count($directive, ' ') > 1 || \array_filter($directives, static fn(string $other): bool => \str_starts_with($other, $directive . ' ')) === [];
        })));
    }

    /**
     * @param Formula $formula
     */
    private static function holds(array $formula, int $assignment): bool
    {
        /** @var mixed $left */
        $left = $formula[1] ?? null;
        /** @var mixed $right */
        $right = $formula[2] ?? null;

        return match ($formula[0] ?? null) {
            'const' => $left === true,
            'atom' => ($assignment >> (\is_int($left) ? $left : 0) & 1) === 1,
            'not' => \is_array($left) && !self::holds(\array_values($left), $assignment),
            'and' => \is_array($left) && \is_array($right) && self::holds(\array_values($left), $assignment) && self::holds(\array_values($right), $assignment),
            'or' => (\is_array($left) && self::holds(\array_values($left), $assignment)) || (\is_array($right) && self::holds(\array_values($right), $assignment)),
            default => throw new \LogicException('not a formula'),
        };
    }

    /**
     * @param Formula $left
     * @param Formula $right
     * @return Formula
     */
    private static function and(array $left, array $right): array
    {
        return match (true) {
            $left === ['const', false] || $right === ['const', false] => ['const', false],
            $left === ['const', true] => $right,
            $right === ['const', true] => $left,
            default => ['and', $left, $right],
        };
    }

    /**
     * @param Formula $left
     * @param Formula $right
     * @return Formula
     */
    private static function or(array $left, array $right): array
    {
        return match (true) {
            $left === ['const', true] || $right === ['const', true] => ['const', true],
            $left === ['const', false] => $right,
            $right === ['const', false] => $left,
            default => ['or', $left, $right],
        };
    }
}
