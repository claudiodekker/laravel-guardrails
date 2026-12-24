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
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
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
     * The method walked last, whose nodes are kept since they are read many times in a row.
     */
    protected ?ClassMethod $walked = null;

    /**
     * The nodes in the body of the method walked last.
     *
     * @var list<Node>
     */
    protected array $nodes = [];

    /**
     * Determine if the node sits inside a call to transaction().
     */
    protected function isInTransaction(ClassMethod $method, Expr $node): bool
    {
        $finder = new NodeFinder;

        foreach ($this->calls($method) as $call) {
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

        return $callback instanceof Closure ? $this->returnedBy($callback) : [];
    }

    /**
     * Get the values the function returns.
     *
     * @return list<Expr>
     */
    protected function returnedBy(ClassMethod|Closure $function): array
    {
        $values = [];

        foreach ($this->ownNodes($function->stmts ?? []) as $node) {
            if ($node instanceof Return_ && $node->expr !== null) {
                array_push($values, $node->expr, ...$this->returnedByCallbacks($node->expr));
            }
        }

        return $values;
    }

    /**
     * Get the values returned by the callbacks a returned call is handed.
     *
     * @return list<Expr>
     */
    protected function returnedByCallbacks(Expr $returned): array
    {
        $values = [];

        foreach ($this->outcomes($returned) as $outcome) {
            foreach ($outcome instanceof CallLike ? $outcome->getRawArgs() : [] as $argument) {
                if ($argument instanceof Arg && $argument->value instanceof Closure) {
                    array_push($values, ...$this->returnedBy($argument->value));
                }
            }
        }

        return $values;
    }

    /**
     * Get the names of the non-public methods the class calls only inside a transaction.
     *
     * A method the class never calls by name, directly or through other methods, has callers
     * the check cannot see, so it counts as called outside one.
     *
     * @param  list<ClassMethod>  $methods
     * @return list<string>
     */
    protected function helpersInTransaction(array $methods): array
    {
        $helpers = [];

        foreach ($methods as $method) {
            if (! $method->isPublic()) {
                $helpers[] = $method->name->toString();
            }
        }

        $outside = array_values(array_diff($helpers, $this->reached($methods)));

        do {
            $before = $outside;

            foreach ($methods as $method) {
                if ($method->isPublic() || in_array($method->name->toString(), $outside, true)) {
                    array_push($outside, ...$this->ownCalls($method, outsideTransaction: true));
                }
            }

            $outside = array_values(array_unique(array_intersect($outside, $helpers)));
            sort($outside);
        } while ($outside !== $before);

        return array_values(array_diff($helpers, $outside));
    }

    /**
     * Get the names of the methods the public methods call, directly or through other methods.
     *
     * @param  list<ClassMethod>  $methods
     * @return list<string>
     */
    protected function reached(array $methods): array
    {
        $reached = [];

        do {
            $before = $reached;

            foreach ($methods as $method) {
                if ($method->isPublic() || in_array($method->name->toString(), $reached, true)) {
                    array_push($reached, ...$this->ownCalls($method));
                }
            }

            $reached = array_values(array_unique($reached));
            sort($reached);
        } while ($reached !== $before);

        return $reached;
    }

    /**
     * Get the names of the methods of its own class the method calls.
     *
     * @return list<string>
     */
    protected function ownCalls(ClassMethod $method, bool $outsideTransaction = false): array
    {
        $names = [];

        foreach ($this->calls($method) as $call) {
            if (! $this->isOwnCall($call)) {
                continue;
            }

            if ($outsideTransaction && $this->isInTransaction($method, $call)) {
                continue;
            }

            $names[] = $this->methodName($call);
        }

        return $names;
    }

    /**
     * Determine if the call goes to a method of the same class, through $this, self:: or static::.
     */
    protected function isOwnCall(MethodCall|NullsafeMethodCall|StaticCall $call): bool
    {
        if (! $call instanceof StaticCall) {
            return $this->variableName($call->var) === 'this';
        }

        return $call->class instanceof Name && in_array($call->class->toLowerString(), ['self', 'static'], true);
    }

    /**
     * Get the method calls in the method, in the order they are written.
     *
     * @return list<MethodCall|NullsafeMethodCall|StaticCall>
     */
    protected function calls(ClassMethod $method): array
    {
        $calls = [];

        foreach ($this->nodesIn($method) as $call) {
            if ($call instanceof CallLike && $this->isMethodCall($call)) {
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * Get every node in the method's body.
     *
     * @return list<Node>
     */
    protected function nodesIn(ClassMethod $method): array
    {
        if ($this->walked !== $method) {
            $this->walked = $method;
            $this->nodes = $this->bodyNodes($method->stmts ?? []);
        }

        return $this->nodes;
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
        return $this->nodesOutside($nodes, [ClassLike::class]);
    }

    /**
     * Get the nodes and every node inside them, leaving out classes and functions declared inside them.
     *
     * @param  array<mixed>  $nodes
     * @return list<Node>
     */
    protected function ownNodes(array $nodes): array
    {
        return $this->nodesOutside($nodes, [ClassLike::class, FunctionLike::class]);
    }

    /**
     * Get the nodes and every node inside them, leaving out nodes of the given types.
     *
     * @param  array<mixed>  $nodes
     * @param  list<class-string<Node>>  $types
     * @return list<Node>
     */
    protected function nodesOutside(array $nodes, array $types): array
    {
        $found = [];

        foreach ($nodes as $node) {
            if (is_array($node)) {
                array_push($found, ...$this->nodesOutside($node, $types));

                continue;
            }

            if (! $node instanceof Node || $this->isOneOf($node, $types)) {
                continue;
            }

            $found[] = $node;

            foreach ($node->getSubNodeNames() as $name) {
                array_push($found, ...$this->nodesOutside([$node->{$name}], $types));
            }
        }

        return $found;
    }

    /**
     * Determine if the node is of one of the types.
     *
     * @param  list<class-string<Node>>  $types
     */
    protected function isOneOf(Node $node, array $types): bool
    {
        foreach ($types as $type) {
            if ($node instanceof $type) {
                return true;
            }
        }

        return false;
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
