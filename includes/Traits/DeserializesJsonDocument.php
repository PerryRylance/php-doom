<?php

namespace PerryRylance\PhpDoom\Traits;

use Remorhaz\JSON\Data\Value\DecodedJson;
use Remorhaz\JSON\Data\Value\NodeValueInterface;

trait DeserializesJsonDocument
{
    final protected function createDocument(string $jsonFile): NodeValueInterface
    {
        $data = file_get_contents($jsonFile);
        $json = json_decode($data);

        $factory = DecodedJson\NodeValueFactory::create();
        $document = $factory->createValue($json);
        
        return $document;
    }
}
