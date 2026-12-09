<?php
// gqlsearch (PROTOTYPE): a GQL / Cypher subset on a lexicon store, next to the LQL search.
//   index.php?action=gqlsearch[&store=KEY][&q=MATCH …][&per=N]
// The engine (gqlengine.inc.php) translates the query into one SELECT over the store's tables; entries open in lexentry.php.
// Stores and chrome: lex.inc.php. What the subset covers: the help below, and the header of gqlengine.inc.php.

require_once __DIR__ . '/lex.inc.php';
require_once __DIR__ . '/gqlengine.inc.php';
if ( getset('lexicons/login') ) check_login(getset('lexicons/login'));

$stores = lx_stores();
$skey = lx_store_key($stores);
$spath = $skey !== '' ? $stores[$skey]['path'] : '';
$tabs = array('LQL search' => lx_url(array('store' => $skey)), 'GQL' => lx_url(array('store' => $skey), 'gqlsearch'));
$maintext .= lx_css() . "<style>
.gq-q{width:100%;box-sizing:border-box;font:13.5px/1.45 ui-monospace,Menlo,Consolas,monospace;padding:.5rem;border:1px solid #d7dce1;border-radius:4px}
.gq-sql{font:12px/1.4 ui-monospace,Menlo,Consolas,monospace;background:#f6f8fa;border:1px solid #e1e4e8;border-radius:4px;padding:.5rem;white-space:pre-wrap;word-break:break-word}
.gq-ex li{margin:.25rem 0}.gq-ex code{font-size:12px;color:#555}
.gq-help dt{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px;margin-top:.5rem}.gq-help dd{margin:0 0 0 1.2rem;color:#444}
</style><div class='lx-shell'>"
	. lx_toolbar('{%Lexicon search}', $stores, $skey, $tabs, 'GQL', array('action' => 'gqlsearch'))
	. "<div class='lx-content'>";
if ( !$stores ) { $maintext .= "<div class='lx-err'>{%This project has no lexicons.}</div></div></div>"; return; };

$q = trim((string)($_GET['q'] ?? ''));
$per = (int)($_GET['per'] ?? 100); if ( !in_array($per, array(20, 100, 500, 1000), true) ) $per = 100;

// Examples that fit this store: its own link types, fields and headwords, each kept only if it finds something. Checking
// them runs queries, so it is not done while the page loads: the page shows cheap examples at once, and a second request
// (act=examples) builds the checked list, within a time budget, and caches it with the store's date (tmp/gql-examples-*.json).
function gq_cachefile ( $spath ) { return "tmp/gql-examples-" . md5($spath . @filemtime($spath)) . ".json"; }
function gq_cheap ( $spath, $st ) {
	$ex = array(array('A few entries', "MATCH (a) RETURN a.lemma LIMIT 20"));
	$types = gql_linktypes($spath);
	if ( $types ) {
		$l = $types[0][0];
		$ex[] = array('How many links of each kind', "MATCH (a)-[r]->(b) RETURN type(r), count(*) ORDER BY count(*) DESC");
		$ex[] = array("Entries and what they point to ($l)", "MATCH (a)-[:$l]->(b) RETURN a.lemma, b.lemma LIMIT 20");
	};
	return $ex;
}
function gq_build ( $spath, $budget = 15 ) {
	$t0 = microtime(true); $left = function () use ( $t0, $budget ) { return $budget - (microtime(true) - $t0) > 0; };
	$st = lx_stats($spath); $fields = (array)($st['fields'] ?? array());
	$ok = function ( $q ) use ( $spath, $left ) { if ( !$left() ) return false; $r = gql_run($spath, $q . ' LIMIT 1', 1); return !isset($r['error']) && !empty($r['rows']); };
	$ex = array(array('A few entries', "MATCH (a) RETURN a.lemma LIMIT 20"));
	if ( in_array('pos', $fields, true) ) $ex[] = array('Entries by part of speech', "MATCH (a) RETURN a.pos, count(*) ORDER BY count(*) DESC");
	$types = array_map(function ( $x ) { return $x[0]; }, gql_linktypes($spath));
	if ( $types ) {
		$ex[] = array('How many links of each kind', "MATCH (a)-[r]->(b) RETURN type(r), count(*) ORDER BY count(*) DESC");
		$l = $types[0];
		$ex[] = array("Entries and what they point to ($l)", "MATCH (a)-[:$l]->(b) RETURN a.lemma, b.lemma LIMIT 20");
		$ex[] = array("Entries with most $l links", "MATCH (a)-[:$l]->(b) RETURN a.lemma, count(b) AS n ORDER BY n DESC LIMIT 20");
		foreach ( array_slice($types, 0, 3) as $t ) { $q = "MATCH (a)-[:$t]->(b)-[:$t]->(c) RETURN a.lemma, b.lemma, c.lemma"; if ( $ok($q) ) { $ex[] = array("Two steps along $t", "$q LIMIT 20"); break; }; };
		for ( $i = 1; $i < count($types) && $i < 3; $i++ ) { $q = "MATCH (a)-[:$types[0]]->(b), (a)-[:$types[$i]]->(c) RETURN DISTINCT a.lemma"; if ( $ok($q) ) { $ex[] = array("Entries with both $types[0] and $types[$i]", "$q LIMIT 20"); break; }; };
	};
	$r = $left() ? gql_run($spath, "MATCH (a) RETURN a.lemma LIMIT 1", 1) : array(); $w = (string)($r['rows'][0][0] ?? '');
	if ( $w !== '' ) {
		$ch = addcslashes(mb_substr($w, 0, 1, 'UTF-8'), "\\'");
		$ex[] = array("Headwords starting with $ch", "MATCH (a) WHERE a.lemma STARTS WITH '$ch' RETURN a.lemma LIMIT 20");
		$ex[] = array('One entry by its headword', "MATCH (a {lemma: '" . addcslashes($w, "\\'") . "'}) RETURN a, a.pos");
	};
	if ( $left() && is_dir('tmp') ) @file_put_contents(gq_cachefile($spath), json_encode($ex, JSON_UNESCAPED_UNICODE));    // only a complete list is kept
	return $ex;
}
$cached = is_file(gq_cachefile($spath)) ? json_decode(file_get_contents(gq_cachefile($spath)), true) : null;
if ( ($_GET['act'] ?? '') == 'examples' && $spath !== '' ) {
	header('Content-Type: application/json; charset=utf-8');
	$list = $cached ?: gq_build($spath);
	print json_encode(array_map(function ( $e ) use ( $skey ) { return array($e[0], $e[1], lx_url(array('store' => $skey, 'q' => $e[1]), 'gqlsearch')); }, $list), JSON_UNESCAPED_UNICODE);
	exit;
};
$st = lx_stats($spath);
$ex = $cached ?: gq_cheap($spath, $st);
$links = array_values(array_filter((array)($st['links'] ?? array()), 'strlen'));

$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>GQL</h2>
	<span class='lx-hint'>{%a subset of GQL / Cypher, read on the store} · <a href='#gq-help'>{%syntax}</a> · <a href='" . lx_h(lx_url(array('store' => $skey))) . "'>LQL</a></span></div>
	<form method='get' action='index.php' id='gq-form'><input type='hidden' name='action' value='gqlsearch'><input type='hidden' name='store' value='" . lx_h($skey) . "'>
	<textarea name='q' rows='4' class='gq-q' placeholder='" . lx_h("MATCH (a)-[:" . ($links[0] ?? 'type') . "]->(b) WHERE a.lemma = 'word' RETURN a.lemma, b.lemma") . "'>" . lx_h($q) . "</textarea>
	<div class='lx-hint'>{%Enter to run} · {%Shift+Enter for a new line}</div>
	<div class='lx-row'><label>{%Rows} <select name='per'>";
foreach ( array(20, 100, 500, 1000) as $n ) $maintext .= "<option" . ($n == $per ? " selected" : "") . ">$n</option>";
$maintext .= "</select></label><button type='submit' class='lx-btn'>{%Run}</button></div></form>
	<details class='lx-examples gq-ex'" . ($q === '' ? " open" : "") . "><summary>{%Examples} (" . count($ex) . ")</summary><ul" . ($cached ? "" : " data-pending='" . lx_h(lx_url(array('store' => $skey, 'act' => 'examples'), 'gqlsearch')) . "'") . ">";
foreach ( $ex as $e ) $maintext .= "<li><a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $e[1]), 'gqlsearch')) . "'>" . lx_h($e[0]) . "</a> <code>" . lx_h($e[1]) . "</code></li>";
$maintext .= "</ul></details></section>
<script>(function(){ var f = document.getElementById('gq-form'), t = f.querySelector('textarea');
	var u = document.querySelector('.gq-ex ul'); if ( u && u.dataset.pending ) fetch(u.dataset.pending).then(function(r){ return r.json(); }).then(function(l){
		u.innerHTML = ''; l.forEach(function(e){ var li = document.createElement('li'), a = document.createElement('a'), c = document.createElement('code');
			a.href = e[2]; a.textContent = e[0]; c.textContent = e[1]; li.appendChild(a); li.appendChild(document.createTextNode(' ')); li.appendChild(c); u.appendChild(li); });
		document.querySelector('.gq-ex summary').textContent = 'Examples (' + l.length + ')'; }).catch(function(){});
	t.addEventListener('keydown', function(ev){ if ( ev.key == 'Enter' && !ev.shiftKey ) { ev.preventDefault(); f.submit(); } }); })();</script>";

if ( $q !== '' ) {
	$res = gql_run($spath, $q, $per);
	$maintext .= "<section class='lx-panel'>";
	if ( isset($res['error']) ) $maintext .= "<div class='lx-err'>" . lx_h($res['error']) . "</div>";
	else {
		$n = count($res['rows']);
		$share = lx_url(array('store' => $skey, 'q' => $q) + ($per != 100 ? array('per' => $per) : array()), 'gqlsearch');
		$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . number_format($n) . ($res['more'] ? "+" : "") . " " . ($n == 1 ? "{%row}" : "{%rows}") . "</h2>"
			. "<span class='lx-hint'>" . sprintf('%.2f', $res['seconds']) . " s</span> <button type='button' class='lx-tab' id='gq-share' data-url='" . lx_h($share) . "'>{%Share link}</button></div>";
		if ( $res['more'] ) $maintext .= "<p class='lx-hint'>{%Only the first} " . $res['limit'] . " {%rows are shown: add LIMIT, or narrow the pattern.}</p>";
		if ( $n ) {
			$maintext .= "<table class='lx-tbl'><tr>";
			foreach ( $res['meta'] as $m ) $maintext .= "<th>" . lx_h($m['name']) . "</th>";
			$maintext .= "</tr>";
			foreach ( $res['rows'] as $row ) {
				$maintext .= "<tr>";
				foreach ( $res['meta'] as $m ) {
					$v = $row[$m['at']] ?? '';
					if ( $m['kind'] == 'node' ) {
						$lemma = (string)($row[$m['at'] + 1] ?? ''); if ( $lemma === '' ) $lemma = '#' . $v;
						$maintext .= "<td><a href='" . lx_h(lx_entry_url($skey, (int)$v)) . "'>" . lx_h($lemma) . "</a></td>";
					} elseif ( $m['kind'] == 'count' ) $maintext .= "<td class='num'>" . number_format((float)$v) . "</td>";
					else $maintext .= "<td>" . lx_h($v) . "</td>";
				};
				$maintext .= "</tr>";
			};
			$maintext .= "</table>";
		};
		$maintext .= "<details class='lx-hint' style='margin-top:8px'><summary>SQL</summary><div class='gq-sql'>" . lx_h($res['sql']) . "</div></details>
<script>(function(){ var b = document.getElementById('gq-share'); if ( !b ) return; b.addEventListener('click', function(){
	var u = new URL(b.dataset.url, window.location.href).href, t = b.textContent, done = function(){ b.textContent = '✓ ' + t; setTimeout(function(){ b.textContent = t; }, 2000); };
	if ( navigator.clipboard && navigator.clipboard.writeText ) navigator.clipboard.writeText(u).then(done, function(){ window.prompt(t, u); }); else window.prompt(t, u); }); })();</script>";
	};
	$maintext .= "</section>";
};

$maintext .= "<section class='lx-panel gq-help' id='gq-help'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Syntax}</h2></div>
<p>{%A node is an entry; a relationship is a link of the entry, or of one of its parts (a morph, a sense), to another entry. Node properties are the entry's own values: lemma, pos, …}</p><dl>
<dt>MATCH (a)-[:derived-from]-&gt;(b)</dt><dd>{%entries a and b joined by a link of that type; <code>&lt;-[…]-</code> goes the other way, <code>[:x|y]</code> allows either type, <code>--&gt;</code> any type. Chains and comma-separated patterns work.}</dd>
<dt>(a {lemma: 'učit'})</dt><dd>{%a property map: the same as WHERE a.lemma = 'učit'}</dd>
<dt>(a:resource-name)</dt><dd>{%only entries of that resource (a store can hold several)}</dd>
<dt>WHERE a.pos = 'NOUN' AND NOT b.lemma CONTAINS 'x'</dt><dd>= &lt;&gt; &lt; &lt;= &gt; &gt;=, CONTAINS, STARTS WITH, ENDS WITH, =~ ({%a regular expression over the whole value}), IN ['a','b'], IS NULL, IS NOT NULL, id(a), type(r). {%A property with several values matches when any value does; numbers compare as numbers.}</dd>
<dt>RETURN DISTINCT a.lemma, b, count(*) AS n</dt><dd>{%an entry (a link to its page), a property, id(a), type(r), count(*), count(DISTINCT x). Then ORDER BY n DESC, SKIP, LIMIT.}</dd>
</dl><p class='lx-hint'>{%Not supported, and said so when used: variable-length paths (*1..3), undirected relationships, OPTIONAL MATCH, WITH, writing queries, arithmetic, sum/avg. Strings are case-sensitive.}</p></section>";
$maintext .= "</div></div>";
?>
