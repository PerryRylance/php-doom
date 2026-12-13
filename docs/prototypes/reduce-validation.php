<?php
// Validates the reducer's file and line tracking against the real source, independently of the reducer's own logic:
// for every named declaration, the source file read at the resolved (file, offset) must contain the declaration's
// name there, and the resolved line must be the line you get by counting newlines up to that offset.
//
// Run (needs the image, whose build generates /app/build/ast):
//   docker run -i --rm php-doom php -d memory_limit=512M < docs/prototypes/reduce-validation.php
require '/app/vendor/autoload.php';
chdir('/app');

use PerryRylance\PhpDoom\Reduce\TranslationUnitReducer;

$cache = []; $stats = ['checked' => 0, 'name ok' => 0, 'name mismatch' => 0, 'line ok' => 0, 'line mismatch' => 0, 'unreadable' => 0];
$examples = []; $unreadable = []; $byOrigin = ['project' => 0, 'system' => 0];
const CHECK = ['VarDecl', 'FunctionDecl', 'TypedefDecl', 'FieldDecl', 'ParmVarDecl', 'EnumConstantDecl'];

$observer = function (string $file, int $offset, int $line, string $kind, string $name) use (&$cache, &$stats, &$examples, &$byOrigin, &$unreadable): void {
    if ($name === '' || !in_array($kind, CHECK, true)) return;
    if (!isset($cache[$file])) { if (count($cache) > 40) $cache = []; $cache[$file] = is_file($file) ? file_get_contents($file) : false; }
    $src = $cache[$file];
    $byOrigin[str_contains($file, 'linuxdoom') ? 'project' : 'system']++;
    if ($src === false) { $stats['unreadable']++; $unreadable[$file] = ($unreadable[$file] ?? 0) + 1; return; }
    $stats['checked']++;
    if (substr($src, $offset, strlen($name)) === $name) $stats['name ok']++;
    else { $stats['name mismatch']++; if (count($examples) < 8) $examples[] = "name   $file:$offset $kind $name  found '" . substr($src, $offset, 20) . "'"; }
    $expected = 1 + substr_count($src, "\n", 0, $offset);
    if ($expected === $line) $stats['line ok']++;
    else { $stats['line mismatch']++; if (count($examples) < 8) $examples[] = "line   $file:$offset $kind $name  resolved $line, actual $expected"; }
};

$reducer = new TranslationUnitReducer(['external/doom/linuxdoom-1.10/'], $observer);
foreach (glob('build/ast/*.ast.json') as $f) { $reducer->reduce(json_decode(file_get_contents($f), false, 1024, JSON_THROW_ON_ERROR)); }
print_r($stats); print_r($byOrigin);
foreach ($examples as $e) echo "  $e\n";
arsort($unreadable); echo "unreadable files:\n"; foreach (array_slice($unreadable, 0, 8, true) as $f => $n) echo "  $n  $f\n";
