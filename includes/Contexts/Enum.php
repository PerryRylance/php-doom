<?php

namespace PerryRylance\PhpDoom\Contexts;

use PerryRylance\PhpDoom\Contexts\Context;
use PerryRylance\PhpDoom\Scanners\Enum as EnumScanner;
use PerryRylance\PhpDoom\Translators\Enum as EnumTranslator;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

class Enum extends Context
{
    public function __construct()
    {
        parent::__construct(
            new EnumScanner,
            'build/php/enums.php'
        );
    }

    protected function transform(): string
    {
        $lines = ["<?php"];
        $translator = new EnumTranslator();

        $this->forEachPath(function(string $path, NodeObjectValue $node) use (&$lines, $translator) {

            $line = $translator->translate($node, $path);

            if(!empty($line))
                $lines []= $line;

        });

        return implode(PHP_EOL, $lines);
    }
}
