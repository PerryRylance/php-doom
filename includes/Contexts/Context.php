<?php

namespace PerryRylance\PhpDoom\Contexts;

use InvalidArgumentException;
use PerryRylance\PhpDoom\AstDocument;
use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\Scanners\Scanner;
use PerryRylance\PhpDoom\Translators\Translator;

abstract class Context
{
    const GLOB_PATTERN = 'build/ast/*.ast.json';

    private readonly array $pathsByFilename;

    public function __construct(
        private Scanner $scanner,
        private string $destination
    ) {}

    final protected function log(string $message): void
    {
        Log::info("\033[32m" . static::class . "\033[0m :- $message");
    }

    private function scan(): void
    {
        $pathsByFilename = [];

        foreach(glob(static::GLOB_PATTERN) as $filename)
        {
            $this->log("Scanning $filename for paths of interest");

            $document = AstDocument::create($filename);

            $pathsByFilename[$filename] = $this->scanner->paths($document);
        }

        $this->pathsByFilename = $pathsByFilename;
    }

    abstract protected function transform(): string;

    final protected function forEachPath(callable $callback): void
    {
        foreach($this->pathsByFilename as $filename => $paths)
        {
            $this->log("Transforming $filename");

            $document = AstDocument::create($filename);

            foreach($paths as $path)
                $callback($path, $document);
        }
    }

    final public function process(): void
    {
        $this->scan();

        $destination = "build/php/{$this->destination}";
        $source = $this->transform();

        $this->log("Writing $destination");

        file_put_contents($destination, $source);
    }
}
