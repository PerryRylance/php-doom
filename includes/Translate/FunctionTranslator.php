<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Memory\Access;

/**
 * Translates one C function, from its clang AST node (a FunctionDecl with its parameters and body), to a PHP function.
 *
 * The rules are in docs/CONVENTIONS.md ("The translator"). In short: clang has already made every conversion explicit, so
 * this follows the AST node for node, and every expression carries its C type, which says when a result must be wrapped.
 * Anything it doesn't handle is an error that names the node and the function, never a guess.
 *
 * A place that can be assigned is an Lvalue, either plain (a PHP variable, a global in `$GLOBALS`, an element of a plain array)
 * or in emulated memory, where it has an address and is read and written with the forms in Access.
 */
final class FunctionTranslator
{
    private const RESERVED = ['this', 'GLOBALS', 'M', 'fp'];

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

    /** @var array<string, int> declaration id => its offset in the emulated stack frame, for the locals that have an address */
    private array $frame = [];

    /** @var array<string, CType> */
    private array $frameTypes = [];

    private int $frameSize = 0;

    /** whether the function calls alloca, which takes from the stack, so has to give it back whatever else is in the frame */
    private bool $usesAlloca = false;

    /** whether the function touches emulated memory, so needs `global $M;` */
    private bool $usesMemory = false;

    private int $temporaries = 0;

    /** @var array<string, string> label declaration id => its name in PHP */
    private array $labels = [];

    /** @var array<string, array{string, string}> */
    private array $pointerCalls = [];

    /** @var array<string, int> the enumerators of enums declared inside the function */
    private array $localEnumerators = [];

    private Sizes $sizes;

    /** @var bool whether a 16 or 32-bit access that isn't known to be loose asserts that it is aligned (PHPDOOM_CHECK_ALIGN, for finding where it isn't) */
    private bool $checkAlignment;

    public function __construct(private Environment $environment)
    {
        $this->sizes = $environment->sizes();
        $this->checkAlignment = (getenv('PHPDOOM_CHECK_ALIGN') ?: '') !== '';
    }

    /**
     * @param array<string, mixed> $function the FunctionDecl
     */
    public function translate(array $function, ?string $file = null): string
    {
        $this->sizes->inFile($file);

        $name = $function['name'] ?? null;

        if (!is_string($name))
            throw new TransformException('A function has no name');

        $this->function = $name;
        $this->locals = [];
        $this->used = [];
        $this->lines = [];
        $this->depth = 1;
        $this->breakables = [];
        $this->calls = [];
        $this->frame = [];
        $this->frameTypes = [];
        $this->frameSize = 0;
        $this->usesAlloca = false;
        $this->usesMemory = false;
        $this->temporaries = 0;
        $this->labels = [];
        $this->localEnumerators = [];

        $types = $this->environment->types();
        $parameters = [];
        $inMemory = [];
        $body = null;

        foreach ($this->children($function) as $child)
        {
            if (($child['kind'] ?? null) === 'ParmVarDecl')
            {
                $type = CType::fromNode($this->node($child, 'type'), $types);
                $local = $this->declare($child);

                $parameters []= $this->phpType($type) . " \$$local";

                $id = $child['id'] ?? null;

                if (is_string($id) && $this->environment->localInMemory($id))
                {
                    // NB: Used from the frame, not as a variable: the PHP parameter only brings the value in
                    unset($this->locals[$id]);
                    $inMemory []= [$id, $local, $type];
                }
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

        // NB: A parameter whose address is taken lives in the frame, and is copied there from the argument
        foreach ($inMemory as [$id, , $type])
            $this->reserve($id, $type);

        $this->scanFrame($body);

        foreach ($this->children($body) as $statement)
            $this->statement($statement);

        $header = ['function ' . $this->environment->functionName($function) . '(' . implode(', ', $parameters) . '): ' . $this->phpType($this->returnType), '{'];

        if ($this->usesMemory)
        {
            $header []= '    ' . Access::prologue();
            $header []= '    /** @var array<int, int> $M */';
        }

        if ($this->hasFrame())
        {
            $header []= '    $fp = Stack::$sp - ' . $this->frameSize . ';';
            $header []= '    Stack::$sp = $fp;';
        }

        foreach ($inMemory as [$id, $local, $type])
            foreach ($this->memoryWrite(Lvalue::memory($this->frameAddress($id), $type), new Expr("\$$local", $type)) as $line)
                $header []= "    $line";

        // NB: Falling off the end of a function that has a frame still gives the frame back
        if ($this->hasFrame() && !str_starts_with(trim((string) end($this->lines)), 'return'))
            $this->line($this->releaseFrame());

        return implode("\n", [...$header, ...$this->lines, '}']) . "\n";
    }

    // ---------------------------------------------------------------- the frame

    /**
     * Finds the locals whose address is taken (the index says which) and gives each a place in the emulated stack frame.
     *
     * @param array<mixed> $node
     */
    private function scanFrame(array $node): void
    {
        $id = $node['id'] ?? null;

        if (($node['kind'] ?? null) === 'LabelStmt' && is_string($node['declId'] ?? null) && is_string($node['name'] ?? null))
            $this->labels[$node['declId']] = $node['name'];

        if (($node['kind'] ?? null) === 'DeclRefExpr' && is_array($node['referencedDecl'] ?? null) && in_array($node['referencedDecl']['name'] ?? null, ['alloca', '__builtin_alloca'], true))
            $this->usesAlloca = true;

        if (($node['kind'] ?? null) === 'VarDecl' && ($node['storageClass'] ?? null) !== 'static' && is_string($id) && $this->environment->localInMemory($id))
        {
            /** @var array<string, mixed> $node */
            $this->reserve($id, CType::fromNode($this->node($node, 'type'), $this->environment->types()));
        }

        // NB: Not into a reference's copy of the declaration it refers to, which is a VarDecl too, of a global perhaps
        foreach ($node as $key => $child)
            if (is_array($child) && $key !== 'referencedDecl')
                $this->scanFrame($child);
    }

    private function reserve(string $id, CType $type): void
    {
        if (isset($this->frame[$id]))
            return;

        $align = max(4, $this->sizes->alignOf($type));

        $this->frameSize = ($this->frameSize + $align - 1) & ~($align - 1);
        $this->frame[$id] = $this->frameSize;
        $this->frameTypes[$id] = $type;
        $this->frameSize += $this->sizes->sizeOf($type);

        // NB: The frame stays a multiple of 8, so a frame is aligned whatever is in it
        $this->frameSize = ($this->frameSize + 7) & ~7;
    }

    private function frameAddress(string $id): Expr
    {
        $offset = $this->frame[$id] ?? throw new TransformException("$this->function has no frame slot for $id");

        return new Expr($offset === 0 ? '$fp' : "(\$fp + $offset)", CType::pointer($this->frameTypes[$id]));
    }

    private function hasFrame(): bool
    {
        return $this->frameSize > 0 || $this->usesAlloca;
    }

    private function releaseFrame(): string
    {
        return 'Stack::$sp = $fp + ' . $this->frameSize . ';';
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
                $this->returnStatement($n);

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
                $target = $n['targetLabelDeclId'] ?? null;

                if (!is_string($target) || !isset($this->labels[$target]))
                    throw $this->error($n, 'a goto to a label that was not found');

                $this->line('goto ' . $this->labels[$target] . ';');

                return;

            case 'LabelStmt':
                // NB: PHP has goto too, and the same rule that a jump can't go into a loop or a switch, which PHP itself refuses to compile
                $declaration = $n['declId'] ?? null;

                if (!is_string($declaration) || !isset($this->labels[$declaration]))
                    throw $this->error($n, 'a label with no id');

                $this->line($this->labels[$declaration] . ':');

                foreach ($this->children($n) as $child)
                    $this->statement($child);

                return;

            default:
                foreach ($this->expressionStatements($n) as $code)
                    $this->line($code);
        }
    }

    /**
     * @param array<string, mixed> $n
     */
    private function returnStatement(array $n): void
    {
        $children = $this->children($n);

        if (!$this->hasFrame())
        {
            $this->line($children === [] ? 'return;' : 'return ' . $this->expr($children[0])->value() . ';');

            return;
        }

        // NB: The value is worked out before the frame is given back, because it may be read from it
        if ($children === [])
        {
            $this->line($this->releaseFrame());
            $this->line('return;');

            return;
        }

        $this->line('$_r = ' . $this->expr($children[0])->value() . ';');
        $this->line($this->releaseFrame());
        $this->line('return $_r;');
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
                $initial = $this->forList($init);
        }

        $test = $this->present($condition) ? $this->condition($condition) : '';
        $step = $this->present($increment) ? $this->forList($increment) : [];

        $this->line('for (' . implode(', ', $initial) . '; ' . $test . '; ' . implode(', ', $step) . ')');
        $this->block($body, 'loop');
    }

    /**
     * The expressions of a for loop's init or increment, which PHP wants as a comma-separated list of expressions, so
     * a store to memory (which is a block of statements) can't be one.
     *
     * @param array<string, mixed> $n
     * @return list<string>
     */
    private function forList(array $n): array
    {
        $list = [];

        foreach ($this->expressionStatements($n) as $statement)
        {
            if (preg_match('/^[^{};]*;$/', $statement) !== 1)
                throw $this->error($n, 'a for loop clause that has to be more than an expression (a store to memory): not translated yet');

            $list []= substr($statement, 0, -1);
        }

        return $list;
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
        // NB: An enum declared inside a function isn't in the index, so its enumerators are worked out here: the next after the last unless given
        if ($this->kind($n) === 'EnumDecl')
        {
            $next = 0;

            foreach ($this->children($n) as $constant)
            {
                if ($this->kind($constant) !== 'EnumConstantDecl')
                    continue;

                $given = $this->children($constant);
                $value = $given === [] ? $next : $this->expr($given[0])->min;

                $this->localEnumerators[$this->text($constant, 'name')] = $value;
                $next = $value + 1;
            }

            return;
        }

        // NB: A type declared inside a function (a struct, a typedef) has nothing to run: its uses carry the type
        if (in_array($this->kind($n), ['RecordDecl', 'TypedefDecl', 'FunctionDecl'], true))
            return;

        if ($this->kind($n) !== 'VarDecl')
            throw $this->error($n, 'a declaration that is not a variable: ' . $this->kind($n));

        // NB: A static local lives with the globals, and has its initial value from the compiled object
        if (($n['storageClass'] ?? null) === 'static')
            return;

        $id = $n['id'] ?? null;
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());
        $children = $this->children($n);

        if (is_string($id) && isset($this->frame[$id]))
        {
            if ($children === [])
                return;

            if ($type->kind === TypeKind::Array)
            {
                $image = $this->constantImage($n, $type, $children[0]);

                // NB: Not constants, so a value at a time
                if ($image === null)
                {
                    foreach ($this->initialiseInMemory($n, $this->frame[$id], $type, $children[0]) as $line)
                        $this->line($line);

                    return;
                }

                $base = $this->frame[$id];
                $words = unpack('l*', str_pad($image, (strlen($image) + 3) & ~3, "\0")) ?: [];

                $this->usesMemory = true;

                foreach (array_values($words) as $i => $word)
                    $this->line(Access::write32('($fp + ' . ($base + $i * 4) . ')', is_int($word) ? (string) $word : '0'));

                return;
            }

            if (!$type->isIntLike() && !$type->isFloat())
                throw $this->error($n, "an initialiser for a local of type $type->text in memory: not translated yet");

            foreach ($this->memoryWrite(Lvalue::memory($this->frameAddress($id), $type), $this->expr($children[0])) as $line)
                $this->line($line);

            return;
        }

        // NB: An array that nothing points at is a plain PHP array, filled as C fills it: what the initialiser gives, then zeros
        if ($type->kind === TypeKind::Array)
        {
            $value = $this->arrayValue($n, $type, $children[0] ?? null);
            $name = $this->declare($n);

            $this->line("\$$name = $value;");

            return;
        }

        if ($type->kind === TypeKind::Record)
        {
            if ($children !== [])
                throw $this->error($n, "an initialiser for a local of type $type->text: not translated yet");

            $name = $this->declare($n);

            $this->line("\$$name = " . (new RecordShape($this->sizes->layouts()))->zero($this->sizes->layoutOf($type)->id) . ';');

            return;
        }

        if (!$type->isIntLike() && !$type->isFloat())
            throw $this->error($n, "a local of type $type->text that isn't in memory: not translated yet");

        $name = $this->declare($n);

        // NB: An uninitialised local is given a value anyway, so the PHP is defined where the C is undefined
        $value = $children === [] ? ($type->isFloat() ? '0.0' : '0') : $this->expr($children[0])->value();

        $this->line("\$$name = $value;");
    }

    /**
     * The PHP array for a C array of a plain type, from its initialiser (a list, a string, or none, which is zeros).
     *
     * @param array<string, mixed> $at where, for an error
     * @param array<string, mixed>|null $initialiser
     */
    private function arrayValue(array $at, CType $type, ?array $initialiser): string
    {
        $element = $type->element ?? throw $this->error($at, 'an array of nothing');
        $count = $type->count ?? throw $this->error($at, 'an array with no size');

        $values = [];

        if ($initialiser !== null && $this->kind($initialiser) === 'StringLiteral')
        {
            if (!$element->isInteger() || $element->bits !== 8)
                throw $this->error($at, 'a string initialising something that is not a char array');

            foreach (str_split(CString::decode($this->text($initialiser, 'value'))) as $byte)
                $values []= (string) (ord($byte) >= 128 && $element->signed ? ord($byte) - 256 : ord($byte));
        }
        else if ($initialiser !== null)
        {
            if ($this->kind($initialiser) !== 'InitListExpr')
                throw $this->error($at, 'an array initialised by something other than a list');

            foreach ($this->initialiserItems($initialiser) as $item)
            {
                if ($element->kind === TypeKind::Array)
                    $values []= $this->arrayValue($at, $element, $item);
                else if ($element->isIntLike() || $element->isFloat())
                    $values []= $this->expr($item)->value();
                else if ($element->kind === TypeKind::Record)
                    throw $this->error($at, "an initialiser for an array of $element->text: not translated yet");
                else
                    throw $this->error($at, "an array of $element->text that isn't in memory: not translated yet");
            }
        }

        if (count($values) > $count)
            throw $this->error($at, 'an initialiser with more elements than the array');

        $zero = $this->zero($element, $at);

        if ($values === [])
            return "array_fill(0, $count, $zero)";

        if (count($values) < $count)
            return '[...[' . implode(', ', $values) . '], ...array_fill(0, ' . ($count - count($values)) . ", $zero)]";

        return '[' . implode(', ', $values) . ']';
    }

    /**
     * The statements that give an array in the frame its initial values, one element at a time: what the initialiser gives, and zeros for the rest.
     *
     * @param array<string, mixed> $at
     * @param array<string, mixed>|null $initialiser
     * @return list<string>
     */
    private function initialiseInMemory(array $at, int $offset, CType $type, ?array $initialiser): array
    {
        $address = fn(int $at) => new Expr($at === 0 ? '$fp' : "(\$fp + $at)", CType::pointer());

        if ($type->kind !== TypeKind::Array)
        {
            if (!$type->isIntLike())
                throw $this->error($at, "an initialiser for $type->text in memory: not translated yet");

            $value = $initialiser === null ? Expr::constant(0, $type) : $this->expr($initialiser);

            return $this->memoryWrite(Lvalue::memory($address($offset), $type), $value);
        }

        $element = $type->element ?? throw $this->error($at, 'an array of nothing');
        $size = $this->sizes->sizeOf($element);
        $lines = [];

        if ($initialiser !== null && $this->kind($initialiser) === 'StringLiteral')
        {
            $bytes = str_pad(CString::decode($this->text($initialiser, 'value')), $type->count ?? 0, "\0");

            foreach (str_split($bytes) as $i => $byte)
                foreach ($this->memoryWrite(Lvalue::memory($address($offset + $i), $element), Expr::constant(ord($byte), CType::int(32, true))) as $line)
                    $lines []= $line;

            return $lines;
        }

        $items = $initialiser === null ? [] : $this->initialiserItems($initialiser);

        for ($i = 0; $i < ($type->count ?? 0); $i++)
            $lines = [...$lines, ...$this->initialiseInMemory($at, $offset + $i * $size, $element, $items[$i] ?? null)];

        return $lines;
    }

    /**
     * The bytes of an array of integers or pointers that is initialised with constants (a list, nested lists, a string), as the
     * memory holds them: the values it is given, and zeros for the rest. Null if some value isn't a constant.
     *
     * @param array<string, mixed> $at
     * @param array<string, mixed>|null $initialiser
     */
    private function constantImage(array $at, CType $type, ?array $initialiser): ?string
    {
        $element = $type->element ?? throw $this->error($at, 'an array of nothing');
        $count = $type->count ?? throw $this->error($at, 'an array with no size');
        $items = [];

        if ($initialiser !== null && $this->kind($initialiser) === 'StringLiteral')
        {
            if (!$element->isInteger() || $element->bits !== 8)
                throw $this->error($at, 'a string initialising something that is not a char array');

            $bytes = CString::decode($this->text($initialiser, 'value'));

            return substr(str_pad($bytes, $count, "\0"), 0, $count);
        }

        if ($initialiser !== null)
        {
            if ($this->kind($initialiser) !== 'InitListExpr')
                throw $this->error($at, 'an array initialised by something other than a list');

            $items = $this->initialiserItems($initialiser);
        }

        if (count($items) > $count)
            throw $this->error($at, 'an initialiser with more elements than the array');

        $image = '';

        for ($i = 0; $i < $count; $i++)
        {
            $item = $items[$i] ?? null;

            if ($element->kind === TypeKind::Array)
            {
                $inner = $this->constantImage($at, $element, $item);

                if ($inner === null)
                    return null;

                $image .= $inner;
            }
            else if ($element->isIntLike())
            {
                $width = $element->isPointer() ? 32 : $element->bits;
                $value = 0;

                if ($item !== null)
                {
                    $given = $this->expr($item);

                    if (!$given->isConstant())
                        return null;

                    $value = $given->min;
                }

                $image .= substr(pack('V', $value & 0xFFFFFFFF), 0, intdiv($width, 8));
            }
            else
                throw $this->error($at, "an array of $element->text initialised in memory: not translated yet");
        }

        return $image;
    }

    /**
     * The elements an initialiser list gives. When it gives fewer than the array has, clang's JSON puts them in `array_filler`
     * instead of `inner`, after the filler (an ImplicitValueInitExpr) that stands for the rest.
     *
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    private function initialiserItems(array $list): array
    {
        if (!isset($list['array_filler']) || !is_array($list['array_filler']))
            return $this->children($list);

        $items = [];

        foreach ($list['array_filler'] as $item)
        {
            if (!is_array($item))
                throw $this->error($list, 'a filler that is not a node');

            /** @var array<string, mixed> $item */
            if (($item['kind'] ?? null) !== 'ImplicitValueInitExpr')
                $items []= $item;
        }

        return [...$items, ...$this->children($list)];
    }

    /**
     * @param array<string, mixed> $at
     */
    private function zero(CType $type, array $at): string
    {
        return match (true)
        {
            $type->isFloat() => '0.0',
            $type->isIntLike() => '0',
            $type->kind === TypeKind::Array => $this->arrayValue($at, $type, null),
            $type->kind === TypeKind::Record => (new RecordShape($this->sizes->layouts()))->zero($this->sizes->layoutOf($type)->id),
            default => throw $this->error($at, "a zero of type $type->text that isn't in memory: not translated yet")
        };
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
     * An expression whose value isn't used, as PHP statements, each complete (with its semicolon, or a block).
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
            return $this->assignmentStatements($n);

        if ($kind === 'CompoundAssignOperator')
            return $this->compoundStatements($n);

        if ($kind === 'UnaryOperator' && in_array($n['opcode'] ?? null, ['++', '--'], true))
            return $this->incrementStatements($n);

        return [$this->expr($n)->value() . ';'];
    }

    /**
     * @param array<string, mixed> $n
     * @return list<string>
     */
    private function assignmentStatements(array $n): array
    {
        [$left, $right] = $this->two($n);

        $place = $this->lvalue($left);

        if ($place->type->kind === TypeKind::Record)
            return [$this->copyRecord($place, $right, $n)];

        return $this->store($place, $this->expr($right));
    }

    /**
     * A struct assigned to another. Between two in memory that is a copy of the bytes; a struct held as a plain array on one
     * side is read from or written to memory field by field, from the layout, and between two plain ones PHP's arrays copy by value.
     *
     * @param array<string, mixed> $right the value
     * @param array<string, mixed> $n
     */
    private function copyRecord(Lvalue $to, array $right, array $n): string
    {
        while ($this->kind($right) === 'ImplicitCastExpr' && ($right['castKind'] ?? null) === 'LValueToRValue')
            $right = $this->children($right)[0];

        $from = $this->lvalue($right);

        if ($to->address !== null && $from->address !== null)
        {
            $this->usesMemory = true;

            return 'memcopy(' . $to->address->value() . ', ' . $from->address->value() . ', ' . $this->sizes->sizeOf($to->type) . ');';
        }

        if ($to->address === null && $from->address === null)
            return $to->place() . ' = ' . $from->place() . ';';

        $shape = new RecordShape($this->sizes->layouts());
        $id = $this->sizes->layoutOf($to->type)->id;

        if (!$to->pure || !$from->pure)
            throw $this->error($n, 'a struct copy where a side has side effects in it');

        // NB: The memory side's address, kept in a variable if it isn't one, since it is used for every field
        $memory = $to->address !== null ? $to : $from;
        $address = $memory->address ?? throw new \LogicException('no address');
        $base = $address->code;
        $prefix = '';

        if (preg_match('/^(\$[A-Za-z_][A-Za-z0-9_]*|\d+)$/', $base) !== 1)
        {
            $variable = '$_c' . (++$this->temporaries);
            $prefix = "$variable = $base; ";
            $base = $variable;
        }

        if ($from->address !== null)
        {
            // NB: Memory to a plain struct
            $built = $shape->build($id, fn(int $offset, CType $type) => $this->memoryRead(new Expr($offset === 0 ? $base : "($base + $offset)", CType::pointer($type)), $type)->value());

            return $prefix . $to->place() . " = $built;";
        }

        // NB: A plain struct to memory
        $lines = [];

        foreach ($shape->leaves($id) as [$path, $offset, $type])
            foreach ($this->memoryWrite(Lvalue::memory(new Expr($offset === 0 ? $base : "($base + $offset)", CType::pointer($type)), $type), new Expr($from->place() . $path, $type)) as $line)
                $lines []= $line;

        return $prefix . '{ ' . implode(' ', $lines) . ' }';
    }

    /**
     * Assigns a value to a place, as statements.
     *
     * @return list<string>
     */
    private function store(Lvalue $place, Expr $value): array
    {
        if ($place->inMemory())
            return $this->memoryWrite($place, $value);

        return [$place->place() . ' = ' . $value->value() . ';'];
    }

    /**
     * @param array<string, mixed> $n
     * @return list<string>
     */
    private function compoundStatements(array $n): array
    {
        [$left, $right] = $this->two($n);

        $place = $this->lvalue($left);
        $computed = $this->compound($n, $place, $right);

        return $this->store($place, $computed);
    }

    /**
     * What `place op= right` stores.
     *
     * @param array<string, mixed> $n
     * @param array<string, mixed> $right
     */
    private function compound(array $n, Lvalue $place, array $right): Expr
    {
        if (!$place->pure)
            throw $this->error($n, 'a compound assignment to a place with side effects in it');

        $types = $this->environment->types();
        $op = substr($this->text($n, 'opcode'), 0, -1);
        $current = $this->read($place);

        // NB: Pointer arithmetic: `p += n` moves by n elements
        if ($place->type->isPointer() && ($op === '+' || $op === '-'))
            return $this->pointerArithmetic($op, $current, $this->expr($right));

        $compute = CType::fromNode($this->node($n, 'computeLHSType'), $types);
        $result = CType::fromNode($this->node($n, 'computeResultType'), $types);

        $current = Arithmetic::convert($current, $compute);
        $given = $this->expr($right);

        // NB: A shift's count is not converted to the type of what is shifted
        $operand = $op === '<<' || $op === '>>' ? $given : Arithmetic::convert($given, $compute);

        return Arithmetic::convert(Arithmetic::binary($op, $current, $operand, $result), $place->type);
    }

    /**
     * @param array<string, mixed> $n
     * @return list<string>
     */
    private function incrementStatements(array $n): array
    {
        $place = $this->lvalue($this->children($n)[0]);

        return $this->store($place, $this->incremented($n, $place));
    }

    /**
     * The value after `++` or `--`.
     *
     * @param array<string, mixed> $n
     */
    private function incremented(array $n, Lvalue $place): Expr
    {
        if (!$place->pure)
            throw $this->error($n, 'an increment of a place with side effects in it');

        $up = ($n['opcode'] ?? '') === '++';
        $current = $this->read($place);

        if ($place->type->isPointer())
            return $this->pointerArithmetic($up ? '+' : '-', $current, Expr::constant(1, CType::int(32, true)));

        if (!$place->type->isInteger())
            throw $this->error($n, "++ or -- on {$place->type->text}: not translated yet");

        return Arithmetic::binary($up ? '+' : '-', $current, Expr::constant(1, $place->type), $place->type);
    }

    // ---------------------------------------------------------------- reading and writing places

    private function read(Lvalue $place): Expr
    {
        if ($place->address === null)
            return new Expr($place->place(), $place->type);

        return $this->memoryRead($place->address, $place->type, $place->loose);
    }

    /**
     * A value read from emulated memory.
     */
    private function memoryRead(Expr $address, CType $type, bool $loose = false): Expr
    {
        $this->usesMemory = true;

        if ($type->isFloat() || $type->kind === TypeKind::Record || $type->kind === TypeKind::Array)
            throw new TransformException("$this->function reads a $type->text from memory, which isn't translated yet");

        $width = $type->isPointer() ? 32 : $type->bits;
        $signed = $type->isInteger() && $type->signed;
        $a = $address->code;

        if ($loose && $width > 8)
            return new Expr('ua_read' . $width . ($signed ? 's' : 'u') . "($a)", $type);

        $a = $this->aligned($a, $width);

        if ($width === 32)
            return new Expr($signed ? Access::read32s($a) : Access::read32u($a), $type);

        // NB: A byte or a halfword is read with the address twice, so the first use also assigns it
        $simple = preg_match('/^(\$[A-Za-z_][A-Za-z0-9_]*|\d+)$/', $a) === 1;
        $variable = $simple ? $a : '$_a' . (++$this->temporaries);

        $code = match ($width . ($signed ? 's' : 'u'))
        {
            '8u' => Access::read8u($variable),
            '8s' => Access::read8s($variable),
            '16u' => Access::read16u($variable),
            '16s' => Access::read16s($variable),
            default => throw new TransformException("$this->function reads a $width-bit value from memory")
        };

        if (!$simple)
            $code = preg_replace('/' . preg_quote($variable, '/') . '/', "($variable = $a)", $code, 1) ?? $code;

        return new Expr($code, $type);
    }

    /**
     * The address, asserted to be aligned for the width if the translation was asked to (see $checkAlignment).
     */
    private function aligned(string $address, int $width): string
    {
        return $this->checkAlignment && $width > 8 ? 'align' . intdiv($width, 8) . "($address)" : $address;
    }

    /**
     * @return list<string> statements
     */
    private function memoryWrite(Lvalue $place, Expr $value): array
    {
        $this->usesMemory = true;

        $type = $place->type;
        $address = $place->address ?? throw new \LogicException('A write to memory needs an address');

        if ($type->isFloat() || $type->kind === TypeKind::Record || $type->kind === TypeKind::Array)
            throw new TransformException("$this->function writes a $type->text to memory, which isn't translated yet");

        $width = $type->isPointer() ? 32 : $type->bits;
        $v = $value->value();

        if ($place->loose && $width > 8)
            return ["ua_write$width({$address->code}, $v);"];

        if ($width === 32)
            return [Access::write32($this->aligned($address->code, 32), $v)];

        $lines = [];
        $a = $this->aligned($address->code, $width);

        if (preg_match('/^(\$[A-Za-z_][A-Za-z0-9_]*|\d+)$/', $a) !== 1)
        {
            $variable = '$_p' . (++$this->temporaries);
            $lines []= "$variable = $a;";
            $a = $variable;
        }

        $lines []= $width === 8 ? Access::write8($a, $v) : Access::write16($a, $v);

        return $lines;
    }

    /**
     * An assignment used for its value, which can't be several statements.
     *
     * @param array<string, mixed> $n
     */
    private function assignedValue(array $n, Lvalue $place, Expr $value): Expr
    {
        if (!$place->inMemory())
            return new Expr('(' . $place->place() . ' = ' . $value->value() . ')', $place->type);

        $type = $place->type;
        $address = $place->address ?? throw new \LogicException('A write to memory needs an address');

        if (!$type->isIntLike())
            throw $this->error($n, "an assignment to a $type->text in memory used as a value: not translated yet");

        $this->usesMemory = true;
        $width = $type->isPointer() ? 32 : $type->bits;
        $unsigned = CType::int($width, false);

        if ($place->loose && $width > 8)
            return Arithmetic::convert(new Expr("ua_store$width({$address->value()}, {$value->value()})", $unsigned), $type);

        // NB: The value of the assignment is the stored value converted to the type, which for 32 bits is the expression itself
        if ($width === 32)
        {
            $code = Access::write32($this->aligned($address->code, 32), $value->value());
            $stored = '(' . substr($code, 0, -1) . ')';

            return Arithmetic::convert(new Expr($type->isPointer() || !$type->signed ? "($stored & 0xFFFFFFFF)" : $stored, $type->isPointer() ? $unsigned : $type), $type);
        }

        return Arithmetic::convert(new Expr("store$width({$this->aligned($address->value(), $width)}, {$value->value()})", $unsigned), $type);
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
                [$left, $right] = $this->two($n);

                $place = $this->lvalue($left);

                return $this->assignedValue($n, $place, $this->compound($n, $place, $right));

            case 'ConditionalOperator':
                [$test, $yes, $no] = $this->three($n);

                $yes = $this->expr($yes);
                $no = $this->expr($no);
                $type = CType::fromNode($this->node($n, 'type'), $types);
                $code = '(' . $this->condition($test) . ' ? ' . ($yes->isBool && $no->isBool ? $yes->code . ' : ' . $no->code : $yes->value() . ' : ' . $no->value()) . ')';

                if ($yes->isBool && $no->isBool)
                    return new Expr($code, $type, true);

                return new Expr($code, $type, false, $type->isInteger() ? min($yes->min, $no->min) : null, $type->isInteger() ? max($yes->max, $no->max) : null);

            case 'CallExpr':
                return $this->call($n);

            case 'UnaryExprOrTypeTraitExpr':
                return $this->sizeOf($n);

            case 'MemberExpr':
            case 'ArraySubscriptExpr':
                // NB: Not under a cast that reads it, so an array or struct used as itself, which is where it is
                $place = $this->lvalue($n);

                if ($place->type->kind !== TypeKind::Array && $place->type->kind !== TypeKind::Record)
                    throw $this->error($n, "a $kind of type {$place->type->text} that is not read");

                return $this->addressOf($place, $n);

            default:
                throw $this->error($n, "an expression of kind $kind: not translated yet");
        }
    }

    /**
     * `sizeof` of a type or of an expression, which clang leaves for us to work out.
     *
     * @param array<string, mixed> $n
     */
    private function sizeOf(array $n): Expr
    {
        $name = $n['name'] ?? null;
        $types = $this->environment->types();

        if ($name !== 'sizeof')
            throw $this->error($n, 'a ' . (is_string($name) ? $name : 'type trait') . ' expression: only sizeof is translated');

        $argument = CType::fromNode($this->node(isset($n['argType']) ? $n : $this->children($n)[0], isset($n['argType']) ? 'argType' : 'type'), $types);

        return Expr::constant($this->sizes->sizeOf($argument), CType::fromNode($this->node($n, 'type'), $types));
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
            $value = $this->localEnumerators[$name] ?? $this->environment->enumerator($name) ?? throw $this->error($n, "an enumerator $name that has no value");

            return Expr::constant($value, CType::fromNode($this->node($n, 'type'), $this->environment->types()));
        }

        // NB: An array or struct used as itself, which is where it is
        if (in_array($declaration['kind'] ?? null, ['VarDecl', 'ParmVarDecl'], true))
        {
            $place = $this->lvalue($n);

            if ($place->type->kind !== TypeKind::Array && $place->type->kind !== TypeKind::Record)
                throw $this->error($n, "the variable {$this->text($declaration, 'name')} used without being read");

            return $this->addressOf($place, $n);
        }

        throw $this->error($n, 'a name used as a value other than an enumerator or a variable: not translated yet');
    }

    /**
     * @param array<string, mixed> $n
     */
    private function lvalue(array $n): Lvalue
    {
        $kind = $this->kind($n);
        $types = $this->environment->types();

        switch ($kind)
        {
            case 'ParenExpr':
                return $this->lvalue($this->children($n)[0]);

            case 'DeclRefExpr':
                return $this->variable($n);

            case 'UnaryOperator':
                if (($n['opcode'] ?? null) !== '*')
                    break;

                // NB: *p is the memory at p, of the type p points to
                $pointer = $this->expr($this->children($n)[0]);

                return Lvalue::memory($pointer, CType::fromNode($this->node($n, 'type'), $types), !$this->hasSideEffects($this->children($n)[0]), $this->widensBytes($this->children($n)[0]));

            case 'ArraySubscriptExpr':
                return $this->subscript($n);

            case 'MemberExpr':
                return $this->member($n);
        }

        throw $this->error($n, "a place of kind $kind: not translated yet");
    }

    /**
     * @param array<string, mixed> $n a DeclRefExpr
     */
    private function variable(array $n): Lvalue
    {
        $declaration = $this->node($n, 'referencedDecl');
        $id = $declaration['id'] ?? null;
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());

        if (is_string($id) && isset($this->locals[$id]))
            return Lvalue::plain('$' . $this->locals[$id], $type);

        if (is_string($id) && isset($this->frame[$id]))
            return Lvalue::memory($this->frameAddress($id), $type);

        if (($declaration['kind'] ?? null) === 'FunctionDecl')
            throw $this->error($n, 'a function used as a place');

        $binding = $this->environment->variable($declaration);

        if ($binding->tier === 3)
            return Lvalue::memory(new Expr($binding->address ?? $binding->code, CType::pointer($binding->type)), $binding->type);

        return Lvalue::plain($binding->code, $binding->type);
    }

    /**
     * `base[index]`, where the base is an array (a plain one, or one in memory) or a pointer.
     *
     * @param array<string, mixed> $n
     */
    private function subscript(array $n): Lvalue
    {
        [$base, $index] = $this->two($n);

        $i = $this->expr($index);
        $pure = !$this->hasSideEffects($index);
        $types = $this->environment->types();
        $element = CType::fromNode($this->node($n, 'type'), $types);

        // NB: An array decays to a pointer to its first element. A plain array has no address, so it is indexed as itself
        $inner = $base;
        $decayed = false;

        while (true)
        {
            if ($this->kind($inner) === 'ParenExpr')
                $inner = $this->children($inner)[0];
            else if ($this->kind($inner) === 'ImplicitCastExpr' && ($inner['castKind'] ?? null) === 'ArrayToPointerDecay')
            {
                $inner = $this->children($inner)[0];
                $decayed = true;
            }
            else
                break;
        }

        if ($decayed)
        {
            $array = $this->lvalue($inner);

            if (!$array->inMemory())
                return Lvalue::plain($array->place() . '[' . $i->value() . ']', $element, $array->pure && $pure);

            return Lvalue::memory($this->offset($array->address ?? throw new \LogicException('no address'), $i, $this->sizes->sizeOf($element)), $element, $array->pure && $pure);
        }

        $pointer = $this->expr($base);

        return Lvalue::memory($this->offset($pointer, $i, $this->sizes->sizeOf($element)), $element, $pure, $this->widensBytes($base));
    }

    /**
     * Whether a pointer is made by casting a pointer to bytes (char, unsigned char) to a pointer to something wider. Data is
     * only aligned for what it was made as, so `*(int *) name` on a string can read across a word boundary, which x86 allows and
     * emulated memory (which is words) has to be told about. Only a cast says it: nothing else gets the slow form.
     *
     * @param array<string, mixed> $n a pointer expression
     */
    private function widensBytes(array $n): bool
    {
        while ($this->kind($n) === 'ParenExpr')
            $n = $this->children($n)[0];

        if (!in_array($this->kind($n), ['CStyleCastExpr', 'ImplicitCastExpr'], true) || !in_array($n['castKind'] ?? null, ['BitCast', 'NoOp'], true))
            return false;

        $types = $this->environment->types();
        $to = CType::fromNode($this->node($n, 'type'), $types);
        $from = CType::fromNode($this->node($this->children($n)[0], 'type'), $types);

        return $to->isPointer() && $from->isPointer()
            && $from->element !== null && $from->element->isInteger() && $from->element->bits === 8
            && $to->element !== null && $to->element->kind !== TypeKind::Void && (!$to->element->isInteger() || $to->element->bits > 8);
    }

    /**
     * `base.field` and `base->field`.
     *
     * @param array<string, mixed> $n
     */
    private function member(array $n): Lvalue
    {
        $name = $this->text($n, 'name');
        $base = $this->children($n)[0];
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());
        $unnamed = $type->kind === TypeKind::Record && str_contains($type->text, 'unnamed');

        if ($n['isArrow'] ?? false)
        {
            $pointer = $this->expr($base);
            $record = CType::fromNode($this->node($base, 'type'), $this->environment->types())->element ?? throw $this->error($n, 'a -> on a pointer to nothing');

            if ($unnamed)
                $type = $this->sizes->fieldRecord($record, $name) ?? $type;

            return Lvalue::memory($this->plus($pointer, $this->sizes->offsetOf($record, $name)), $type, !$this->hasSideEffects($base), $this->widensBytes($base));
        }

        $struct = $this->lvalue($base);

        if ($unnamed)
            $type = $this->sizes->fieldRecord($struct->type, $name) ?? $type;

        if (!$struct->inMemory())
            return Lvalue::plain($struct->place() . "['$name']", $type, $struct->pure);

        return Lvalue::memory($this->plus($struct->address ?? throw new \LogicException('no address'), $this->sizes->offsetOf($struct->type, $name)), $type, $struct->pure);
    }

    /**
     * The address of a place: its address if it is in memory, and an error if it isn't (a plain variable has none).
     *
     * @param array<string, mixed> $n
     */
    private function addressOf(Lvalue $place, array $n): Expr
    {
        if ($place->address === null)
            throw $this->error($n, 'the address of something that is not in memory (the index says nothing can point at it)');

        return new Expr($place->address->code, CType::pointer($place->type), false, $place->address->min, $place->address->max);
    }

    /**
     * An address and a constant number of bytes further on.
     */
    private function plus(Expr $address, int $bytes): Expr
    {
        if ($bytes === 0)
            return $address;

        if ($address->isConstant())
            return Expr::constant($address->min + $bytes, $address->type);

        return new Expr('(' . $address->code . ' + ' . $bytes . ')', $address->type);
    }

    /**
     * An address and an index of elements of a size further on.
     */
    private function offset(Expr $address, Expr $index, int $size): Expr
    {
        if ($index->isConstant())
            return $this->plus($address, $index->min * $size);

        $scaled = $size === 1 ? $index->value() : '(' . $index->value() . " * $size)";

        return new Expr('(' . $address->code . ' + ' . $scaled . ')', $address->type);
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
                return $this->read($this->lvalue($inner));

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
                // NB: A string literal's address is already a number; an array in memory is its address; a plain array has none
                if ($this->kind($inner) === 'StringLiteral')
                    return $this->expr($inner);

                return $this->retyped($this->addressOf($this->lvalue($inner), $n), $to);

            case 'FunctionToPointerDecay':
                return $this->functionPointer($inner, $to, $n);

            default:
                throw $this->error($n, "a cast of kind " . (is_string($kind) ? $kind : '?') . ': not translated yet');
        }
    }

    /**
     * @param array<string, mixed> $n
     */
    private function isFunction(array $n): bool
    {
        while ($this->kind($n) === 'ParenExpr')
            $n = $this->children($n)[0];

        return $this->kind($n) === 'DeclRefExpr' && is_array($n['referencedDecl'] ?? null) && ($n['referencedDecl']['kind'] ?? null) === 'FunctionDecl';
    }

    /**
     * A function used as a pointer: its index in the function table (0 is NULL).
     *
     * @param array<string, mixed> $function a DeclRefExpr to a function, or `*pointer`
     * @param array<string, mixed> $n
     */
    private function functionPointer(array $function, CType $to, array $n): Expr
    {
        while ($this->kind($function) === 'ParenExpr')
            $function = $this->children($function)[0];

        // NB: `*fp` is a function, which decays straight back to the pointer
        if ($this->kind($function) === 'UnaryOperator' && ($function['opcode'] ?? null) === '*')
            return $this->retyped($this->expr($this->children($function)[0]), $to);

        if (!$this->isFunction($function))
            throw $this->error($n, 'a function pointer from something that is not a named function');

        return Expr::constant($this->environment->functionIndex($this->node($function, 'referencedDecl')), $to);
    }

    private function retyped(Expr $e, CType $to): Expr
    {
        if ($e->type->sameAs($to) || !$e->type->isIntLike() || !$to->isIntLike())
            return new Expr($e->code, $to, $e->isBool, $e->isBool || !$to->isIntLike() ? null : $e->min, $e->isBool || !$to->isIntLike() ? null : $e->max, $e->unwrapped);

        if ($e->type->isPointer() && $to->isPointer())
            return new Expr($e->code, $to, false, $e->min, $e->max);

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
            return $this->incrementValue($n);

        if ($op === '&')
        {
            $operand = $this->children($n)[0];

            // NB: A function's address is its index in the function table
            if ($this->isFunction($operand))
                return $this->functionPointer($operand, $type, $n);

            return $this->addressOf($this->lvalue($operand), $n);
        }

        if ($op === '*')
            return $this->read($this->lvalue($n));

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
     * `++x`, `x++` and the decrements, as a value.
     *
     * @param array<string, mixed> $n
     */
    private function incrementValue(array $n): Expr
    {
        $place = $this->lvalue($this->children($n)[0]);

        if ($place->inMemory())
        {
            $address = $place->address ?? throw new \LogicException('no address');
            $simple = preg_match('/^(\$[A-Za-z_][A-Za-z0-9_]*|\d+)$/', $address->code) === 1;

            // NB: The address is worked out once, into a temporary, because it is used to read and to write
            $temporary = $simple ? $address->code : '$_i' . (++$this->temporaries);
            $at = Lvalue::memory(new Expr($temporary, $address->type), $place->type, true, $place->loose);
            $stored = $this->assignedValue($n, $at, $this->incremented($n, $at));
            $assigned = $simple ? $stored->code : "[$temporary = {$address->code}, {$stored->code}][1]";
        }
        else
            $assigned = '(' . $place->place() . ' = ' . $this->incremented($n, $place)->value() . ')';

        if (!($n['isPostfix'] ?? false))
            return new Expr($assigned, $place->type);

        // NB: The value of a postfix is the old one, which is the new one put back by the opposite step
        $opposite = ($n['opcode'] ?? '') === '++' ? '-' : '+';

        if ($place->type->isPointer())
            return new Expr("($assigned $opposite {$this->stepOf($place->type)->min})", $place->type);

        return Arithmetic::binary($opposite, new Expr($assigned, $place->type), $this->stepOf($place->type), $place->type);
    }

    private function stepOf(CType $type): Expr
    {
        if ($type->isPointer())
            return Expr::constant($type->element === null ? 1 : max(1, $this->sizes->sizeOf($type->element)), CType::int(32, true));

        return Expr::constant(1, $type);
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
        {
            $place = $this->lvalue($left);

            if ($place->type->kind === TypeKind::Record)
                throw $this->error($n, 'a struct assignment used as a value');

            return $this->assignedValue($n, $place, $this->expr($right));
        }

        if ($op === ',')
            return new Expr('[' . $this->expr($left)->value() . ', ' . $this->expr($right)->value() . '][1]', $type);

        if ($op === '&&' || $op === '||')
            return new Expr('(' . $this->condition($left) . " $op " . $this->condition($right) . ')', $type, true);

        $a = $this->expr($left);
        $b = $this->expr($right);

        if ($a->type->isPointer() || $b->type->isPointer())
        {
            if (in_array($op, ['<', '<=', '>', '>=', '==', '!='], true))
                return Arithmetic::binary($op, $a, $b, $a->type);

            if ($op === '+' || $op === '-')
                return $this->pointerArithmetic($op, $a, $b);

            throw $this->error($n, 'the operator ' . (is_string($op) ? $op : '?') . ' on a pointer: not translated yet');
        }

        // NB: The type of a comparison is int, but it is done in the type of its operands
        $in = in_array($op, ['<', '<=', '>', '>=', '==', '!='], true) ? $a->type : $type;

        return Arithmetic::binary($this->text($n, 'opcode'), $a, $b, $in);
    }

    /**
     * `pointer + n`, `n + pointer`, `pointer - n` and `pointer - pointer`: in elements, not bytes.
     */
    private function pointerArithmetic(string $op, Expr $a, Expr $b): Expr
    {
        if ($a->type->isPointer() && $b->type->isPointer())
        {
            $size = $this->stepOf($a->type)->min;
            $difference = '(' . $a->code . ' - ' . $b->code . ')';

            return new Expr($size === 1 ? $difference : "intdiv($difference, $size)", CType::int(32, true));
        }

        [$pointer, $number] = $a->type->isPointer() ? [$a, $b] : [$b, $a];

        // NB: Pointers stay within the emulated address space, which is a few megabytes, so there is no wrapping to do
        if ($op === '-')
            $number = $number->isConstant() ? Expr::constant(-$number->min, CType::int(32, true)) : new Expr('(-' . $number->value() . ')', CType::int(64, true));

        return $this->offset($pointer, $number, $this->stepOf($pointer->type)->min);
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

        // NB: A name used as a function is wrapped in a decay to a pointer, and `(*fp)(x)` is a call through a pointer too
        while (true)
        {
            $kind = $this->kind($callee);

            if ($kind === 'ParenExpr' || ($kind === 'ImplicitCastExpr' && in_array($callee['castKind'] ?? null, ['FunctionToPointerDecay', 'BuiltinFnToFnPtr'], true)) || ($kind === 'UnaryOperator' && ($callee['opcode'] ?? null) === '*' && $this->isFunctionPointer($this->children($callee)[0])))
                $callee = $this->children($callee)[0];
            else
                break;
        }

        if ($this->kind($callee) !== 'DeclRefExpr' || !is_array($callee['referencedDecl'] ?? null) || ($callee['referencedDecl']['kind'] ?? null) !== 'FunctionDecl')
            return $this->pointerCall($n, $callee, $children, $type);

        $declaration = $this->node($callee, 'referencedDecl');
        $arguments = array_map(fn(array $argument) => $this->expr($argument)->value(), $children);
        $name = $this->environment->functionName($declaration);

        // NB: The headers turn some library calls into the compiler's builtins of the same name (alloca, memcpy); the library's is what runs here
        if (str_starts_with($name, '__builtin_'))
            $name = substr($name, 10);

        $this->calls[$name] = true;

        return new Expr($name . '(' . implode(', ', $arguments) . ')', $type);
    }

    /**
     * Whether an expression is a pointer to a function (as opposed to a function, which is the same thing before it decays).
     *
     * @param array<string, mixed> $n
     */
    private function isFunctionPointer(array $n): bool
    {
        $type = CType::fromNode($this->node($n, 'type'), $this->environment->types());

        return $type->isPointer() && $type->element !== null && $type->element->kind === TypeKind::Function;
    }

    /**
     * A call through a function pointer, which is an index into the function table (runtime/Funcs.php). The call is made by a
     * helper that translate.php writes for each signature that is called, so the arguments and result have types PHP can check.
     *
     * @param array<string, mixed> $n
     * @param array<string, mixed> $callee
     * @param list<array<string, mixed>> $arguments
     */
    private function pointerCall(array $n, array $callee, array $arguments, CType $type): Expr
    {
        $pointer = $this->expr($callee);
        $code = [];
        $signature = '';

        foreach ($arguments as $argument)
        {
            $value = $this->expr($argument);

            $signature .= $value->type->isFloat() ? 'f' : 'i';
            $code []= $value->value();
        }

        $return = match (true)
        {
            $type->kind === TypeKind::Void => 'v',
            $type->isFloat() => 'f',
            $type->isIntLike() => 'i',
            default => throw $this->error($n, "a call through a function pointer that returns a $type->text")
        };

        $helper = "ptrcall_{$return}_$signature";

        $this->pointerCalls[$helper] = [$return, $signature];
        $this->calls[$helper] = true;

        return new Expr($helper . '(' . implode(', ', [$pointer->value(), ...$code]) . ')', $type);
    }

    /**
     * The helpers for calls through function pointers that the functions translated so far make: name => [return, parameters],
     * as letters (v void, i integer or pointer, f double).
     *
     * @return array<string, array{string, string}>
     */
    public function pointerCalls(): array
    {
        return $this->pointerCalls;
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
     * The functions the one just translated calls, by their PHP names.
     *
     * @return list<string>
     */
    public function calls(): array
    {
        return array_keys($this->calls);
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
