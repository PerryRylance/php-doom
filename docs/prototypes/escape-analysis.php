<?php
// PROTOTYPE (throwaway): whole-program escape analysis. A variable "escapes" if its address is taken (&x, &a[i]) or an
// array decays to a pointer; otherwise it is only ever indexed / member-accessed ("pure"). Also reports allocation call
// sites, static name clashes across files, and function-name clashes with PHP. Basis for step 7 of docs/WORKING-PLAN.md.
// Run (needs the image, whose build generates /app/build/ast):
//   docker run -i --rm php-doom php -d memory_limit=-1 < docs/prototypes/escape-analysis.php
// Escape analysis: which arrays/structs are only ever accessed by direct indexing / member access
// (could be plain PHP values) vs have an address taken or decay to a pointer (need emulated memory).
ini_set('memory_limit', '-1');
$recTypedefs = []; $decl = []; $esc = []; $alloc = []; $statics = []; $funcs = []; $fnStatics = [];

function isRecord($t) { global $recTypedefs; $t = trim(preg_replace('/\b(const|volatile)\b/', '', $t)); if (substr($t,-1)==='*') return false; return (bool)preg_match('/^(struct|union) /', $t) || isset($recTypedefs[$t]); }
function kindOf($t) { if (strpos($t,'[')!==false) { $base = trim(preg_replace('/\[.*$/','',$t)); return isRecord($base) ? 'array of records' : 'array of scalars'; } return isRecord($t) ? 'record' : 'scalar'; }
function rootOf($n) {
    while (true) {
        $k = $n->kind ?? '';
        if ($k === 'DeclRefExpr') return (($n->referencedDecl->kind ?? '') === 'VarDecl') ? $n->referencedDecl->id : null;
        if ($k === 'ParenExpr' || $k === 'ImplicitCastExpr') { $n = $n->inner[0]; continue; }
        if ($k === 'ArraySubscriptExpr') { $b = $n->inner[0]; $n = $b; continue; }   // base is the array (or a pointer, ending the chain)
        if ($k === 'MemberExpr' && empty($n->isArrow)) { $n = $n->inner[0]; continue; }
        return null;
    }
}
function isDecay($n) { return ($n->kind ?? '') === 'ImplicitCastExpr' && ($n->castKind ?? '') === 'ArrayToPointerDecay'; }
function locs($n, &$file) { foreach ([$n->loc ?? null, $n->range->begin ?? null, $n->range->end ?? null] as $l) { if (!$l) continue; foreach ([$l->spellingLoc ?? null, $l->expansionLoc ?? null, $l] as $x) if ($x && isset($x->file)) $file = $x->file; } }

function visit($n, &$file, $fn) {
    global $recTypedefs, $decl, $esc, $alloc, $statics, $funcs, $fnStatics;
    locs($n, $file);
    $k = $n->kind ?? ''; $mine = strpos($file ?? '', 'linuxdoom') !== false;
    if ($k === 'TypedefDecl' && ((($n->inner[0]->ownedTagDecl->kind ?? '') === 'RecordDecl') || isRecord($n->type->qualType ?? ''))) $recTypedefs[$n->name] = 1;
    if ($k === 'FunctionDecl') {
        $def = isset($n->inner) && end($n->inner)->kind === 'CompoundStmt';
        if ($mine && $def) { $fn = $n->name; $funcs[$fn] = 1; if (($n->storageClass ?? '') === 'static') $fnStatics[$fn][basename($file)] = 1; } else if (!$def) $fn = null;
    }
    if ($k === 'VarDecl' && $mine) {
        $static = ($n->storageClass ?? '') === 'static'; $scope = ($fn === null || $static) ? 'g' : 'l';
        $key = $scope === 'l' ? "l:$fn.$n->name" : "g:$n->name";
        $decl[$n->id] = [$key, kindOf($n->type->qualType ?? ''), $n->type->qualType ?? '', $scope === 'g' && $static && $fn === null];
        if ($scope === 'g' && $static && $fn === null) $statics[$n->name][basename($file)] = 1;
    }
    if ($k === 'CallExpr') {
        $c = $n->inner[0]; while (in_array($c->kind ?? '', ['ImplicitCastExpr','ParenExpr'], true)) $c = $c->inner[0];
        $name = $c->referencedDecl->name ?? null;
        if (in_array($name, ['Z_Malloc','Z_Free','Z_FreeTags','Z_ChangeTag2','malloc','calloc','realloc','free'], true) && $mine) $alloc[$name][$fn ?? '(global)'] = ($alloc[$name][$fn ?? '(global)'] ?? 0) + 1;
    }
    if ($k === 'UnaryExprOrTypeTraitExpr') return;                       // sizeof(x): no escape
    if ($k === 'UnaryOperator' && ($n->opcode ?? '') === '&') { $r = rootOf($n->inner[0]); if ($r) $esc[$r] = 1; }
    if ($k === 'ArraySubscriptExpr') {
        $b = $n->inner[0];
        if (isDecay($b)) visit($b->inner[0], $file, $fn); else visit($b, $file, $fn);   // direct indexing: the decay is not an escape
        visit($n->inner[1], $file, $fn); return;
    }
    if (isDecay($n)) { $r = rootOf($n->inner[0]); if ($r) $esc[$r] = 1; }
    foreach ($n->inner ?? [] as $c) visit($c, $file, $fn);
}
foreach (glob('/app/build/ast/*.ast.json') as $f) { $j = json_decode(file_get_contents($f)); $file = null; foreach ($j->inner as $t) visit($t, $file, null); unset($j); }

$vars = [];
foreach ($decl as $id => [$key, $kind, $type, $isStatic]) {
    $vars[$key] ??= ['kind'=>$kind,'type'=>$type,'esc'=>false];
    if (isset($esc[$id])) $vars[$key]['esc'] = true;
}
$tab = [];
foreach ($vars as $key => $v) { if ($v['kind']==='scalar') continue; $scope = $key[0]; $tab[$scope][$v['kind']][$v['esc'] ? 'escapes' : 'pure'][] = substr($key,2) . ' : ' . $v['type']; }
foreach ($tab as $scope => $kinds) foreach ($kinds as $kind => $r) {
    printf("%s %-18s pure-indexed: %3d   escapes: %3d\n", $scope === 'g' ? 'GLOBAL' : 'LOCAL ', $kind, count($r['pure'] ?? []), count($r['escapes'] ?? []));
}
echo "\n--- GLOBAL pure-indexed (could be plain PHP arrays/values):\n  ", implode("\n  ", $tab['g']['array of scalars']['pure'] ?? []), "\n";
echo "\n--- GLOBAL pure-indexed arrays of records / records:\n  ", implode("\n  ", array_merge($tab['g']['array of records']['pure'] ?? [], $tab['g']['record']['pure'] ?? [])), "\n";
echo "\n--- GLOBAL arrays of scalars that ESCAPE:\n  ", implode("\n  ", $tab['g']['array of scalars']['escapes'] ?? []), "\n";
echo "\n--- GLOBAL arrays of records / records that ESCAPE:\n  ", implode("\n  ", array_merge($tab['g']['array of records']['escapes'] ?? [], $tab['g']['record']['escapes'] ?? [])), "\n";
echo "\n--- allocation call sites (function => count)\n"; foreach ($alloc as $a => $fns) echo "  $a: ", array_sum($fns), " calls in ", count($fns), " functions\n";
echo "\n--- static globals defined in more than one file (name clash if flattened):\n"; foreach ($statics as $n => $fs) if (count($fs) > 1) echo "  $n  [", implode(', ', array_keys($fs)), "]\n";
echo "\n--- static functions in more than one file:\n"; foreach ($fnStatics as $n => $fs) if (count($fs) > 1) echo "  $n\n";
$lc = []; foreach (array_keys($funcs) as $f) $lc[strtolower($f)][] = $f;
echo "\n--- function names equal case-insensitively (PHP functions are case-insensitive):\n"; foreach ($lc as $l => $v) if (count($v) > 1) echo "  ", implode(' / ', $v), "\n";
echo "\n--- Doom function names that already exist as PHP built-ins:\n"; foreach (array_keys($funcs) as $f) if (function_exists($f)) echo "  $f\n";
echo "\ndefined functions: ", count($funcs), "\n";
