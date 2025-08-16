<?php

namespace PerryRylance\PhpDoom\Contexts;

use InvalidArgumentException;
use PerryRylance\PhpDoom\AstDocument;
use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\Scanners\Scanner;
use PerryRylance\PhpDoom\Translators\Translator;

abstract class Context
{
    private readonly array $pathsByFilename;

    public function __construct(
        private Scanner $scanner,
        private string $destination,
        private ?string $source = null
    )
    {
        if($source === null)
            $this->source = 'build/ast/*.ast.json';
    }

    final protected function log(string $message): void
    {
        Log::info("\033[32m" . static::class . "\033[0m :- $message");
    }

    private function scan(): void
    {
        $pathsByFilename = [];

        foreach(glob($this->source) as $filename)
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

        $source = $this->transform();

        $this->log("Writing {$this->destination}");

        file_put_contents($this->destination, $source);
    }
}
