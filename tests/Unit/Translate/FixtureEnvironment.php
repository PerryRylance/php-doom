<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\Binding;
use PerryRylance\PhpDoom\Translate\CType;
use PerryRylance\PhpDoom\Globals\FunctionTable;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Memory\Layout as MemoryLayout;
use PerryRylance\PhpDoom\Translate\Environment;
use PerryRylance\PhpDoom\Translate\Sizes;
use PerryRylance\PhpDoom\Translate\TypeContext;

/**
 * What a test source file's own globals, enumerators and functions are, read from its clang AST. Globals are tier 1 (scalars)
 * and tier 2 (arrays) under `$GLOBALS['name']`, except those named `m_*`, which are in emulated memory, as are locals and
 * parameters named `m_*` (the real pipeline decides by escape analysis; a test says so by name). String literals are given
 * addresses after the globals, and the bytes are in `literals()` for the test to write into memory.
 */
final class FixtureEnvironment implements Environment
{
    /** @var array<string, array<mixed>> */
    private array $variables = [];

    /** @var array<string, int> */
    private array $enumerators = [];

    private TypeContext $types;

    private Sizes $sizes;

    private FunctionTable $functions;

    /** @var array<string, int> */
    private array $addresses = [];

    /** @var array<string, true> */
    private array $memoryLocals = [];

    /** @var array<int, string> address => bytes */
    private array $literals = [];

    private int $next = MemoryLayout::GUARD;

    /**
     * @param array<string, mixed> $ast a TranslationUnitDecl
     * @param array<string, string> $typedefs
     * @param list<string> $records typedef names of anonymous structs
     */
    public function __construct(array $ast, array $typedefs = [], ?Layouts $layouts = null, array $records = [])
    {
        $this->types = new TypeContext([], $typedefs, $records);
        $this->sizes = new Sizes($layouts ?? new Layouts([]));

        // NB: Every function with a body is in the function table, by name order, as in the real pipeline
        $names = [];

        foreach (is_array($ast['inner'] ?? null) ? $ast['inner'] : [] as $node)
            if (is_array($node) && ($node['kind'] ?? null) === 'FunctionDecl' && is_string($node['name'] ?? null))
                foreach (is_array($node['inner'] ?? null) ? $node['inner'] : [] as $child)
                    if (is_array($child) && ($child['kind'] ?? null) === 'CompoundStmt')
                        $names []= $node['name'];

        $this->functions = new FunctionTable($names);

        foreach (is_array($ast['inner'] ?? null) ? $ast['inner'] : [] as $node)
        {
            if (!is_array($node))
                continue;

            if (($node['kind'] ?? null) === 'VarDecl' && is_string($node['name'] ?? null))
                $this->variables[$node['name']] = $node;

            if (($node['kind'] ?? null) === 'EnumDecl')
                $this->enumerators($node);

            if (($node['kind'] ?? null) === 'FunctionDecl')
                $this->memoryLocals($node);
        }

        // NB: In declaration order, each aligned as its type says
        foreach ($this->variables as $name => $node)
        {
            if (!str_starts_with($name, 'm_') || !is_array($node['type'] ?? null))
                continue;

            /** @var array<string, mixed> $type */
            $type = $node['type'];
            $ctype = CType::fromNode($type, $this->types);
            $align = max(4, $this->sizes->alignOf($ctype));

            $this->next = ($this->next + $align - 1) & ~($align - 1);
            $this->addresses[$name] = $this->next;
            $this->next += $this->sizes->sizeOf($ctype);
        }

        $this->next = ($this->next + 15) & ~15;
    }

    /**
     * The locals and parameters of a function that are named m_*: the ones that are in the frame.
     *
     * @param array<mixed> $node
     */
    private function memoryLocals(array $node): void
    {
        if (in_array($node['kind'] ?? null, ['VarDecl', 'ParmVarDecl'], true) && is_string($node['name'] ?? null) && str_starts_with($node['name'], 'm_') && is_string($node['id'] ?? null))
            $this->memoryLocals[$node['id']] = true;

        foreach ($node as $child)
            if (is_array($child))
                $this->memoryLocals($child);
    }

    /**
     * Where the data ends, for sizing the memory.
     */
    public function dataEnd(): int
    {
        return $this->next;
    }

    /**
     * @return array<int, string> the string literals met so far, by address
     */
    public function literals(): array
    {
        return $this->literals;
    }

    /**
     * @param array<mixed> $enum
     */
    private function enumerators(array $enum): void
    {
        $next = 0;

        foreach (is_array($enum['inner'] ?? null) ? $enum['inner'] : [] as $constant)
        {
            if (!is_array($constant) || !is_string($constant['name'] ?? null))
                continue;

            $explicit = $this->constantValue($constant);

            if ($explicit !== null)
                $next = $explicit;

            $this->enumerators[$constant['name']] = $next++;
        }
    }

    /**
     * @param array<mixed> $node
     */
    private function constantValue(array $node): ?int
    {
        foreach (is_array($node['inner'] ?? null) ? $node['inner'] : [] as $child)
        {
            if (!is_array($child))
                continue;

            if (is_string($child['value'] ?? null) && is_numeric($child['value']))
                return (int) $child['value'];

            $sign = ($child['kind'] ?? null) === 'UnaryOperator' && ($child['opcode'] ?? null) === '-' ? -1 : 1;
            $inner = $this->constantValue($child);

            if ($inner !== null)
                return $sign * $inner;
        }

        return null;
    }

    public function types(): TypeContext
    {
        return $this->types;
    }

    public function variable(array $declaration): Binding
    {
        $name = $declaration['name'] ?? null;
        $node = is_string($name) ? ($this->variables[$name] ?? null) : null;

        if ($node === null || !is_array($node['type'] ?? null))
            throw new TransformException('The fixture has no global ' . json_encode($name));

        /** @var array<string, mixed> $type */
        $type = $node['type'];
        $ctype = CType::fromNode($type, $this->types);

        if (isset($this->addresses[(string) $name]))
            return new Binding((string) $this->addresses[(string) $name], 3, $ctype, (string) $this->addresses[(string) $name]);

        return new Binding("\$GLOBALS['$name']", $ctype->kind->value === 'array' ? 2 : 1, $ctype);
    }

    public function localInMemory(string $id): bool
    {
        return isset($this->memoryLocals[$id]);
    }

    public function functionTable(): FunctionTable
    {
        return $this->functions;
    }

    public function functionIndex(array $declaration): int
    {
        $name = $declaration['name'] ?? null;

        if (!is_string($name) || !$this->functions->has($name))
            throw new TransformException('A pointer to a function that has no body here: ' . json_encode($name));

        return $this->functions->indexOf($name);
    }

    public function sizes(): Sizes
    {
        return $this->sizes;
    }

    public function enumerator(string $name): ?int
    {
        return $this->enumerators[$name] ?? null;
    }

    public function functionName(array $declaration): string
    {
        $name = $declaration['name'] ?? null;

        if (!is_string($name))
            throw new TransformException('A function with no name');

        return $name;
    }

    public function string(string $bytes): int
    {
        $found = array_search($bytes, $this->literals, true);

        if (is_int($found))
            return $found;

        $address = $this->next;
        $this->next += strlen($bytes) + 1;
        $this->literals[$address] = $bytes;

        return $address;
    }

    /**
     * @return list<string> the names of the global variables
     */
    public function variableNames(): array
    {
        return array_keys($this->variables);
    }

    /**
     * @return array<mixed>|null
     */
    public function variableNode(string $name): ?array
    {
        return $this->variables[$name] ?? null;
    }
}
