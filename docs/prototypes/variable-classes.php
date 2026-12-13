<?php
// PROTOTYPE (throwaway): classifies linuxdoom variables as scalar / array / record and finds which scalars have their
// address taken. Produced the first set of numbers in docs/CONVENTIONS.md ("Where variables live").
// Run (needs the image, whose build generates /app/build/ast):
//   docker run -i --rm php-doom php -d memory_limit=-1 < docs/prototypes/variable-classes.php
// Classify Doom's variables: scalar vs memory, and which scalars have their address taken.
ini_set('memory_limit', '-1');
$globals = []; $locals = []; $addr = []; $byValueStruct = 0; $fnFile = [];

function ty($n) { return $n->type->qualType ?? ''; }
$recTypedefs = [];
function isRecord($t) {
    global $recTypedefs;
    $t = trim(preg_replace('/\b(const|volatile)\b/', '', $t));
    if (substr($t, -1) === '*') return false;   // pointer to a record is a scalar
    return (bool)preg_match('/^(struct|union) /', $t) || isset($recTypedefs[$t]);
}
function isScalar($t) {
    if (strpos($t, '[') !== false) return false;               // array
    if (isRecord($t)) return false;                            // record
    return true;
}
function strip($n) {  // through parens / implicit casts to the real operand
    while (isset($n->kind) && in_array($n->kind, ['ParenExpr','ImplicitCastExpr','CStyleCastExpr'], true) && isset($n->inner[0])) $n = $n->inner[0];
    return $n;
}
$file = null;
function locs($n, &$file) {   // clang only writes loc.file when it changes: track it in write order
    foreach ([$n->loc ?? null, $n->range->begin ?? null, $n->range->end ?? null] as $l) {
        if (!$l) continue;
        foreach ([$l->spellingLoc ?? null, $l->expansionLoc ?? null, $l] as $x)
            if ($x && isset($x->file)) $file = $x->file;
    }
}
function walk($n, &$st, &$file, $fn) {
    locs($n, $file);
    $k = $n->kind ?? '';
    if ($k === 'TypedefDecl' && ((($n->inner[0]->ownedTagDecl->kind ?? '') === 'RecordDecl') || isRecord($n->type->qualType ?? ''))) { global $recTypedefs; $recTypedefs[$n->name] = 1; }
    if ($k === 'FunctionDecl') { if (isset($n->inner) && end($n->inner)->kind === 'CompoundStmt' && strpos($file ?? '', 'linuxdoom') !== false) { $fn = $n->name; $st['fn'][$fn] = 1;
        foreach ($n->inner as $p) if ($p->kind === 'ParmVarDecl' && isRecord(ty($p))) $st['structParam'][$fn.'.'.$p->name] = 1;
        $ret = trim(explode('(', $n->type->qualType ?? '')[0]); if ($ret !== '' && isRecord($ret)) $st['structRet'][$fn] = 1; } else $fn = null; }
    if ($k === 'VarDecl' && strpos($file ?? '', 'linuxdoom') !== false) {
        $isStatic = ($n->storageClass ?? '') === 'static';
        $scope = $fn === null ? 'g' : ($isStatic ? 'g' : 'l');
        $st['decl'][$n->id] = [$scope, $n->name, ty($n), isScalar(ty($n)), $fn];
    }
    if ($k === 'UnaryOperator' && ($n->opcode ?? '') === '&') {
        $o = strip($n->inner[0]);
        if (($o->kind ?? '') === 'DeclRefExpr' && ($o->referencedDecl->kind ?? '') === 'VarDecl') $st['addr'][$o->referencedDecl->id] = $fn;
    }
    foreach ($n->inner ?? [] as $c) walk($c, $st, $file, $fn);
}
$st = ['decl'=>[], 'addr'=>[], 'fn'=>[], 'structParam'=>[], 'structRet'=>[]];
foreach (glob('/app/build/ast/*.ast.json') as $f) {
    $j = json_decode(file_get_contents($f)); $file = null;
    foreach ($j->inner as $top) walk($top, $st, $file, null);
    unset($j);
}
// Merge by (scope,name,fn): header-declared globals repeat across TUs, ids differ per TU
$vars = [];
foreach ($st['decl'] as $id => [$sc, $name, $t, $scalar, $fn]) {
    $key = "$sc:" . ($sc === 'l' ? "$fn." : '') . $name;
    $vars[$key] ??= ['sc'=>$sc,'name'=>$name,'t'=>$t,'scalar'=>$scalar,'fn'=>$fn,'addr'=>false];
    if (isset($st['addr'][$id]) || array_key_exists($id, $st['addr'])) $vars[$key]['addr'] = true;
}
$c = ['g_scalar'=>0,'g_scalar_addr'=>0,'g_mem'=>0,'l_scalar'=>0,'l_scalar_addr'=>0,'l_mem'=>0];
$gAddr = []; $lAddr = []; $lMem = [];
foreach ($vars as $v) {
    $p = $v['sc'];
    if ($v['scalar']) { if ($v['addr']) { $c["{$p}_scalar_addr"]++; if ($p==='g') $gAddr[]=$v['name'].' : '.$v['t']; else $lAddr[]=$v['fn'].'.'.$v['name'].' : '.$v['t']; } else $c["{$p}_scalar"]++; }
    else { $c["{$p}_mem"]++; if ($p==='l') $lMem[]=$v['fn'].'.'.$v['name'].' : '.$v['t']; }
}
echo "functions defined in linuxdoom: ", count($st['fn']), "\n";
print_r($c);
echo "\nGLOBAL scalars with address taken (", count($gAddr), "):\n  ", implode("\n  ", $gAddr), "\n";
echo "\nLOCAL scalars with address taken (", count($lAddr), "):\n  ", implode("\n  ", array_slice($lAddr,0,40)), "\n";
echo "\nLOCAL arrays/structs (", count($lMem), ") first 25:\n  ", implode("\n  ", array_slice($lMem,0,25)), "\n";
echo "\nstruct-by-value params: ", count($st['structParam']), " ", implode(', ', array_keys($st['structParam'])), "\n";
echo "struct-by-value returns: ", count($st['structRet']), " ", implode(', ', array_keys($st['structRet'])), "\n";
