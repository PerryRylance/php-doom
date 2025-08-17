<?php

namespace PerryRylance\PhpDoom\Scanners;

use Ghostwriter\CaseConverter\CaseConverter;
use PerryRylance\PhpDoom\Traits\DeserializesJsonDocument;
use ReflectionClass;
use Remorhaz\JSON\Path\Query\QueryFactory;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;
use Remorhaz\JSON\Path\Processor\PathEncoder;
use Remorhaz\JSON\Path\Processor\Processor;

abstract class Scanner
{
    use DeserializesJsonDocument;

    abstract protected function getQuery(): string;

    protected function whereKind(string $kind): string
    {
        return "$.inner[?(@.kind == '$kind')]";
    }

    private function getCacheFilename(string $source): string
    {
        $reflect = new ReflectionClass($this);
        $name = $reflect->getShortName();
        $convert = CaseConverter::new();
        $dir = $convert->kebabCase($name);

        $result = preg_replace('#build/ast#', "build/paths/$dir", $source);
        $result = preg_replace('/\(ast\.)?.json$/', ".paths.json", $result);

        return $result;
    }

    private function cache(string $source, array $paths): void
    {
        $filename = $this->getCacheFilename($source);

        $dir = dirname($filename);

        if (!is_dir($dir))
            mkdir($dir, 0777, true);

        file_put_contents($filename, json_encode($paths));
    }

    private function getCache(string $source): ?array
    {
        $filename = $this->getCacheFilename($source);

        if(!file_exists($filename))
            return null;

        return json_decode( file_get_contents($filename) );
    }

    public function paths(string $filename): array
    {
        if($cache = $this->getCache($filename))
            return $cache;

        $document = $this->createDocument($filename);

        $query = $this->getQuery();
        $processor = Processor::create();

        $results = $processor->select( QueryFactory::create()->createQuery($query), $document )->get();
        $encoder = new PathEncoder();

        $result = array_map(fn(NodeObjectValue $obj) => $encoder->encodePath($obj->getPath()), $results);

        $this->cache($filename, $result);

        return $result;
    }
}
