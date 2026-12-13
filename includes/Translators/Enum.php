<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\Clang;
use PerryRylance\PhpDoom\Exceptions\TranslationException;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

class Enum extends Translator
{
    private array $declared = [];

    public function isTranslatable(NodeObjectValue $document, string $path): bool
    {
        return true;
    }

    public function translate(NodeObjectValue $document, string $path): string
    {
        $this->assertKind(Clang::ENUM_DECL, $document, $path);

        $inner = $this->query("$path.inner", $document);

        $lines = [];
        $next = 0; // NB: C semantics, an enumerator without an initialiser is the previous value + 1

        foreach($inner->decode()[0] as $obj)
        {
            if($obj->kind !== Clang::ENUM_CONSTANT_DECL)
                throw new TranslationException("Expected 'kind' to be " . Clang::ENUM_CONSTANT_DECL);

            if($obj->type->qualType !== 'int')
                throw new TranslationException("Expected 'type.qualType' to be " . Clang::INT);

            $name = $obj->name;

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
                $value = $next;

            $next = $value + 1;

            if(isset($this->declared[$name]))
                continue; // NB: Same enum seen from another translation unit

            $lines []= "define('$name', $value);";

            $this->declared[$name] = true;
        }

        return implode(PHP_EOL, $lines);
    }
}
