<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

use ClaudioDekker\LaravelGuardrails\Check;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsTouches;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsTransactions;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\TracesAssignments;
use ClaudioDekker\LaravelGuardrails\File;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Violation;
use Error;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * @api
 */
class NoUnlockedWrites extends Check
{
    use FindsTouches;
    use FindsTransactions;
    use TracesAssignments;

    /**
     * The class every Eloquent model extends.
     */
    protected const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    /**
     * The model methods that write the record they are called on.
     *
     * increment() and decrement() are left out: each is one UPDATE that reads no stale value.
     */
    protected const WRITES = ['delete', 'deleteQuietly', 'forceDelete', 'push', 'save', 'saveQuietly', 'update', 'updateQuietly'];

    /**
     * The model methods that return the model itself, so a write may follow them.
     */
    protected const FLUENT = ['fill', 'forceFill', 'load', 'loadMissing', 'setAttribute'];

    /**
     * The query and model methods that read a record from the database and return it.
     */
    protected const READS = ['find', 'findOr', 'findOrFail', 'findOrNew', 'findSole', 'first', 'firstOr', 'firstOrFail', 'firstWhere', 'fresh', 'refresh', 'sole'];

    /**
     * The query methods that lock the rows they read against other writers.
     */
    protected const LOCKS = ['lock', 'lockForUpdate'];

    /**
     * The message for a write on the model the method was handed, naming its variable.
     */
    protected const HANDED = 'Re-read [$%s] with lockForUpdate() inside DB::transaction() and write that copy. If the work calls an outside service, guard it with Cache::lock() instead, so no row stays locked during the call.';

    /**
     * The message for a write on a copy re-read without a lock, naming its variable and the read.
     */
    protected const UNLOCKED = 'Re-read [$%s] with lockForUpdate(): %s() takes no lock.';

    /**
     * The message for a write on a locked copy outside a transaction.
     */
    protected const OUTSIDE = 'Move the locked re-read and the write inside DB::transaction(): outside one, the lock is released as soon as the read returns.';

    /**
     * The message for a write on a copy re-read under a shared lock.
     */
    protected const SHARED = 'Use lockForUpdate() instead of sharedLock() before a write: two requests holding a shared lock that both write deadlock.';

    /**
     * Create the check with the names of the app's own methods that re-read a model under a lock.
     *
     * @param  list<string>  $lockHelpers
     */
    public function __construct(protected array $lockHelpers = [])
    {
        //
    }

    /**
     * Get the one-line description of the rule, shown when the checks are chosen.
     */
    public function description(): string
    {
        return 'A model handed to a method is written only after it is re-read under a lock.';
    }

    /**
     * Get the explanation of the rule, shown under the checks when they are chosen.
     */
    public function explanation(): string
    {
        return 'A model a method is handed, such as a route-bound $holiday, was read without a lock, so two requests at once can both write a stale copy. This flags a public method that writes such a model, or a copy read without lockForUpdate() or lock(), itself or through a method of its class, and a locked copy written outside DB::transaction(). Each failure names its fix. Name the app\'s own lock methods as in new NoUnlockedWrites(lockHelpers: [\'lockedCopy\']). A model on a property or handed to another class is not seen.';
    }

    /**
     * Get the kinds of code the check reads.
     *
     * @return list<Kind>
     */
    public function kinds(): array
    {
        return [Kind::SOURCE];
    }

    /**
     * Get a violation at each unlocked write in a method that was handed a model.
     *
     * @return list<Violation>
     */
    protected function violations(File $file): array
    {
        $violations = [];

        foreach ($file->findInstanceOf(ClassLike::class) as $class) {
            array_push($violations, ...$this->violationsIn($class->getMethods()));
        }

        return $violations;
    }

    /**
     * Get a violation at each unlocked write in the methods of one class.
     *
     * @param  list<ClassMethod>  $methods
     * @return list<Violation>
     */
    protected function violationsIn(array $methods): array
    {
        $writers = $this->writingPositions($methods);
        $helpers = $this->helpersInTransaction($methods);
        $violations = [];

        foreach ($methods as $method) {
            $names = $this->modelParameters($method);
            $calledInTransaction = in_array($method->name->toString(), $helpers, true);

            if ($names === []) {
                continue;
            }

            foreach ($this->writes($method, $writers) as [$write, $target]) {
                $inTransaction = $calledInTransaction || $this->isInTransaction($method, $write);

                $message = $this->messageFor($method, $write, $target, $names, $inTransaction);

                if ($message !== null) {
                    $violations[] = Violation::at($write, $message);
                }
            }
        }

        return $violations;
    }

    /**
     * Get, for each method, the positions of the model parameters it writes as it was handed them, directly or through another method.
     *
     * @param  list<ClassMethod>  $methods
     * @return array<string, list<int>>
     */
    protected function writingPositions(array $methods): array
    {
        $writers = [];

        do {
            $before = $writers;

            foreach ($methods as $method) {
                $writers[$method->name->toString()] = $this->handedPositions($method, $writers);
            }
        } while ($writers !== $before);

        return $writers;
    }

    /**
     * Get the positions of the model parameters the method writes as it was handed them.
     *
     * A public method's write is flagged inside it, so a call to it hands on none.
     *
     * @param  array<string, list<int>>  $writers
     * @return list<int>
     */
    protected function handedPositions(ClassMethod $method, array $writers): array
    {
        if ($method->isPublic()) {
            return [];
        }

        $positions = [];

        foreach ($method->params as $position => $param) {
            if ($this->isModelTyped($param) && $this->writesHanded($method, $this->nameOf($param), $writers)) {
                $positions[] = $position;
            }
        }

        return $positions;
    }

    /**
     * Determine if the method writes the variable while it may still hold the value the method was handed.
     *
     * @param  array<string, list<int>>  $writers
     */
    protected function writesHanded(ClassMethod $method, string $variable, array $writers): bool
    {
        foreach ($this->writes($method, $writers) as [$write, $target]) {
            if ($this->variableName($target) === $variable && in_array(null, $this->valuesAt($method, $write, $variable), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get each write in the method, with the expression it writes.
     *
     * @param  array<string, list<int>>  $writers
     * @return list<array{Expr, Expr}>
     */
    protected function writes(ClassMethod $method, array $writers): array
    {
        $writes = [];

        foreach ($this->calls($method->stmts ?? []) as $call) {
            if ($this->isTouchAfterChange($method, $call)) {
                $writes[] = [$call, $this->beforeFluent($call->var)];
            }

            foreach ($this->targets($call, $writers) as $target) {
                $writes[] = [$call, $target];
            }
        }

        return $writes;
    }

    /**
     * Get the expressions the call writes: the model a write is called on, or each argument a method of the same class writes.
     *
     * @param  array<string, list<int>>  $writers
     * @return list<Expr>
     */
    protected function targets(MethodCall|NullsafeMethodCall|StaticCall $call, array $writers): array
    {
        $name = $this->methodName($call);

        if (! $call instanceof StaticCall && in_array($name, static::WRITES, true)) {
            return [$this->beforeFluent($call->var)];
        }

        if (! $this->isOwnCall($call)) {
            return [];
        }

        $targets = [];

        foreach ($writers[$name] ?? [] as $position) {
            $argument = $call->args[$position] ?? null;

            if ($argument instanceof Arg) {
                $targets[] = $argument->value;
            }
        }

        return $targets;
    }

    /**
     * Get the message for a write on a model a public method was handed, or on a copy of it not re-read under a lock inside a transaction.
     *
     * A non-public method's handed model is judged where the class calls it. Null means the write is safe.
     *
     * @param  array<int, string>  $names
     */
    protected function messageFor(ClassMethod $method, Expr $write, Expr $target, array $names, bool $inTransaction): ?string
    {
        $variable = $this->variableName($target);

        if ($variable === null) {
            return $this->copyMessage([$target], $names, $inTransaction);
        }

        foreach ($this->valuesAt($method, $write, $variable) as $value) {
            $message = $value === null
                ? $this->handedMessage($method, $variable, $names)
                : $this->copyMessage([$value], $names, $inTransaction, $variable);

            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Get the message for a write on the variable's value as the method was handed it.
     *
     * @param  array<int, string>  $names
     */
    protected function handedMessage(ClassMethod $method, string $variable, array $names): ?string
    {
        if (! $method->isPublic() || ! in_array($variable, $names, true)) {
            return null;
        }

        return sprintf(static::HANDED, $variable);
    }

    /**
     * Get the message for the first of the values that may be a copy of a handed model, not re-read under a lock inside the write's transaction.
     *
     * @param  list<Expr>  $values
     * @param  array<int, string>  $names
     */
    protected function copyMessage(array $values, array $names, bool $inTransaction, ?string $variable = null): ?string
    {
        foreach ($values as $value) {
            foreach ($this->outcomes($value) as $outcome) {
                $message = $this->outcomeMessage($outcome, $names, $inTransaction, $variable);

                if ($message !== null) {
                    return $message;
                }
            }
        }

        return null;
    }

    /**
     * Get the message for an outcome that is a handed model or a copy of it, not re-read under a lock inside the write's transaction.
     *
     * A copy a transaction returns is judged as written outside it, since its lock ends with that transaction.
     *
     * @param  array<int, string>  $names
     */
    protected function outcomeMessage(Expr $outcome, array $names, bool $inTransaction, ?string $variable): ?string
    {
        if ($outcome instanceof CallLike && $this->isTransaction($outcome)) {
            return $this->copyMessage($this->returned($outcome), $names, inTransaction: false, variable: $variable);
        }

        $model = $this->beforeFluent($outcome);
        $handed = $this->variableName($model);

        if ($handed !== null) {
            return in_array($handed, $names, true) ? sprintf(static::HANDED, $handed) : null;
        }

        $read = $this->readCall($model);
        $from = $this->readFrom($model, $names);

        if ($read === null || $from === null) {
            return null;
        }

        return $this->readMessage($model, $read, $variable ?? $from, $inTransaction);
    }

    /**
     * Get the message for a re-read of a handed model's row, by the lock it takes and where it is written.
     */
    protected function readMessage(Expr $model, string $read, string $variable, bool $inTransaction): ?string
    {
        if ($this->isLocked($model)) {
            return $inTransaction ? null : static::OUTSIDE;
        }

        if (in_array('sharedLock', $this->calledMethods($model), true)) {
            return static::SHARED;
        }

        return sprintf(static::UNLOCKED, $variable, $read);
    }

    /**
     * Get the values the expression may take: each branch of a ternary, a ?? or a match, each item of an array, the value of an assignment, or else the expression itself.
     *
     * @return list<Expr>
     */
    protected function outcomes(Expr $value): array
    {
        return match (true) {
            $value instanceof Array_ => array_merge(...array_map(fn (ArrayItem $item): array => $this->outcomes($item->value), $value->items)),
            $value instanceof Assign => $this->outcomes($value->expr),
            $value instanceof Coalesce => [...$this->outcomes($value->left), ...$this->outcomes($value->right)],
            $value instanceof Match_ => array_merge(...array_map(fn (MatchArm $arm): array => $this->outcomes($arm->body), $value->arms)),
            $value instanceof Ternary => [...$this->outcomes($value->if ?? $value->cond), ...$this->outcomes($value->else)],
            default => [$value],
        };
    }

    /**
     * Get the name of the read that ends the chain of calls and returns a record, or null when it ends in no read.
     *
     * Only such a read of the model's row is a copy: a record created through the model, and a query or relation that writes in one statement, are none.
     */
    protected function readCall(Expr $value): ?string
    {
        $last = $this->chain($value)[0] ?? null;
        $name = $last === null ? null : $this->methodName($last);

        return in_array($name, [...static::READS, ...$this->lockHelpers], true) ? $name : null;
    }

    /**
     * Get the name of the model whose row the chain reads, through the model itself or a query that names it.
     *
     * @param  array<int, string>  $names
     */
    protected function readFrom(Expr $value, array $names): ?string
    {
        $origin = $this->variableName($this->origin($value));

        if (in_array($origin, $names, true)) {
            return $origin;
        }

        foreach ($this->chain($value) as $call) {
            foreach ($call->getArgs() as $argument) {
                $named = $this->namedIn($argument->value, $names);

                if ($named !== null) {
                    return $named;
                }
            }
        }

        return null;
    }

    /**
     * Determine if the chain of calls locks the rows it reads.
     */
    protected function isLocked(Expr $value): bool
    {
        return array_intersect($this->calledMethods($value), [...static::LOCKS, ...$this->lockHelpers]) !== [];
    }

    /**
     * Get the name of the named variable the expression is, or reads a property or method of, such as $holiday->id.
     *
     * @param  array<int, string>  $names
     */
    protected function namedIn(Expr $expr, array $names): ?string
    {
        if ($expr instanceof MethodCall
            || $expr instanceof NullsafeMethodCall
            || $expr instanceof NullsafePropertyFetch
            || $expr instanceof PropertyFetch
        ) {
            $expr = $expr->var;
        }

        $variable = $this->variableName($expr);

        return in_array($variable, $names, true) ? $variable : null;
    }

    /**
     * Get the calls of the chain the value is, from the last to the first.
     *
     * @return list<MethodCall|NullsafeMethodCall|StaticCall>
     */
    protected function chain(Expr $value): array
    {
        $calls = [];

        while ($value instanceof MethodCall || $value instanceof NullsafeMethodCall) {
            $calls[] = $value;
            $value = $value->var;
        }

        if ($value instanceof StaticCall) {
            $calls[] = $value;
        }

        return $calls;
    }

    /**
     * Get the names of the methods the chain calls.
     *
     * @return list<string>
     */
    protected function calledMethods(Expr $value): array
    {
        return array_map($this->methodName(...), $this->chain($value));
    }

    /**
     * Follow the chain of method calls back to the expression it starts from.
     */
    protected function origin(Expr $expr): Expr
    {
        while ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
            $expr = $expr->var;
        }

        return $expr;
    }

    /**
     * Follow fluent model calls back to the model they return.
     */
    protected function beforeFluent(Expr $expr): Expr
    {
        while (($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) && in_array($this->methodName($expr), static::FLUENT, true)) {
            $expr = $expr->var;
        }

        return $expr;
    }

    /**
     * Get the names of the parameters typed as an Eloquent model.
     *
     * @return array<int, string>
     */
    protected function modelParameters(ClassMethod $method): array
    {
        return array_map($this->nameOf(...), array_filter($method->params, $this->isModelTyped(...)));
    }

    /**
     * Determine if the parameter's type is an Eloquent model the project autoloads.
     *
     * A class that fails to load, such as one using a trait that is missing, is taken as no model.
     */
    protected function isModelTyped(Param $param): bool
    {
        $type = $param->type instanceof NullableType ? $param->type->type : $param->type;

        if (! $type instanceof Name) {
            return false;
        }

        try {
            return is_a($type->toString(), static::MODEL, true);
        } catch (Error) {
            return false;
        }
    }

    /**
     * Get the name of the parameter's variable.
     */
    protected function nameOf(Param $param): string
    {
        return (string) $this->variableName($param->var);
    }
}
