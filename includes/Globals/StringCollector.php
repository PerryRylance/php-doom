<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\CString;

/**
 * The string literals in function bodies. A literal in an initialiser comes with the compiled data (a relocation), but one in
 * a function is in code the translator writes, so it has to be given an address with the rest of the data.
 */
final class StringCollector
{
    /**
     * @param string $directory build/index/functions: one file per function
     * @return list<string> each literal once, in order of first use (by file then function name, so it doesn't depend on the filesystem)
     */
    public function collect(string $directory): array
    {
        $files = glob("$directory/*/*.json") ?: [];
        sort($files);

        $found = [];

        foreach ($files as $file)
        {
            $json = file_get_contents($file);

            if ($json === false)
                throw new TransformException("Couldn't read $file");

            $this->walk(json_decode($json, true, 1024, JSON_THROW_ON_ERROR), $found);
        }

        return array_keys($found);
    }

    /**
     * @param array<string, true> $found
     */
    private function walk(mixed $node, array &$found): void
    {
        if (!is_array($node))
            return;

        if (($node['kind'] ?? null) === 'StringLiteral' && is_string($node['value'] ?? null))
            $found[CString::decode($node['value'])] = true;

        foreach ($node as $child)
            if (is_array($child))
                $this->walk($child, $found);
    }
}
