<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

/**
 * @internal
 */
trait FindsTransactions
{
    /**
     * Determine if the node sits inside a call to transaction().
     */
    protected function isInTransaction(ClassMethod $method, Expr $node): bool
    {
        $finder = new NodeFinder;

        foreach ($this->calls($method->stmts ?? []) as $call) {
            if ($this->isTransaction($call) && $finder->findFirst($call, fn (Node $found): bool => $found === $node) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the call is a call to transaction().
     */
    protected function isTransaction(CallLike $call): bool
    {
        return $this->isMethodCall($call) && $this->methodName($call) === 'transaction';
    }

    /**
     * Get the values the callback handed to the transaction returns.
     *
     * @return list<Expr>
     */
    protected function returned(CallLike $transaction): array
    {
        $argument = $transaction->getRawArgs()[0] ?? null;
        $callback = $argument instanceof Arg ? $argument->value : null;

        if ($callback instanceof ArrowFunction) {
            return [$callback->expr];
        }

        if (! $callback instanceof Closure) {
            return [];
        }

        $values = [];

        foreach ((new NodeFinder)->findInstanceOf($callback->stmts, Return_::class) as $return) {
            if ($return->expr !== null) {
                $values[] = $return->expr;
            }
        }

        return $values;
    }

    /**
     * Get the method calls among the nodes and inside them, in the order they are written.
     *
     * @param  array<Node>  $nodes
     * @return list<MethodCall|NullsafeMethodCall|StaticCall>
     */
    protected function calls(array $nodes): array
    {
        $calls = [];

        foreach ($this->bodyNodes($nodes) as $call) {
            if ($call instanceof CallLike && $this->isMethodCall($call)) {
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * Get the nodes and every node inside them, leaving out classes declared inside them.
     *
     * A class declared inside a method, such as an anonymous class, is judged as a class of its own.
     *
     * @param  array<mixed>  $nodes
     * @return list<Node>
     */
    protected function bodyNodes(array $nodes): array
    {
        $found = [];

        foreach ($nodes as $node) {
            if (is_array($node)) {
                array_push($found, ...$this->bodyNodes($node));

                continue;
            }

            if (! $node instanceof Node || $node instanceof ClassLike) {
                continue;
            }

            $found[] = $node;

            foreach ($node->getSubNodeNames() as $name) {
                array_push($found, ...$this->bodyNodes([$node->{$name}]));
            }
        }

        return $found;
    }

    /**
     * Determine if the call is a call to a method, as opposed to a function or a constructor.
     *
     * @phpstan-assert-if-true MethodCall|NullsafeMethodCall|StaticCall $call
     */
    protected function isMethodCall(CallLike $call): bool
    {
        return $call instanceof MethodCall
            || $call instanceof NullsafeMethodCall
            || $call instanceof StaticCall;
    }

    /**
     * Get the name of the method the call calls, or an empty string for a name given at runtime.
     */
    protected function methodName(MethodCall|NullsafeMethodCall|StaticCall $call): string
    {
        return $call->name instanceof Identifier ? $call->name->toString() : '';
    }
}
