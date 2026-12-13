<?php

namespace PerryRylance\PhpDoom\Reduce;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use stdClass;

/**
 * Typed access to the stdClass trees that json_decode() makes of a clang AST.
 *
 * Anything that isn't the shape we expect is an error, not a silent null, so that a
 * different clang version fails loudly rather than producing a quietly wrong reduction.
 */
final class Json
{
    public static function optString(stdClass $object, string $key): ?string
    {
        if (!property_exists($object, $key))
            return null;

        $value = $object->$key;

        if (!is_string($value))
            throw new TransformException("Expected '$key' to be a string");

        return $value;
    }

    public static function string(stdClass $object, string $key): string
    {
        $value = self::optString($object, $key);

        if ($value === null)
            throw new TransformException("Expected '$key' to be present");

        return $value;
    }

    public static function optBool(stdClass $object, string $key): ?bool
    {
        if (!property_exists($object, $key))
            return null;

        $value = $object->$key;

        if (!is_bool($value))
            throw new TransformException("Expected '$key' to be a boolean");

        return $value;
    }

    public static function optInt(stdClass $object, string $key): ?int
    {
        if (!property_exists($object, $key))
            return null;

        $value = $object->$key;

        if (!is_int($value))
            throw new TransformException("Expected '$key' to be an integer");

        return $value;
    }

    public static function optObject(stdClass $object, string $key): ?stdClass
    {
        if (!property_exists($object, $key))
            return null;

        $value = $object->$key;

        if (!$value instanceof stdClass)
            throw new TransformException("Expected '$key' to be an object");

        return $value;
    }

    /**
     * The 'inner' nodes of a node, or an empty list if it has none.
     *
     * @return list<stdClass>
     */
    public static function children(stdClass $node): array
    {
        if (!property_exists($node, 'inner'))
            return [];

        $inner = $node->inner;

        if (!is_array($inner))
            throw new TransformException("Expected 'inner' to be an array");

        $children = [];

        foreach ($inner as $child)
        {
            if (!$child instanceof stdClass)
                throw new TransformException("Expected every 'inner' entry to be an object");

            $children []= $child;
        }

        return $children;
    }
}
