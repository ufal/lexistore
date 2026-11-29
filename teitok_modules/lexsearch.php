<?php
// lexsearch (DRAFT): search page for lexicon stores, in the look of flexicorp.
//   index.php?action=lexsearch[&store=KEY][&q=QUERY][&start=N][&per=N]   search and results
//   index.php?action=lexsearch&tab=browse[&store=KEY][&res=R][&from=WORD|&after=PLACE|&before=PLACE][&uid=N]
//                                                                        the headword list, page by page (uid: marked)
//   index.php?action=lexsearch&tab=lexicons[&store=KEY][&res=ID]         the dictionaries of a store, or one (lexlist.inc.php)
//   index.php?action=lexsearch&tab=help                                  query syntax
// Entries open in lexentry.php. Stores and the query program: lex.inc.php.

require_once __DIR__ . '/lex.inc.php';
if ( getset('lexicons/login') ) check_login(getset('lexicons/login'));

$stores = lx_stores();
$skey = lx_store_key($stores);
$spath = $skey !== '' ? $stores[$skey]['path'] : '';
// the query builder's two small requests: values for a field as one types, and a typed query read back
$act = (string)($_GET['act'] ?? '');
if ( ($act == 'suggest' || $act == 'parse') && $spath !== '' ) {
	header('Content-Type: application/json; charset=utf-8');
	if ( $act == 'suggest' ) {
		$args = array('--suggest', (string)($_GET['field'] ?? ''), (string)($_GET['q'] ?? ''), '--limit', '12');
		if ( preg_match('/^[a-z]+$/', (string)($_GET['kind'] ?? '')) ) array_push($args, '--kind', $_GET['kind']);
	} else $args = array('--parse', (string)($_GET['q'] ?? ''));
	print json_encode(lx_run($spath, $args, 20), JSON_UNESCAPED_UNICODE);
	exit;
};
$tab = $_GET['tab'] ?? 'search';
if ( !in_array($tab, array('search', 'browse', 'lexicons', 'help'), true) ) $tab = 'search';

$tabs = array('Search' => lx_url(array('store' => $skey)), 'Browse' => lx_url(array('store' => $skey, 'tab' => 'browse')), 'Lexicons' => lx_url(array('store' => $skey, 'tab' => 'lexicons')),
	'Help' => lx_url(array('store' => $skey, 'tab' => 'help')));
if ( ($GLOBALS['user']['permissions'] ?? '') == 'admin' ) $tabs['Settings'] = lx_url(array('store' => $skey), 'lexadmin');    // administrators: how the dictionaries are shown
$maintext .= lx_css() . "<div class='lx-shell'>"
	. lx_toolbar('{%Lexicon search}', $stores, $skey, $tabs, ucfirst($tab), array('action' => 'lexsearch', 'tab' => $tab))
	. "<div class='lx-content'>";
if ( !$stores ) { $maintext .= "<div class='lx-err'>{%This project has no lexicons.}</div></div></div>"; return; };
$st = lx_stats($spath);
$infos = lx_resinfo($stores[$skey], $st);    // what each resource says about itself (and the project about it)
$rnames = lx_resnames($infos);
$raw = lx_can_raw($stores[$skey]);

if ( $tab == 'lexicons' ) { require __DIR__ . '/lexlist.inc.php'; return; };

if ( $tab == 'browse' ) { require __DIR__ . '/lexbrowse.inc.php'; return; };

if ( $tab == 'help' ) {
	$maintext .= "<section class='lx-panel lx-help'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Query syntax}</h2></div>
	<p>Queries are written in LQL, the lexicon query language. A query finds entries. With no brackets it is LexCQL, and it means the same thing on a LexFCS endpoint. Brackets do what <code>within</code> does in CQL: the conditions inside them hold on one and the same part.</p><dl>
	<dt><i>word</i></dt><dd>a word in the headword</dd>
	<dt>lemma == <i>word</i></dt><dd>the exact value; <code>=</code> matches a word in the value and ignores case</dd>
	<dt>pos is NOUN</dt><dd>a UD value</dd>
	<dt>translation =/ignoreAccents <i>word</i></dt><dd>modifiers: <code>/ignoreAccents</code>, <code>/regexp</code>, <code>/lang=cs</code></dd>
	<dt>form[ Case is Loc AND Number is Plur ]</dt><dd>one part meets every condition in the brackets. Parts are
	<code>entry</code>, <code>sense</code>, <code>form</code>, <code>morph</code>, <code>example</code>, <code>translation</code>, <code>etymology</code>, <code>frame</code>, <code>slot</code>.
	<code>entry[ … ]</code> is the entry's own values. <code>lemma</code> is always the headword</dd>
	<dt>frame[ slot[ functor == ADDR ] ]</dt><dd>brackets nest</dd>
	<dt>pos is VERB AND NOT frame[ slot[ functor == LOC ] ]</dt><dd>no such part</dd>
	<dt>derived-from[ lemma == <i>word</i> ]</dt><dd>follows a link to another entry; <code>^derived-from[ … ]</code> follows it backwards</dd>
	<dt>pos is NOUN ; count by lang</dt><dd>counts the entries found per value of a field, or <code>; count by resource</code></dd>
	</dl><p>{%Which fields, parts and links a lexicon has differs per lexicon: they are listed under Lexicons, and its own examples are on the Search tab.}</p></section></div></div>";
	return;
}

$q = (string)($_GET['q'] ?? '');
$start = max(0, (int)($_GET['start'] ?? 0));
$per = (int)($_GET['per'] ?? 50); if ( !in_array($per, array(20, 50, 100, 200), true) ) $per = 50;
// example queries: written per project (Resources/lex-example.txt, see lx_examples), shown with their explanation
$examples = lx_examples($skey);

// the search panel
$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Search}</h2>
	<span class='lx-hint'><button type='button' class='lx-tab' id='lxb-toggle'>{%Query builder}</button> {%LQL} · <a href='" . lx_h($tabs['Help']) . "'>{%syntax}</a></span></div>
	<form method='get' action='index.php' id='lx-form'>
	<input type='hidden' name='action' value='lexsearch'><input type='hidden' name='store' value='" . lx_h($skey) . "'>
	<textarea name='q' rows='3' placeholder='" . lx_h($examples ? '{%e.g.} ' . preg_replace('/\s+/', ' ', $examples[0][1]) : '{%a word, or an LQL query}') . "'>" . lx_h($q) . "</textarea>
	<div class='lx-hint'>{%Enter to search} · {%Shift+Enter for a new line}</div>
	<div class='lxb' id='lxb' hidden></div>
	<div class='lx-row'><label>{%Entries per page} <select name='per'>";
foreach ( array(20, 50, 100, 200) as $n ) $maintext .= "<option" . ($n == $per ? " selected" : "") . ">$n</option>";
$maintext .= "</select></label><button type='submit' class='lx-btn'>{%Run search}</button></div></form>";
if ( $examples ) {
	// open while nothing has been searched yet; a title runs the example, the query and note say what it does
	$maintext .= "<details class='lx-examples'" . ($q === '' ? " open" : "") . "><summary>{%Examples} (" . count($examples) . ")</summary><ul>";
	foreach ( $examples as $ex ) $maintext .= "<li><a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $ex[1]))) . "'>" . lx_h($ex[0]) . "</a>"
		. " <code>" . lx_h($ex[1]) . "</code>" . ($ex[2] !== '' ? "<div class='lx-exnote'>" . lx_h($ex[2]) . "</div>" : "") . "</li>";
	$maintext .= "</ul></details>";
};
if ( !isset($st['error']) && $st ) {
	$maintext .= "<details class='lx-hint' style='margin-top:6px'><summary>{%Fields in this lexicon}</summary><p class='lx-fields'>";
	foreach ( $st['fields'] as $f ) $maintext .= "<a href='#' data-f='" . lx_h($f) . "'>" . lx_h($f) . "</a>";
	$maintext .= "</p></details>";
};
// the builder: next to this file (development), or in the layer's Scripts/ (as installed)
$sc = lx_schema($spath);
$bjs = is_file(__DIR__ . '/lexsearch-builder.js') ? __DIR__ . '/lexsearch-builder.js' : dirname(__DIR__) . '/Scripts/lexsearch-builder.js';
// field names as the dictionaries' people give them (display settings), for the builder
// and what the fields and levels are called and what they are (display settings, per resource; the first one wins)
$labels = array(); $descs = array(); $klabels = array(); $disp = lx_display($stores[$skey]);
$layers = array_merge(array($disp), array_values((array)($disp['resources'] ?? array())));
foreach ( $layers as $d ) {
	foreach ( (array)($d['fields'] ?? array()) as $f => $c ) {
		if ( !isset($labels[$f]) && ($c['label'] ?? '') !== '' ) $labels[$f] = $c['label'];
		if ( !isset($descs[$f]) && ($c['description'] ?? '') !== '' ) $descs[$f] = $c['description'];
	};
	foreach ( (array)($d['kinds'] ?? array()) as $k => $c ) if ( !isset($klabels[$k]) ) $klabels[$k] = $c;
};
if ( !isset($sc['error']) && is_file($bjs) ) $maintext .= "<script>window.LXB_SCHEMA = " . json_encode($sc, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_LABELS = " . json_encode((object)$labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_DESC = " . json_encode((object)$descs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_KINDS = " . json_encode((object)$klabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_API = " . json_encode(lx_url(array('store' => $skey)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ";\n"
	. file_get_contents($bjs) . "</script>";
$maintext .= "</section>
<script>
(function(){
	var f = document.getElementById('lx-form'), t = f.querySelector('textarea');
	t.addEventListener('keydown', function(ev){ if ( ev.key == 'Enter' && !ev.shiftKey ) { ev.preventDefault(); f.submit(); } });
	document.querySelectorAll('.lx-fields a[data-f]').forEach(function(a){ a.addEventListener('click', function(ev){
		ev.preventDefault(); t.value += (t.value && !/\\s$/.test(t.value) ? ' ' : '') + a.dataset.f + ' '; t.focus(); }); });
})();
</script>";

if ( $q === '' ) { $maintext .= "</div></div>"; return; };

// the results panel
$res = lx_run($spath, array($q, '--json', '--limit', (string)$per, '--offset', (string)$start));
$maintext .= "<section class='lx-panel'>";
if ( isset($res['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($res['error']) . "</div></section></div></div>"; return; };
$secs = "<span class='lx-hint'>" . sprintf('%.2f', $res['seconds']) . " s</span>";
if ( isset($res['count_by']) ) {
	$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Entries by} " . lx_h($res['count_by']) . "</h2>$secs</div>"
		. "<table class='lx-tbl' style='width:auto'><tr><th>" . lx_h($res['count_by']) . "</th><th>{%entries}</th></tr>";
	$cb = strtolower($res['count_by']);
	foreach ( $res['rows'] as $r ) {
		$v = $cb == 'resource' ? ($rnames[$r[0]] ?? lx_resname(array(), $r[0])) : ($cb == 'lang' ? lx_langname($r[0]) : $r[0]);
		$maintext .= "<tr><td>" . lx_h($v) . "</td><td class='num'>" . number_format($r[1]) . "</td></tr>";
	};
	$maintext .= "</table></section></div></div>";
	return;
}
$n = $res['total'];
$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . number_format($n) . " " . ($n == 1 ? "{%entry}" : "{%entries}") . "</h2>"
	. "<span class='lx-hint'>" . ($n > $per ? ($start + 1) . "–" . min($n, $start + $per) : "") . "</span>$secs</div>";
if ( $n > 0 ) {
	// only the columns that have a value in some row
	$cols = array('lemma' => '{%headword}', 'pos' => '{%part of speech}', 'lang' => '{%language}', 'segmentation' => '{%segmentation}', 'resource' => '{%resource}', 'id' => '{%id}');
	foreach ( $cols as $c => $label ) { $any = false; foreach ( $res['rows'] as $r ) if ( ($r[$c] ?? '') !== '' ) { $any = true; break; }; if ( !$any ) unset($cols[$c]); };
	// the resource only when the store has several; entry ids only for administrators
	if ( count($infos) < 2 ) unset($cols['resource']);
	if ( !$raw ) unset($cols['id']);
	$maintext .= "<table class='lx-tbl'><tr>";
	foreach ( $cols as $label ) $maintext .= "<th>$label</th>";
	$maintext .= "</tr>";
	foreach ( $res['rows'] as $r ) {
		$maintext .= "<tr>";
		foreach ( $cols as $c => $label ) {
			$v = (string)($r[$c] ?? '');
			if ( $c == 'lemma' ) $maintext .= "<td><a href='" . lx_h(lx_entry_url($skey, $r['uid'], array('q' => $q, 'start' => $start))) . "'>" . lx_h($v) . "</a></td>";
			elseif ( $c == 'segmentation' ) $maintext .= "<td class='mono'>" . lx_h($v) . "</td>";
			elseif ( $c == 'id' ) $maintext .= "<td class='id'>" . lx_h($v) . "</td>";
			elseif ( $c == 'resource' ) $maintext .= "<td>" . lx_h($rnames[$v] ?? lx_resname(array(), $v)) . "</td>";
			elseif ( $c == 'lang' ) $maintext .= "<td>" . lx_h(implode(', ', array_map('lx_langname', explode(' ', $v)))) . "</td>";
			else $maintext .= "<td>" . lx_h($v) . "</td>";
		};
		$maintext .= "</tr>";
	};
	$maintext .= "</table><div class='lx-pager'>";
	if ( $start > 0 ) $maintext .= "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'per' => $per, 'start' => max(0, $start - $per)))) . "'>← {%previous}</a>";
	if ( $start + $per < $n ) $maintext .= "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'per' => $per, 'start' => $start + $per))) . "'>{%next} →</a>";
	$maintext .= "</div>";
};
$maintext .= "</section></div></div>";
?>
