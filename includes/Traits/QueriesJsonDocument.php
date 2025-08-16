<?php

namespace PerryRylance\PhpDoom\Traits;

use Remorhaz\JSON\Path\Processor\Processor;
use Remorhaz\JSON\Path\Processor\Result\SelectResultInterface;
use Remorhaz\JSON\Path\Query\QueryFactory;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

trait QueriesJsonDocument
{
    private bool $initialized = false;
    private Processor $processor;
    private QueryFactory $queryFactory;

    private function init()
    {
        if($this->initialized)
            return;

        $this->processor = Processor::create();
        $this->queryFactory = QueryFactory::create();

        $this->initialized = true;
    }

    final protected function query(string $path, NodeObjectValue $document): SelectResultInterface
    {
        $this->init();

        return $this->processor->select( $this->queryFactory->createQuery("$path"), $document );
    }

    final protected function queryWhereId(string $id, NodeObjectValue $document): SelectResultInterface
    {
        return $this->query('$.inner[?(@.id == "' . $id . '")]', $document);
    }
}
