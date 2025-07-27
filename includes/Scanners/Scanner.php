<?php

namespace PerryRylance\PhpDoom\Scanners;

use Remorhaz\JSON\Data\Path\Path;
use Remorhaz\JSON\Path\Query\QueryFactory;
use Remorhaz\JSON\Data\Value\DecodedJson;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;
use Remorhaz\JSON\Path\Processor\PathEncoder;
use Remorhaz\JSON\Path\Processor\Processor;

abstract class Scanner
{
    abstract protected function getQuery(): string;

    protected function whereKind(string $kind): string
    {
        return "$.inner[?(@.kind == '$kind')]";

        // NB: Recursive, hangs
        // return "$..[?(@.kind == '$kind')]";
    }

    public function paths(NodeObjectValue $document): array
    {
        $query = $this->getQuery();
        $processor = Processor::create();

        $results = $processor->select( QueryFactory::create()->createQuery($query), $document )->get();
        $encoder = new PathEncoder();

        return array_map(fn(NodeObjectValue $obj) => $encoder->encodePath($obj->getPath()), $results);
    }
}
