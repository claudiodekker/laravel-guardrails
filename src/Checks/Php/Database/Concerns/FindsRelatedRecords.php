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
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;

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
     * The declaration of each model, and of its parents and traits, looked up for its methods, by its name in lowercase.
     *
     * @var array<string, ClassLike|null>
     */
    protected array $modelClasses = [];

    /**
     * Whether each model method looked up so far returns a record it reaches through its model, by its class and name.
     *
     * @var array<string, bool>
     */
    protected array $relatedMethods = [];

    /**
     * Get the sources of a record reached through a parent, which are the parent's.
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
     * Get the model the record is reached through, or null when it is no related record or takes a lock of its own.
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
     * Determine if the model's method returns a record it reaches through the model.
     */
    protected function returnsRelated(MethodScope $scope, Expr $model, string $name): bool
    {
        $method = $this->modelMethod($scope, $model, $name);

        if ($method === null) {
            return false;
        }

        $type = $method->method->returnType;
        $type = $type instanceof NullableType ? $type->type : $type;

        if (! $type instanceof Name || ! $this->isModel($this->classNamed($method, $type))) {
            return false;
        }

        $key = strtolower("{$method->className}::{$name}");

        if (isset($this->relatedMethods[$key])) {
            return $this->relatedMethods[$key];
        }

        // We will take the method as one that returns no related record till
        // its body is read, so two methods that return the record of each
        // other end the search here instead of going around in circles.
        $this->relatedMethods[$key] = false;

        foreach ($this->returnedBy($method->method) as $returned) {
            foreach ($this->sources($method, $returned, inTransaction: true) as $source) {
                if ($source->handed === 'this' || $source->readFrom === 'this') {
                    return $this->relatedMethods[$key] = true;
                }
            }
        }

        return false;
    }

    /**
     * Get the scope of the model's method, in which $this is the handed model.
     */
    protected function modelMethod(MethodScope $scope, Expr $model, string $name): ?MethodScope
    {
        $class = $this->classOf($scope, $model);

        if ($class === null || ! $this->isModel($class)) {
            return null;
        }

        $find = fn (string $name) => $this->modelClasses[strtolower($name)] ??= $this->declarationOf($name);
        $declaring = $this->declaringClass($class, $name, $find);
        $method = $declaring?->getMethod($name);

        return $declaring === null || $method === null ? null : new MethodScope($class, $declaring, $method, ['this']);
    }

    /**
     * Get the values the method returns.
     *
     * @return list<Expr>
     */
    protected function returnedBy(ClassMethod $method): array
    {
        $values = [];

        foreach ($this->nodesIn($method) as $node) {
            if ($node instanceof Return_ && $node->expr !== null) {
                $values[] = $node->expr;
            }
        }

        return $values;
    }
}
