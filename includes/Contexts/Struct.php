<?php

namespace PerryRylance\PhpDoom\Contexts;

use LogicException;
use PerryRylance\PhpDoom\Exceptions\TransformException;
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

    protected function transform(): string
    {
        // $lines = ["<?php"];
        // $translator = new StructTranslator();

        $dependenciesByIdentifier = [];

        $this->forEachPath(function(string $path, NodeObjectValue $node) use (&$dependenciesByIdentifier) {

            $obj = $this->query($path, $node)->decode()[0];
            $record = $this->queryWhereId($obj->inner[0]->ownedTagDecl->id, $node)->decode()[0];

            if(isset($dependenciesByIdentifier[$obj->name]))
                throw new TransformException("Duplicate identifier {$obj->name}");

            $dependenciesByIdentifier[$obj->name] = [];

            foreach($record->inner as $field)
            {
                if(!property_exists($field->type, 'typeAliasDeclId'))
                    continue; // NB: Probably a simple type

                $ref = $this->queryWhereId($field->type->typeAliasDeclId, $node)->decode()[0];

                if(!preg_match('/^struct /', $ref->type->qualType))
                    throw new TransformException('Expected referenced declaration to be a struct');

                if(array_search($field->type->qualType, $dependenciesByIdentifier[$obj->name]) !== false)
                    continue; // NB: Already added

                $dependenciesByIdentifier[$obj->name] []= $field->type->qualType;
            }

        });

        return "";
    }

}
