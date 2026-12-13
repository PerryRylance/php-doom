<?php

namespace PerryRylance\PhpDoom\Translators;

use PerryRylance\PhpDoom\Clang;
use PerryRylance\PhpDoom\Exceptions\TranslationException;
use PhpParser\BuilderFactory;
use PhpParser\PrettyPrinter\Standard;
use Remorhaz\JSON\Data\Value\DecodedJson\NodeObjectValue;

class Struct extends Translator
{
    private function getOwnerTagDeclId(NodeObjectValue $document, string $path): string
    {
        $results = $this->query("$path.inner[0].ownedTagDecl.id", $document)->decode();

        if(empty($results))
            throw new TranslationException("Couldn't find ownedTagDecl.id on $path.inner[0]");

        return $results[0];
    }

    private function getRecordDeclInner(NodeObjectValue $document, string $ownerTagDeclId): array
    {
        $results = $this->query("$.inner.[?(@.kind==\"RecordDecl\" && @.id==\"$ownerTagDeclId\")].inner", $document)->decode();

        if(empty($results) || !is_array($results[0]))
            throw new TranslationException('Failed to find corresponding RecordDecl for typedef'); // TODO: Might need to check for actual structs, pretty sure this will try to translate typedef aliases

        return $results[0];
    }

    public function isTranslatable(NodeObjectValue $document, string $path): bool
    {
        $results = $this->query($path, $document)->decode();

        if(empty($results))
            throw new TranslationException("Failed to query $path");

        $obj = $results[0];

        if(property_exists($obj, 'isImplicit') && $obj->isImplicit)
            return false;

        if(preg_match('#^/usr/include/#', $obj->loc->includedFrom->file))
            return false;

        return true;
    }
    
    public function translate(NodeObjectValue $document, string $path): string
    {
        $this->assertKind(Clang::TYPEDEF_DECL, $document, $path);

        $name = $this->query("$path.name", $document)->decode()[0];

        $ownerTagDeclId = $this->getOwnerTagDeclId($document, $path);
        $recordDeclInner = $this->getRecordDeclInner($document, $ownerTagDeclId);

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
