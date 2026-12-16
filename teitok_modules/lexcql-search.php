<?php
// lexcql-search (DRAFT): a LexCQL search page for lexicon stores built with the lexistore prototype
// (lexistore: lexjsonl → SQLite store; queries in LexCQL with nested parts, QUERY-SPEC.md).
//   index.php?action=lexcql-search[&store=KEY][&q=QUERY][&start=N]   search form and results
//   index.php?action=lexcql-search&act=entry&store=KEY&uid=N          one entry, rebuilt from the store
//   index.php?action=lexcql-search&act=stores[&store=KEY]             what a store holds (resources, fields)
// The queries run in the prototype's Python (proto/lexq.py), called without a shell.
// Settings (optional; without them the stores in work/ of the repository folder, one level up from here, are used):
//   <lexcql python="/opt/homebrew/bin/python3" lexq="/path/proto/lexq.py" login="">
//     <store key="uniseg" path="/path/work/uniseg.db" title="UniSegments 1.5"/>
//   </lexcql>

if ( getset('lexcql/login') ) check_login(getset('lexcql/login'));

$lx_home = dirname(__DIR__);     # the repository folder (this file is in teitok_modules/)
function lx_h ( $s ) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function lx_python () { return getset('lexcql/python') ?: '/opt/homebrew/bin/python3'; }
function lx_lexq () { global $lx_home; return getset('lexcql/lexq') ?: "$lx_home/proto/lexq.py"; }
function lx_stores () {
	global $settings, $lx_home;
	$out = array();
	if ( isset($settings['lexcql']['store']) && is_array($settings['lexcql']['store']) ) {
		foreach ( $settings['lexcql']['store'] as $k => $s ) {
			if ( !is_array($s) || empty($s['path']) ) continue;
			$key = $s['key'] ?? $k;
			$out[$key] = array('path' => $s['path'], 'title' => $s['title'] ?? $key);
		};
	};
	if ( !$out ) {
		foreach ( array('uniseg' => array("$lx_home/work/uniseg.db", 'UniSegments 1.5 (62 datasets)'),
		                'vallex' => array("$lx_home/work/vallex.db", 'VALLEX 4.5 (verbs, LVC nouns)'),
		                'examples' => array("$lx_home/work/examples.db", 'Hand-written examples (XDXF, VALLEX, UniSeg)')) as $k => $v )
			if ( is_file($v[0]) ) $out[$k] = array('path' => $v[0], 'title' => $v[1]);
	};
	return $out;
}

// run lexq.py with ARGS (after the store path); returns the decoded JSON, or array('error' => …)
function lx_run ( $store, $args, $timeout = 120 ) {
	$cmd = array_merge(array(lx_python(), '-I', '-B', lx_lexq(), $store), $args);
	$proc = @proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if ( !is_resource($proc) ) return array('error' => 'the query program could not be started');
	stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
	$out = ''; $err = ''; $t0 = microtime(true);
	while ( true ) {
		$out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
		$st = proc_get_status($proc);
		if ( !$st['running'] ) break;
		if ( microtime(true) - $t0 > $timeout ) { proc_terminate($proc); return array('error' => "the query took longer than $timeout seconds and was stopped"); };
		usleep(20000);
	};
	$out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
	$j = json_decode($out, true);
	if ( !is_array($j) ) return array('error' => 'no answer from the query program' . ($err !== '' ? ': ' . trim(substr($err, -600)) : ''));
	$j['_ms'] = round((microtime(true) - $t0) * 1000);
	return $j;
}

// a run of component units as "učit · el · e" with the position (or source type) under each morph
function lx_morphs ( $units ) {
	$parts = array();
	foreach ( $units as $m ) {
		$p = $m['props'];
		$label = $p['position'] ?? ($p['function'] ?? ($p['x_type'] ?? ''));
		$parts[] = "<span class='lx-m'>" . lx_h($p['morph'] ?? '?') . ($label !== '' ? "<sub>" . lx_h($label) . "</sub>" : "") . "</span>";
	};
	return implode(" · ", $parts);
}
function lx_simple_form ( $f ) { foreach ( $f['units'] as $c ) if ( $c['kind'] != 'component' || $c['units'] ) return false; return !$f['texts'] && !$f['links']; }

function lx_url ( $params ) { return 'index.php?action=lexcql-search&' . http_build_query($params); }

$stores = lx_stores();
$skey = $_GET['store'] ?? '';
if ( !isset($stores[$skey]) ) $skey = array_key_first($stores) ?? '';
$spath = $skey !== '' ? $stores[$skey]['path'] : '';

$maintext .= "<style>
.lx-form textarea{width:100%;font-family:monospace;font-size:14px;padding:6px;box-sizing:border-box}
.lx-form .row{display:flex;gap:10px;align-items:center;margin:6px 0;flex-wrap:wrap}
.lx-ex{font-family:monospace;font-size:12px;line-height:1.7}
.lx-ex a{display:inline-block;margin-right:12px;text-decoration:none}
.lx-res{border-collapse:collapse;margin-top:8px;font-size:14px}
.lx-res th,.lx-res td{border-bottom:1px solid #ddd;padding:3px 10px;text-align:left;vertical-align:top}
.lx-res td.seg{font-family:monospace;color:#555}
.lx-err{background:#fde8e8;border:1px solid #e0a0a0;padding:6px 10px;margin:8px 0}
.lx-note{color:#666;font-size:12px}
.lx-unit{border-left:3px solid #ccd;margin:4px 0 4px 6px;padding:2px 0 2px 10px}
.lx-unit.k-sense{border-color:#7a9}.lx-unit.k-form{border-color:#99c}.lx-unit.k-component{border-color:#c96}
.lx-unit.k-example,.lx-unit.k-translation{border-color:#c9c}.lx-unit.k-slot{border-color:#cc6}
.lx-kind{font-weight:bold;font-size:12px;text-transform:uppercase;color:#456}
.lx-id{font-family:monospace;font-size:11px;color:#999;margin-left:6px}
.lx-p{display:inline-block;background:#eef2f7;border-radius:3px;padding:0 5px;margin:1px 3px 1px 0;font-size:13px}
.lx-p.x{background:#f4f4f4;color:#888}
.lx-p b{font-weight:normal;color:#567}
.lx-text{margin:2px 0;font-size:14px}
.lx-text i{color:#888;font-size:12px}
.lx-m{font-family:monospace;font-size:13px}.lx-m sub{font-family:sans-serif;font-size:10px;color:#888;margin-left:2px}
.lx-forms{margin:4px 0 4px 6px;font-size:13px}
.lx-fields a{font-family:monospace;font-size:12px;margin-right:8px}
pre.lx-native{background:#f8f8f8;border:1px solid #ddd;padding:6px;font-size:12px;white-space:pre-wrap;max-height:300px;overflow:auto}
</style>";

$maintext .= "<h1>Lexicon search <span class='lx-note'>(draft)</span></h1>";
if ( !$stores ) { $maintext .= "<div class='lx-err'>No lexicon store is configured or found.</div>"; return; };

$storelinks = array();
foreach ( $stores as $k => $s ) $storelinks[] = $k == $skey ? "<b>" . lx_h($s['title']) . "</b>"
	: "<a href='" . lx_h(lx_url(array('store' => $k))) . "'>" . lx_h($s['title']) . "</a>";
$maintext .= "<p>Store: " . implode(' · ', $storelinks) . " · <a href='" . lx_h(lx_url(array('store' => $skey, 'act' => 'stores'))) . "'>what is in it</a></p>";

if ( $act == 'entry' ) {
	$uid = (int)($_GET['uid'] ?? 0);
	$e = lx_run($spath, array('--entry', (string)$uid));
	if ( isset($e['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($e['error']) . "</div>"; return; };
	$q = (string)($_GET['q'] ?? '');
	if ( $q !== '' ) $maintext .= "<p><a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'start' => $_GET['start'] ?? 0))) . "'>← back to the results</a></p>";
	$render = function ( $u, $top ) use ( &$render, $skey ) {
		$o = "<div class='lx-unit k-" . lx_h($u['kind']) . "'>";
		if ( !$top ) $o .= "<span class='lx-kind'>" . lx_h($u['kind']) . (isset($u['n']) ? " " . lx_h($u['n']) : "") . "</span><span class='lx-id'>" . lx_h($u['id']) . "</span><br>";
		$props = $u['props']; ksort($props);
		$plain = ''; $xs = '';
		foreach ( $props as $k => $v ) {
			$v = is_array($v) ? implode(' | ', $v) : $v;
			$chip = "<span class='lx-p" . (substr($k, 0, 2) == 'x_' ? " x" : "") . "'><b>" . lx_h($k) . "</b> " . lx_h($v) . "</span>";
			if ( substr($k, 0, 2) == 'x_' ) $xs .= $chip; else $plain .= $chip;
		};
		$o .= $plain;
		if ( $xs ) $o .= " <details style='display:inline'><summary class='lx-note' style='display:inline;cursor:pointer'>source values</summary>$xs</details>";
		foreach ( $u['texts'] as $t ) $o .= "<div class='lx-text'><i>" . lx_h($t['type']) . ($t['lang'] ? " (" . lx_h($t['lang']) . ")" : "") . ":</i> " . lx_h($t['value']) . "</div>";
		foreach ( $u['links'] as $l ) {
			$tgt = $l['target'] ? "<a href='" . lx_h(lx_url(array('store' => $skey, 'act' => 'entry', 'uid' => $l['target']))) . "'>" . lx_h($l['target_id']) . "</a>"
				: lx_h($l['label'] ?? '?') . " <span class='lx-note'>(not in this resource)</span>";
			$o .= "<div class='lx-text'>→ <i>" . lx_h($l['type']) . "</i> $tgt" . (!empty($l['ambiguous']) ? " <span class='lx-note'>(one of several candidates)</span>" : "") . "</div>";
		};
		// morphs on one line; forms whose only children are morphs as one table
		$kids = $u['units']; $i = 0; $nk = count($kids);
		while ( $i < $nk ) {
			$c = $kids[$i];
			if ( $c['kind'] == 'component' ) {
				$run = array();
				while ( $i < $nk && $kids[$i]['kind'] == 'component' && !$kids[$i]['units'] ) $run[] = $kids[$i++];
				if ( $run ) { $o .= "<div class='lx-text'><span class='lx-kind'>morphs</span> " . lx_morphs($run) . "</div>"; continue; };
			};
			if ( $c['kind'] == 'form' && lx_simple_form($c) ) {
				$rows = array();
				while ( $i < $nk && $kids[$i]['kind'] == 'form' && lx_simple_form($kids[$i]) ) $rows[] = $kids[$i++];
				$o .= "<table class='lx-res lx-forms'><tr><th>form</th><th>features</th><th>morphs</th></tr>";
				foreach ( $rows as $f ) {
					$feat = array();
					foreach ( $f['props'] as $k => $v ) if ( $k != 'form' && $k != 'segmentation' && $k != 'structure' && substr($k, 0, 2) != 'x_' ) $feat[] = lx_h($k) . "=" . lx_h(is_array($v) ? implode('|', $v) : $v);
					$o .= "<tr><td>" . lx_h(is_array($f['props']['form'] ?? '') ? implode(' / ', $f['props']['form']) : ($f['props']['form'] ?? '')) . "</td><td class='seg'>" . implode(' ', $feat) . "</td><td>" . lx_morphs($f['units']) . "</td></tr>";
				};
				$o .= "</table>";
				continue;
			};
			$o .= $render($c, false);
			$i++;
		};
		return $o . "</div>";
	};
	// the article view (lexentry-view.inc.php); the unit-by-unit rendering above stays as its technical view
	require_once __DIR__ . '/lexentry-view.inc.php';
	$maintext .= lxv_entry($e, $skey, "<p class='lx-note'>" . lx_h($e['resource']) . " · " . lx_h($e['id']) . "</p>" . $render($e, true));
	return;
}

// what the store holds (cached per store file version)
$cache = "tmp/lexcql-stats-" . md5($spath . @filemtime($spath)) . ".json";
$st = is_file($cache) ? json_decode(file_get_contents($cache), true) : null;
if ( !$st ) { $st = lx_run($spath, array('--stats')); if ( !isset($st['error']) && is_dir('tmp') ) @file_put_contents($cache, json_encode($st)); };

if ( $act == 'stores' ) {
	if ( isset($st['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($st['error']) . "</div>"; return; };
	$maintext .= "<h2>Resources</h2><table class='lx-res'><tr><th>resource</th><th>languages</th><th>entries</th><th>licence</th></tr>";
	foreach ( $st['resources'] as $r ) $maintext .= "<tr><td>" . lx_h($r['name']) . "</td><td>" . lx_h(implode(' ', $r['langs'])) . "</td><td style='text-align:right'>" . number_format($r['entries']) . "</td><td>" . lx_h($r['licence']) . "</td></tr>";
	$maintext .= "</table><h2>Fields</h2><p class='lx-fields'>" . lx_h(implode(' · ', $st['fields'])) . "</p>";
	$maintext .= "<p>Texts: " . lx_h(implode(', ', $st['texts']) ?: '–') . " · Links: " . lx_h(implode(', ', $st['links']) ?: '–') . "</p>";
	return;
}

$q = (string)($_GET['q'] ?? '');
$start = max(0, (int)($_GET['start'] ?? 0)); $per = 50;
$examples = $skey == 'vallex' ? array(
	'brát', 'refl == se AND slot[ functor == PAT AND prep == na ]',
	'slot[ functor == ADDR AND Case is Dat ] AND slot[ functor == PAT AND conj == že ]',
	'sense[ class = communication ] ; count by functor', 'example = úplatek',
	'example[ construction == passive AND auxiliary == bývat ] ; count by resource',
	'^lvc[ lemma == brát ]', 'sense[ idiom == true AND slot[ functor == DPHR ] ]',
	'pos is NOUN AND slot[ forms == poss ]', 'definition = zakončit',
) : ($skey == 'uniseg' ? array(
	'učitel', 'lemma == učitel', 'segmentation = ost AND pos is NOUN',
	'morph[ position == suffix AND morph == ost ] AND pos is NOUN',
	'derived-from[ lemma == učit ]', '^derived-from[ lemma == učitelka ]',
	'form[ Case is Loc AND Number is Plur ] AND lemma == učitel',
	'form[ Case is Ine AND Number is Plur ] AND lang = fi', 'lang = fi ; count by Case',
	'translation = teacher', 'lemma =/regexp "^nej.*ší$"',
	'morph[ position == root AND morph == dik ] ; count by resource', 'pos is NOUN ; count by lang',
) : array(
	'light', 'lemma == "light bulb"', 'sense[ translation = osvětlení ]',
	'sense[ usage = figurative AND example[ citation = shed ] ]', 'translation =/ignoreAccents svetlo',
	'pos is VERB AND frame[ slot[ functor == ADDR AND forms == 4 ] ]', 'pos is VERB AND NOT frame[ slot[ functor == LOC ] ]',
	'subentry[ lemma = bulb ]', 'form[ Case is Loc AND Number is Plur ]', 'pos is NOUN ; count by resource',
));
$maintext .= "<form class='lx-form' method='get' action='index.php'>
	<input type='hidden' name='action' value='lexcql-search'><input type='hidden' name='store' value='" . lx_h($skey) . "'>
	<textarea name='q' rows='2' placeholder='LexCQL, e.g. lemma == učitel  or  morph[ position == suffix AND morph == ost ]'>" . lx_h($q) . "</textarea>
	<div class='row'><button type='submit'>Search</button>
	<span class='lx-note'><code>=</code> word match (ignores case) · <code>==</code> exact · <code>is</code> UD value · <code>/ignoreAccents</code> <code>/regexp</code> ·
	<code>sense[ … ]</code> <code>form[ … ]</code> <code>morph[ … ]</code> <code>frame[ slot[ … ] ]</code> a part anywhere in the entry ·
	<code>derived-from[ … ]</code> follow a link, <code>^derived-from[ … ]</code> backwards · <code>NOT part[ … ]</code> · <code>; count by FIELD</code></span></div></form>";
$maintext .= "<div class='lx-ex'>Examples: ";
foreach ( $examples as $ex ) $maintext .= "<a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $ex))) . "'>" . lx_h($ex) . "</a>";
$maintext .= "</div>";
if ( !isset($st['error']) && $st ) {
	$maintext .= "<details class='lx-note'><summary>Fields in this store</summary><p class='lx-fields'>";
	foreach ( $st['fields'] as $f ) $maintext .= "<a href='#' onclick=\"var t=document.querySelector('.lx-form textarea');t.value+=(t.value?' ':'')+'" . lx_h($f) . " ';t.focus();return false;\">" . lx_h($f) . "</a>";
	$maintext .= "</p></details>";
};

if ( $q === '' ) return;
$res = lx_run($spath, array($q, '--json', '--limit', (string)$per, '--offset', (string)$start));
if ( isset($res['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($res['error']) . "</div>"; return; };
$secs = sprintf('%.2f', $res['seconds']) . " s query, " . sprintf('%.2f', $res['_ms'] / 1000) . " s in all";
if ( isset($res['count_by']) ) {
	$maintext .= "<h2>Count by " . lx_h($res['count_by']) . "</h2><p class='lx-note'>$secs</p><table class='lx-res'><tr><th>" . lx_h($res['count_by']) . "</th><th>entries</th></tr>";
	foreach ( $res['rows'] as $r ) $maintext .= "<tr><td>" . lx_h($r[0]) . "</td><td style='text-align:right'>" . number_format($r[1]) . "</td></tr>";
	$maintext .= "</table>";
	return;
}
$n = $res['total'];
$maintext .= "<h2>" . number_format($n) . " entr" . ($n == 1 ? "y" : "ies") . "</h2><p class='lx-note'>$secs" . ($n > $per ? " · showing " . ($start + 1) . "–" . min($n, $start + $per) : "") . "</p>";
if ( $n == 0 ) return;
$maintext .= "<table class='lx-res'><tr><th>headword</th><th>pos</th><th>lang</th><th>segmentation</th><th>resource</th><th>id</th></tr>";
foreach ( $res['rows'] as $r ) {
	$link = lx_url(array('store' => $skey, 'act' => 'entry', 'uid' => $r['uid'], 'q' => $q, 'start' => $start));
	$maintext .= "<tr><td><a href='" . lx_h($link) . "'>" . lx_h($r['lemma']) . "</a></td><td>" . lx_h($r['pos']) . "</td><td>" . lx_h($r['lang']) . "</td><td class='seg'>" . lx_h($r['segmentation']) . "</td><td>" . lx_h(preg_replace('#^unisegments-1\.5/#', '', $r['resource'])) . "</td><td class='lx-id'>" . lx_h($r['id']) . "</td></tr>";
}
$maintext .= "</table><p>";
if ( $start > 0 ) $maintext .= "<a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'start' => max(0, $start - $per)))) . "'>← previous</a> ";
if ( $start + $per < $n ) $maintext .= "<a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'start' => $start + $per)))  . "'>next →</a>";
$maintext .= "</p>";
?>
