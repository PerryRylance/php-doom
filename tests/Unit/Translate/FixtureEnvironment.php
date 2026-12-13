<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\Binding;
use PerryRylance\PhpDoom\Translate\CType;
use PerryRylance\PhpDoom\Translate\Environment;
use PerryRylance\PhpDoom\Translate\TypeContext;

/**
 * What a test source file's own globals, enumerators and functions are, read from its clang AST. Globals are tier 1 (scalars)
 * and tier 2 (arrays) under `$GLOBALS['name']`.
 */
final class FixtureEnvironment implements Environment
{
    /** @var array<string, array<mixed>> */
    private array $variables = [];

    /** @var array<string, int> */
    private array $enumerators = [];

    private TypeContext $types;

    /**
     * @param array<string, mixed> $ast a TranslationUnitDecl
     * @param array<string, string> $typedefs
     */
    public function __construct(array $ast, array $typedefs = [])
    {
        $this->types = new TypeContext([], $typedefs);

        foreach (is_array($ast['inner'] ?? null) ? $ast['inner'] : [] as $node)
        {
            if (!is_array($node))
                continue;

            if (($node['kind'] ?? null) === 'VarDecl' && is_string($node['name'] ?? null))
                $this->variables[$node['name']] = $node;

            if (($node['kind'] ?? null) === 'EnumDecl')
                $this->enumerators($node);
        }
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

        return new Binding("\$GLOBALS['$name']", $ctype->kind->value === 'array' ? 2 : 1, $ctype);
    }

    public function localInMemory(string $id): bool
    {
        return false;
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
        throw new TransformException('The fixture has no string literals');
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
