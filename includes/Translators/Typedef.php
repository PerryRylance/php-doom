<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\Clang;
use PerryRylance\PhpDoom\Exceptions\TranslationException;
use PhpParser\BuilderFactory;
use PhpParser\PrettyPrinter\Standard;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeArrayValue;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

class Typedef extends Translator
{
    public function translate(NodeObjectValue | NodeArrayValue $document, string $path): string
    {
        $this->assertKind(Clang::TYPEDEF_DECL, $document, $path);

        $name = $this->query("$path.name", $document)->decode()[0];

        $ownerTagDeclId = $this->query("$path.inner[0].ownedTagDecl.id", $document)->decode()[0];

        $recordDeclInner = $this->query("$.inner.[?(@.kind==\"RecordDecl\" && @.id==\"$ownerTagDeclId\")].inner", $document)->decode()[0];

        if(!is_array($recordDeclInner))
            throw new TranslationException('Failed to find corresponding RecordDecl for typedef'); // TODO: Might need to check for actual structs, pretty sure this will try to translate typedef aliases

        $factory = new BuilderFactory();
        $builder = $factory->class($name);

        foreach($recordDeclInner as $property)
        {
            $builder->addStmt(
                $factory
                    ->property($property->name)
                    ->setType($property->type->qualType)
                    ->makePublic()
            );
        }

        $printer = new Standard();
        $source = $printer->prettyPrint([$builder->getNode()]);

        return $source;
    }
}
