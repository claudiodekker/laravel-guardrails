<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * @internal
 */
trait FindsTouches
{
    /**
     * The model methods that save the record only to stamp its timestamps.
     *
     * They also save every attribute changed before them, so they write once the method changed the model.
     */
    protected const TOUCHES = ['touch', 'touchQuietly'];

    /**
     * The model methods that change the model's attributes without saving them.
     */
    protected const CHANGES = ['fill', 'forceFill', 'setAttribute'];

    /**
     * Determine if the call touches a model the method changed before it.
     *
     * @phpstan-assert-if-true MethodCall|NullsafeMethodCall $call
     */
    protected function isTouchAfterChange(ClassMethod $method, MethodCall|NullsafeMethodCall|StaticCall $call): bool
    {
        if ($call instanceof StaticCall || ! in_array($this->methodName($call), static::TOUCHES, true)) {
            return false;
        }

        $model = $this->beforeFluent($call->var);

        if ($this->changesInChain($call->var)) {
            return true;
        }

        $variable = $this->variableName($model);

        if ($variable === null) {
            return false;
        }

        foreach ($this->bodyNodes($method->stmts ?? []) as $node) {
            if ($node->getStartFilePos() < $call->getStartFilePos() && $this->changes($node, $variable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a fluent chain changes the model's attributes on the way.
     */
    protected function changesInChain(Expr $expr): bool
    {
        while ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
            if (in_array($this->methodName($expr), static::CHANGES, true)) {
                return true;
            }

            $expr = $expr->var;
        }

        return false;
    }

    /**
     * Determine if the node changes an attribute of the variable's model.
     */
    protected function changes(Node $node, string $variable): bool
    {
        $owner = $this->attributeOwner($node);

        if ($owner !== null) {
            return $this->variableName($owner) === $variable;
        }

        if (($node instanceof MethodCall || $node instanceof NullsafeMethodCall) && in_array($this->methodName($node), static::CHANGES, true)) {
            return $this->variableName($this->beforeFluent($node->var)) === $variable;
        }

        return false;
    }

    /**
     * Get the model whose attribute the node sets, adds to or counts, through a property or a key.
     */
    protected function attributeOwner(Node $node): ?Expr
    {
        if (! $node instanceof Assign
            && ! $node instanceof AssignOp
            && ! $node instanceof PreInc
            && ! $node instanceof PostInc
            && ! $node instanceof PreDec
            && ! $node instanceof PostDec
        ) {
            return null;
        }

        $target = $node->var;

        if ($target instanceof ArrayDimFetch
            || $target instanceof PropertyFetch
            || $target instanceof NullsafePropertyFetch
        ) {
            return $target->var;
        }

        return null;
    }
}
