<?php

namespace PerryRylance\PhpDoom\Contexts;

use InvalidArgumentException;
use PerryRylance\PhpDoom\AstDocument;
use PerryRylance\PhpDoom\Exceptions\ContextException;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Exceptions\TranslationException;
use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\LogMessageType;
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

    final protected function log(string $message, LogMessageType $type = LogMessageType::INFO): void
    {
        $prefix = "\033[90;40m" . static::class . "\033[0m :- ";

        switch($type)
        {
            case LogMessageType::WARNING:
                Log::info("$prefix\033[30;43m$message\033[0m");
                break;
            
            case LogMessageType::ERROR:
                Log::info("$prefix\033[97;41m$message\033[0m");
                break;

            default:
                Log::info($prefix . $message);
                break;
        }

    }

    private function scan(): void
    {
        $pathsByFilename = [];

        foreach(glob($this->source) as $filename)
        {
            $this->log("Scanning $filename for paths of interest");

            $pathsByFilename[$filename] = $this->scanner->paths($filename);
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
                try{
                    $callback($path, $document);
                }catch(TranslationException | TransformException $e) {
                    // NB: Help pinpoint these for debugging
                    $this->log(get_class($e) . " ($filename @ $path): " . $e->getMessage(), LogMessageType::ERROR);
                    exit(1);
                }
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
