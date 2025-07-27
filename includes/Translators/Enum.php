<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\Clang;
use PerryRylance\PhpDoom\Exceptions\TranslationException;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;
use Remorhaz\JSON\Path\Processor\Processor;
use Remorhaz\JSON\Path\Query\QueryFactory;

class Enum
{
    public function translate(NodeObjectValue $document, string $path)
    {
        $processor = Processor::create();
        $factory = QueryFactory::create();

        $kind = $processor->select( $factory->createQuery("$path.kind"), $document );

        if($kind->decode()[0] !== Clang::ENUM_DECL)
            throw new TranslationException("Expected 'kind' to be " . Clang::ENUM_DECL);

        $inner = $processor->select( $factory->createQuery("$path.inner"), $document );

        $lines = [];
        $value = 0;

        foreach($inner->decode()[0] as $obj)
        {
            if($obj->kind !== Clang::ENUM_CONSTANT_DECL)
                throw new TranslationException("Expected 'kind' to be " . Clang::ENUM_CONSTANT_DECL);

            if($obj->type->qualType !== 'int')
                throw new TranslationException("Expected 'type.qualType' to be " . Clang::INT);

            $name = $obj->name;
            $lines []= "define('$name', $value);";
            $value++;
        }

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }
}
