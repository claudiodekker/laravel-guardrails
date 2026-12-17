<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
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
        if ($node instanceof Assign && ($node->var instanceof PropertyFetch || $node->var instanceof NullsafePropertyFetch)) {
            return $this->variableName($node->var->var) === $variable;
        }

        if (($node instanceof MethodCall || $node instanceof NullsafeMethodCall) && in_array($this->methodName($node), static::CHANGES, true)) {
            return $this->variableName($this->beforeFluent($node->var)) === $variable;
        }

        return false;
    }
}
