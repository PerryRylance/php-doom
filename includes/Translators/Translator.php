<?php

namespace PerryRylance\PhpDoom\Translators;

use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

abstract class Translator
{
    abstract public function translate(NodeObjectValue $document, string $path): string;
}
