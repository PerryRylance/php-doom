<?php

namespace Tests;

use PerryRylance\PhpDoom\Scanners\Scanner;
use PerryRylance\PhpDoom\Traits\DeserializesJsonDocument;
use PerryRylance\PhpDoom\Translators\Translator;

class TranslationTestCase extends TestCase
{
    use DeserializesJsonDocument;

    protected function evaluateTranslation(string $jsonFile, Translator $translator, ?string $path = '$'): void
    {
        $document = $this->createDocument($jsonFile);

        $php = $translator->translate($document, $path);

        eval($php);
    }

    protected function assertExclusivelyScansPath(string $expected, Scanner $scanner, string $jsonFile): void
    {
        $paths = $scanner->paths($jsonFile);

        $this->assertCount(1, $paths);
        $this->assertEquals($expected, $paths[0]);
    }
}
