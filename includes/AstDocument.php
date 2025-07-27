<?php

namespace PerryRylance\PhpDoom;

use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeValueFactory;

class AstDocument
{
    public static function create(string $jsonFile): NodeObjectValue
    {
        $data = file_get_contents($jsonFile);
        $json = json_decode($data, flags: JSON_THROW_ON_ERROR);

        $factory = NodeValueFactory::create();
        $document = $factory->createValue($json);

        return $document;
    }
}
