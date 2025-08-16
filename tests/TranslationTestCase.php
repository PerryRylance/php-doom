<?php

namespace Tests;

use PerryRylance\PhpDoom\Scanners\Scanner;
use PerryRylance\PhpDoom\Translators\Translator;
use Remorhaz\JSON\Data\Value\DecodedJson;
use Remorhaz\JSON\Data\Value\NodeValueInterface;

class TranslationTestCase extends TestCase
{
    protected function createDocument(string $jsonFile): NodeValueInterface
    {
        $data = file_get_contents($jsonFile);
        $json = json_decode($data);

        $factory = DecodedJson\NodeValueFactory::create();
        $document = $factory->createValue($json);
        
        return $document;
    }

    protected function evaluateTranslation(string $jsonFile, Translator $translator, ?string $path = '$'): void
    {
        $document = $this->createDocument($jsonFile);

        $php = $translator->translate($document, $path);

        eval($php);
    }

    protected function assertExclusivelyScansPath(string $expected, Scanner $scanner, string $jsonFile): void
    {
        $document = $this->createDocument($jsonFile);

        $paths = $scanner->paths($document);

        $this->assertCount(1, $paths);
        $this->assertEquals($expected, $paths[0]);
    }
}
