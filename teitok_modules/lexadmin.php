<?php
// lexadmin (DRAFT): for the people responsible for a dictionary: how it is described, what is shown under each entry,
// and what its fields are called (or that they are not shown). Saved in the display file next to the store
// (STORE.db.display.json, read by lex.inc.php: lx_display); the store itself is never changed.
//   index.php?action=lexadmin&store=KEY[&res=ID]          administrators only

require_once __DIR__ . '/lex.inc.php';
global $user;
$stores = lx_stores();
$skey = lx_store_key($stores);
$tabs = array('Search' => lx_url(array('store' => $skey)), 'Browse' => lx_url(array('store' => $skey, 'tab' => 'browse')),
	'Lexicons' => lx_url(array('store' => $skey, 'tab' => 'lexicons')), 'Settings' => lx_url(array('store' => $skey), 'lexadmin'));
$maintext .= lx_css() . "<div class='lx-shell'>" . lx_toolbar('{%Lexicon settings}', $stores, $skey, $tabs, 'Settings', array('action' => 'lexadmin'))
	. "<div class='lx-content'>";
if ( ($user['permissions'] ?? '') != 'admin' ) { $maintext .= "<div class='lx-err'>{%Only administrators can change how a dictionary is shown.}</div></div></div>"; return; };
if ( !$stores ) { $maintext .= "<div class='lx-err'>{%This project has no lexicons.}</div></div></div>"; return; };

$store = $stores[$skey];
$st = lx_stats($store['path']);
$heads = array(); foreach ( ($st['resources'] ?? array()) as $r ) $heads[$r['name']] = $r['info'] ?? array();
// what can be described: each resource, and each collection (a dictionary in several parts)
$infos = lx_resinfo($store, $st); $colls = array();
foreach ( lx_toplevel($infos) as $tid => $t ) if ( $t['parts'] ) $colls[$tid] = $t['info'];
$res = (string)($_GET['res'] ?? ''); if ( !isset($heads[$res]) && !isset($colls[$res]) ) $res = (string)array_key_first($heads);
$iscoll = isset($colls[$res]);
$file = lx_display_path($store);
$disp = lx_display($store);
$mine = (array)($iscoll ? ($disp['collections'][$res] ?? array()) : ($disp['resources'][$res] ?? array()));

// the description fields, in the order of a bibliographic record (LEXJSONL-SPEC §2.1)
$META = array('short_name' => '{%Short name}', 'part' => '{%Name of the part}', 'title' => '{%Title}', 'authors' => '{%Authors} (;)', 'editors' => '{%Editors} (;)',
	'year' => '{%Year}', 'published' => '{%Published}', 'place' => '{%Place}', 'publisher' => '{%Publisher}', 'edition' => '{%Edition}',
	'version' => '{%Version}', 'region' => '{%Region}', 'project' => '{%Project}', 'description' => '{%Description}',
	'remarks' => '{%Remarks}', 'licence' => '{%Licence}', 'citation' => '{%How to cite}', 'url' => '{%Web address}', 'url_label' => '{%Link text}');
$LONG = array('title', 'description', 'remarks', 'citation');
$SHOWABLE = array('name' => '{%name}', 'title' => '{%title}', 'authors' => '{%authors}', 'year' => '{%year}', 'region' => '{%region}',
	'edition' => '{%edition}', 'licence' => '{%licence}', 'citation' => '{%how to cite}', 'url' => '{%link}');
// the fields of the dictionary: from the store's schema, per kind of unit (source fields x_… are never shown)
$sc = lx_schema($store['path']);
$fields = array();
foreach ( ($sc['kinds'] ?? array()) as $kind => $k ) foreach ( $k['fields'] as $f ) {
	if ( !empty($f['source']) || in_array($f['name'], array('lemma', 'lang'), true) ) continue;
	$fields[$f['name']]['kinds'][] = $kind;
	if ( !empty($f['values']) ) foreach ( array_slice($f['values'], 0, 4) as $v ) $fields[$f['name']]['ex'][$v[0]] = 1;
};
foreach ( ($sc['kinds'] ?? array()) as $kind => $k ) foreach ( ($k['texts'] ?? array()) as $t ) {   // texts (definition, gloss, note) can be named or hidden too
	if ( $t === 'text' ) continue;
	$fields[$t]['kinds'][] = $kind;
};
ksort($fields, SORT_NATURAL | SORT_FLAG_CASE);
$kinds = array_keys($sc['kinds'] ?? array());

if ( session_status() != PHP_SESSION_ACTIVE ) @session_start();
if ( empty($_SESSION['lxadm']) ) $_SESSION['lxadm'] = bin2hex(random_bytes(12));
$msg = '';
$EXPFORMATS = lx_run($store['path'], array('--formats'), 30, lx_lexexport());
if ( !is_array($EXPFORMATS) || isset($EXPFORMATS['error']) ) $EXPFORMATS = array();
if ( $_SERVER['REQUEST_METHOD'] == 'POST' ) {
	if ( ($_POST['tok'] ?? '') !== $_SESSION['lxadm'] ) $msg = "<div class='lx-err'>{%The form was out of date; nothing was saved. Please try again.}</div>";
	else {
		$new = array();
		foreach ( $META as $k => $label ) {
			$v = trim((string)($_POST['m'][$k] ?? ''));
			if ( $v === '' ) continue;
			$new[$k] = in_array($k, array('authors', 'editors'), true) ? array_values(array_filter(array_map('trim', explode(';', $v)), 'strlen')) : $v;
		};
		$show = array_values(array_intersect(array_keys($SHOWABLE), (array)($_POST['show'] ?? array())));
		if ( $show && $show != array('name') ) $new['show'] = $show;
		// the dictionary's own view of its entries (a view module), when one is chosen
		$v = (string)($_POST['view'] ?? '');
		if ( $v !== '' && isset(lx_views()[$v]) ) $new['view'] = $v;
		$fs = array();
		foreach ( $fields as $f => $x ) {
			$label = trim((string)($_POST['fl'][$f] ?? '')); $hide = !empty($_POST['fh'][$f]); $main = !empty($_POST['fm'][$f]);
			$desc = trim((string)($_POST['fd'][$f] ?? ''));
			if ( $label !== '' || $hide || $main || $desc !== '' ) $fs[$f] = array_filter(array('label' => $label, 'description' => $desc, 'main' => $main, 'hide' => $hide));
		};
		if ( $fs ) $new['fields'] = $fs;
		// the levels of the dictionary (sense, slot, …): what they are called and what they are, for the query builder
		$ks = array();
		foreach ( $kinds as $k ) {
			$label = trim((string)($_POST['kl'][$k] ?? '')); $desc = trim((string)($_POST['kd'][$k] ?? ''));
			if ( $label !== '' || $desc !== '' ) $ks[$k] = array_filter(array('label' => $label, 'description' => $desc));
		};
		if ( $ks ) $new['kinds'] = $ks;
		// what may be exported, and how (the Export tab): nothing until the author allows it
		$ef = array_values(array_intersect(array_column($EXPFORMATS, 'id'), (array)($_POST['xformats'] ?? array())));
		$xu = trim((string)($_POST['xuri'] ?? ''));
		$old = $disp[$iscoll ? 'collections' : 'resources'][$res]['export'] ?? null;
		$outer = !empty($disp['export']['allow']) || ( !$iscoll && !empty($disp['collections'][(string)($mine['collection']['id'] ?? $mine['parent'] ?? '')]['export']['allow']) );
		// saved when allowed, when a web address is given, or when it switches off what an outer level allows
		if ( !empty($_POST['xallow']) || $xu !== '' || is_array($old) || $outer ) {
			$new['export'] = array('allow' => !empty($_POST['xallow']), 'uri_base' => $xu, 'formats' => $ef);
			if ( !empty($old['exclude']) ) $new['export']['exclude'] = $old['exclude'];
		};
		$where = $iscoll ? 'collections' : 'resources';
		if ( $iscoll ) unset($new['part'], $new['fields'], $new['show'], $new['kinds']);
		if ( $new ) $disp[$where][$res] = $new; else unset($disp[$where][$res]);
		$disp['version'] = 1;
		$json = json_encode($disp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
		$tmp = $file . '.tmp' . getmypid();
		if ( is_writable(dirname($file)) && @file_put_contents($tmp, $json) !== false && @rename($tmp, $file) ) {
			$msg = "<div class='lx-ok'>{%Saved.} <a href='" . lx_h(lx_url(array('store' => $skey, 'tab' => 'lexicons', 'res' => $res))) . "'>{%See the dictionary page}</a></div>";
			$mine = (array)($disp[$iscoll ? 'collections' : 'resources'][$res] ?? array());
		} else {
			@unlink($tmp);
			$msg = "<div class='lx-err'>{%The web server cannot write next to the store. Save this as} <code>" . lx_h(basename($file)) . "</code> {%in} <code>" . lx_h(realpath(dirname($file)) ?: dirname($file)) . "</code>:"
				. "<textarea rows='12' style='width:100%;font-family:monospace' readonly>" . lx_h($json) . "</textarea></div>";
			$mine = $new;
		};
	};
};

$h = $iscoll ? $colls[$res] : $heads[$res];
if ( $iscoll || (empty($h['collection']) && empty($h['parent'])) ) unset($META['part']);
$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . lx_h(lx_resname(array_merge($h, $mine), $res)) . "</h2>";
if ( count($heads) + count($colls) > 1 ) {
	$maintext .= "<form method='get' action='index.php' style='margin:0'><input type='hidden' name='action' value='lexadmin'><input type='hidden' name='store' value='" . lx_h($skey) . "'>"
		. "<select name='res' onchange='this.form.submit()' aria-label='{%Dictionary}'>";
	$names = lx_resnames($infos); asort($names, SORT_NATURAL | SORT_FLAG_CASE);
	foreach ( $colls as $cid => $c ) $maintext .= "<option value='" . lx_h($cid) . "'" . ($cid === $res ? " selected" : "") . ">" . lx_h(lx_resname($c, $cid)) . " ({%the whole collection})</option>";
	foreach ( $names as $id => $n ) $maintext .= "<option value='" . lx_h($id) . "'" . ($id === $res ? " selected" : "") . ">" . lx_h($n) . "</option>";
	$maintext .= "</select></form>";
};
$maintext .= "</div>$msg<p class='lx-note'>{%An empty field keeps what the dictionary file says (shown in grey).} "
	. "{%Saved next to the store, in} <code>" . lx_h(basename($file)) . "</code>; {%the dictionary file is not changed.}"
	. ( !empty($store['resources'][$res]) ? " {%The project's settings also describe this dictionary; they win over what is saved here.}" : "" ) . "</p>"
	. "<form method='post' action='" . lx_h(lx_url(array('store' => $skey, 'res' => $res), 'lexadmin')) . "'><input type='hidden' name='tok' value='" . lx_h($_SESSION['lxadm']) . "'>"
	. "<h3>{%How the dictionary is described}</h3><table class='lx-meta lx-form'>";
foreach ( $META as $k => $label ) {
	$cur = $mine[$k] ?? ''; if ( is_array($cur) ) $cur = implode('; ', $cur);
	$ph = $h[$k] ?? ''; if ( is_array($ph) ) $ph = implode('; ', $ph);
	$in = in_array($k, $LONG, true)
		? "<textarea name='m[$k]' rows='2' placeholder='" . lx_h($ph) . "'>" . lx_h($cur) . "</textarea>"
		: "<input type='text' name='m[$k]' value='" . lx_h($cur) . "' placeholder='" . lx_h($ph) . "'>";
	$maintext .= "<tr><th>$label</th><td>$in</td></tr>";
};
// export: allowed or not, the URI base the RDF formats need, and which formats are offered (default: all of them)
$ex = isset($mine['export']) ? (array)$mine['export'] : lx_export_settings($store, $res, $mine);   // what applies now, from this level or an outer one
$xhtml = "<h3>{%Export}</h3><p><label><input type='checkbox' name='xallow' value='1'" . (!empty($ex['allow']) ? " checked" : "") . "> {%Allow this dictionary to be downloaded in other formats}</label></p>"
	. "<p class='lx-hint'>{%Off until you allow it. Users are offered the formats that fit completely (verdict yes); tick a format to offer it even when it only fits partly. The Export tab lists what each format can take of this dictionary; only what can be mapped is exported. Check the licence first: a converted copy is an adaptation.}</p>"
	. "<table class='lx-tbl' style='width:auto'><tr><th>{%Formats offered}</th></tr><tr><td>";
$chosen = array_diff((array)($ex['formats'] ?? array()), array('@yes'));   // none ticked = the formats that fit completely
foreach ( $EXPFORMATS as $f ) $xhtml .= "<label style='margin-right:14px'><input type='checkbox' name='xformats[]' value='" . lx_h($f['id']) . "'" . (in_array($f['id'], $chosen, true) ? " checked" : "") . "> " . lx_h($f['label']) . "</label>";
$xhtml .= "</td></tr><tr><th>{%Web address for the exported items}</th></tr><tr><td><input type='text' name='xuri' value='" . lx_h($ex['uri_base'] ?? '') . "' placeholder='https://example.org/lexicon/' style='width:100%'>"
	. "<div class='lx-hint'>{%Needed by the RDF formats (SKOS, OntoLex, RDF): every entry and concept gets an address under it. Choose one that will stay.}</div></td></tr></table>";
if ( $iscoll ) { $maintext .= "</table>" . $xhtml . "<p class='lx-note'>{%This is shown on the collection's page; the page of each part links to it.}</p>"
	. "<div class='lx-row'><button type='submit' class='lx-btn'>{%Save}</button></div></form></section></div></div>"; return; };
$maintext .= "</table>" . $xhtml;
// the dictionary's own view of its entries, when there are view modules (lexview-*.inc.php)
$views = lx_views();
if ( $views ) {
	$cur = (string)($mine['view'] ?? '');
	$maintext .= "<h3>{%Display of entries}</h3><p><select name='view' aria-label='{%Display of entries}'><option value=''>{%standard}</option>";
	foreach ( $views as $k => $vw ) $maintext .= "<option value='" . lx_h($k) . "'" . ($k === $cur ? " selected" : "") . ">" . lx_h($vw['label']) . "</option>";
	$maintext .= "</select> <span class='lx-hint'>{%a view of its own, built from the source record; the standard view where it cannot read one}</span></p>";
};
$maintext .= "<h3>{%Shown under each entry}</h3><p>";
$show = (array)($mine['show'] ?? $h['show'] ?? array('name'));
foreach ( $SHOWABLE as $k => $label ) $maintext .= "<label style='margin-right:12px'><input type='checkbox' name='show[]' value='$k'" . (in_array($k, $show, true) ? " checked" : "") . "> $label</label>";
$maintext .= "</p><h3>{%Levels}</h3><p class='lx-note'>{%What the levels of an entry are called in this dictionary (a sense may be a lexical unit, a slot a valency slot), and a line about each, for the query builder.}</p>"
	. "<table class='lx-tbl lx-form'><tr><th>{%level}</th><th>{%name}</th><th>{%explanation}</th></tr>";
$kcfg = (array)($mine['kinds'] ?? array());
foreach ( $kinds as $k ) {
	$c = (array)($kcfg[$k] ?? array());
	$maintext .= "<tr><td class='mono'>" . lx_h($k) . "</td><td><input type='text' name='kl[" . lx_h($k) . "]' value='" . lx_h($c['label'] ?? '') . "'></td>"
		. "<td><input type='text' name='kd[" . lx_h($k) . "]' value='" . lx_h($c['description'] ?? '') . "'></td></tr>";
};
$maintext .= "</table><h3>{%Fields}</h3><p class='lx-note'>{%What a field is called on the entry pages and in the query builder, a line explaining it, or that it is not shown. A field that is true or false (a locution, an idiom) is shown by its name alone.}</p>"
	. "<table class='lx-tbl lx-form'><tr><th>{%field}</th><th>{%in}</th><th>{%values, for example}</th><th>{%name}</th><th>{%explanation}</th><th title='{%the query builder shows a row for these from the start; the others under more fields}'>{%main}</th><th>{%not shown}</th></tr>";
$fcfg = (array)($mine['fields'] ?? array());
foreach ( $fields as $f => $x ) {
	$c = (array)($fcfg[$f] ?? array());
	$maintext .= "<tr><td class='mono'>" . lx_h($f) . "</td><td>" . lx_h(implode(', ', array_unique($x['kinds']))) . "</td><td>" . lx_h(implode(', ', array_keys($x['ex'] ?? array()))) . "</td>"
		. "<td><input type='text' name='fl[" . lx_h($f) . "]' value='" . lx_h($c['label'] ?? '') . "'></td>"
		. "<td><input type='text' name='fd[" . lx_h($f) . "]' value='" . lx_h($c['description'] ?? '') . "'></td>"
		. "<td><input type='checkbox' name='fm[" . lx_h($f) . "]' value='1'" . (!empty($c['main']) ? " checked" : "") . "></td>"
		. "<td><input type='checkbox' name='fh[" . lx_h($f) . "]' value='1'" . (!empty($c['hide']) ? " checked" : "") . "></td></tr>";
};
$maintext .= "</table><div class='lx-row'><button type='submit' class='lx-btn'>{%Save}</button></div></form></section></div></div>";
