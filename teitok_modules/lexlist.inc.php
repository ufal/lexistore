<?php
// The Lexicons tab of lexsearch: all dictionaries of the project, over all its stores. The columns are the project's
// <lexicons columns="title year publisher region entries">, in that order (the same names as the description fields).
// Without that setting: author, title, year, region, entries, and a column only when some dictionary has a value.
// A dictionary in several parts (a collection: VALLEX 4.5, UniSegments 1.5) is one row with its parts under it.
// A page per dictionary, collection or part shows everything it says about itself (LEXJSONL-SPEC §2.1).
// Only what the resources and the people responsible for them state; codes only for administrators.
// Expects from lexsearch.php: $stores, $skey, $raw; ends the page itself.
//   &tab=lexicons            the list            &tab=lexicons&store=KEY&res=ID     a dictionary, collection or part

$lists = array();    // store key => array(infos, toplevel)
foreach ( $stores as $k => $s ) {
	$sst = lx_stats($s['path']);
	if ( isset($sst['error']) ) continue;
	$inf = lx_resinfo($s, $sst);
	$lists[$k] = array('infos' => $inf, 'top' => lx_toplevel($inf));
};
$browse = function ( $k, $id = '' ) { return lx_url(array('store' => $k, 'tab' => 'browse') + ($id !== '' ? array('res' => $id) : array())); };
$detail = function ( $k, $id ) { return lx_url(array('store' => $k, 'tab' => 'lexicons', 'res' => $id)); };
$authors = function ( $i ) { return implode('; ', (array)($i['authors'] ?? $i['editors'] ?? array())); };
$langs = function ( $i ) { $l = (array)($i['langs'] ?? array()); return count($l) > 4 ? count($l) . " {%languages}" : implode(', ', array_map('lx_langname', $l)); };
$region = function ( $i ) use ( $langs ) { return !empty($i['region']) ? lx_h($i['region']) : $langs($i); };

// everything a dictionary (or collection, or part) says about itself, as label => html
function lx_meta_rows ( $i ) {
	$dl = array();
	if ( !empty($i['title']) ) $dl['{%Title}'] = lx_rich($i['title']);
	if ( !empty($i['part']) ) $dl['{%Part}'] = lx_h($i['part']);
	if ( !empty($i['authors']) ) $dl['{%Author}'] = lx_h(implode('; ', (array)$i['authors']));
	if ( !empty($i['editors']) ) $dl['{%Editor}'] = lx_h(implode('; ', (array)$i['editors']));
	foreach ( array('year' => '{%Year}', 'published' => '{%Published}', 'place' => '{%Place}', 'publisher' => '{%Publisher}',
		'edition' => '{%Edition}', 'version' => '{%Version}', 'region' => '{%Region}') as $k => $label )
		if ( !empty($i[$k]) ) $dl[$label] = lx_h($i[$k]);
	if ( !empty($i['langs']) ) $dl['{%Language}'] = lx_h(implode(', ', array_map('lx_langname', (array)$i['langs'])));
	if ( !empty($i['project']) ) $dl['{%Project}'] = lx_h($i['project']);
	foreach ( (array)($i['contributors'] ?? array()) as $c ) {
		$role = array('transcription' => '{%Transcription}', 'revision' => '{%Revision}')[$c['role'] ?? ''] ?? lx_h(ucfirst($c['role'] ?? ''));
		$dl[$role] = lx_h(trim(($c['name'] ?? '') . (!empty($c['date']) ? ", " . $c['date'] : '')));
	};
	if ( !empty($i['description']) ) $dl['{%Description}'] = lx_rich($i['description']);
	if ( !empty($i['remarks']) ) $dl['{%Remarks}'] = lx_rich($i['remarks']);
	if ( !empty($i['licence']) ) $dl['{%Licence}'] = lx_h($i['licence']);
	if ( !empty($i['citation']) ) $dl['{%How to cite}'] = lx_rich($i['citation']);
	if ( !empty($i['url']) ) $dl['{%Source}'] = "<a href='" . lx_h($i['url']) . "' rel='noopener'>" . lx_h($i['url_label'] ?? $i['url']) . "</a>";
	return $dl;
}
function lx_meta_table ( $dl ) {
	$o = "<table class='lx-meta'>"; foreach ( $dl as $k => $v ) $o .= "<tr><th>$k</th><td>$v</td></tr>"; return $o . "</table>";
}

// one dictionary, collection or part
$one = (string)($_GET['res'] ?? '');
if ( $one !== '' && isset($lists[$skey]) ) {
	$L = $lists[$skey]; $back = "<a href='" . lx_h(lx_url(array('store' => $skey, 'tab' => 'lexicons'))) . "'>← {%all dictionaries}</a>";
	if ( isset($L['top'][$one]) && $L['top'][$one]['parts'] ) {
		// a collection: its description, then its parts
		$c = $L['top'][$one]['info'];
		$dl = lx_meta_rows($c);
		$dl['{%Entries}'] = number_format($c['entries']) . " · <a href='" . lx_h($browse($skey)) . "'>{%browse}</a>";
		$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . lx_h(lx_resname($c, $one)) . "</h2><span class='lx-hint'>$back</span></div>"
			. lx_meta_table($dl) . "<h3>" . count($L['top'][$one]['parts']) . " {%parts}</h3><table class='lx-tbl'><tr><th>{%part}</th><th>{%language}</th><th>{%entries}</th></tr>";
		$parts = $L['top'][$one]['parts'];
		usort($parts, function ( $a, $b ) use ( $L ) { return strcasecmp((string)($L['infos'][$a]['part'] ?? $a), (string)($L['infos'][$b]['part'] ?? $b)); });
		foreach ( $parts as $p ) { $i = $L['infos'][$p];
			$maintext .= "<tr><td><a href='" . lx_h($detail($skey, $p)) . "'>" . lx_h($i['part'] ?? lx_resname($i, $p)) . "</a></td><td>" . $langs($i) . "</td>"
				. "<td class='num'><a href='" . lx_h($browse($skey, $p)) . "' title='{%browse}'>" . number_format($i['entries']) . "</a></td></tr>"; };
		$maintext .= "</table></section></div></div>";
		return;
	};
	if ( isset($L['infos'][$one]) ) {
		$i = $L['infos'][$one];
		$dl = array();
		if ( !empty($i['collection']['id']) ) $dl['{%Part of}'] = "<a href='" . lx_h($detail($skey, $i['collection']['id'])) . "'>" . lx_h(lx_resname($i['collection'], $i['collection']['id'])) . "</a>";
		// a part repeats only what differs from its collection
		$own = $i; if ( !empty($i['collection']) ) foreach ( $i['collection'] as $k => $v ) if ( isset($own[$k]) && $own[$k] == $v ) unset($own[$k]);
		$name = lx_resname($i, $one);
		if ( !empty($i['collection']['id']) ) {
			$ctitle = trim(strip_tags((string)($i['collection']['title'] ?? $i['collection']['short_name'] ?? '')));
			if ( $ctitle !== '' && isset($own['title']) && strpos(strip_tags($own['title']), $ctitle) === 0 ) unset($own['title']);   // "UniSegments 1.5: Morphynet" says no more than the part
			$cl = (array)($L['top'][$i['collection']['id']]['info']['langs'] ?? array());
			if ( count($cl) > 1 && !empty($i['langs']) ) $name .= " (" . implode(', ', array_map('lx_langname', (array)$i['langs'])) . ")";
		};
		$dl += lx_meta_rows($own);
		$dl['{%Entries}'] = number_format($i['entries']) . " · <a href='" . lx_h($browse($skey, $one)) . "'>{%browse}</a>";
		if ( $raw ) $dl['{%Code}'] = "<span class='lx-code'>" . lx_h($one) . "</span> <span class='lx-hint'>({%administrators only})</span>";
		$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>" . lx_h($name) . "</h2><span class='lx-hint'>$back</span></div>"
			. lx_meta_table($dl) . "</section></div></div>";
		return;
	};
};

// the list: every dictionary and collection of the project, by author, then year, then title
$rows = array();
foreach ( $lists as $k => $L ) foreach ( $L['top'] as $id => $t ) $rows[] = array('store' => $k, 'id' => $id) + $t;
usort($rows, function ( $a, $b ) use ( $authors ) {
	return strcasecmp($authors($a['info']), $authors($b['info'])) ?: strcmp((string)($a['info']['year'] ?? ''), (string)($b['info']['year'] ?? ''))
		?: strcasecmp(lx_resname($a['info'], $a['id']), lx_resname($b['info'], $b['id']));
});
// names a project may put in <lexicons columns="…">; the cell is that field of the dictionary, except the ones drawn below
$labels = array('author' => '{%Author}', 'title' => '{%Title}', 'year' => '{%Year}', 'published' => '{%Published}',
	'place' => '{%Place}', 'publisher' => '{%Publisher}', 'edition' => '{%Edition}', 'version' => '{%Version}',
	'region' => '{%Region}', 'langs' => '{%Language}', 'family' => '{%Family}', 'project' => '{%Project}', 'licence' => '{%Licence}', 'entries' => '{%Entries}');
$plain = array('year', 'published', 'place', 'publisher', 'edition', 'version', 'project', 'licence', 'family');
$anyregion = false; foreach ( $rows as $r ) if ( !empty($r['info']['region']) ) $anyregion = true;
$asked = trim((string)getset('lexicons/columns', ''));
if ( $asked !== '' ) {
	$cols = array();
	foreach ( preg_split('/[\s,]+/', $asked) as $c ) if ( isset($labels[$c]) ) $cols[$c] = $labels[$c];
	if ( isset($cols['region']) && !$anyregion ) $cols['region'] = '{%Language}';
} else {
	$cols = array('author' => $labels['author'], 'title' => $labels['title'], 'year' => $labels['year'], 'region' => $labels['region'], 'entries' => $labels['entries']);
	$has = array('author' => false, 'year' => false, 'region' => false);
	foreach ( $rows as $r ) { $i = $r['info']; if ( $authors($i) !== '' ) $has['author'] = true; if ( !empty($i['year']) ) $has['year'] = true;
		if ( $region($i) !== '' ) $has['region'] = true; };
	foreach ( $has as $c => $h ) if ( !$h ) unset($cols[$c]);
	if ( isset($cols['region']) && !$anyregion ) $cols['region'] = '{%Language}';
};

$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Dictionaries}</h2>"
	. "<span class='lx-hint'>" . count($rows) . "</span></div><table class='lx-tbl lx-list'><tr>";
foreach ( $cols as $label ) $maintext .= "<th>$label</th>";
$maintext .= "</tr>";
foreach ( $rows as $r ) {
	$i = $r['info']; $k = $r['store'];
	$maintext .= "<tr>";
	foreach ( $cols as $c => $label ) {
		if ( $c == 'author' ) $maintext .= "<td>" . lx_h($authors($i)) . "</td>";
		elseif ( $c == 'title' ) {
			$name = lx_resname($i, $r['id']); $title = !empty($i['title']) ? lx_rich($i['title']) : '';
			$maintext .= "<td><a href='" . lx_h($detail($k, $r['id'])) . "'><b>" . lx_h($name) . "</b></a>"
				. ($title !== '' && strip_tags($title) !== $name ? "<div>$title</div>" : "");
			if ( $r['parts'] ) {
				// the parts of a collection, by name
				$L = $lists[$k]; $parts = $r['parts'];
				usort($parts, function ( $a, $b ) use ( $L ) { return strcasecmp((string)($L['infos'][$a]['part'] ?? $a), (string)($L['infos'][$b]['part'] ?? $b)); });
				$items = array();
				foreach ( $parts as $p ) { $pi = $L['infos'][$p]; $pl = count($r['info']['langs']) > 1 ? " (" . $langs($pi) . ")" : "";
					$items[] = "<a href='" . lx_h($detail($k, $p)) . "'>" . lx_h($pi['part'] ?? lx_resname($pi, $p)) . "</a>$pl"; };
				$maintext .= count($items) > 6
					? "<details class='lx-parts'><summary>" . count($items) . " {%parts}</summary>" . implode(' · ', $items) . "</details>"
					: "<div class='lx-parts'>{%Parts}: " . implode(' · ', $items) . "</div>";
			};
			$maintext .= "</td>";
		}
		elseif ( $c == 'region' ) $maintext .= "<td>" . $region($i) . "</td>";
		elseif ( $c == 'langs' ) $maintext .= "<td>" . $langs($i) . "</td>";
		elseif ( $c == 'entries' ) $maintext .= "<td class='num'><a href='" . lx_h($browse($k, $r['parts'] ? '' : $r['id'])) . "' title='{%browse}'>" . number_format($i['entries']) . "</a></td>";
		elseif ( in_array($c, $plain, true) ) {
			$v = $i[$c] ?? '';
			if ( ($v === '' || $v === array()) && isset($i['props'][$c]) ) $v = $i['props'][$c];
			$maintext .= "<td>" . lx_h(is_array($v) ? implode('; ', $v) : (string)$v) . "</td>";
		}
	};
	$maintext .= "</tr>";
};
$maintext .= "</table></section></div></div>";
