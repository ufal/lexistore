<?php
// lexentry (DRAFT): one lexicon entry as a dictionary article, on a page of its own.
//   index.php?action=lexentry&store=KEY&uid=N[&q=QUERY&start=N]   (q/start: the search to go back to)
//   index.php?action=lexentry&store=KEY&uid=N&browse=PARAMS        (the browse page to go back to)
//   …&view=standard | &view=NAME                                     this view instead of the dictionary's own choice
//   index.php?action=lexentry&store=KEY&uid=N&act=record             the entry's lexjsonl record, as a download
// The raw parts (source record, technical view, lexjsonl record) are for administrators unless the lexicon's
// declaration says otherwise (raw="users" or raw="public"; see lex.inc.php).
// The article layout is lexentry-view.inc.php; stores and the query program come from lex.inc.php.

require_once __DIR__ . '/lex.inc.php';
require_once __DIR__ . '/lexentry-view.inc.php';
if ( getset('lexicons/login') ) check_login(getset('lexicons/login'));

$stores = lx_stores();
$skey = lx_store_key($stores);
$uid = (int)($_GET['uid'] ?? 0);
$q = (string)($_GET['q'] ?? '');
$back = $q !== '' ? array('q' => $q, 'start' => (int)($_GET['start'] ?? 0)) : array();
if ( $q !== '' && in_array($_GET['ql'] ?? '', array('dcql', 'lexcql'), true) ) $back['ql'] = $_GET['ql'];
$browse = (string)($_GET['browse'] ?? '');    // the browse page we came from, as its query string
if ( $browse !== '' ) { parse_str($browse, $bp); $bp = array_intersect_key($bp, array_flip(array('res', 'lang', 'at', 'per'))); $back = array('browse' => http_build_query($bp)); };
// a view asked for in the URL (standard, or a view module's name): kept while stepping through entries
$askview = preg_match('/^[a-z0-9_-]{1,40}$/', (string)($_GET['view'] ?? '')) ? (string)$_GET['view'] : '';
if ( $askview !== '' ) $back['view'] = $askview;
$raw = $stores && lx_can_raw($stores[$skey]);

// the lexjsonl record as a file
if ( ($_GET['act'] ?? '') == 'record' && $stores && $uid ) {
	if ( !$raw ) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); print "Only administrators can download the record of an entry.\n"; exit; };
	$r = lx_run($stores[$skey]['path'], array('--record', (string)$uid));
	if ( isset($r['error']) ) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); print $r['error'] . "\n"; exit; };
	header('Content-Type: application/json; charset=utf-8');
	$fn = preg_replace('/[^\w.\-]+/u', '_', $r['record']['id']) . '.lex.json';    // ids are often not ASCII (brát): RFC 6266 both ways
	header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9.\-_]/', '_', $fn) . '"; filename*=UTF-8\'\'' . rawurlencode($fn));
	print json_encode($r['record'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
	exit;
};

$e = ( $stores && $uid ) ? lx_run($stores[$skey]['path'], array('--entry', (string)$uid)) : null;
// what the resource says about itself, with the project's settings over it: the line under the entry shows what it asks for
if ( $e && !isset($e['error']) ) {
	$infos = lx_resinfo($stores[$skey], lx_stats($stores[$skey]['path']));
	$GLOBALS['lxv_fields'] = lx_fields($stores[$skey], $e['resource']);    // display names of fields, hidden fields
	$lemma = $e['props']['lemma'] ?? '';
	$e['resource_line'] = lx_resline($infos[$e['resource']] ?? ($e['resource_info'] ?? array()), $e['resource'], $skey, is_array($lemma) ? (string)reset($lemma) : (string)$lemma,
		array_map(function ( $v ) { return is_array($v) ? (string)reset($v) : (string)$v; }, (array)($e['props'] ?? array())) + array('id' => (string)($e['id'] ?? '')));
};
// the neighbouring headwords in the list we came from when that was a language list (all Czech lexicons), else in
// the same resource (lexq --browse order)
$nsel = ( preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]+)*$/', (string)($bp['lang'] ?? '')) ) ? array_intersect_key($bp, array_flip(array('res', 'lang'))) : array('res' => $e['resource'] ?? '');
$nb = ( $e && !isset($e['error']) ) ? lx_run($stores[$skey]['path'], array_merge(array('--neighbours', (string)$uid),
	isset($nsel['res']) ? array('--resource', $nsel['res']) : array(), isset($nsel['lang']) ? array('--lang', $nsel['lang']) : array())) : null;
$atplace = ( $nb && !isset($nb['error']) && isset($nb['place']) ) ? (int)$nb['place'] : null;

$tabs = array();
if ( $q !== '' && $browse === '' ) $tabs['← Results'] = lx_url(array_merge(array('store' => $skey), $back));
if ( $browse !== '' ) $tabs['← List'] = lx_url(array('store' => $skey, 'tab' => 'browse', 'uid' => $uid) + $bp);
$tabs['Search'] = lx_url(array('store' => $skey));
// Browse opens the list of this entry's resource a few headwords above it, with the entry marked
$tabs['Browse'] = lx_url(array('store' => $skey, 'tab' => 'browse') + ($atplace !== null ? $nsel + array('at' => max(0, $atplace - 5), 'uid' => $uid) : array()));
$tabs['Lexicons'] = lx_url(array('store' => $skey, 'tab' => 'lexicons'));
if ( ($GLOBALS['user']['permissions'] ?? '') == 'admin' ) $tabs['Settings'] = lx_url(array('store' => $skey), 'lexadmin');    // administrators: how the dictionaries are shown

$maintext .= lx_css() . "<div class='lx-shell'>" . lx_toolbar('{%Lexicon entry}', $stores, $skey, $tabs, '', array('action' => 'lexsearch'))
	. "<div class='lx-content'>";
if ( !$stores || !$uid ) $maintext .= "<div class='lx-err'>" . (!$stores ? "{%This project has no lexicons.}" : "{%No entry was given.}") . "</div>";
elseif ( isset($e['error']) ) $maintext .= "<div class='lx-err'>" . lx_h($e['error']) . "</div>";
else {
	if ( $atplace !== null ) {
		// stepping keeps the search or list to go back to
		$step = function ( $r, $dir ) use ( $skey, $back ) {
			if ( !$r ) return "<span></span>";
			$a = "<a href='" . lx_h(lx_entry_url($skey, $r['uid'], $back)) . "' title='" . ($dir < 0 ? "{%previous headword}" : "{%next headword}") . "'>";
			return $dir < 0 ? $a . "‹ " . lx_h($r['headword']) . "</a>" : $a . lx_h($r['headword']) . " ›</a>";
		};
		$maintext .= "<div class='lx-nav'>" . $step($nb['prev'], -1) . $step($nb['next'], 1) . "</div>";
	};
	$more = '';
	if ( $raw ) {
		$who = $stores[$skey]['raw'] ?? 'admin';
		$r = lx_run($stores[$skey]['path'], array('--record', (string)$uid));
		if ( !isset($r['error']) ) $more = "<details><summary>{%Record} (lexjsonl)</summary><p class='lx-note'>{%Rebuilt from the store: as the reader wrote it, except that a one-item list comes back as a single value and a resolved link names its target by id.} "
			. "<a href='" . lx_h(lx_url(array('store' => $skey, 'uid' => $uid, 'act' => 'record'), 'lexentry')) . "'>{%Download}</a>"
			. ($who == 'admin' ? " · {%the raw parts of an entry are shown to administrators only}" : "") . "</p>"
			. "<pre class='lx-native'>" . lx_h(json_encode($r['record'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "</pre></details>";
	};
	// the dictionary's own view, when it has one and the module can read this record; else the standard one
	$chosen = (string)($infos[$e['resource']]['view'] ?? '');
	$vname = $askview !== '' ? ($askview == 'standard' ? '' : $askview) : $chosen;
	$views = lx_views();
	// a switch between the dictionary's own view and the standard one, where it has one (to compare them)
	$alt = $chosen !== '' ? $chosen : ($askview !== '' && $askview != 'standard' ? $askview : '');
	if ( $alt !== '' && isset($views[$alt]) && !empty($e['native']) ) {
		$here = array('store' => $skey, 'uid' => $uid) + array_diff_key($back, array('view' => 1));
		$sw = function ( $v, $label ) use ( $here, $vname ) {
			$on = ($v == 'standard' ? '' : $v) === $vname;
			return $on ? "<b>$label</b>" : "<a href='" . lx_h(lx_url($here + array('view' => $v), 'lexentry')) . "'>$label</a>";
		};
		$maintext .= "<div class='lx-hint' style='text-align:right;margin:-4px 0 4px'>{%View}: " . $sw($alt, lx_h($views[$alt]['short'] ?? $views[$alt]['label'])) . " · " . $sw('standard', '{%standard}') . "</div>";
	};
	$tech = "<p class='lx-note'>" . lx_h($e['resource']) . " · " . lx_h($e['id']) . "</p>" . lx_technical($e, $skey);
	$own = isset($views[$vname]) && !empty($e['native']) ? lxv_entry_view($views[$vname], $e, $skey, $tech, $raw, $more) : null;
	if ( $own !== null ) $maintext .= "<section class='lx-panel'>$own</section>";
	else $maintext .= "<section class='lx-panel'>" . lxv_entry($e, $skey, $tech, $raw, $more) . "</section>";
};
$maintext .= "</div></div>";
?>
