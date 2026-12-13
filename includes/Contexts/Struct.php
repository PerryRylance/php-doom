<?php

namespace PerryRylance\PhpDoom\Contexts;

use LogicException;
use MJS\TopSort\Implementations\StringSort;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\Scanners\Struct as StructScanner;
use PerryRylance\PhpDoom\Traits\QueriesJsonDocument;
use PerryRylance\PhpDoom\Translators\Struct as StructTranslator;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

class Struct extends Context
{
    use QueriesJsonDocument;

    public function __construct(?string $destination = null, ?string $source = null)
    {
        parent::__construct(
            new StructScanner,
            $destination ?? 'build/php/structs.php',
            $source
        );
    }

    private function getDependencies(object $obj, NodeObjectValue $node): array
    {
        $result = [];

        $record = $this->queryWhereId($obj->inner[0]->ownedTagDecl->id, $node)->decode()[0];

        foreach($record->inner as $field)
        {
            if(!property_exists($field->type, 'typeAliasDeclId'))
                continue; // NB: Probably a simple type

            $ref = $this->queryWhereId($field->type->typeAliasDeclId, $node)->decode()[0];

            if(preg_match('/^enum /', $ref->type->qualType))
                continue; // NB: Enums will be declared first in the PHP build, and are all simple types anyways. No need to have them as dependencies

            if(!preg_match('/^struct /', $ref->type->qualType))
                throw new TransformException('Expected referenced declaration to be a struct');

            if(array_search($field->type->qualType, $result) !== false)
                continue; // NB: Already added

            $result []= $field->type->qualType;
        }

        return $result;
    }

    protected function transform(): string
    {
        $translator = new StructTranslator();
        $sorter = new StringSort();

        $translationsByIdentifier = [];

        $this->forEachPath(function(string $path, NodeObjectValue $node) use (&$translationsByIdentifier, $translator, $sorter) {

            $obj = $this->query($path, $node)->decode()[0];
            
            if(isset($translationsByIdentifier[$obj->name]))
                throw new TransformException("Duplicate identifier {$obj->name}");

            $this->log("Translating {$obj->name}");

            if(!$translator->isTranslatable($node, $path))
                return; // NB: Skip things like implicit structs

            $translationsByIdentifier[$obj->name] = $translator->translate($node, $path);

            $this->log("Finding dependencies for {$obj->name}");

            $sorter->add($obj->name, $this->getDependencies($obj, $node));

        });

        $this->log("Building dependency graph");

        $order = $sorter->sort();

        $result = "<?php" . PHP_EOL . PHP_EOL;

        foreach($order as $identifier)
            $result .= $translationsByIdentifier[$identifier] . PHP_EOL . PHP_EOL;

        return $result;
    }

}
