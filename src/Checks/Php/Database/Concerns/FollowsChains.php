<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;

/**
 * @internal
 */
trait FollowsChains
{
    /**
     * The model methods that return the model itself, so a write may follow them.
     */
    protected const FLUENT = ['fill', 'forceFill', 'load', 'loadMissing', 'setAttribute'];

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
     * Follow fluent model calls and array keys back to the model or list they start from.
     */
    protected function pickedFrom(Expr $expr): Expr
    {
        $expr = $this->beforeFluent($expr);

        return $expr instanceof ArrayDimFetch ? $this->pickedFrom($expr->var) : $expr;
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
}
