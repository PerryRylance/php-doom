<?php

use PerryRylance\PhpDoom\AstDocument;
use PerryRylance\PhpDoom\Clang;
use PerryRylance\PhpDoom\Scanners\Enum as Scanner;
use PerryRylance\PhpDoom\Translators\Enum as Translator;

require_once 'vendor/autoload.php';

foreach(glob('build/*.ast.json') as $astFilename)
{
    echo "Translating enums from $astFilename..." . PHP_EOL;

    $document = AstDocument::create($astFilename);

    $scanner = new Scanner(); // TODO: Make this take the document instead of loading twice...
    $translator = new Translator();

    $paths = $scanner->paths($document);
    $translations = array_map(fn(string $path) => $translator->translate($document, $path), $paths);

    // TODO: Will need to dedupe :) or add PHP logic

    if(empty($translations))
        continue;

    $source = implode(PHP_EOL, [
        '<?php',
        ...$translations
    ]);

    $destination = "build/" . preg_replace('/\.ast\.json$/', '.enums.php', basename($astFilename));

    file_put_contents($destination, $source);
}
