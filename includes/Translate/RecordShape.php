<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\FieldType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;

/**
 * A struct held as a plain PHP array (tier 2: a struct that nothing points at) is nested arrays, a struct's fields by name
 * and an array's elements by index. This writes the PHP that builds one, from memory or as zeros, and lists the places in a
 * struct that hold a value, so a plain struct can be copied to and from the struct of the same layout in emulated memory.
 */
final readonly class RecordShape
{
    public function __construct(private Layouts $layouts) {}

    /**
     * The PHP for a struct with a value for each of its leaves.
     *
     * @param string $id the id of the struct's layout
     * @param callable(int, CType): string $leaf the PHP for the value of the leaf at a byte offset, of a type
     */
    public function build(string $id, callable $leaf, int $base = 0): string
    {
        $layout = $this->layouts->get($id);

        if ($layout->isUnion)
            throw new TransformException("{$layout->type} is a union, which is not held as a plain array");

        $parts = [];

        foreach ($layout->fields as $field)
            $parts []= var_export($field->name, true) . ' => ' . $this->value($field->type, $leaf, $base + $field->offset);

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * @param callable(int, CType): string $leaf
     */
    private function value(FieldType $type, callable $leaf, int $offset): string
    {
        if ($type instanceof IntegerType)
            return $leaf($offset, CType::int($type->width * 8, $type->signed));

        if ($type instanceof PointerType)
            return $leaf($offset, CType::pointer());

        if ($type instanceof RecordType)
            return $this->build($type->id, $leaf, $offset);

        if ($type instanceof ArrayType)
        {
            $size = $this->layouts->sizeOfType($type->element);
            $items = [];

            for ($i = 0; $i < $type->count; $i++)
                $items []= $this->value($type->element, $leaf, $offset + $i * $size);

            return '[' . implode(', ', $items) . ']';
        }

        throw new TransformException('A field of a kind that is not held as a plain value');
    }

    /**
     * The PHP for the struct with every value zero.
     */
    public function zero(string $id): string
    {
        return $this->build($id, fn() => '0');
    }

    /**
     * Where each value of a struct is: the PHP for reaching it in a plain struct (`['a'][2]['x']`), its byte offset and its type.
     *
     * @return list<array{string, int, CType}>
     */
    public function leaves(string $id, string $path = '', int $base = 0): array
    {
        $layout = $this->layouts->get($id);

        if ($layout->isUnion)
            throw new TransformException("{$layout->type} is a union, which is not held as a plain array");

        $found = [];

        foreach ($layout->fields as $field)
            $found = [...$found, ...$this->leavesOf($field->type, $path . '[' . var_export($field->name, true) . ']', $base + $field->offset)];

        return $found;
    }

    /**
     * @return list<array{string, int, CType}>
     */
    private function leavesOf(FieldType $type, string $path, int $offset): array
    {
        if ($type instanceof IntegerType)
            return [[$path, $offset, CType::int($type->width * 8, $type->signed)]];

        if ($type instanceof PointerType)
            return [[$path, $offset, CType::pointer()]];

        if ($type instanceof RecordType)
            return $this->leaves($type->id, $path, $offset);

        if ($type instanceof ArrayType)
        {
            $size = $this->layouts->sizeOfType($type->element);
            $found = [];

            for ($i = 0; $i < $type->count; $i++)
                $found = [...$found, ...$this->leavesOf($type->element, "{$path}[$i]", $offset + $i * $size)];

            return $found;
        }

        throw new TransformException('A field of a kind that is not held as a plain value');
    }
}
