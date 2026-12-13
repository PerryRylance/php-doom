<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * Translates one C function, from its clang AST node (a FunctionDecl with its parameters and body), to a PHP function.
 *
 * The rules are in docs/CONVENTIONS.md ("The translator"). In short: clang has already made every conversion explicit, so
 * this follows the AST node for node, and every expression carries its C type, which says when a result must be wrapped.
 * Anything it doesn't handle is an error that names the node and the function, never a guess.
 */
final class FunctionTranslator
{
    private const RESERVED = ['this', 'GLOBALS', 'M'];

    /** @var array<string, string> declaration id => PHP variable name (without the $) */
    private array $locals = [];

    /** @var array<string, true> */
    private array $used = [];

    /** @var list<string> */
    private array $lines = [];

    private int $depth = 0;

    /** @var list<'loop'|'switch'> */
    private array $breakables = [];

    private string $function = '';

    /** @var array<string, true> the functions the one being translated calls, by their PHP names */
    private array $calls = [];

    private CType $returnType;

    public function __construct(private Environment $environment) {}

    /**
     * @param array<string, mixed> $function the FunctionDecl
     */
    public function translate(array $function): string
    {
        $name = $function['name'] ?? null;

        if (!is_string($name))
            throw new TransformException('A function has no name');

        $this->function = $name;
        $this->locals = [];
        $this->used = [];
        $this->lines = [];
        $this->depth = 0;
        $this->breakables = [];
        $this->calls = [];

        $types = $this->environment->types();
        $parameters = [];
        $body = null;

        foreach ($this->children($function) as $child)
        {
            if (($child['kind'] ?? null) === 'ParmVarDecl')
            {
                $type = CType::fromNode($this->node($child, 'type'), $types);
                $local = $this->declare($child);

                $parameters []= $this->phpType($type) . " \$$local";
            }
            else if (($child['kind'] ?? null) === 'CompoundStmt')
                $body = $child;
        }

        if ($body === null)
            throw new TransformException("$name has no body");

        $functionType = $this->node($function, 'type')['qualType'] ?? null;

        if (!is_string($functionType) || preg_match('/^(.*?)\s*\(.*\)$/', $functionType, $m) !== 1)
            throw new TransformException("$name has a type that isn't a function's: " . json_encode($functionType));

        $this->returnType = CType::parse($m[1], $types);

        $this->line('function ' . $this->environment->functionName($function) . '(' . implode(', ', $parameters) . '): ' . $this->phpType($this->returnType));
        $this->line('{');
        $this->depth++;

        foreach ($this->children($body) as $statement)
            $this->statement($statement);

        $this->depth--;
        $this->line('}');

        return implode("\n", $this->lines) . "\n";
    }

    /**
     * The functions the one just translated calls, by their PHP names.
     *
     * @return list<string>
     */
    public function calls(): array
    {
        return array_keys($this->calls);
    }

    // ---------------------------------------------------------------- statements

    /**
     * @param array<string, mixed> $n
     */
    private function statement(array $n): void
    {
        $kind = $this->kind($n);

        switch ($kind)
        {
            case 'CompoundStmt':
                foreach ($this->children($n) as $child)
                    $this->statement($child);

                return;

            case 'NullStmt':
                return;

            case 'DeclStmt':
                foreach ($this->children($n) as $declaration)
                    $this->declaration($declaration);

                return;

            case 'IfStmt':
                $this->ifStatement($n);

                return;

            case 'WhileStmt':
                [$condition, $body] = $this->two($n);

                $this->line('while (' . $this->condition($condition) . ')');
                $this->block($body, 'loop');

                return;

            case 'DoStmt':
                [$body, $condition] = $this->two($n);

                $this->line('do');
                $this->block($body, 'loop');
                $this->line('while (' . $this->condition($condition) . ');');

                return;

            case 'ForStmt':
                $this->forStatement($n);

                return;

            case 'SwitchStmt':
                $this->switchStatement($n);

                return;

            case 'ReturnStmt':
                $children = $this->children($n);

                $this->line($children === [] ? 'return;' : 'return ' . $this->expr($children[0])->value() . ';');

                return;

            case 'BreakStmt':
                $this->line('break;');

                return;

            case 'ContinueStmt':
                $this->line($this->continueStatement());

                return;

            case 'CaseStmt':
            case 'DefaultStmt':
                throw $this->error($n, 'a case label outside the top level of a switch');

            case 'GotoStmt':
            case 'LabelStmt':
                throw $this->error($n, 'goto is not supported yet');

            default:
                foreach ($this->expressionStatements($n) as $code)
                    $this->line($code . ';');
        }
    }

    /**
     * @param array<string, mixed> $n
     */
    private function ifStatement(array $n): void
    {
        $children = $this->children($n);

        $this->line('if (' . $this->condition($children[0]) . ')');
        $this->block($children[1]);

        if (isset($children[2]))
        {
            $this->line('else');
            $this->block($children[2]);
        }
    }

    /**
     * @param array<string, mixed> $n
     */
    private function forStatement(array $n): void
    {
        // NB: clang gives a for loop five children, init, condition variable, condition, increment and body, and an empty object for each missing one
        $children = $this->children($n);

        if (count($children) !== 5)
            throw $this->error($n, 'a for loop without five children');

        $init = $children[0];
        $condition = $children[2];
        $increment = $children[3];
        $body = $children[4];

        $initial = [];

        if ($this->present($init))
        {
            // NB: `for (int i = 0, j = 1; ...)` declares; a PHP for can't, so the declarations go before it
            if ($this->kind($init) === 'DeclStmt')
            {
                foreach ($this->children($init) as $declaration)
                    $this->declaration($declaration);
            }
            else
                $initial = $this->expressionStatements($init);
        }

        $test = $this->present($condition) ? $this->condition($condition) : '';
        $step = $this->present($increment) ? $this->expressionStatements($increment) : [];

        $this->line('for (' . implode(', ', $initial) . '; ' . $test . '; ' . implode(', ', $step) . ')');
        $this->block($body, 'loop');
    }

    /**
     * @param array<string, mixed> $n
     */
    private function switchStatement(array $n): void
    {
        $children = $this->children($n);

        if (count($children) !== 2 || $this->kind($children[1]) !== 'CompoundStmt')
            throw $this->error($n, 'a switch whose body is not a block');

        $this->line('switch (' . $this->expr($children[0])->value() . ')');
        $this->line('{');
        $this->depth++;
        $this->breakables []= 'switch';

        foreach ($this->children($children[1]) as $statement)
            $this->switchItem($statement);

        array_pop($this->breakables);
        $this->depth--;
        $this->line('}');
    }

    /**
     * @param array<string, mixed> $n
     */
    private function switchItem(array $n): void
    {
        $kind = $this->kind($n);

        if ($kind === 'CaseStmt' || $kind === 'DefaultStmt')
        {
            $children = $this->children($n);

            if ($kind === 'CaseStmt')
            {
                // NB: GNU case ranges have a second value
                if (count($children) === 3)
                    throw $this->error($n, 'a case range');

                $this->line('case ' . $this->expr($children[0])->value() . ':');
            }
            else
                $this->line('default:');

            $this->depth++;
            $sub = end($children);

            if (is_array($sub))
                $this->switchItem($sub);

            $this->depth--;

            return;
        }

        $this->statement($n);
    }

    private function continueStatement(): string
    {
        // NB: In PHP `continue` inside a switch acts as `break` for the switch, so a C continue has to count the switches it is inside
        $levels = 1;

        for ($i = count($this->breakables) - 1; $i >= 0; $i--)
        {
            if ($this->breakables[$i] === 'loop')
                return $levels === 1 ? 'continue;' : "continue $levels;";

            $levels++;
        }

        throw new TransformException("$this->function has a continue outside a loop");
    }

    /**
     * @param array<string, mixed> $n
     * @param 'loop'|'switch'|null $breakable
     */
    private function block(array $n, ?string $breakable = null): void
    {
        $this->line('{');
        $this->depth++;

        if ($breakable !== null)
            $this->breakables []= $breakable;

        $this->statement($n);

        if ($breakable !== null)
            array_pop($this->breakables);

        $this->depth--;
        $this->line('}');
    }

    /**
     * @param array<string, mixed> $n
     */
    private function declaration(array $n): void
    {
        if ($this->kind($n) !== 'VarDecl')
            throw $this->error($n, 'a declaration that is not a variable');

        // NB: A static local lives with the globals, and has its initial value from the compiled object
        if (($n['storageClass'] ?? null) === 'static')
            return;

        $id = $n['id'] ?? null;

        if (is_string($id) && $this->environment->localInMemory($id))
            throw $this->error($n, 'a local variable in emulated memory (its address is taken): not translated yet');

        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());

        if (!$type->isIntLike() && !$type->isFloat())
            throw $this->error($n, "a local of type $type->text: not translated yet");

        $name = $this->declare($n);
        $children = $this->children($n);

        // NB: An uninitialised local is given a value anyway, so the PHP is defined where the C is undefined
        $value = $children === [] ? ($type->isFloat() ? '0.0' : '0') : $this->expr($children[0])->value();

        $this->line("\$$name = $value;");
    }

    /**
     * @param array<string, mixed> $n a VarDecl or ParmVarDecl
     */
    private function declare(array $n): string
    {
        $id = $n['id'] ?? null;
        $name = $n['name'] ?? null;

        if (!is_string($id) || !is_string($name))
            throw $this->error($n, 'a variable with no id or name');

        $base = in_array($name, self::RESERVED, true) || str_starts_with($name, '_') ? "v$name" : $name;
        $php = $base;

        // NB: C lets an inner block reuse a name, and PHP has one scope per function
        for ($i = 2; isset($this->used[$php]); $i++)
            $php = $base . '_' . $i;

        $this->used[$php] = true;

        return $this->locals[$id] = $php;
    }

    // ---------------------------------------------------------------- expressions as statements

    /**
     * An expression whose value isn't used, as PHP statements (without their semicolons).
     *
     * @param array<string, mixed> $n
     * @return list<string>
     */
    private function expressionStatements(array $n): array
    {
        $kind = $this->kind($n);

        if ($kind === 'ParenExpr')
            return $this->expressionStatements($this->children($n)[0]);

        if (($kind === 'ImplicitCastExpr' || $kind === 'CStyleCastExpr') && ($n['castKind'] ?? null) === 'ToVoid')
            return $this->expressionStatements($this->children($n)[0]);

        if ($kind === 'BinaryOperator' && ($n['opcode'] ?? null) === ',')
        {
            [$a, $b] = $this->two($n);

            return [...$this->expressionStatements($a), ...$this->expressionStatements($b)];
        }

        if ($kind === 'BinaryOperator' && ($n['opcode'] ?? null) === '=')
            return [$this->assignment($n, false)];

        if ($kind === 'CompoundAssignOperator')
            return [$this->compoundAssignment($n, false)];

        if ($kind === 'UnaryOperator' && in_array($n['opcode'] ?? null, ['++', '--'], true))
            return [$this->incrementOrDecrement($n, false)];

        return [$this->expr($n)->value()];
    }

    /**
     * @param array<string, mixed> $n
     */
    private function assignment(array $n, bool $asValue): string
    {
        [$left, $right] = $this->two($n);

        $place = $this->lvalue($left);
        $code = $place->code . ' = ' . $this->expr($right)->value();

        return $asValue ? "($code)" : $code;
    }

    /**
     * @param array<string, mixed> $n
     */
    private function compoundAssignment(array $n, bool $asValue): string
    {
        [$left, $right] = $this->two($n);

        $place = $this->lvalue($left);

        if (!$place->pure)
            throw $this->error($n, 'a compound assignment to a place with side effects in it');

        $types = $this->environment->types();
        $compute = CType::fromNode($this->node($n, 'computeLHSType'), $types);
        $result = CType::fromNode($this->node($n, 'computeResultType'), $types);
        $op = substr($this->text($n, 'opcode'), 0, -1);

        $current = Arithmetic::convert($place->read(), $compute);
        $given = $this->expr($right);

        // NB: A shift's count is not converted to the type of what is shifted
        $operand = $op === '<<' || $op === '>>' ? $given : Arithmetic::convert($given, $compute);
        $computed = Arithmetic::convert(Arithmetic::binary($op, $current, $operand, $result), $place->type);

        $code = $place->code . ' = ' . $computed->value();

        return $asValue ? "($code)" : $code;
    }

    /**
     * @param array<string, mixed> $n
     */
    private function incrementOrDecrement(array $n, bool $asValue): string
    {
        $place = $this->lvalue($this->children($n)[0]);

        if (!$place->pure)
            throw $this->error($n, 'an increment of a place with side effects in it');

        if (!$place->type->isInteger())
            throw $this->error($n, "++ or -- on {$place->type->text}: not translated yet");

        $one = Expr::constant(1, $place->type);
        $next = Arithmetic::binary(($n['opcode'] ?? '') === '++' ? '+' : '-', $place->read(), $one, $place->type);

        $code = $place->code . ' = ' . $next->value();

        if (!$asValue)
            return $code;

        // NB: The value of a postfix is the old one. The array is evaluated left to right, so the old value is read first
        return ($n['isPostfix'] ?? false) ? "[$place->code, $code][0]" : "($code)";
    }

    // ---------------------------------------------------------------- expressions

    /**
     * @param array<string, mixed> $n
     */
    private function condition(array $n): string
    {
        return Arithmetic::toBool($this->expr($n))->condition();
    }

    /**
     * @param array<string, mixed> $n
     */
    private function expr(array $n): Expr
    {
        $kind = $this->kind($n);
        $types = $this->environment->types();

        switch ($kind)
        {
            case 'ParenExpr':
            case 'ConstantExpr':
                return $this->expr($this->children($n)[0]);

            case 'IntegerLiteral':
                $value = $n['value'] ?? null;

                if (!is_string($value) || preg_match('/^\d+$/', $value) !== 1)
                    throw $this->error($n, 'an integer literal that is not a number');

                $int = (int) $value;

                if ((string) $int !== ltrim($value, '0') && $value !== '0')
                    throw $this->error($n, "an integer literal too big for a PHP int: $value");

                return Expr::constant($int, CType::fromNode($this->node($n, 'type'), $types));

            case 'CharacterLiteral':
                return Expr::constant((int) $this->text($n, 'value'), CType::fromNode($this->node($n, 'type'), $types));

            case 'FloatingLiteral':
                return new Expr($this->floatLiteral($this->text($n, 'value')), CType::fromNode($this->node($n, 'type'), $types));

            case 'StringLiteral':
                $address = $this->environment->string(CString::decode($this->text($n, 'value')));

                return Expr::constant($address, CType::pointer(CType::int(8, true)));

            case 'DeclRefExpr':
                return $this->reference($n);

            case 'ImplicitCastExpr':
            case 'CStyleCastExpr':
                return $this->cast($n);

            case 'UnaryOperator':
                return $this->unary($n);

            case 'BinaryOperator':
                return $this->binary($n);

            case 'CompoundAssignOperator':
                return new Expr($this->compoundAssignment($n, true), CType::fromNode($this->node($n, 'type'), $types));

            case 'ConditionalOperator':
                [$test, $yes, $no] = $this->three($n);

                $yes = $this->expr($yes);
                $no = $this->expr($no);
                $type = CType::fromNode($this->node($n, 'type'), $types);
                $code = '(' . $this->condition($test) . ' ? ' . ($yes->isBool && $no->isBool ? $yes->code . ' : ' . $no->code : $yes->value() . ' : ' . $no->value()) . ')';

                if ($yes->isBool && $no->isBool)
                    return new Expr($code, $type, true);

                return new Expr($code, $type, false, $type->isIntLike() ? min($yes->min, $no->min) : null, $type->isIntLike() ? max($yes->max, $no->max) : null);

            case 'CallExpr':
                return $this->call($n);

            default:
                throw $this->error($n, "an expression of kind $kind: not translated yet");
        }
    }

    /**
     * A name used as a value (not read from: that is a cast).
     *
     * @param array<string, mixed> $n
     */
    private function reference(array $n): Expr
    {
        $declaration = $this->node($n, 'referencedDecl');

        if (($declaration['kind'] ?? null) === 'EnumConstantDecl')
        {
            $name = $this->text($declaration, 'name');
            $value = $this->environment->enumerator($name) ?? throw $this->error($n, "an enumerator $name that has no value");

            return Expr::constant($value, CType::fromNode($this->node($n, 'type'), $this->environment->types()));
        }

        throw $this->error($n, 'a name used as a value other than an enumerator: not translated yet');
    }

    /**
     * @param array<string, mixed> $n
     */
    private function lvalue(array $n): Lvalue
    {
        $kind = $this->kind($n);

        if ($kind === 'ParenExpr')
            return $this->lvalue($this->children($n)[0]);

        if ($kind === 'DeclRefExpr')
        {
            $declaration = $this->node($n, 'referencedDecl');
            $id = $declaration['id'] ?? null;

            if (is_string($id) && isset($this->locals[$id]))
                return new Lvalue('$' . $this->locals[$id], CType::fromNode($this->node($n, 'type'), $this->environment->types()));

            $binding = $this->environment->variable($declaration);

            if ($binding->tier !== 1)
                throw $this->error($n, "the variable {$this->text($declaration, 'name')}, which is tier $binding->tier: not translated yet");

            return new Lvalue($binding->code, $binding->type);
        }

        if ($kind === 'ArraySubscriptExpr')
        {
            [$base, $index] = $this->two($n);

            $array = $this->arrayBase($base);

            if ($array === null)
                throw $this->error($n, 'an index into something other than a plain global array: not translated yet');

            $i = $this->expr($index);

            return new Lvalue($array->code . '[' . $i->value() . ']', $array->type, !$this->hasSideEffects($index));
        }

        throw $this->error($n, "a place of kind $kind: not translated yet");
    }

    /**
     * A tier 2 array reached by name: `table[i]`, where the base is the array itself decayed.
     *
     * @param array<string, mixed> $n
     */
    private function arrayBase(array $n): ?Binding
    {
        while (in_array($this->kind($n), ['ParenExpr', 'ImplicitCastExpr'], true))
            $n = $this->children($n)[0];

        if ($this->kind($n) !== 'DeclRefExpr')
            return null;

        $declaration = $this->node($n, 'referencedDecl');
        $id = $declaration['id'] ?? null;

        if (is_string($id) && isset($this->locals[$id]))
            return null;

        $binding = $this->environment->variable($declaration);

        if ($binding->tier !== 2 || $binding->type->kind !== TypeKind::Array || $binding->type->element === null)
            return null;

        return new Binding($binding->code, 2, $binding->type->element);
    }

    /**
     * @param array<string, mixed> $n
     */
    private function cast(array $n): Expr
    {
        $kind = $n['castKind'] ?? null;
        $types = $this->environment->types();
        $to = CType::fromNode($this->node($n, 'type'), $types);
        $inner = $this->children($n)[0];

        switch ($kind)
        {
            case 'LValueToRValue':
                return $this->lvalue($inner)->read();

            case 'NoOp':
            case 'BitCast':
                return $this->retyped($this->expr($inner), $to);

            case 'IntegralCast':
            case 'IntegralToFloating':
            case 'FloatingToIntegral':
            case 'FloatingCast':
            case 'IntegralToPointer':
            case 'PointerToIntegral':
                return Arithmetic::convert($this->expr($inner), $to);

            case 'IntegralToBoolean':
            case 'FloatingToBoolean':
            case 'PointerToBoolean':
                return Arithmetic::toBool($this->expr($inner));

            case 'NullToPointer':
                return Expr::constant(0, $to);

            case 'ToVoid':
                return new Expr($this->expr($inner)->value(), CType::void());

            case 'ArrayToPointerDecay':
                $e = $this->expr($inner);

                // NB: A string literal's address is already a number
                if ($this->kind($inner) !== 'StringLiteral')
                    throw $this->error($n, 'an array decaying to a pointer: not translated yet');

                return $e;

            case 'FunctionToPointerDecay':
                throw $this->error($n, 'a function used as a value (a pointer to it): not translated yet');

            default:
                throw $this->error($n, "a cast of kind " . (is_string($kind) ? $kind : '?') . ': not translated yet');
        }
    }

    private function retyped(Expr $e, CType $to): Expr
    {
        if ($e->type->sameAs($to) || !$e->type->isIntLike() || !$to->isIntLike())
            return new Expr($e->code, $to, $e->isBool, $e->isBool || !$to->isIntLike() ? null : $e->min, $e->isBool || !$to->isIntLike() ? null : $e->max, $e->unwrapped);

        return Arithmetic::convert($e, $to);
    }

    /**
     * @param array<string, mixed> $n
     */
    private function unary(array $n): Expr
    {
        $op = $n['opcode'] ?? null;
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());

        if ($op === '++' || $op === '--')
            return new Expr($this->incrementOrDecrement($n, true), $type);

        $operand = $this->expr($this->children($n)[0]);

        return match ($op)
        {
            '-' => Arithmetic::negate($operand, $type),
            '+' => $operand,
            '~' => Arithmetic::complement($operand, $type),
            '!' => new Expr('(!' . Arithmetic::toBool($operand)->condition() . ')', $type, true),
            default => throw $this->error($n, 'the unary operator ' . (is_string($op) ? $op : '?') . ': not translated yet')
        };
    }

    /**
     * @param array<string, mixed> $n
     */
    private function binary(array $n): Expr
    {
        $op = $n['opcode'] ?? null;
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());
        [$left, $right] = $this->two($n);

        if ($op === '=')
            return new Expr($this->assignment($n, true), $type);

        if ($op === ',')
            return new Expr('[' . $this->expr($left)->value() . ', ' . $this->expr($right)->value() . '][1]', $type);

        if ($op === '&&' || $op === '||')
            return new Expr('(' . $this->condition($left) . " $op " . $this->condition($right) . ')', $type, true);

        $a = $this->expr($left);
        $b = $this->expr($right);

        if ($a->type->isPointer() || $b->type->isPointer())
        {
            if (!in_array($op, ['<', '<=', '>', '>=', '==', '!='], true))
                throw $this->error($n, 'pointer arithmetic: not translated yet');

            return Arithmetic::binary($op, $a, $b, $type);
        }

        // NB: The type of a comparison is int, but it is done in the type of its operands
        $in = in_array($op, ['<', '<=', '>', '>=', '==', '!='], true) ? $a->type : $type;

        return Arithmetic::binary($this->text($n, 'opcode'), $a, $b, $in);
    }

    /**
     * @param array<string, mixed> $n
     */
    private function call(array $n): Expr
    {
        $children = $this->children($n);
        $callee = $children[0] ?? throw $this->error($n, 'a call with no callee');
        $children = array_slice($children, 1);
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());

        while (in_array($this->kind($callee), ['ParenExpr', 'ImplicitCastExpr'], true))
            $callee = $this->children($callee)[0];

        if ($this->kind($callee) !== 'DeclRefExpr' || !is_array($callee['referencedDecl'] ?? null) || ($callee['referencedDecl']['kind'] ?? null) !== 'FunctionDecl')
            throw $this->error($n, 'a call through a function pointer: not translated yet');

        $declaration = $this->node($callee, 'referencedDecl');

        $arguments = array_map(fn(array $argument) => $this->expr($argument)->value(), $children);
        $name = $this->environment->functionName($declaration);

        $this->calls[$name] = true;

        return new Expr($name . '(' . implode(', ', $arguments) . ')', $type);
    }

    // ---------------------------------------------------------------- helpers

    private function floatLiteral(string $value): string
    {
        if (!is_numeric($value))
            throw new TransformException("$this->function has a floating literal that isn't a number: $value");

        $text = var_export((float) $value, true);

        return str_contains($text, '.') || str_contains($text, 'E') || str_contains($text, 'e') ? $text : $text . '.0';
    }

    /**
     * Whether evaluating it twice would differ from once: it assigns, increments or calls.
     *
     * @param array<string, mixed> $n
     */
    private function hasSideEffects(array $n): bool
    {
        $kind = $this->kind($n);

        if ($kind === 'CallExpr' || $kind === 'CompoundAssignOperator')
            return true;

        if ($kind === 'BinaryOperator' && in_array($n['opcode'] ?? null, ['=', ','], true))
            return true;

        if ($kind === 'UnaryOperator' && in_array($n['opcode'] ?? null, ['++', '--'], true))
            return true;

        foreach ($this->children($n) as $child)
            if ($this->hasSideEffects($child))
                return true;

        return false;
    }

    private function phpType(CType $type): string
    {
        return match (true)
        {
            $type->kind === TypeKind::Void => 'void',
            $type->isFloat() => 'float',
            $type->isIntLike() => 'int',
            default => throw new TransformException("$this->function uses a $type->text by value, which isn't translated")
        };
    }

    /**
     * clang writes a missing part of a for loop as an empty object.
     *
     * @param array<string, mixed> $n
     */
    private function present(array $n): bool
    {
        return isset($n['kind']);
    }

    private function line(string $text): void
    {
        $this->lines []= str_repeat('    ', $this->depth) . $text;
    }

    /**
     * @param array<string, mixed> $n
     */
    private function kind(array $n): string
    {
        $kind = $n['kind'] ?? null;

        if (!is_string($kind))
            throw new TransformException("$this->function has a node with no kind");

        return $kind;
    }

    /**
     * @param array<string, mixed> $n
     * @return list<array<string, mixed>>
     */
    private function children(array $n): array
    {
        $inner = $n['inner'] ?? [];

        if (!is_array($inner))
            throw $this->error($n, 'inner that is not a list');

        $children = [];

        foreach ($inner as $child)
        {
            if (!is_array($child))
                throw $this->error($n, 'a child that is not a node');

            /** @var array<string, mixed> $child */
            $children []= $child;
        }

        return $children;
    }

    /**
     * @param array<string, mixed> $n
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function two(array $n): array
    {
        $c = $this->children($n);

        if (count($c) !== 2)
            throw $this->error($n, 'expected two children, found ' . count($c));

        return [$c[0], $c[1]];
    }

    /**
     * @param array<string, mixed> $n
     * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>}
     */
    private function three(array $n): array
    {
        $c = $this->children($n);

        if (count($c) !== 3)
            throw $this->error($n, 'expected three children, found ' . count($c));

        return [$c[0], $c[1], $c[2]];
    }

    /**
     * @param array<string, mixed> $n
     */
    private function text(array $n, string $key): string
    {
        $value = $n[$key] ?? null;

        if (!is_string($value) && !is_int($value))
            throw $this->error($n, "a missing or non-text $key");

        return (string) $value;
    }

    /**
     * @param array<string, mixed> $n
     * @return array<string, mixed>
     */
    private function node(array $n, string $key): array
    {
        $value = $n[$key] ?? null;

        if (!is_array($value))
            throw $this->error($n, "a missing $key");

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $n
     */
    private function error(array $n, string $what): TransformException
    {
        $loc = $n['loc'] ?? null;
        $line = is_array($loc) ? ($loc['line'] ?? null) : null;

        return new TransformException(sprintf('%s, %s%s: %s', $this->function, is_string($n['kind'] ?? null) ? $n['kind'] : 'node', is_int($line) ? " (line $line)" : '', $what));
    }
}
