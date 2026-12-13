<?php

namespace PerryRylance\PhpDoom\Layout;

use InvalidArgumentException;

/**
 * The size, alignment, fields and field types of one struct or union, as clang lays it out for the target.
 */
final readonly class Layout
{
    /**
     * @param string $type how C names it, e.g. `struct foo_s`, `foo_t`, or for something nested `__typeof__(((foo_t *) 0)->bar)`
     * @param list<LayoutField> $fields in declaration order
     * @param list<string> $aliases the typedefs that are other names for it (`mobj_t` for `struct mobj_s`)
     */
    public function __construct(
        public string $id,
        public string $type,
        public bool $isUnion,
        public int $size,
        public int $align,
        public array $fields,
        public array $aliases = []
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'kind' => $this->isUnion ? 'union' : 'struct',
            'size' => $this->size,
            'align' => $this->align,
            'aliases' => $this->aliases,
            'fields' => array_map(fn(LayoutField $f) => [
                'name' => $f->name,
                'offset' => $f->offset,
                'size' => $f->size,
                'type' => $f->type->toArray()
            ], $this->fields)
        ];
    }

    /**
     * @param array<mixed> $data as toArray() makes it
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $type = $data['type'] ?? null;
        $kind = $data['kind'] ?? null;
        $size = $data['size'] ?? null;
        $align = $data['align'] ?? null;
        $aliases = $data['aliases'] ?? null;
        $fields = $data['fields'] ?? null;

        if (!is_string($id) || !is_string($type) || !in_array($kind, ['struct', 'union'], true) || !is_int($size) || !is_int($align) || !is_array($aliases) || !is_array($fields))
            throw new InvalidArgumentException('Not a layout');

        $parsed = [];

        foreach ($fields as $field)
        {
            if (!is_array($field) || !is_string($field['name'] ?? null) || !is_int($field['offset'] ?? null) || !is_int($field['size'] ?? null) || !is_array($field['type'] ?? null))
                throw new InvalidArgumentException("Not a field of $type");

            $parsed []= new LayoutField($field['name'], $field['offset'], $field['size'], FieldType::fromArray($field['type']));
        }

        $names = [];

        foreach ($aliases as $alias)
        {
            if (!is_string($alias))
                throw new InvalidArgumentException("Not an alias of $type");

            $names []= $alias;
        }

        return new self($id, $type, $kind === 'union', $size, $align, $parsed, $names);
    }
}
