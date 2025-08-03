<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\AstBatchTransformer;
use PerryRylance\PhpDoom\Clang;
use PerryRylance\PhpDoom\Exceptions\TranslationException;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeArrayValue;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;
use Remorhaz\JSON\Path\Processor\Processor;
use Remorhaz\JSON\Path\Query\QueryFactory;

class Enum extends Translator
{
    private array $declared = [];

    // TODO: Really should only be a NodeObjectValue, but some arrays are used in tests. This is not a Clang pattern - Clang puts all child nodes in "inner", probs should copy this pattern in the test data
    public function translate(NodeObjectValue | NodeArrayValue $document, string $path): string
    {
        $processor = Processor::create();
        $factory = QueryFactory::create();

        $kind = $processor->select( $factory->createQuery("$path.kind"), $document );

        if($kind->decode()[0] !== Clang::ENUM_DECL)
            throw new TranslationException("Expected 'kind' to be " . Clang::ENUM_DECL);

        $inner = $processor->select( $factory->createQuery("$path.inner"), $document );

        $lines = [];
        $index = 0;

        foreach($inner->decode()[0] as $obj)
        {
            if($obj->kind !== Clang::ENUM_CONSTANT_DECL)
                throw new TranslationException("Expected 'kind' to be " . Clang::ENUM_CONSTANT_DECL);

            if($obj->type->qualType !== 'int')
                throw new TranslationException("Expected 'type.qualType' to be " . Clang::INT);

            $name = $obj->name;

            if(isset($this->declared[$name]))
                continue;

            if(property_exists($obj, 'inner'))
            {
                if($obj->inner[0]->kind !== Clang::CONSTANT_EXPR)
                    throw new TranslationException("Expected 'inner.0.kind' to be " . Clang::CONSTANT_EXPR);

                $constant = $obj->inner[0];

                if($constant->type->qualType === Clang::INT)
                    $value = (int)$constant->value;
                else
                    throw new TranslationException("Unknown qualType '{$constant->type->qualType}'");
            }
            else
                $value = $index++;

            $lines []= "define('$name', $value);";

            $this->declared[$name] = true;
        }

        return implode(PHP_EOL, $lines);
    }
}
