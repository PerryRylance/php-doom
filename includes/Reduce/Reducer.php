<?php

namespace PerryRylance\PhpDoom\Reduce;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;

/**
 * Reduces every raw AST to the small artefacts everything else works from:
 *
 *   declarations.json            the project's declarations, deduped across translation units
 *   functions/<file>/<name>.json    one function definition, with its body
 *   initialisers/<file>/<name>.json one variable's initialiser
 *
 * Translation units are read one at a time and reduced immediately, so peak memory is that of
 * decoding the single largest raw AST, not of all of them.
 */
final class Reducer
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param list<string> $projectRoots path prefixes of the files whose declarations to keep
     */
    public function __construct(private array $projectRoots) {}

    public function run(string $astGlob, string $outputDir): ReductionReport
    {
        $files = glob($astGlob);

        if ($files === false || $files === [])
            throw new TransformException("No ASTs found matching $astGlob");

        sort($files);

        $this->clean($outputDir);

        $report = new ReductionReport();

        /** @var array<string, array{string, int, string}> $declarations identity => [file, offset, encoded] */
        $declarations = [];
        $written = [];

        $reducer = new TranslationUnitReducer($this->projectRoots);

        foreach ($files as $file)
        {
            Log::info("Reducing $file");

            $unit = $reducer->reduce($this->decode($file));
            $report->translationUnits++;

            foreach ($unit->declarations as $id => $node)
            {
                $report->declarationsSeen++;

                $encoded = json_encode($node, self::JSON_FLAGS);
                $location = $unit->locations[$id];

                if (isset($declarations[$id]))
                {
                    // NB: The same declaration, seen from another translation unit. It should be identical
                    if ($declarations[$id][2] !== $encoded)
                        $report->variants[$id] = ($report->variants[$id] ?? 0) + 1;

                    continue;
                }

                $declarations[$id] = [$location->originFile(), $location->originOffset(), $encoded];
            }

            foreach ([['functions', $unit->functions], ['initialisers', $unit->initialisers]] as [$directory, $nodes])
                foreach ($nodes as $id => $node)
                {
                    if (isset($written[$id]))
                        continue; // NB: Defined in a header, so seen from more than one translation unit

                    $written[$id] = true;

                    $report->bytes += $this->writeNode($outputDir, $directory, $unit->locations[$id], $node);

                    if ($directory === 'functions')
                        $report->functions++;
                    else
                        $report->initialisers++;
                }

            $report->peakMemory = max($report->peakMemory, memory_get_peak_usage(true));

            unset($unit);
        }

        uasort($declarations, fn(array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $report->declarations = count($declarations);

        $encoded = array_map(fn(array $declaration) => $declaration[2], array_values($declarations));
        $contents = "[\n" . implode(",\n", $encoded) . "\n]\n";

        $this->write("$outputDir/declarations.json", $contents);
        $report->bytes += strlen($contents);

        return $report;
    }

    private function decode(string $file): stdClass
    {
        $data = file_get_contents($file);

        if ($data === false)
            throw new TransformException("Couldn't read $file");

        $decoded = json_decode($data, false, 1024, JSON_THROW_ON_ERROR);

        if (!$decoded instanceof stdClass)
            throw new TransformException("$file is not a JSON object");

        return $decoded;
    }

    private function writeNode(string $outputDir, string $directory, ResolvedLocation $location, stdClass $node): int
    {
        $name = Json::string($node, 'name');

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1)
            throw new TransformException("Not safe to use '$name' as a file name");

        $stem = pathinfo($location->originFile(), PATHINFO_FILENAME);
        $contents = json_encode($node, self::JSON_FLAGS) . "\n";

        $this->write("$outputDir/$directory/$stem/$name.json", $contents);

        return strlen($contents);
    }

    private function write(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory))
            throw new TransformException("Couldn't create $directory");

        if (file_put_contents($path, $contents) === false)
            throw new TransformException("Couldn't write $path");
    }

    /**
     * Removes what an earlier run left behind: only .json files, and then directories that are left empty.
     */
    private function clean(string $outputDir): void
    {
        if (!is_dir($outputDir))
            return;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($outputDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry)
        {
            if (!$entry instanceof \SplFileInfo)
                continue;

            if ($entry->isDir())
                @rmdir($entry->getPathname()); // NB: Only succeeds if empty
            elseif ($entry->getExtension() === 'json')
                unlink($entry->getPathname());
        }
    }
}
