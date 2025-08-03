<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\Exceptions\TranslationException;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeArrayValue;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;
use Remorhaz\JSON\Path\Processor\Processor;
use Remorhaz\JSON\Path\Processor\Result\SelectResultInterface;
use Remorhaz\JSON\Path\Query\QueryFactory;

abstract class Translator
{
    private Processor $processor;
    private QueryFactory $queryFactory;

    public function __construct()
    {
        $this->processor = Processor::create();
        $this->queryFactory = QueryFactory::create();
    }

    abstract public function translate(NodeObjectValue $document, string $path): string;

    final protected function query(string $path, NodeObjectValue | NodeArrayValue $document): SelectResultInterface
    {
        return $this->processor->select( $this->queryFactory->createQuery("$path"), $document );
    }

    final protected function assertKind(string $expected, NodeObjectValue | NodeArrayValue $document, string $path): void
    {
        $kind = $this->query("$path.kind", $document);

        if($kind->decode()[0] !== $expected)
            throw new TranslationException("Expected 'kind' to be '$kind'");
    }
}
