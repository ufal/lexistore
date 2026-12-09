<?php
// The Export tab of lexsearch: for each dictionary the author has allowed to be exported, the formats the author offers,
// with the program's verdict per format (yes / partly / needs / no, and why) and what is left out. Downloads: lexexport.php.
// Expects lexsearch's variables: $store (= $stores[$skey]), $skey, $spath, $st, $infos, $rnames.

$verdicts = array('yes' => array('{%yes}', '#1a7f37'), 'partly' => array('{%partly}', '#9a6700'), 'needs' => array('{%needs a setting}', '#9a6700'), 'no' => array('{%no}', '#6e7781'));
$isadmin = ($GLOBALS['user']['permissions'] ?? '') == 'admin';
$per = array(); $perres = array();
foreach ( ($st['resources'] ?? array()) as $r ) {
	$e = lx_export_settings($store, $r['name'], $infos[$r['name']] ?? array());
	if ( $e['allow'] ) { $per[$r['name']] = $e; $perres[$r['name']] = array('uri_base' => $e['uri_base']); };
};
$maintext .= "<section class='lx-panel'><div class='lx-panel-title-row'><h2 class='lx-panel-title'>{%Export}</h2></div>";
if ( !$per ) { $maintext .= "<p>{%The authors of these dictionaries have not made them available for export.}</p></section></div></div>"; return; };
$list = lx_run($spath, array('--list', '--settings', json_encode(array('resources' => (object)$perres))), 120, lx_lexexport());
if ( isset($list['error']) ) { $maintext .= "<div class='lx-err'>" . lx_h($list['error']) . "</div></section></div></div>"; return; };
if ( $isadmin ) $maintext .= "<p class='lx-hint'>{%Each format is judged from what the dictionary declares. Only what can be mapped onto a format is exported; the rest is listed under the format, and nothing is guessed. Users are offered the formats that fit completely, and those you have ticked in the settings.}</p>";
// a store with many dictionaries (UDer: 27, UniSegments: 60+) lists each folded, grouped under its collection
$many = count($per) > 3; $lastc = null;
foreach ( $list['resources'] as $r ) {
	if ( !isset($per[$r['name']]) ) continue;
	$e = $per[$r['name']];
	$any = false; foreach ( $r['formats'] as $f ) if ( lx_export_offers($per[$r['name']], $f['id'], $f['verdict']) ) $any = true;
	if ( !$any && !$isadmin ) continue;
	$ci = $infos[$r['name']]['collection'] ?? array();
	if ( $many && ($ci['id'] ?? '') !== $lastc ) { $lastc = $ci['id'] ?? ''; if ( $lastc !== '' ) $maintext .= "<h2 class='lx-panel-title' style='margin-top:14px'>" . lx_h($ci['short_name'] ?? $ci['title'] ?? $lastc) . "</h2>"; };
	$head = lx_h($rnames[$r['name']] ?? lx_resname(array(), $r['name'])) . " <span class='lx-hint'>" . number_format($r['records']) . " {%records}"
		. ($r['licence'] ? " · " . lx_h($r['licence']) : "") . "</span>";
	$maintext .= $many ? "<details style='margin:4px 0'><summary><b>$head</b></summary>" : "<h3>$head</h3>";
	if ( preg_match('/(^|[-\s])ND(\b|[-\s])/', (string)$r['licence']) ) $maintext .= "<p class='lx-hint'>{%This licence does not allow adaptations: a converted copy may need the rights holders' permission before it is shared.}</p>";
	$maintext .= $isadmin ? "<table class='lx-tbl'><tr><th>{%Format}</th><th>{%Fit}</th><th>{%Why}</th><th></th></tr>" : "<table class='lx-tbl'><tr><th>{%Format}</th><th></th></tr>";
	foreach ( $r['formats'] as $f ) {
		$offered = lx_export_offers($e, $f['id'], $f['verdict']);
		if ( !$offered && !$isadmin ) continue;   // people see what they can download; administrators also what is not offered and why
		$v = $verdicts[$f['verdict']] ?? array($f['verdict'], '#6e7781');
		$dl = $offered
			? "<a class='lx-tab' href='" . lx_h(lx_url(array('store' => $skey, 'res' => $r['name'], 'format' => $f['id']), 'lexexport')) . "'>{%Download} ." . lx_h($f['ext']) . "</a>" : "";
		$left = '';
		if ( $isadmin && ($f['omitted'] || $f['omitted_extension']) ) {
			$left = "<details><summary class='lx-hint'>" . count($f['omitted']) . " {%left out}" . ($f['omitted_extension'] ? " (+" . (int)$f['omitted_extension'] . " {%extension fields})" : "") . "</summary><ul>";
			foreach ( $f['omitted'] as $o ) $left .= "<li><span class='mono'>" . lx_h($o[0] . ($o[1] == 'kind' ? '' : '.' . $o[2])) . "</span> <span class='lx-hint'>" . lx_h($o[3]) . "</span></li>";
			$left .= "</ul></details>";
		};
		$maintext .= $isadmin
			? "<tr" . ($offered ? "" : " style='opacity:.6'") . "><td>" . lx_h($f['label']) . "</td><td><b style='color:" . $v[1] . "'>" . $v[0] . "</b></td><td>" . lx_h($f['reason']) . ($offered ? "" : " <i>({%not offered to users}: {%tick it in the settings to offer it})</i>") . $left . "</td><td>$dl</td></tr>"
			: "<tr><td>" . lx_h($f['label']) . "</td><td>$dl</td></tr>";
	};
	$maintext .= "</table>" . (!$isadmin ? "" : ($r['definition'] ? "<p class='lx-hint'>{%Mapping}: " . lx_h($r['definition']) . "</p>" : "<p class='lx-hint'>{%Mapping}: {%standard names only}</p>"));
	if ( $many ) $maintext .= "</details>";
};
$maintext .= "</section></div></div>";
