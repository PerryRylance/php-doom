<?php

namespace PerryRylance\PhpDoom\Index;

use Closure;
use PerryRylance\PhpDoom\Reduce\Json;
use stdClass;

/**
 * Walks one function body or initialiser and reports every way a variable's address can come to exist.
 *
 * A variable's address exists if `&` is applied to it or to part of it, or if an array decays to a pointer
 * (which is how arrays are passed to functions, assigned to pointers and added to). Reaching an element or
 * a member directly (`a[i]`, `s.x`, `a[i].x`, `s.arr[i]`) does neither.
 *
 * It is conservative on purpose: an array is only left alone where it is *directly* indexed, a struct only
 * where it is directly accessed, copied or assigned. Any other way of using one counts as an escape. Wrongly
 * calling something an escape makes it slower, wrongly missing one would break pointer semantics.
 */
final class EscapeWalker
{
    /**
     * @param Closure(stdClass): void $declared called for every VarDecl and ParmVarDecl, before anything can refer to it
     * @param Closure(string, string): void $escaped called with a referenced declaration's id and why it escapes
     */
    public function __construct(
        private TypeClassifier $types,
        private Closure $declared,
        private Closure $escaped
    ) {}

    public function walk(stdClass $node, bool $wholeStructOk = false): void
    {
        $kind = Json::optString($node, 'kind');

        switch ($kind)
        {
            case 'VarDecl':
            case 'ParmVarDecl':
                ($this->declared)($node);
                break;

            case 'UnaryExprOrTypeTraitExpr':
                return; // NB: sizeof and friends only need the type

            case 'DeclRefExpr':
                $this->whole($node, $wholeStructOk);

                return;

            case 'UnaryOperator':
                if (Json::optString($node, 'opcode') === '&')
                {
                    $root = $this->root(Json::children($node)[0] ?? null);

                    if ($root !== null)
                        ($this->escaped)($root, 'address taken');
                }

                break;

            case 'ArraySubscriptExpr':
                $children = Json::children($node);

                if (count($children) === 2)
                {
                    $this->access($children[0]);
                    $this->walk($children[1]);

                    return;
                }

                break;

            case 'MemberExpr':
                $base = Json::children($node)[0] ?? null;

                if ($base !== null && Json::optBool($node, 'isArrow') !== true)
                {
                    $this->access($base);

                    return;
                }

                break;

            case 'ImplicitCastExpr':
                $operand = Json::children($node)[0] ?? null;

                if ($operand === null)
                    break;

                switch (Json::optString($node, 'castKind'))
                {
                    case 'ArrayToPointerDecay':
                        $root = $this->root($operand);

                        if ($root !== null)
                            ($this->escaped)($root, 'decays to a pointer');

                        // NB: Said already, so don't also say it as a whole array
                        if (Json::optString($this->strip($operand), 'kind') === 'DeclRefExpr')
                            return;

                        break;

                    case 'LValueToRValue':
                        $this->walk($operand, true);

                        return;
                }

                break;

            case 'BinaryOperator':
                if (Json::optString($node, 'opcode') === '=')
                {
                    foreach (Json::children($node) as $operand)
                        $this->walk($operand, true);

                    return;
                }

                break;
        }

        foreach (Json::children($node) as $child)
            $this->walk($child);

        $filler = Json::optObject($node, 'arrayFiller');

        if ($filler !== null)
            $this->walk($filler);
    }

    /**
     * A variable used other than by reaching into it.
     */
    private function whole(stdClass $reference, bool $wholeStructOk): void
    {
        $id = $this->variableId($reference);

        if ($id === null)
            return;

        $type = Json::optObject($reference, 'type');
        $shape = $type === null ? Shape::ArrayOfScalars : $this->types->shape(Json::string($type, 'qualType'));

        if ($shape === Shape::Scalar)
            return;

        if ($shape === Shape::Record && $wholeStructOk)
            return;

        ($this->escaped)($id, 'used as a whole');
    }

    /**
     * The base of an index or a member access: reaching into it is not an escape.
     */
    private function access(stdClass $base): void
    {
        $inner = $this->strip($base);

        switch (Json::optString($inner, 'kind'))
        {
            case 'DeclRefExpr':
                return;

            case 'MemberExpr':
                if (Json::optBool($inner, 'isArrow') !== true && Json::children($inner) !== [])
                {
                    $this->access(Json::children($inner)[0]);

                    return;
                }

                break;
        }

        $this->walk($inner);
    }

    /**
     * The variable that `&expr` or a decay of `expr` is the address of, if it is one directly
     * (not one a pointer points at).
     */
    private function root(?stdClass $node): ?string
    {
        while ($node !== null)
        {
            $node = $this->strip($node);

            switch (Json::optString($node, 'kind'))
            {
                case 'DeclRefExpr':
                    return $this->variableId($node);

                case 'MemberExpr':
                    if (Json::optBool($node, 'isArrow') === true)
                        return null;

                    $node = Json::children($node)[0] ?? null;

                    break;

                case 'ArraySubscriptExpr':
                    $base = Json::children($node)[0] ?? null;

                    // NB: Only if the base is an array that decayed. `p[i]` for a pointer p is not p's address
                    if ($base === null || Json::optString($base, 'kind') !== 'ImplicitCastExpr' || Json::optString($base, 'castKind') !== 'ArrayToPointerDecay')
                        return null;

                    $node = Json::children($base)[0] ?? null;

                    break;

                default:
                    return null;
            }
        }

        return null;
    }

    /**
     * Without parentheses and implicit casts that don't change what the expression refers to.
     */
    private function strip(stdClass $node): stdClass
    {
        while (true)
        {
            $kind = Json::optString($node, 'kind');
            $child = Json::children($node)[0] ?? null;

            if ($child === null)
                return $node;

            if ($kind === 'ParenExpr')
            {
                $node = $child;

                continue;
            }

            if ($kind === 'ImplicitCastExpr' && in_array(Json::optString($node, 'castKind'), ['NoOp', 'ArrayToPointerDecay'], true))
            {
                $node = $child;

                continue;
            }

            return $node;
        }
    }

    private function variableId(stdClass $reference): ?string
    {
        $declaration = Json::optObject($reference, 'referencedDecl');

        if ($declaration === null || !in_array(Json::optString($declaration, 'kind'), ['VarDecl', 'ParmVarDecl'], true))
            return null;

        return Json::string($declaration, 'id');
    }
}
