<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Index\Variable;

/**
 * Reads the compiled objects and the variable index from disk and pairs them up.
 */
final class GlobalCollector
{
    /**
     * @param string $sourceDirectory where the C files are, project-relative: an object `x.o` is for `<this>/x.c`
     */
    public function __construct(private string $sourceDirectory) {}

    public function collect(string $indexDirectory, string $objectsDirectory): GlobalMatch
    {
        $json = is_file("$indexDirectory/variables.json") ? file_get_contents("$indexDirectory/variables.json") : false;

        if ($json === false)
            throw new TransformException("Couldn't read $indexDirectory/variables.json. Has the index stage been run?");

        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

        if (!is_array($decoded))
            throw new TransformException("$indexDirectory/variables.json is not a list");

        $variables = [];

        foreach ($decoded as $entry)
        {
            if (!is_array($entry))
                throw new TransformException("$indexDirectory/variables.json has an entry that is not a variable");

            $variables []= Variable::fromArray($entry);
        }

        unset($json, $decoded);

        $paths = glob("$objectsDirectory/*.o") ?: [];

        if ($paths === [])
            throw new TransformException("There are no objects in $objectsDirectory. Has the objects stage been run?");

        $objects = [];

        foreach ($paths as $path)
        {
            $bytes = file_get_contents($path);

            if ($bytes === false)
                throw new TransformException("Couldn't read $path");

            $objects[rtrim($this->sourceDirectory, '/') . '/' . basename($path, '.o') . '.c'] = ElfObject::parse($bytes);
        }

        return (new GlobalMatcher())->match($variables, $objects);
    }
}
