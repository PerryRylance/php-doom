<?php

namespace PerryRylance\PhpDoom\Enum;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * Every enum in the program, and the value of every enumerator. C allows two private enums in different files to
 * reuse a name, but the generated PHP has one namespace of constants, so that is refused when it is found.
 */
final class Enumerations
{
    /** @var array<string, array{int, Enumeration}> name => value and the enumeration it is in */
    private array $byName = [];

    /**
     * @param list<Enumeration> $enumerations
     */
    public function __construct(private array $enumerations)
    {
        foreach ($enumerations as $enumeration)
            foreach ($enumeration->constants as $constant)
            {
                if (isset($this->byName[$constant->name]))
                    throw new TransformException("The enumerator {$constant->name} is in both {$this->byName[$constant->name][1]->id} and $enumeration->id");

                $this->byName[$constant->name] = [$constant->value, $enumeration];
            }
    }

    public static function load(string $path): self
    {
        $data = is_file($path) ? file_get_contents($path) : false;

        if ($data === false)
            throw new InvalidArgumentException("Couldn't read $path. Has the enums stage been run?");

        $decoded = json_decode($data, true, 16, JSON_THROW_ON_ERROR);

        if (!is_array($decoded))
            throw new InvalidArgumentException("$path is not a list of enums");

        $enumerations = [];

        foreach ($decoded as $entry)
        {
            if (!is_array($entry))
                throw new InvalidArgumentException("$path has an entry that is not an enum");

            $enumerations []= Enumeration::fromArray($entry);
        }

        return new self($enumerations);
    }

    /**
     * @return list<Enumeration>
     */
    public function all(): array
    {
        return $this->enumerations;
    }

    public function value(string $name): int
    {
        return ($this->byName[$name] ?? throw new InvalidArgumentException("No enumerator is called $name"))[0];
    }

    public function fileOf(string $name): string
    {
        return ($this->byName[$name] ?? throw new InvalidArgumentException("No enumerator is called $name"))[1]->file;
    }

    public function has(string $name): bool
    {
        return isset($this->byName[$name]);
    }
}
