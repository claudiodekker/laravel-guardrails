<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Coalesce as AssignCoalesce;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;

/**
 * @internal
 */
trait TracesAssignments
{
    /**
     * What the name of a property of $this starts with, as in this->holiday.
     */
    protected const PROPERTY = 'this->';

    /**
     * Get the values the variable may hold at the write, with null for the value it held when the method began.
     *
     * @return list<Expr|null>
     */
    protected function valuesAt(ClassMethod $method, Expr $write, string $variable): array
    {
        $values = [];

        foreach (array_reverse($this->assignmentsReaching($method, $write, $variable)) as [$assignment, $value]) {
            $values[] = $value;

            if ($this->alwaysRunsBefore($method, $assignment, $write)) {
                return $values;
            }
        }

        return [...$values, null];
    }

    /**
     * Determine if the variable may still hold what the method was handed.
     */
    protected function isStillHanded(ClassMethod $method, Expr $at, string $variable): bool
    {
        return in_array(null, $this->valuesAt($method, $at, $variable), true);
    }

    /**
     * Get the assignments to the variable that may reach the write, with their values, in the order they are written.
     *
     * An assignment reaches the write when it starts before it, or follows it in a loop around both.
     *
     * @return list<array{Node, Expr}>
     */
    protected function assignmentsReaching(ClassMethod $method, Expr $write, string $variable): array
    {
        return array_values(array_filter(
            $this->assignments($method, $variable),
            fn (array $assignment): bool => $assignment[0]->getStartFilePos() < $write->getStartFilePos() || $this->isRepeated($method, $assignment[0], $write),
        ));
    }

    /**
     * Get each assignment to the variable in the method, with the value it assigns.
     *
     * The node of a foreach is its value variable, and its value the list it walks.
     *
     * @return list<array{Node, Expr}>
     */
    protected function assignments(ClassMethod $method, string $variable): array
    {
        $assignments = [];

        foreach ($this->bodyNodes($method->stmts ?? []) as $node) {
            if ($this->isAssignment($node) && $this->binds($node->var, $variable)) {
                $assignments[] = [$node, $node->expr];
            }

            if ($node instanceof Foreach_ && $this->binds($node->valueVar, $variable)) {
                $assignments[] = [$node->valueVar, $node->expr];
            }
        }

        return $assignments;
    }

    /**
     * Determine if the node gives the variable on its left a value.
     *
     * @phpstan-assert-if-true Assign|AssignCoalesce|AssignRef $node
     */
    protected function isAssignment(Node $node): bool
    {
        return $node instanceof Assign
            || $node instanceof AssignCoalesce
            || $node instanceof AssignRef;
    }

    /**
     * Determine if assigning to the target gives the variable a value, directly or by destructuring.
     */
    protected function binds(Expr $target, string $variable): bool
    {
        if (! $target instanceof List_) {
            return $this->variableName($target) === $variable;
        }

        foreach ($target->items as $item) {
            if ($item !== null && $this->binds($item->value, $variable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the assignment always replaces the variable's value before the write, on every path that reaches it.
     */
    protected function alwaysRunsBefore(ClassMethod $method, Node $assignment, Expr $write): bool
    {
        if ($assignment instanceof AssignCoalesce || $assignment->getStartFilePos() > $write->getStartFilePos()) {
            return false;
        }

        foreach ((new NodeFinder)->find($method->stmts ?? [], fn (Node $node): bool => true) as $node) {
            foreach ($this->optionalParts($node) as $part) {
                if ($this->isWithin($assignment, $part) && ! $this->isWithin($write, $part)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Determine if a loop holds both the assignment and the write, so the assignment reaches the write on the loop's next run.
     */
    protected function isRepeated(ClassMethod $method, Node $assignment, Expr $write): bool
    {
        foreach ((new NodeFinder)->find($method->stmts ?? [], $this->isLoop(...)) as $loop) {
            if ($this->isWithin($assignment, [$loop]) && $this->isWithin($write, [$loop])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the node is a loop.
     */
    protected function isLoop(Node $node): bool
    {
        return $node instanceof Do_
            || $node instanceof For_
            || $node instanceof Foreach_
            || $node instanceof While_;
    }

    /**
     * Get the parts of the node that may be skipped, such as each branch of an if, the body of a loop or the right side of &&.
     *
     * @return array<array<Node>>
     */
    protected function optionalParts(Node $node): array
    {
        return match (true) {
            $node instanceof ArrowFunction => [[$node->expr]],
            $node instanceof BooleanAnd,
            $node instanceof BooleanOr,
            $node instanceof Coalesce,
            $node instanceof LogicalAnd,
            $node instanceof LogicalOr => [[$node->right]],
            $node instanceof Case_,
            $node instanceof Catch_,
            $node instanceof Closure,
            $node instanceof Else_,
            $node instanceof ElseIf_,
            $node instanceof For_,
            $node instanceof If_,
            $node instanceof TryCatch,
            $node instanceof While_ => [$node->stmts],
            $node instanceof Foreach_ => [[$node->valueVar, ...$node->stmts]],
            $node instanceof Match_ => array_map(fn (MatchArm $arm): array => [$arm], $node->arms),
            $node instanceof Ternary => [array_filter([$node->if]), [$node->else]],
            default => [],
        };
    }

    /**
     * Determine if the node sits within the run of nodes.
     *
     * @param  array<Node>  $part
     */
    protected function isWithin(Node $node, array $part): bool
    {
        if ($part === []) {
            return false;
        }

        return $node->getStartFilePos() >= reset($part)->getStartFilePos()
            && $node->getEndFilePos() <= end($part)->getEndFilePos();
    }

    /**
     * Get the name of the variable or property of $this the expression is, such as holiday or this->holiday, or null when it is neither or has no fixed name.
     */
    protected function variableName(Expr $expr): ?string
    {
        if ($expr instanceof PropertyFetch
            && $expr->name instanceof Identifier
            && $this->variableName($expr->var) === 'this'
        ) {
            return static::PROPERTY.$expr->name->toString();
        }

        return $expr instanceof Variable && is_string($expr->name) ? $expr->name : null;
    }

    /**
     * Determine if the name is that of a property of $this.
     */
    protected function isPropertyName(string $name): bool
    {
        return str_starts_with($name, static::PROPERTY);
    }
}
