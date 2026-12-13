<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\FunctionTranslator;
use Tests\TestCase;

class FunctionTranslatorTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function function(string $name, array $body, string $type = 'int ()'): array
    {
        return ['kind' => 'FunctionDecl', 'id' => "f:$name", 'name' => $name, 'type' => ['qualType' => $type], 'inner' => [$body]];
    }

    /**
     * @return array<string, mixed>
     */
    private function literal(string $value): array
    {
        return ['kind' => 'IntegerLiteral', 'type' => ['qualType' => 'int'], 'value' => $value];
    }

    private function translator(): FunctionTranslator
    {
        return new FunctionTranslator(new FixtureEnvironment(['inner' => []]));
    }

    public function testItWritesAFunction(): void
    {
        $php = $this->translator()->translate($this->function('answer', ['kind' => 'CompoundStmt', 'inner' => [['kind' => 'ReturnStmt', 'inner' => [$this->literal('42')]]]]));

        $this->assertSame("function answer(): int\n{\n    return 42;\n}\n", $php);
    }

    public function testWhatIsNotTranslatedYetIsAnErrorThatNamesTheFunctionAndTheNode(): void
    {
        $body = ['kind' => 'CompoundStmt', 'inner' => [['kind' => 'ReturnStmt', 'inner' => [['kind' => 'OffsetOfExpr', 'loc' => ['line' => 12]]]]]];

        try
        {
            $this->translator()->translate($this->function('broken', $body));
            $this->fail('Should have refused');
        }
        catch (TransformException $e)
        {
            $this->assertStringContainsString('broken', $e->getMessage());
            $this->assertStringContainsString('OffsetOfExpr', $e->getMessage());
            $this->assertStringContainsString('line 12', $e->getMessage());
            $this->assertStringContainsString('not translated yet', $e->getMessage());
        }
    }

    public function testGotoIsRefusedForNow(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/goto/');

        $this->translator()->translate($this->function('jumpy', ['kind' => 'CompoundStmt', 'inner' => [['kind' => 'GotoStmt']]]));
    }

    public function testAFunctionWithoutABodyIsAnError(): void
    {
        $this->expectException(TransformException::class);

        $this->translator()->translate(['kind' => 'FunctionDecl', 'name' => 'declared', 'type' => ['qualType' => 'int ()'], 'inner' => []]);
    }

    public function testAnIntegerLiteralTooBigForAPhpIntIsRefused(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/too big/');

        $this->translator()->translate($this->function('big', ['kind' => 'CompoundStmt', 'inner' => [['kind' => 'ReturnStmt', 'inner' => [$this->literal('99999999999999999999')]]]]));
    }

    public function testItRecordsWhatItCalls(): void
    {
        $call = [
            'kind' => 'CallExpr',
            'type' => ['qualType' => 'int'],
            'inner' => [
                ['kind' => 'ImplicitCastExpr', 'castKind' => 'FunctionToPointerDecay', 'type' => ['qualType' => 'int (*)()'], 'inner' => [['kind' => 'DeclRefExpr', 'type' => ['qualType' => 'int ()'], 'referencedDecl' => ['kind' => 'FunctionDecl', 'name' => 'other', 'id' => 'f:other']]]],
            ]
        ];

        $translator = $this->translator();
        $php = $translator->translate($this->function('caller', ['kind' => 'CompoundStmt', 'inner' => [['kind' => 'ReturnStmt', 'inner' => [$call]]]]));

        $this->assertStringContainsString('return other();', $php);
        $this->assertSame(['other'], $translator->calls());
    }
}
