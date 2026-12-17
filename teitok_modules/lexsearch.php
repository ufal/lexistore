<?php
// lexsearch (DRAFT): search page for lexicon stores, in the look of flexicorp.
//   index.php?action=lexsearch[&store=KEY][&q=QUERY][&ql=dcql][&start=N][&per=N]   search and results (ql: the query
//                                                                        language, LQL or DCQL for derivational networks)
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
if ( $act == 'schema' && $spath !== '' ) {    // the query builder's schema, asked for after the page is up (a big store takes a while)
	header('Content-Type: application/json; charset=utf-8');
	print json_encode(lx_schema($spath), JSON_UNESCAPED_UNICODE);
	exit;
};
if ( ($act == 'suggest' || $act == 'parse') && $spath !== '' ) {
	header('Content-Type: application/json; charset=utf-8');
	if ( $act == 'suggest' ) {
		$args = array('--suggest', (string)($_GET['field'] ?? ''), (string)($_GET['q'] ?? ''), '--limit', '12');
		if ( preg_match('/^[a-z]+$/', (string)($_GET['kind'] ?? '')) ) array_push($args, '--kind', $_GET['kind']);
	} else $args = array('--parse', (string)($_GET['q'] ?? ''), '--ql', ($_GET['ql'] ?? '') === 'dcql' ? 'dcql' : 'lql');
	print json_encode(lx_run($spath, $args, 20), JSON_UNESCAPED_UNICODE);
	exit;
};
$tab = $_GET['tab'] ?? 'search';
if ( !in_array($tab, array('search', 'browse', 'lexicons', 'export', 'help'), true) ) $tab = 'search';

$tabs = array('Search' => lx_url(array('store' => $skey)), 'Browse' => lx_url(array('store' => $skey, 'tab' => 'browse')), 'Lexicons' => lx_url(array('store' => $skey, 'tab' => 'lexicons')),
	'Help' => lx_url(array('store' => $skey, 'tab' => 'help')));
// Export: only where an author has allowed a dictionary of this store to be exported (lexadmin)
$export_on = false;
if ( $skey !== '' ) { $st0 = lx_stats($stores[$skey]['path']); $i0 = lx_resinfo($stores[$skey], $st0); foreach ( ($st0['resources'] ?? array()) as $r0 ) { $e0 = lx_export_settings($stores[$skey], $r0['name'], $i0[$r0['name']] ?? array()); if ( $e0['allow'] && $e0['formats'] ) { $export_on = true; break; } } };
if ( $export_on ) { $keepHelp = $tabs['Help']; unset($tabs['Help']); $tabs['Export'] = lx_url(array('store' => $skey, 'tab' => 'export')); $tabs['Help'] = $keepHelp; };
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

if ( $tab == 'export' ) { $store = $stores[$skey]; require __DIR__ . '/lexexport.inc.php'; return; };

if ( $tab == 'help' ) {
	$maintext .= "<section class='lx-panel lx-help'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Query syntax}</h2></div>
	<p>Queries are written in LQL, the lexicon query language. A query finds entries. Brackets do what <code>within</code> does in CQL: the conditions inside them hold on one and the same part.</p><dl>
	<dt><i>word</i></dt><dd>the headword is this word; case is ignored</dd>
	<dt>lemma = a*</dt><dd>without quotes, <code>*</code> and <code>?</code> are wildcards: headwords that start with a</dd>
	<dt>lemma = &quot;a.*(t|ci)&quot;</dt><dd>in quotes, a regular expression over the whole value, with case; add <code>%c</code> to ignore case, <code>%d</code> to ignore accents</dd>
	<dt>lemma == <i>word</i></dt><dd>exactly this string; nothing in it is special</dd>
	<dt>definition = <i>word</i></dt><dd>in running text (definitions, examples, notes), and in <code>segmentation</code>, <code>=</code> looks for a word</dd>
	<dt>pos is NOUN</dt><dd>a UD value</dd>
	<dt>translation =/ignoreAccents <i>word</i></dt><dd>modifiers: <code>/ignoreCase</code>, <code>/ignoreAccents</code>, <code>/lang=cs</code></dd>
	<dt>form[ Case is Loc AND Number is Plur ]</dt><dd>one part meets every condition in the brackets. Parts are
	<code>entry</code>, <code>sense</code>, <code>form</code>, <code>morph</code>, <code>example</code>, <code>translation</code>, <code>etymology</code>, <code>frame</code>, <code>slot</code>.
	<code>entry[ … ]</code> is the entry's own values. <code>lemma</code> is always the headword</dd>
	<dt>frame[ slot[ functor == ADDR ] ]</dt><dd>brackets nest</dd>
	<dt>pos is VERB AND NOT frame[ slot[ functor == LOC ] ]</dt><dd>no such part</dd>
	<dt>derived-from[ lemma == <i>word</i> ]</dt><dd>follows a link to another entry; <code>^derived-from[ … ]</code> follows it backwards</dd>
	<dt>a &amp; b &nbsp; a | b &nbsp; ! a</dt><dd>CQL's spelling of AND, OR and NOT (with spaces around them); not in LexCQL</dd>
	<dt>sense[ definition = *@lemma* ]</dt><dd><code>@name</code> is the value of another field of the enclosing unit (here the entry's lemma); in quotes <code>&quot;@name&quot;</code> is the plain text</dd>
	<dt>length(lemma) = 8 &nbsp; count(sense) &gt;= 3</dt><dd>computed numbers: the length of a value, the number of parts (<code>count(example)</code>) or links (<code>count(^see)</code>); also <code>; count by length(lemma)</code></dd>
	<dt>length(lemma) = 8 &amp; letters(lemma) contains eert</dt><dd>word games: <code>contains</code> has at least these letters, <code>within</code> can be made from these (a <code>?</code> is a blank), <code>=</code> is an anagram</dd>
	<dt>length(lemma) &gt; 3 ; sort by length(lemma) desc, lemma</dt><dd>orders the results by one or more keys (a field, <code>lemma</code>, <code>resource</code>, <code>length(F)</code>, <code>count(PART)</code>), <code>desc</code> reverses a key</dd>
	<dt>example[ text = kind ] ; list example</dt><dd>shows the parts that matched (here the example sentences, each with its entry) instead of the entries; <code>list sense</code>, <code>list etymology</code> …</dd>
	<dt>has definition &nbsp; NOT has etymology</dt><dd>the entry has a value of that field, or a part (<code>has sense</code>, <code>has example</code>) or a link (<code>has derived-from</code>, <code>has ^see</code>)</dd>
	<dt>NOT pos = VERB &nbsp; pos != VERB</dt><dd>entries with no such value, also those without the field; <code>pos &lt;&gt; VERB</code> asks for another value. <code>NOT</code> stands before a clause, a part or <code>( … )</code></dd>
	<dt>resource = vallex*</dt><dd>entries of one resource (dictionary) of a lexicon</dd>
	<dt>*</dt><dd>every entry; <code>* ; count by pos</code> counts over the whole lexicon</dd>
	<dt>pos is NOUN ; count by lang</dt><dd>counts the entries found per value of a field, or <code>; count by resource</code></dd>
	<dt>* ; count by aspect, pos</dt><dd>two fields: entries per pair of values; the two values of a slot or another part are paired within that part</dd>
	<dt>frequency &gt; 1000</dt><dd>numeric comparison: <code>&lt;</code> <code>&gt;</code> <code>&lt;=</code> <code>&gt;=</code></dd>
	<dt>^derived-from[ pos == NOUN ] AND ^derived-from[ pos == ADJ ]</dt><dd>two clauses on the same link or part match two different entries or parts</dd>
	</dl>
	<h2 class='lx-panel-title'>LexCQL</h2>
	<p>{%LexCQL is the query language of CLARIN's federated search for lexicons: choose it next to the search box. There = finds a word in the value and ignores case, == is the exact value with * and ? as wildcards, and /regexp makes the term a regular expression. It has no brackets and no counts.}</p>
	<h2 class='lx-panel-title'>DCQL</h2>
	<p>{%Lexicons of derivations (DeriNet, Universal Derivations, UniSegments) can also be searched in DCQL, the query language of DeriSearch: choose DCQL next to the search box. The results show the same query in LQL.}</p><dl>
	<dt><i>word</i> &nbsp; &quot;<i>regex</i>&quot;</dt><dd>the lemma is the word, or matches the regular expression (the whole lemma)</dd>
	<dt>[lemma==&quot;učit&quot; pos==&quot;VERB&quot;]</dt><dd>one lexeme; <code>==</code> <code>!==</code> the exact value, <code>=</code> <code>!=</code> a regular expression, <code>&lt;</code> <code>&gt;</code> <code>&lt;=</code> <code>&gt;=</code> numbers; <code>and</code>, <code>or</code>, <code>not</code>, parentheses; <code>[]</code> any lexeme</dd>
	<dt>[lemma==&quot;učit&quot;] [pos==&quot;NOUN&quot;]</dt><dd>a lexeme and one derived from it; the hit is the first lexeme</dd>
	<dt>[] ([lemma=&quot;.*tel&quot;], [lemma=&quot;.*ní&quot;])</dt><dd>a lexeme with two different derived lexemes</dd>
	<dt>[pos==&quot;NOUN&quot;] &lt;SemanticLabel==&quot;Diminutive&quot;&gt; [pos==&quot;NOUN&quot;]</dt><dd>the relation: <code>Type</code>, <code>SemanticLabel</code></dd>
	<dt>feats/Gender, misc/corpus_stats/absolute_count</dt><dd>attributes as in DeriSearch</dd>
	</dl><p>{%Which fields, parts and links a lexicon has differs per lexicon: they are listed under Lexicons, and its own examples are on the Search tab.}</p>
	<h2 class='lx-panel-title'>{%Export}</h2>
	<p>{%Where the Export tab is shown, the dictionaries can be downloaded in other formats. Only what fits a format is in the file; what has no place in it is left out, and nothing is guessed. Check the licence of a dictionary before you reuse a copy: a converted copy is an adaptation.}</p><dl>
	<dt>lexjsonl</dt><dd>{%our own format: the complete dictionary, one record per line, as the lexicon stores it}</dd>
	<dt>SKOS</dt><dd>{%concepts (classes, hierarchies) with labels, broader and narrower; for dictionaries that have concepts}</dd>
	<dt>OntoLex-Lemon</dt><dd>{%entries, senses, forms and links as linked data (Turtle), for dictionaries with entries}</dd>
	<dt>TEI Lex-0</dt><dd>{%entries as TEI XML: lemma, part of speech, senses with definitions and examples, valency frames as subcategorisation, cross-references}</dd>
	<dt>XDXF</dt><dd>{%dictionary articles that dictionary programs can read: headword, part of speech, senses, translations, examples}</dd>
	<dt>RDF</dt><dd>{%everything, in the export's own vocabulary (Turtle); not a shared standard}</dd>
	</dl><p>{%The formats offered for a dictionary are those that fit it completely, and those its administrators have added. Administrators also see how each format fits and what is left out.}</p></section></div></div>";
	return;
}

$q = (string)($_GET['q'] ?? '');
// DCQL (DeriSearch's query language) is offered where the store has derivations to search
$dcql_ok = in_array('derived-from', (array)($st['links'] ?? array()), true);
$ql = (string)($_GET['ql'] ?? '');
if ( $ql !== 'lexcql' && !($ql === 'dcql' && $dcql_ok) ) $ql = 'lql';
$qlp = $ql != 'lql' ? array('ql' => $ql) : array();
$start = max(0, (int)($_GET['start'] ?? 0));
$per = (int)($_GET['per'] ?? 50); if ( !in_array($per, array(20, 50, 100, 200), true) ) $per = 50;
// example queries: written per project (Resources/lex-example.txt, see lx_examples), shown with their explanation
$examples = lx_examples($skey);

// the search panel
$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Search}</h2>
	<span class='lx-hint'><button type='button' class='lx-tab' id='lxb-toggle'" . ($ql != 'lql' ? " hidden" : "") . ">{%Query builder}</button> "
	. "<select name='ql' form='lx-form' title='{%Query language}'><option value='lql'>LQL</option><option value='lexcql'" . ($ql == 'lexcql' ? " selected" : "") . ">LexCQL</option>"
	. ($dcql_ok ? "<option value='dcql'" . ($ql == 'dcql' ? " selected" : "") . ">DCQL</option>" : "") . "</select>"
	. " · <a href='" . lx_h($tabs['Help']) . "'>{%syntax}</a></span></div>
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
	foreach ( $examples as $ex ) $maintext .= "<li><a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $ex[1]) + (($ex[3] ?? 'lql') != 'lql' ? array('ql' => $ex[3]) : array()))) . "'>" . lx_h($ex[0]) . "</a>"
		. (($ex[3] ?? 'lql') != 'lql' ? " <span class='lx-hint'>" . ($ex[3] == 'dcql' ? "DCQL" : "LexCQL") . "</span>" : "") . " <code>" . lx_h($ex[1]) . "</code>" . ($ex[2] !== '' ? "<div class='lx-exnote'>" . lx_h($ex[2]) . "</div>" : "") . "</li>";
	$maintext .= "</ul></details>";
};
if ( !isset($st['error']) && $st ) {
	$maintext .= "<details class='lx-hint' style='margin-top:6px'><summary>{%Fields in this lexicon}</summary><p class='lx-fields'>";
	foreach ( $st['fields'] as $f ) $maintext .= "<a href='#' data-f='" . lx_h($f) . "'>" . lx_h($f) . "</a>";
	$maintext .= "</p></details>";
};
// the builder: next to this file (development), or in the layer's Scripts/ (as installed)
$sc = lx_schema_cached($spath); $lazy = ($sc === null);    // not at hand: the page comes up now and the builder loads it in the background
$bjs = is_file(__DIR__ . '/lexsearch-builder.js') ? __DIR__ . '/lexsearch-builder.js' : dirname(__DIR__) . '/Scripts/lexsearch-builder.js';
// field names as the dictionaries' people give them (display settings), for the builder
// and what the fields and levels are called and what they are (display settings, per resource; the first one wins)
$labels = array(); $descs = array(); $klabels = array(); $hidden = array(); $disp = lx_display($stores[$skey]);
$layers = array_merge(array($disp), array_values((array)($disp['resources'] ?? array())));
foreach ( $layers as $d ) {
	foreach ( (array)($d['fields'] ?? array()) as $f => $c ) {
		if ( !isset($labels[$f]) && ($c['label'] ?? '') !== '' ) $labels[$f] = $c['label'];
		if ( !isset($descs[$f]) && ($c['description'] ?? '') !== '' ) $descs[$f] = $c['description'];
		if ( !empty($c['hide']) ) $hidden[$f] = true;
	};
	foreach ( (array)($d['kinds'] ?? array()) as $k => $c ) if ( !isset($klabels[$k]) ) $klabels[$k] = $c;
};
// the fields the dictionary's people call main (display settings: "main": true), and what each resource says about a field (for the hover)
$mainf = array(); $fieldres = array();
foreach ( $layers as $d ) foreach ( (array)($d['fields'] ?? array()) as $f => $c ) if ( !empty($c['main']) ) $mainf[$f] = true;
foreach ( (array)($disp['resources'] ?? array()) as $rid => $d ) foreach ( (array)($d['fields'] ?? array()) as $f => $c ) {
	if ( ($c['label'] ?? '') === '' && ($c['description'] ?? '') === '' ) continue;
	$fieldres[$f][] = array($rnames[$rid] ?? $rid, (string)($c['label'] ?? ''), (string)($c['description'] ?? ''));
};
$bglobals = "window.LXB_LABELS = " . json_encode((object)$labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_DESC = " . json_encode((object)$descs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_MAIN = " . json_encode(array_keys($mainf), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_FIELDRES = " . json_encode((object)$fieldres, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_HIDE = " . json_encode(array_keys($hidden), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_KINDS = " . json_encode((object)$klabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_RESOURCES = " . json_encode(count($st['resources'] ?? array()) > 1 ? array_map(function ( $r ) use ( $rnames ) { return array('id' => $r['name'], 'name' => $rnames[$r['name']] ?? $r['name'], 'entries' => (int)($r['entries'] ?? 0)); }, array_values($st['resources'])) : array(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n"
	. "window.LXB_API = " . json_encode(lx_url(array('store' => $skey)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ";\n";
if ( is_file($bjs) && !isset($sc['error']) ) {
	$maintext .= lx_fx_tip_script();    // the hover hints of the builder (FX.tip)
	$bcode = file_get_contents($bjs);
	if ( !$lazy ) $maintext .= "<script>window.LXB_SCHEMA = " . json_encode($sc, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ";\n" . $bglobals . $bcode . "</script>";
	else $maintext .= "<script>" . $bglobals . "(function(){ var b = document.getElementById('lxb-toggle'), t0 = b ? b.textContent : '';
		if ( b ) { b.disabled = true; b.textContent = t0 + ' (loading…)'; }
		var fail = function ( m ) { if ( b ) b.textContent = t0 + ' (unavailable)'; if ( m && window.console ) console.error(m); };
		fetch(window.LXB_API + '&act=schema').then(function ( r ) { return r.json(); }).then(function ( s ) {
			if ( !s || s.error ) return fail(s && s.error);
			window.LXB_SCHEMA = s; if ( b ) { b.disabled = false; b.textContent = t0; }
			" . $bcode . "
		}).catch(function () { fail(); }); })();</script>";
};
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
$res = lx_run($spath, array($q, '--json', '--limit', (string)$per, '--offset', (string)$start, '--ql', $ql));
$maintext .= "<section class='lx-panel'>";
if ( isset($res['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($res['error']) . "</div></section></div></div>"; return; };
// share link: the page's whole state (store, query, language, page size, position) in one URL that reproduces this result
$share = lx_url(array('store' => $skey, 'q' => $q) + $qlp + ($per != 50 ? array('per' => $per) : array()) + ($start > 0 ? array('start' => $start) : array()));
$qlinks = implode(' ', lx_query_links(lx_resinfo($stores[$skey], lx_stats($spath)), $q, $ql));    // "the same on the resource's own site", where a lexicon declares query_url
$secs = "<span class='lx-hint'>" . sprintf('%.2f', $res['seconds']) . " s</span> "
	. "<button type='button' class='lx-tab lx-share' data-url='" . lx_h($share) . "' title='{%Copy a link to this search}'>{%Share link}</button> $qlinks"
	. "<script>(function(){ document.querySelectorAll('.lx-share').forEach(function(b){ if ( b.dataset.on ) return; b.dataset.on = 1; b.addEventListener('click', function(){"
	. " var u = new URL(b.dataset.url, window.location.href).href, t = b.textContent;"
	. " var done = function(){ b.textContent = '✓ ' + t; setTimeout(function(){ b.textContent = t; }, 2000); };"
	. " if ( navigator.clipboard && navigator.clipboard.writeText ) navigator.clipboard.writeText(u).then(done, function(){ window.prompt(t, u); }); else window.prompt(t, u); }); }); })();</script>";
if ( isset($res['list']) ) {    // ; list KIND: the parts that matched, each with its entry
	$n = $res['total']; $kn = lx_h($res['list']);
	$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . number_format($n) . " $kn" . ($n == 1 ? "" : "s") . "</h2>"
		. "<span class='lx-hint'>" . ($n > $per ? ($start + 1) . "–" . min($n, $start + $per) : "") . "</span>$secs</div>";
	if ( $n > 0 ) {
		$maintext .= "<table class='lx-tbl'><tr><th>{%headword}</th><th>$kn</th></tr>";
		foreach ( $res['rows'] as $r ) {
			$cell = array();
			foreach ( $r['texts'] as $t ) $cell[] = ( $t[0] === 'text' ? '' : "<i class='lx-hint'>" . lx_h($t[0]) . "</i> " ) . lx_h($t[1]);
			foreach ( $r['props'] as $f => $vs ) if ( strpos($f, 'x_') !== 0 ) $cell[] = "<span class='lx-hint'>" . lx_h($f) . ":</span> " . lx_h(implode(', ', $vs));
			$maintext .= "<tr><td><a href='" . lx_h(lx_entry_url($skey, $r['entry']['uid'], array('q' => $q, 'start' => $start) + $qlp)) . "'>" . lx_h($r['entry']['lemma']) . "</a></td><td>" . implode("<br>", $cell) . "</td></tr>";
		};
		$maintext .= "</table><div class='lx-pager'>";
		if ( $start > 0 ) $maintext .= "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'per' => $per, 'start' => max(0, $start - $per)) + $qlp)) . "'>← {%previous}</a>";
		if ( $start + $per < $n ) $maintext .= "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'per' => $per, 'start' => $start + $per) + $qlp)) . "'>{%next} →</a>";
		$maintext .= "</div>";
	};
	$maintext .= "</section></div></div>";
	return;
}
if ( isset($res['fields']) ) {    // two fields
	require_once( __DIR__ . '/lexcount.inc.php' );
	$base = trim(preg_replace('/;\s*count\s+by\s+[^;"]+$/i', '', $q));
	$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Entries by} " . lx_h($res['count_by']) . "</h2>$secs</div>"
		. lx_pair_table($res, $base,
			function ( $f, $v ) use ( $rnames ) { $f = strtolower($f); return $f == 'resource' ? ($rnames[$v] ?? lx_resname(array(), $v)) : ($f == 'lang' ? lx_langname($v) : $v); },
			function ( $cond ) use ( $skey, $base, $per ) { return lx_url(array('store' => $skey, 'q' => $base === '*' ? $cond : "($base) AND $cond", 'per' => $per)); })
		. "</section></div></div>";
	return;
}
if ( isset($res['count_by']) ) {
	$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Entries by} " . lx_h($res['count_by']) . "</h2>$secs</div>"
		. "<table class='lx-tbl' style='width:auto'><tr><th>" . lx_h($res['count_by']) . "</th><th>{%entries}</th></tr>";
	$cb = strtolower($res['count_by']);
	// each value links to its entries: the query that was counted, with that value added
	$base = trim(preg_replace('/;\s*count\s+by\s+\S+\s*$/i', '', $q));
	foreach ( $res['rows'] as $r ) {
		$v = $cb == 'resource' ? ($rnames[$r[0]] ?? lx_resname(array(), $r[0])) : ($cb == 'lang' ? lx_langname($r[0]) : $r[0]);
		$cell = lx_h($v);
		if ( (string)$r[0] !== '(none)' ) {
			$cond = $res['count_by'] . ' == "' . addcslashes((string)$r[0], '\\"*?') . '"';
			$cell = "<a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $base === '*' ? $cond : "($base) AND $cond", 'per' => $per))) . "'>$cell</a>";
		};
		$maintext .= "<tr><td>$cell</td><td class='num'>" . number_format($r[1]) . "</td></tr>";
	};
	$sum = array_sum(array_column($res['rows'], 1));
	if ( isset($res['total']) ) $maintext .= "<tr style='border-top:2px solid #999;font-weight:600'><td>{%total entries}</td><td class='num'>" . number_format($res['total']) . "</td></tr>";
	$maintext .= "</table>";
	// why the rows need not add up to the total
	if ( isset($res['total']) && $sum != $res['total'] ) $maintext .= "<p class='lx-hint'>" . (count($res['rows']) >= 50 ? "{%Only the 50 most frequent values are listed.} " : "")
		. "{%The rows need not add up to the total: an entry without a value is in no row, and one with several values is in each of them.}</p>";
	$maintext .= "</section></div></div>";
	return;
}
$n = $res['total'];
$maintext .= "<div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . number_format($n) . " " . ($n == 1 ? "{%entry}" : "{%entries}") . "</h2>"
	. "<span class='lx-hint'>" . ($n > $per ? ($start + 1) . "–" . min($n, $start + $per) : "") . "</span>$secs</div>";
// a DCQL query in LQL: the same search, to read or to go on with in LQL
if ( isset($res['lql']) ) $maintext .= "<p class='lx-hint'>{%In LQL}: <a href='" . lx_h(lx_url(array('store' => $skey, 'q' => $res['lql']))) . "'><code>" . lx_h($res['lql']) . "</code></a></p>";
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
			if ( $c == 'lemma' ) $maintext .= "<td><a href='" . lx_h(lx_entry_url($skey, $r['uid'], array('q' => $q, 'start' => $start) + $qlp)) . "'>" . lx_h($v) . "</a></td>";
			elseif ( $c == 'segmentation' ) $maintext .= "<td class='mono'>" . lx_h($v) . "</td>";
			elseif ( $c == 'id' ) $maintext .= "<td class='id'>" . lx_h($v) . "</td>";
			elseif ( $c == 'resource' ) $maintext .= "<td>" . lx_h($rnames[$v] ?? lx_resname(array(), $v)) . "</td>";
			elseif ( $c == 'lang' ) $maintext .= "<td>" . lx_h(implode(', ', array_map('lx_langname', explode(' ', $v)))) . "</td>";
			else $maintext .= "<td>" . lx_h($v) . "</td>";
		};
		$maintext .= "</tr>";
	};
	$maintext .= "</table><div class='lx-pager'>";
	if ( $start > 0 ) $maintext .= "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'per' => $per, 'start' => max(0, $start - $per)) + $qlp)) . "'>← {%previous}</a>";
	if ( $start + $per < $n ) $maintext .= "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'q' => $q, 'per' => $per, 'start' => $start + $per) + $qlp)) . "'>{%next} →</a>";
	$maintext .= "</div>";
};
$maintext .= "</section></div></div>";
?>
