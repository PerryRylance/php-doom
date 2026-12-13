<?php

use PerryRylance\PhpDoom\Emit\GlobalsEmitter;
use PerryRylance\PhpDoom\Emit\ImageEmitter;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Globals\FunctionTable;
use PerryRylance\PhpDoom\Globals\GlobalCollector;
use PerryRylance\PhpDoom\Globals\GlobalNames;
use PerryRylance\PhpDoom\Globals\ImageBuilder;
use PerryRylance\PhpDoom\Globals\StringCollector;
use PerryRylance\PhpDoom\Globals\ValueTypes;
use PerryRylance\PhpDoom\Layout\ConstantEvaluator;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\ProbeGenerator;
use PerryRylance\PhpDoom\Struct\StructCodec;
use PerryRylance\PhpDoom\Log;

require_once 'vendor/autoload.php';

$match = (new GlobalCollector('external/doom/linuxdoom-1.10'))->collect('build/index', 'build/objects');

// NB: The functions we translate are the ones the reduce stage wrote a file for. A pointer to any other is an error
$functionNames = [];

foreach (glob('build/index/functions/*/*.json') ?: [] as $file)
    $functionNames []= basename($file, '.json');

if ($functionNames === [])
    throw new TransformException('There are no functions in build/index/functions. Has the reduce stage been run?');

$literals = (new StringCollector())->collect('build/index/functions');
$image = (new ImageBuilder(new FunctionTable($functionNames)))->build($match, $literals);

Log::info(sprintf(
    'Placed %d globals in memory: %d bytes of data, to address %d. %d initial values for the others, %d functions pointed at',
    count($image->addresses),
    strlen($image->image),
    $image->end,
    count($image->values),
    count($image->functions)
));

$names = new GlobalNames([
    ...array_map(fn($d) => $d->variable, array_values($match->data)),
    ...$match->undefined
]);

if (!is_dir('build/php') && !mkdir('build/php', 0777, true))
    throw new TransformException("Couldn't make build/php");

// NB: What the translator needs to know about the program's data, so that it doesn't have to work it out again
$known = [];

foreach (array_merge(array_map(fn($d) => $d->variable, array_values($match->data))) as $variable)
    if ($variable->scope !== \PerryRylance\PhpDoom\Index\Scope::Local && $variable->scope !== \PerryRylance\PhpDoom\Index\Scope::Parameter)
        $known[$variable->key] = ['constant' => $names->constantOf($variable->key), 'tier' => $variable->tier()];

if (file_put_contents('build/index/globals.json', json_encode($known, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) === false)
    throw new TransformException("Couldn't write build/index/globals.json");

$strings = [];

foreach ($image->strings as $literal => $address)
    $strings []= [base64_encode($literal), $address];

if (file_put_contents('build/index/strings.json', json_encode($strings, JSON_THROW_ON_ERROR)) === false)
    throw new TransformException("Couldn't write build/index/strings.json");

$source = (new ImageEmitter($names))->emit($image);

if (file_put_contents('build/php/Image.php', $source) === false)
    throw new TransformException("Couldn't write build/php/Image.php");

Log::info(sprintf('Wrote build/php/Image.php (%d bytes)', strlen($source)));

// Tiers 1 and 2: the initial bytes, decoded by type into the values the generated program starts with.
$declarations = json_decode((string) file_get_contents('build/index/declarations.json'), false, 1024, JSON_THROW_ON_ERROR);

if (!is_array($declarations))
    throw new TransformException('build/index/declarations.json is not a list');

$generator = new ProbeGenerator((string) getcwd());
$generator->generate(array_values(array_filter($declarations, fn(mixed $d) => $d instanceof stdClass)));

unset($declarations);

$flags = shell_exec('bash scripts/clang-flags.sh');

if (!is_string($flags))
    throw new TransformException("Couldn't run scripts/clang-flags.sh");

$arguments = array_values(array_filter(explode("\n", $flags), fn(string $line) => $line !== ''));
$arguments []= '-w';

$layouts = Layouts::load('build/index/layouts.json');
$codec = new StructCodec($layouts);

// NB: The platform layer is written by hand (docs/WORKING-PLAN.md, step 25), against X11 types we don't keep, so its
// globals are not translated. Everything else has to be.
const PLATFORM = ['i_video', 'i_sound', 'i_net', 'i_system'];

$plain = [];
$platform = 0;

foreach ($match->data as $key => $item)
{
    if ($item->variable->tier() === 3)
        continue;

    if (in_array(basename($item->source, '.c'), PLATFORM, true))
        $platform++;
    else
        $plain[$key] = $item;
}

$types = (new ValueTypes(
    $generator->resolver(),
    $layouts,
    new ConstantEvaluator($arguments, getenv('CLANG') ?: 'clang'),
    'build/probes/data',
    (string) getcwd()
))->resolve($plain);

$initial = [];

foreach ($plain as $key => $item)
    $initial[$key] = $codec->decodeType($types[$key], $image->values[$key] ?? throw new TransformException("No initial value for $key"));

$globals = (new GlobalsEmitter($names))->emit($initial);

if (file_put_contents('build/php/Globals.php', $globals) === false)
    throw new TransformException("Couldn't write build/php/Globals.php");

Log::info(sprintf('Wrote build/php/Globals.php (%d globals, %d bytes; %d belong to the platform layer, which is hand-written)', count($initial), strlen($globals), $platform));
