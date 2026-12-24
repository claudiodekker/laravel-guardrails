<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\MethodScope;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\RecordSource;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;

/**
 * @internal
 */
trait FindsRelatedRecords
{
    /**
     * The namespace of the classes Eloquent's relation methods return.
     */
    protected const RELATIONS = 'Illuminate\\Database\\Eloquent\\Relations\\';

    /**
     * The declarations read from the files Composer loads, by lowercase class name.
     *
     * @var array<string, ClassLike|null>
     */
    protected array $loadedClasses = [];

    /**
     * Whether each model method returns a related record, by its class and name.
     *
     * @var array<string, bool>
     */
    protected array $relatedMethods = [];

    /**
     * The model methods in the middle of being read.
     *
     * @var list<string>
     */
    protected array $openMethods = [];

    /**
     * Get the sources of a related record.
     *
     * @param  list<Expr>  $seen
     * @return list<RecordSource>
     */
    protected function relatedSources(MethodScope $scope, Expr $parent, bool $inTransaction, array $seen): array
    {
        return array_map(
            fn (RecordSource $source) => $source->handed === null
                ? $source
                : new RecordSource(sprintf(static::RELATED, $source->handed), handed: $source->handed),
            $this->sources($scope, $parent, $inTransaction, seen: $seen),
        );
    }

    /**
     * Get the model the record is reached through.
     */
    protected function relatedParent(MethodScope $scope, Expr $record): ?Expr
    {
        if ($record instanceof PropertyFetch || $record instanceof NullsafePropertyFetch) {
            return $this->isRelation($scope, $record->var, $record->name) ? $record->var : null;
        }

        $calls = $this->chain($record);
        $first = end($calls);

        if ($first === false
            || $first instanceof StaticCall
            || $this->isLocked($record)
            || in_array('sharedLock', $this->calledMethods($record), true)
        ) {
            return null;
        }

        if (count($calls) === 1 && $this->returnsRelated($scope, $first->var, $this->methodName($first))) {
            return $first->var;
        }

        if ($this->readCall($record) === null) {
            return null;
        }

        if ($first->var instanceof PropertyFetch || $first->var instanceof NullsafePropertyFetch) {
            return $this->relatedParent($scope, $first->var);
        }

        return count($calls) > 1 && $this->isRelation($scope, $first->var, $first->name) ? $first->var : null;
    }

    /**
     * Determine if the name is a relation method of the model.
     */
    protected function isRelation(MethodScope $scope, Expr $model, Expr|Identifier $name): bool
    {
        $method = $name instanceof Identifier ? $this->modelMethod($scope, $model, $name->toString())?->method : null;

        if ($method === null) {
            return false;
        }

        if ($method->returnType !== null) {
            return $method->returnType instanceof Name && str_starts_with($method->returnType->toString(), static::RELATIONS);
        }

        foreach ($this->returnedBy($method) as $returned) {
            $calls = $this->chain($returned);
            $first = end($calls);
            $argument = $first === false ? null : ($first->getRawArgs()[0] ?? null);

            if ($argument instanceof Arg
                && $argument->value instanceof ClassConstFetch
                && $this->variableName($this->origin($returned)) === 'this'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the model's method returns a related record.
     */
    protected function returnsRelated(MethodScope $scope, Expr $model, string $name): bool
    {
        $method = $this->modelMethod($scope, $model, $name);

        if ($method === null) {
            return false;
        }

        $class = $this->classTyped($method, $method->method->returnType);

        if ($class === null || ! $this->isModel($class)) {
            return false;
        }

        $key = strtolower("{$method->className}::{$name}");

        if (isset($this->relatedMethods[$key]) || in_array($key, $this->openMethods, true)) {
            return $this->relatedMethods[$key] ?? false;
        }

        // We will count a method that is still being read as returning none, so
        // two methods that return the record of each other end the search. A
        // no found on the way is not kept, as it may rest on that guess.
        $this->openMethods[] = $key;
        $isRelated = $this->returnsReached($method);
        array_pop($this->openMethods);

        if ($isRelated || $this->openMethods === []) {
            $this->relatedMethods[$key] = $isRelated;
        }

        return $isRelated;
    }

    /**
     * Determine if the method returns a record reached through $this.
     */
    protected function returnsReached(MethodScope $method): bool
    {
        foreach ($this->returnedBy($method->method) as $returned) {
            foreach ($this->sources($method, $returned, inTransaction: true) as $source) {
                if ($source->handed === 'this' || $source->readFrom === 'this') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the scope of the model's method.
     */
    protected function modelMethod(MethodScope $scope, Expr $model, string $name): ?MethodScope
    {
        $class = $this->classOf($scope, $model);

        if ($class === null || ! $this->isModel($class)) {
            return null;
        }

        $declaring = $this->declaringClass($class, $name, $this->modelDeclaration(...));
        $method = $declaring?->getMethod($name);

        return $declaring === null || $method === null ? null : new MethodScope($class, $declaring, $method, ['this']);
    }

    /**
     * Find the declaration of a model, its parent or trait.
     */
    protected function modelDeclaration(string $class): ?ClassLike
    {
        return $this->sourceClass($class) ?? $this->loadedClasses[strtolower($class)] ??= $this->declarationOf($class);
    }
}
