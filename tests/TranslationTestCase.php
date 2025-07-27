<?php

namespace Tests;

use PerryRylance\PhpDoom\Translators\Translator;
use Remorhaz\JSON\Data\Value\DecodedJson;

class TranslationTestCase extends TestCase
{
    protected function assertDefined(string $name): void
    {
        $this->assertTrue(defined($name));
    }

    protected function evaluateTranslation(string $jsonFile, Translator $translator, ?string $path = '$'): void
    {
        $data = file_get_contents($jsonFile);
        $json = json_decode($data);

        $factory = DecodedJson\NodeValueFactory::create();
        $document = $factory->createValue($json);

        $php = $translator->translate($document, $path);

        eval($php);
    }
}
