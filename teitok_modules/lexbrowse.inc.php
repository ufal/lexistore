<?php
// The Browse tab of lexsearch: the headword list of a lexicon, page by page (lexq.py --browse over the table hw that
// headwords.py builds). The order is that of the resource's language (ICU); "all resources" is in their shared language, else ICU root.
// A language (&lang=) lists the headwords of that language only, over all resources (all Czech valency lexicons as
// one list) or of one resource, in that language's order and with its letter row.
// Expects from lexsearch.php: $stores, $skey, $spath, $st (stats), $tabs; ends the page itself.
//   &res=R   one resource      &lang=L   one language
//   &at=N / &after=N / &before=N   a place in the list      &letter=L      &from=WORD (Go to)
//   &uid=N   an entry to mark  &per=N

$res = (string)($_GET['res'] ?? '');
$names = array(); $langs = array();
foreach ( ($st['resources'] ?? array()) as $r ) { $names[] = $r['name']; $langs[$r['name']] = $r['langs'][0] ?? ''; };
// people see names; the code of a resource stays in the address
if ( !in_array($res, $names, true) ) $res = '';
if ( $res === '' && count($names) == 1 ) $res = $names[0];    // one resource: its own language's order
// the languages of the headword list (an entry's own language, else its resource's), with their resources
$lgs = array();
$lq = lx_run($spath, array('--languages'));
foreach ( ($lq['languages'] ?? array()) as $l ) if ( $l['lang'] !== '' ) $lgs[$l['lang']] = $l;
$lang = (string)($_GET['lang'] ?? '');
if ( !isset($lgs[$lang]) || count($lgs) < 2 ) $lang = '';
if ( $lang !== '' && $res !== '' && !isset($lgs[$lang]['resources'][$res]) ) $res = '';   // a resource without that language
$num = function ( $k ) { return isset($_GET[$k]) && preg_match('/^\d+$/', (string)$_GET[$k]) ? (int)$_GET[$k] : null; };
$at = $num('at'); $after = $num('after'); $before = $num('before');
$letter = mb_substr((string)($_GET['letter'] ?? ''), 0, 3, 'UTF-8');
$from = (string)($_GET['from'] ?? '');
$mark = (int)($_GET['uid'] ?? 0);
$per = (int)($_GET['per'] ?? 50); if ( !in_array($per, array(20, 50, 100, 200), true) ) $per = 50;
$sel = ($res !== '' ? array('res' => $res) : array()) + ($lang !== '' ? array('lang' => $lang) : array()) + ($per != 50 ? array('per' => $per) : array());
$base = array('store' => $skey, 'tab' => 'browse') + $sel;
$ra = array_merge($res !== '' ? array('--resource', $res) : array(), $lang !== '' ? array('--lang', $lang) : array());

// Go to: the place of the first headword not before the word, found with the language's collator (as the list was
// ordered), narrowing the list with a few probes; without intl, lexq's folded approximation
// as collate.php sorts: leading punctuation left out ("-able" as "able")
function lx_sortform_b ( $w ) { $t = preg_replace('/^[^\p{L}\p{N}]+/u', '', $w); return $t === '' || $t === null ? $w : $t; }
function lx_goto ( $spath, $ra, $word, $lang ) {
	$col = class_exists('Collator') ? collator_create($lang !== '' ? preg_replace('/[-_].*$/', '', $lang) : 'root') : null;
	if ( !$col ) return null;
	$lo = 0; $hi = -1;
	for ( $round = 0; $round < 8; $round++ ) {
		$p = lx_run($spath, array_merge(array('--probe', (string)$lo, (string)$hi, '--k', '64'), $ra));
		if ( isset($p['error']) || !$p['probes'] ) return null;
		$hi = $p['hi']; $prev = null; $first = null;
		foreach ( $p['probes'] as $x ) { if ( $col->compare(lx_sortform_b($x[1]), lx_sortform_b($word)) >= 0 ) { $first = $x[0]; break; }; $prev = $x[0]; };
		if ( $first === null ) return $hi + 1;                              // after the last headword
		if ( $prev === null || $first - $prev <= 1 ) return $first;         // the first probe, or neighbours: found
		$lo = $prev + 1; $hi = $first;
	};
	return $lo;
}
// all resources: in their language when they share one (as headwords.py ordered them), else ICU root
$alllang = count(array_unique(array_values($langs))) == 1 ? (string)reset($langs) : '';
if ( count($lgs) == 1 ) $alllang = (string)key($lgs);
if ( $from !== '' && $at === null && $after === null && $before === null ) $at = lx_goto($spath, $ra, $from, $lang !== '' ? $lang : ($res !== '' ? $langs[$res] : $alllang));

$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Browse}</h2>"
	. "<span class='lx-hint' id='lx-order'></span></div>"
	. "<form method='get' action='index.php' class='lx-row' style='margin:0 0 8px'><input type='hidden' name='action' value='lexsearch'>"
	. "<input type='hidden' name='store' value='" . lx_h($skey) . "'><input type='hidden' name='tab' value='browse'>";
if ( count($lgs) > 1 ) {
	$maintext .= "<label>{%Language} <select name='lang' onchange='this.form.submit()'><option value=''>{%all languages}</option>";
	foreach ( $lgs as $c => $l ) $maintext .= "<option value='" . lx_h($c) . "'" . ($c === $lang ? " selected" : "") . ">" . lx_h(lx_langname($c))
		. " (" . number_format($l['headwords']) . ")</option>";
	$maintext .= "</select></label>";
};
if ( count($names) > 1 ) {
	$maintext .= "<label>{%Resource} <select name='res' onchange='this.form.submit()'><option value=''>{%all resources}</option>";
	$sorted = $rnames; asort($sorted, SORT_NATURAL | SORT_FLAG_CASE);
	foreach ( $sorted as $n => $label ) {
		if ( $lang !== '' && !isset($lgs[$lang]['resources'][$n]) ) continue;    // only the resources with this language
		$maintext .= "<option value='" . lx_h($n) . "'" . ($n === $res ? " selected" : "") . ">" . lx_h($label) . "</option>";
	};
	$maintext .= "</select></label>";
};
$maintext .= "<label>{%Go to} <input type='text' name='from' value='" . lx_h($from) . "' placeholder='{%a word or its beginning}'></label>"
	. "<label>{%Per page} <select name='per'>";
foreach ( array(20, 50, 100, 200) as $n ) $maintext .= "<option" . ($n == $per ? " selected" : "") . ">$n</option>";
$maintext .= "</select></label><button type='submit' class='lx-btn'>{%Go}</button></form>";

// the letter row, in the language's order (from the store's letters file): as in pw_dict, "#" is numbers and
// symbols, "*" other scripts, and a script with hundreds of letters gets no row unless the resource declares its
// own index (header resource.index: radicals)
$cache = "tmp/lex-letters-" . md5($spath . @filemtime($spath) . "|$res|$lang") . ".json";
$lt = is_file($cache) ? json_decode(file_get_contents($cache), true) : null;
if ( !$lt ) { $lt = lx_run($spath, array_merge(array('--letters'), $ra)); if ( !isset($lt['error']) && is_dir('tmp') ) @file_put_contents($cache, json_encode($lt)); };
$ls = $lt['letters'] ?? array();
$nreal = 0; foreach ( $ls as $l ) if ( $l[0] !== '#' && $l[0] !== '*' ) $nreal++;
if ( $nreal && $nreal <= (!empty($lt['declared']) ? 400 : 80) ) {    // a declared index (radicals) may be long
	$maintext .= "<div class='lx-letters" . ($nreal > 80 ? " long" : "") . "'>";    // a long row (radicals) scrolls
	foreach ( array_merge(array_filter($ls, function ( $l ) { return $l[0] === '#'; }), array_filter($ls, function ( $l ) { return $l[0] !== '#' && $l[0] !== '*'; }), array_filter($ls, function ( $l ) { return $l[0] === '*'; })) as $l ) {
		$label = $l[0] === '#' ? '{%0–9, symbols}' : ($l[0] === '*' ? '{%other scripts}' : lx_h($l[0]));
		$maintext .= "<a href='" . lx_h(lx_url($base + array('letter' => $l[0]))) . "' title='" . number_format($l[1]) . "'"
			. ($l[0] === $letter ? " class='on'" : "") . ">$label</a>";
	};
	$maintext .= "</div>";
};

$args = array('--browse', '--limit', (string)$per);
if ( $before !== null ) array_push($args, '--before', (string)$before);
elseif ( $after !== null ) array_push($args, '--after', (string)$after);
elseif ( $at !== null ) array_push($args, '--at', (string)$at);
elseif ( $letter !== '' ) array_push($args, '--letter', $letter);
else array_push($args, '--start', $from);
$b = lx_run($spath, array_merge($args, $ra));
if ( isset($b['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($b['error']) . "</div></section></div></div>"; return; };
if ( !$b['rows'] ) { $maintext .= "<p>{%This lexicon has no headwords to list.}</p></section></div></div>"; return; };
if ( !empty($b['order']) ) {
	$o = preg_match('/^icu:(\S+)/', $b['order'], $m) ? ($m[1] == 'root' ? '{%alphabetical order}' : '{%alphabetical order of} ' . lx_h(lx_langname($m[1]))) : '{%alphabetical order, accents ignored}';
	$maintext = str_replace("<span class='lx-hint' id='lx-order'></span>", "<span class='lx-hint' id='lx-order'>$o</span>", $maintext);
};

$pager = "<div class='lx-pager'>"
	. ($b['prev'] !== null ? "<a class='lx-tab' href='" . lx_h(lx_url($base + array('before' => $b['prev']))) . "'>‹ {%Previous}</a>" : "<span></span>")
	. "<span class='lx-hint'>" . lx_h($b['rows'][0]['headword']) . " – " . lx_h(end($b['rows'])['headword']) . "</span>"
	. ($b['next'] !== null ? "<a class='lx-tab' href='" . lx_h(lx_url($base + array('after' => $b['next']))) . "'>{%Next} ›</a>" : "<span></span>") . "</div>";
$cols = array('headword' => '{%headword}', 'pos' => '{%part of speech}', 'lang' => '{%language}', 'resource' => '{%resource}');
foreach ( array('pos', 'lang') as $c ) { $any = false; foreach ( $b['rows'] as $r ) if ( ($r[$c] ?? '') !== '' ) { $any = true; break; }; if ( !$any ) unset($cols[$c]); };
if ( $res !== '' ) unset($cols['resource']);
if ( $lang !== '' ) unset($cols['lang']);
// the way back from an entry: this page, by its first place
$here = array('at' => $b['rows'][0]['place']) + $sel;
$maintext .= $pager . "<table class='lx-tbl'><tr>";
foreach ( $cols as $label ) $maintext .= "<th>$label</th>";
$maintext .= "</tr>";
foreach ( $b['rows'] as $r ) {
	$maintext .= "<tr" . ($r['uid'] == $mark ? " class='lx-mark'" : "") . ">";
	foreach ( $cols as $c => $label ) {
		$v = (string)($r[$c] ?? '');
		if ( $c == 'headword' ) $maintext .= "<td><a href='" . lx_h(lx_entry_url($skey, $r['uid'], array('browse' => http_build_query($here)))) . "'>" . lx_h($v) . "</a>"
			. (strpos($r['lemma'], ' / ') !== false ? " <span class='lx-hint'>(" . lx_h($r['lemma']) . ")</span>" : "") . "</td>";
		elseif ( $c == 'resource' ) $maintext .= "<td>" . lx_h($rnames[$v] ?? lx_resname(array(), $v)) . "</td>";
		elseif ( $c == 'lang' ) $maintext .= "<td>" . lx_h(implode(', ', array_map('lx_langname', explode(' ', $v)))) . "</td>";
		else $maintext .= "<td>" . lx_h($v) . "</td>";
	};
	$maintext .= "</tr>";
};
$maintext .= "</table>$pager</section></div></div>";
