<?php

namespace PerryRylance\PhpDoom\Reduce;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use stdClass;

/**
 * Makes the 'file' and 'line' of every location in a clang JSON AST explicit.
 *
 * Clang only writes a location's 'file' when it differs from the previous location it wrote, and
 * only writes 'line' when file or line changed. So a node's file can only be known by reading the
 * locations in exactly the order clang wrote them: for each node its 'loc', then 'range.begin' and
 * 'range.end', then its children. Once nodes are split out of that context (as the reducer does)
 * the information would be lost, so this puts it back on every location.
 *
 * To keep the output small, a location in the same file as its enclosing top-level declaration
 * has no 'file'. Top-level declarations always have one.
 */
final class Locations
{
    private ?string $file = null;
    private ?int $line = null;

    /**
     * Resolves the locations of one node, in clang's write order, rewriting them in place.
     *
     * @param ?string $contextFile the file of the enclosing top-level declaration, or null for a top-level node
     * @return ?ResolvedLocation where the node's own 'loc' is, or null if it has none (implicit declarations)
     */
    public function visit(stdClass $node, ?string $contextFile): ?ResolvedLocation
    {
        $loc = Json::optObject($node, 'loc');
        $resolved = $loc === null ? null : $this->location($loc, $contextFile);

        $range = Json::optObject($node, 'range');

        if ($range !== null)
            foreach (['begin', 'end'] as $key)
            {
                $end = Json::optObject($range, $key);

                if ($end !== null)
                    $this->location($end, $contextFile);
            }

        return $resolved;
    }

    private function location(stdClass $location, ?string $contextFile): ?ResolvedLocation
    {
        $spelling = Json::optObject($location, 'spellingLoc');
        $expansion = Json::optObject($location, 'expansionLoc');

        if ($spelling === null && $expansion === null)
            return $this->bare($location, $contextFile);

        // NB: A macro. Clang writes the spelling location first, then the expansion
        $s = $spelling === null ? null : $this->bare($spelling, $contextFile);
        $e = $expansion === null ? null : $this->bare($expansion, $contextFile);

        if ($s === null)
            return $e;

        if ($e === null)
            return $s;

        return new ResolvedLocation($s->file, $s->offset, $s->line, $e->file, $e->offset);
    }

    private function bare(stdClass $location, ?string $contextFile): ?ResolvedLocation
    {
        $offset = Json::optInt($location, 'offset');

        if ($offset === null)
            return null; // NB: An empty location, as written for implicit declarations. Doesn't affect the state

        $file = Json::optString($location, 'file');
        $line = Json::optInt($location, 'line');

        if ($file !== null)
            $this->file = $file;

        if ($line !== null)
            $this->line = $line;

        if ($this->file === null || $this->line === null)
            throw new TransformException('Location at offset ' . $offset . ' appeared before any file or line was established');

        $properties = get_object_vars($location);

        // NB: Include stacks and #line directives aren't needed, and are noise
        unset($properties['includedFrom'], $properties['presumedFile'], $properties['presumedLine']);

        if ($this->file === $contextFile)
            unset($properties['file']);
        else
            $properties['file'] = $this->file;

        $properties['line'] = $this->line;

        // NB: In a fixed order, or the same declaration wouldn't be byte-for-byte identical in two translation
        // units just because clang happened to leave 'file' or 'line' out of one of them
        foreach (array_keys(get_object_vars($location)) as $key)
            unset($location->$key);

        foreach (['offset', 'file', 'line', 'col', 'tokLen'] as $key)
            if (array_key_exists($key, $properties))
            {
                $location->$key = $properties[$key];

                unset($properties[$key]);
            }

        foreach ($properties as $key => $value)
            $location->$key = $value;

        return new ResolvedLocation($this->file, $offset, $this->line);
    }
}
