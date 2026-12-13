<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\Exceptions\TranslationException;
use PerryRylance\PhpDoom\Traits\QueriesJsonDocument;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;


abstract class Translator
{
    use QueriesJsonDocument;

    abstract public function isTranslatable(NodeObjectValue $document, string $path): bool;
    abstract public function translate(NodeObjectValue $document, string $path): string;

    final protected function assertKind(string $expected, NodeObjectValue $document, string $path): void
    {
        $kind = $this->query("$path.kind", $document);

        if($kind->decode()[0] !== $expected)
            throw new TranslationException("Expected 'kind' to be '$kind'");
    }
}
