<?php

namespace PerryRylance\PhpDoom\Enum;

use InvalidArgumentException;

/**
 * One C `enum`, with every enumerator's value as clang worked it out.
 */
final readonly class Enumeration
{
    /**
     * @param string|null $name the tag, or the typedef for an anonymous enum, or null if it has neither
     * @param string $file project-relative path of the file that declares it
     * @param list<Enumerator> $constants in declaration order
     */
    public function __construct(
        public string $id,
        public ?string $name,
        public string $file,
        public array $constants
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'file' => $this->file,
            'constants' => array_map(fn(Enumerator $c) => ['name' => $c->name, 'value' => $c->value], $this->constants)
        ];
    }

    /**
     * @param array<mixed> $data as toArray() makes it
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        $file = $data['file'] ?? null;
        $constants = $data['constants'] ?? null;

        if (!is_string($id) || !(is_string($name) || $name === null) || !is_string($file) || !is_array($constants))
            throw new InvalidArgumentException('Not an enumeration');

        $parsed = [];

        foreach ($constants as $constant)
        {
            if (!is_array($constant) || !is_string($constant['name'] ?? null) || !is_int($constant['value'] ?? null))
                throw new InvalidArgumentException("Not an enumerator of $id");

            $parsed []= new Enumerator($constant['name'], $constant['value']);
        }

        return new self($id, $name, $file, $parsed);
    }
}
