<?php

namespace PerryRylance\PhpDoom\Layout;

use InvalidArgumentException;

/**
 * Every struct and union layout, and the questions the translator asks of them: how big is this, where is that field
 * (`sizeof` and `offsetof`, evaluated at translation time), and what type is it.
 */
final class Layouts
{
    /** @var array<string, Layout> */
    private array $byId = [];

    /** @var array<string, Layout> a type or an alias => its layout */
    private array $byName = [];

    /** @var array<string, list<string>> names that are several layouts => their ids (two files each have a private `anim_t`) */
    private array $ambiguous = [];

    /**
     * @param iterable<Layout> $layouts
     */
    public function __construct(iterable $layouts)
    {
        foreach ($layouts as $layout)
        {
            $this->byId[$layout->id] = $layout;

            foreach ([$layout->type, ...$layout->aliases] as $name)
            {
                if (isset($this->byName[$name]) && $this->byName[$name]->id !== $layout->id)
                    $this->ambiguous[$name] = [...($this->ambiguous[$name] ?? [$this->byName[$name]->id]), $layout->id];

                $this->byName[$name] = $layout;
            }
        }
    }

    public static function load(string $path): self
    {
        $data = is_file($path) ? file_get_contents($path) : false;

        if ($data === false)
            throw new InvalidArgumentException("Couldn't read $path. Has the layout stage been run?");

        $decoded = json_decode($data, true, 64, JSON_THROW_ON_ERROR);

        if (!is_array($decoded))
            throw new InvalidArgumentException("$path is not a list of layouts");

        $layouts = [];

        foreach ($decoded as $entry)
        {
            if (!is_array($entry))
                throw new InvalidArgumentException("$path has an entry that is not a layout");

            $layouts []= Layout::fromArray($entry);
        }

        return new self($layouts);
    }

    /**
     * @return array<string, Layout> id => layout
     */
    public function all(): array
    {
        return $this->byId;
    }

    public function get(string $id): Layout
    {
        return $this->byId[$id] ?? throw new InvalidArgumentException("No layout has the id $id");
    }

    /**
     * The ids of the structs that a name stands for, when it is more than one (a private typedef that two files each have).
     *
     * @return list<string>
     */
    public function ambiguousIds(string $name): array
    {
        return $this->ambiguous[$name] ?? [];
    }

    /**
     * By how C names it: `struct mobj_s`, or `mobj_t`.
     */
    public function find(string $name): Layout
    {
        if (isset($this->ambiguous[$name]))
            throw new InvalidArgumentException("'$name' is more than one struct or union: " . implode(', ', $this->ambiguous[$name]) . '. Use an id');

        return $this->byName[$name] ?? throw new InvalidArgumentException("No struct or union is called '$name'");
    }

    /**
     * @param string $record a name or an id
     */
    public function sizeof(string $record): int
    {
        return $this->resolve($record)->size;
    }

    /**
     * Where `path` is within the record, in bytes: `offsetof($mobj, 'x')`, `'pads[1].i'`, `'grid[1][2]'`.
     */
    public function offsetof(string $record, string $path): int
    {
        return $this->walk($record, $path)[0];
    }

    public function typeAt(string $record, string $path): FieldType
    {
        return $this->walk($record, $path)[1];
    }

    public function sizeOfType(FieldType $type): int
    {
        return match (true)
        {
            $type instanceof IntegerType => $type->width,
            $type instanceof PointerType => PointerType::SIZE,
            $type instanceof RecordType => $this->get($type->id)->size,
            $type instanceof ArrayType => $type->count * $this->sizeOfType($type->element),
            default => throw new InvalidArgumentException('Unknown type ' . $type::class)
        };
    }

    /**
     * @param string $record an id or a name
     */
    public function resolve(string $record): Layout
    {
        return $this->byId[$record] ?? $this->find($record);
    }

    /**
     * @return array{int, FieldType}
     */
    private function walk(string $record, string $path): array
    {
        $layout = $this->resolve($record);
        $type = new RecordType($layout->id);
        $offset = 0;

        $tokens = [];

        if ($path === ''
            || preg_match_all('/\G(?:\.?([A-Za-z_][A-Za-z0-9_]*)|\[(\d+)\])/', $path, $tokens, PREG_SET_ORDER) === false
            || implode('', array_column($tokens, 0)) !== $path)
            throw new InvalidArgumentException("'$path' is not a path like a.b[2].c");

        foreach ($tokens as $token)
        {
            $digits = $token[2] ?? '';

            if ($digits !== '')
            {
                $index = (int) $digits;

                if (!$type instanceof ArrayType)
                    throw new InvalidArgumentException("'$path': [$index] is applied to something that isn't an array");

                if ($index >= $type->count)
                    throw new InvalidArgumentException("'$path': [$index] is outside an array of {$type->count}");

                $offset += $index * $this->sizeOfType($type->element);
                $type = $type->element;

                continue;
            }

            $name = $token[1] ?? '';

            if (!$type instanceof RecordType)
                throw new InvalidArgumentException("'$path': .$name is applied to something that isn't a struct or union");

            $field = null;

            foreach ($this->get($type->id)->fields as $candidate)
                if ($candidate->name === $name)
                    $field = $candidate;

            if ($field === null)
                throw new InvalidArgumentException("'$path': {$this->get($type->id)->type} has no field $name");

            $offset += $field->offset;
            $type = $field->type;
        }

        return [$offset, $type];
    }
}
