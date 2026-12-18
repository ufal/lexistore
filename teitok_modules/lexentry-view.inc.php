<?php
// lexentry view (DRAFT): one lexjsonl entry, as returned by `lexq.py STORE --entry UID`, laid out as a
// dictionary article. Included by lexentry.php and lexcql-search.php; defines functions only.
// Needs lx_h() and lx_url() from the including page. A page can set $GLOBALS['lxv_entry_url'] to a
// callable (store key, uid) → URL to send entry links elsewhere.
//   headword line (lemma, POS, pronunciation, language, grammar) · morph bar · numbered senses with
//   definitions, translations, valency frames and examples · paradigm table · word family · related entries
//   · technical view (every unit and value) and the source record folded away at the bottom.
// Nothing here knows a resource: layouts come from unit kinds and standard field names (LEXJSONL-SPEC.md).

function lxv_css () {
	return "<style>
.lxv{max-width:980px;font-size:15px;line-height:1.45}
.lxv-head{border-bottom:2px solid #dde3ea;padding-bottom:8px;margin-bottom:12px}
.lxv-hw{font-size:30px;font-weight:600;margin-right:10px}
.lxv-alt{font-size:20px;color:#555;margin-right:10px}
.lxv-pos{font-style:italic;color:#2a6b4f;margin-right:10px}
.lxv-pron{color:#555;margin-right:10px}
.lxv-lang{font-size:12px;background:#eef2f7;border-radius:10px;padding:1px 8px;color:#456;vertical-align:middle}
.lxv-gram{margin-top:4px;color:#555;font-size:13px}
.lxv-src{font-size:12px;color:#888;margin-top:4px}
.lxv-src a{color:#888}
.lxv h3{font-size:13px;text-transform:uppercase;letter-spacing:.04em;color:#567;margin:18px 0 6px;border-bottom:1px solid #eee}
.lxv-bar{display:inline-flex;border-radius:4px;overflow:hidden;border:1px solid #ccd;margin:2px 0}
.lxv-seg{padding:3px 9px 1px;text-align:center;border-right:1px solid #fff}
.lxv-seg:last-child{border-right:0}
.lxv-seg b{display:block;font-family:monospace;font-size:17px;font-weight:600}
.lxv-seg small{display:block;font-size:10px;opacity:.85}
.lxv-seg a{color:inherit;text-decoration:none}.lxv-seg a:hover{text-decoration:underline}
.p-prefix{background:#dbe7fb;color:#1d4f9a}.p-root,.p-stem{background:#3b4652;color:#fff}
.p-suffix{background:#fbe3c8;color:#8a4a07}.p-ending{background:#d3efdc;color:#1d6b38}
.p-interfix{background:#eee;color:#555}.p-infix{background:#ecdcf5;color:#6a2c8a}.p-clitic{background:#f6d6d6;color:#8a2c2c}
.p-x{background:#f6f6f6;color:#444}
.lxv-senses,.lxv-senses ol{margin:4px 0;padding-left:0;list-style:none}
.lxv-sense{display:flex;gap:8px;margin:8px 0}
.lxv-num{font-weight:600;color:#2a6b4f;min-width:24px}
.lxv-sense .lxv-sense{margin:5px 0}
.lxv-label{font-style:italic;color:#7a5a2a;font-size:13px;margin-right:6px}
.lxv-def{}
.lxv-tr{color:#1d4f9a}
.lxv-tr i{color:#889;font-size:11px;font-style:normal;margin-right:3px;text-transform:uppercase}
.lxv-exhead{margin:8px 0 2px 2px;font-size:13px;font-weight:600;color:#7a5a2a}
.lxv-ex{margin:3px 0 3px 2px;padding-left:10px;border-left:2px solid #e3e7ec;color:#333}
.lxv-ex q{font-style:italic;quotes:none}
.lxv-ex .tr{color:#666}
.lxv-frame{font-family:monospace;font-size:13px;margin:3px 0}
.lxv-slot{display:inline-block;border:1px solid #cdd5df;border-radius:3px;padding:0 5px;margin:1px 4px 1px 0;background:#f7f9fb}
.lxv-slot.opt{border-style:dashed;background:#fff}.lxv-slot.typ{border-style:dotted;background:#fff}
.lxv-slot b{color:#2a4a6b}.lxv-slot .add{color:#1a7f37;font-weight:600}
.lxv-chip{display:inline-block;background:#eef2f7;border-radius:3px;padding:0 5px;margin:1px 3px 1px 0;font-size:12px;color:#456}
.lxv-para{border-collapse:collapse;font-size:14px;margin:4px 0 10px}
.lxv-para th{font-weight:normal;color:#567;font-size:12px;text-align:left;padding:3px 12px 3px 4px;border-bottom:1px solid #dde3ea}
.lxv-para td{padding:3px 14px 3px 4px;border-bottom:1px solid #f0f2f5}
.lxv-para th.lxv-rowh{border-bottom:1px solid #f0f2f5}
.lxv-f .m{color:#333}.lxv-f .e{color:#1d6b38;font-weight:600}
.lxv-f .sep{color:#bbb;margin:0 1px}
.lxv-cap{font-size:12px;color:#777;margin:2px 0}
.lxv-fam{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.lxv-fam .lxv-col{display:flex;flex-direction:column;gap:3px}
.lxv-fam .lxv-many{display:flex;flex-wrap:wrap;gap:4px;max-width:560px}
.lxv-w{display:inline-block;border:1px solid #cdd5df;border-radius:14px;padding:1px 10px;background:#fff;text-decoration:none}
.lxv-w.cur{background:#3b4652;color:#fff;border-color:#3b4652;font-weight:600}
.lxv-w.out{border-style:dashed;color:#777}
.lxv-arrow{color:#aab;font-size:18px}
.lxv-sfd{margin:3px 0}.lxv-sfd summary{cursor:pointer;color:#456}.lxv-sforms{margin:2px 0;padding-left:18px}.lxv-sforms li{margin:1px 0}.lxv-sforms .tr{color:#666}
.lxv-rel{margin:3px 0}.lxv-rel i{color:#678;margin-right:6px}
.lxv-note{color:#777;font-size:12px}
.lxv details{margin-top:14px}.lxv summary{cursor:pointer;color:#567;font-size:13px}
</style>";
}

function lxv_val ( $v ) { return is_array($v) ? implode(' / ', $v) : (string)$v; }
function lxv_first ( $v ) { return is_array($v) ? ($v[0] ?? '') : (string)$v; }
function lxv_word ( $id ) { return preg_replace('/(#[^#\/]*)?(~\d+)?$/u', '', (string)$id); }   // light#NOUN → light

function lxv_langname ( $code ) {
	if ( !$code ) return '';
	$n = function_exists('locale_get_display_language') ? locale_get_display_language($code, 'en') : '';
	return ( $n && $n !== $code ) ? $n : $code;
}
function lxv_posname ( $pos ) {
	static $names = array('NOUN' => 'noun', 'PROPN' => 'proper noun', 'VERB' => 'verb', 'AUX' => 'auxiliary', 'ADJ' => 'adjective',
		'ADV' => 'adverb', 'PRON' => 'pronoun', 'DET' => 'determiner', 'NUM' => 'numeral', 'ADP' => 'adposition',
		'CCONJ' => 'conjunction', 'SCONJ' => 'conjunction', 'PART' => 'particle', 'INTJ' => 'interjection',
		'SYM' => 'symbol', 'PUNCT' => 'punctuation', 'X' => 'other');
	return $names[$pos] ?? $pos;
}

// standard value orders for paradigm axes; values not listed follow alphabetically
function lxv_order ( $feat, $values ) {
	static $orders = array(
		'Case' => array('Nom', 'Gen', 'Par', 'Dat', 'Acc', 'Voc', 'Ess', 'Tra', 'Loc', 'Ine', 'Ela', 'Ill', 'Ade', 'Abl', 'All', 'Abe', 'Com', 'Ins', 'Ins'),
		'Number' => array('Sing', 'Dual', 'Plur', 'Coll'), 'Person' => array('0', '1', '2', '3', '4'),
		'Gender' => array('Masc', 'Fem', 'Neut', 'Com'), 'Degree' => array('Pos', 'Cmp', 'Sup', 'Abs'),
		'Tense' => array('Pres', 'Past', 'Imp', 'Pqp', 'Fut'), 'Mood' => array('Ind', 'Imp', 'Cnd', 'Sub', 'Pot'),
		'Aspect' => array('Imp', 'Perf'), 'Animacy' => array('Anim', 'Inan', 'Hum', 'Nhum'),
		'VerbForm' => array('Inf', 'Fin', 'Part', 'Conv', 'Ger', 'Sup', 'Vnoun'), 'Voice' => array('Act', 'Mid', 'Pass'),
		'Polarity' => array('Pos', 'Neg'), 'Definite' => array('Ind', 'Def', 'Cons', 'Spec'));
	$known = $orders[$feat] ?? array();
	usort($values, function ( $a, $b ) use ( $known ) {
		$ia = array_search($a, $known); $ib = array_search($b, $known);
		if ( $ia !== false && $ib !== false ) return $ia - $ib;
		if ( $ia !== false ) return -1;
		if ( $ib !== false ) return 1;
		return strcmp($a, $b);
	});
	return $values;
}

// which features divide the forms first when there are more than a table can show (pw_dict: pwd_infl_rank)
function lxv_dim_rank ( $d ) {
	$i = array_search($d, array('VerbForm', 'Mood', 'Tense', 'Voice', 'Case', 'Degree', 'Definite', 'Gender', 'Person', 'Polarity'), true);
	return $i === false ? 100 : $i;
}

function lxv_entry_url ( $skey, $uid ) {
	if ( isset($GLOBALS['lxv_entry_url']) ) return call_user_func($GLOBALS['lxv_entry_url'], $skey, $uid);
	return lx_url(array('store' => $skey, 'act' => 'entry', 'uid' => $uid));
}
function lxv_wordlink ( $skey, $uid, $word, $class = '' ) {
	return "<a class='lxv-w $class' href='" . lx_h(lxv_entry_url($skey, $uid)) . "'>" . lx_h($word) . "</a>";
}

// ── morphs ──
function lxv_position ( $p ) { return $p['position'] ?? ($p['function'] ?? ''); }
function lxv_morphbar ( $comps, $skey = '' ) {
	$o = "<div class='lxv-bar'>";
	foreach ( $comps as $c ) {
		$p = $c['props']; $pos = lxv_position($p); $label = $pos !== '' ? $pos : ($p['x_type'] ?? '');
		$m = lx_h(lxv_val($p['morph'] ?? '?'));
		// a component that links to an entry of its own (a word's morphemes): the morph opens that entry
		foreach ( (array)($c['links'] ?? array()) as $l ) if ( !empty($l['target']) && $skey !== '' ) { $m = "<a href='" . lx_h(lxv_entry_url($skey, $l['target'])) . "'>$m</a>"; break; };
		$o .= "<span class='lxv-seg p-" . lx_h($pos !== '' ? $pos : 'x') . "' title='" . lx_h(lxv_val($p['morpheme'] ?? '')) . "'><b>"
			. $m . "</b><small>" . lx_h($label !== '' ? $label : ' ') . "</small></span>";
	};
	return $o . "</div>";
}
// a form with its morph boundaries; morphs that differ from the entry's own segmentation are marked as the ending
function lxv_formcell ( $f, $base ) {
	$comps = array_values(array_filter($f['units'], function ( $u ) { return $u['kind'] == 'component'; }));
	$form = lxv_val($f['props']['form'] ?? '');
	if ( count($comps) < 2 ) return "<span class='lxv-f'>" . lx_h($form) . "</span>";
	$parts = array();
	foreach ( $comps as $i => $c ) {
		$m = lxv_val($c['props']['morph'] ?? '');
		$cls = ( $base && ( $i >= count($base) || $base[$i] !== $m ) ) ? 'e' : 'm';
		$parts[] = "<span class='$cls'>" . lx_h($m) . "</span>";
	};
	return "<span class='lxv-f' title='" . lx_h($form) . "'>" . implode("<span class='sep'>·</span>", $parts) . "</span>";
}

// ── paradigm: forms laid out by the features that vary between them ──
function lxv_feats ( $f ) {
	$out = array();
	// (as in pw_dict: what says how the word is used or written, not how it is inflected, is no dimension of the table)
	foreach ( $f['props'] as $k => $v ) if ( !in_array($k, array('form', 'segmentation', 'structure', 'frequency', 'pron', 'added', 'uncertain', 'ExtPos', 'Typo', 'Foreign', 'Abbr', 'Style'), true) && substr($k, 0, 2) != 'x_' ) $out[$k] = lxv_val($v);
	return $out;
}
// a grid of forms: rows and columns are each one or more features (Person+Number × Mood+Tense)
function lxv_key_sort ( $feats, $keys ) {
	// $keys: list of value tuples; sorted feature by feature in the standard orders
	usort($keys, function ( $a, $b ) use ( $feats ) {
		foreach ( $feats as $n => $f ) {
			if ( $a[$n] === $b[$n] ) continue;
			$ord = lxv_order($f, array($a[$n], $b[$n]));
			return $ord[0] === $a[$n] ? -1 : 1;
		};
		return 0;
	});
	return $keys;
}
function lxv_grid ( $forms, $fs, $idx, $rowf, $colf, $base, $rowsort = null ) {
	$rows = array(); $cols = array(); $cell = array();
	foreach ( $idx as $i ) {
		$r = array(); foreach ( $rowf as $f ) $r[] = $fs[$i][$f] ?? '–';
		$c = array(); foreach ( $colf as $f ) $c[] = $fs[$i][$f] ?? '–';
		$rk = implode(' ', $r); $ck = implode(' ', $c);
		$rows[$rk] = $r; $cols[$ck] = $c; $cell[$rk][$ck][] = lxv_formcell($forms[$i], $base);
	};
	// rows may sort in another feature order than they are labelled (1 Sing, 2 Sing, 3 Sing, 1 Plur …)
	$perm = $rowsort ? array_map(function ( $f ) use ( $rowf ) { return array_search($f, $rowf); }, $rowsort) : array_keys($rowf);
	$sorted = lxv_key_sort($rowsort ?: $rowf, array_map(function ( $r ) use ( $perm ) { return array_map(function ( $n ) use ( $r ) { return $r[$n]; }, $perm); }, array_values($rows)));
	$rows = array_map(function ( $r ) use ( $perm ) { $o = array(); foreach ( $perm as $j => $n ) $o[$n] = $r[$j]; ksort($o); return $o; }, $sorted); $cols = $colf ? lxv_key_sort($colf, array_values($cols)) : array(array());
	$o = "<table class='lxv-para'><tr><th>" . lx_h(implode(' ', $rowf)) . ($colf ? " \\ " . lx_h(implode(' ', $colf)) : "") . "</th>";
	foreach ( $cols as $c ) $o .= "<th>" . lx_h(implode(' ', $c)) . "</th>";
	$o .= "</tr>";
	foreach ( $rows as $r ) {
		$rk = implode(' ', $r);
		$o .= "<tr><th class='lxv-rowh'>" . lx_h($rk) . "</th>";
		foreach ( $cols as $c ) $o .= "<td>" . implode(', ', $cell[$rk][implode(' ', $c)] ?? array()) . "</td>";
		$o .= "</tr>";
	};
	return $o . "</table>";
}
// the features that differ between the forms IDX, most values first, and those that are the same for all
function lxv_varying ( $fs, $idx ) {
	$all = array();
	foreach ( $idx as $i ) foreach ( $fs[$i] as $k => $v ) $all[$k][$v] = 1;
	$vary = array(); $same = array();
	foreach ( $all as $k => $vals ) {
		$everywhere = true; foreach ( $idx as $i ) if ( !isset($fs[$i][$k]) ) $everywhere = false;
		if ( count($vals) > 1 || !$everywhere ) $vary[$k] = count($vals); else $same[$k] = array_key_first($vals);
	};
	arsort($vary);
	return array(array_keys($vary), $same);
}
function lxv_combos ( $fs, $idx, $feats ) {
	$c = array(); foreach ( $idx as $i ) { $k = array(); foreach ( $feats as $f ) $k[] = $fs[$i][$f] ?? ''; $c[implode('|', $k)] = 1; };
	return count($c);
}
function lxv_flat ( $forms, $fs, $idx, $keys, $base ) {
	// the forms in the standard order of their feature values, feature by feature
	usort($idx, function ( $a, $b ) use ( $fs, $keys ) {
		foreach ( $keys as $k ) { $va = $fs[$a][$k] ?? ''; $vb = $fs[$b][$k] ?? ''; if ( $va === $vb ) continue; return lxv_order($k, array($va, $vb))[0] === $va ? -1 : 1; };
		return $a - $b;
	});
	$o = "<table class='lxv-para'><tr><th>{%form}</th>"; foreach ( $keys as $k ) $o .= "<th>" . lx_h($k) . "</th>"; $o .= "</tr>";
	foreach ( $idx as $i ) {
		$o .= "<tr><td>" . lxv_formcell($forms[$i], $base) . "</td>";
		foreach ( $keys as $k ) $o .= "<td>" . lx_h($fs[$i][$k] ?? '') . "</td>";
		$o .= "</tr>";
	};
	return $o . "</table>";
}
// forms laid out by the features that vary between them:
//   Person and Number varying (verbs): finite forms as Person+Number rows × the other features as columns,
//   the other forms listed below; otherwise Case (or the feature with most values) × Number (or the next one),
//   one table per value of any further feature; a plain list when no layout fits
function lxv_paradigm ( $forms, $base, $idx = null ) {
	$fs = array(); foreach ( $forms as $f ) $fs[] = lxv_feats($f);
	if ( $idx === null ) $idx = array_keys($forms);
	list($vary, $same) = lxv_varying($fs, $idx);
	$o = '';
	if ( $same ) {
		$c = array(); foreach ( $same as $k => $v ) $c[] = lx_h("$k=$v");
		$o .= "<div class='lxv-cap'>{%all forms}: " . implode(', ', $c) . "</div>";
	};
	if ( !$vary ) {
		// no standard features tell the forms apart: show the source values that do
		$xs = array(); foreach ( $idx as $i ) { $xs[$i] = array(); foreach ( $forms[$i]['props'] as $k => $v ) if ( substr($k, 0, 2) == 'x_' ) $xs[$i][$k] = lxv_val($v); };
		list($xv) = lxv_varying($xs, $idx);
		if ( $xv ) $o .= "<div class='lxv-cap'>{%The forms have no standard features; source values}:</div>";
		return $o . lxv_flat($forms, $xs, $idx, $xv, $base);
	};
	if ( in_array('Person', $vary) && in_array('Number', $vary) ) {
		$finite = array_values(array_filter($idx, function ( $i ) use ( $fs ) { return isset($fs[$i]['Person']); }));
		$other = array_values(array_diff($idx, $finite));
		list($fv) = lxv_varying($fs, $finite);
		$colf = array_values(array_filter(array_diff($fv, array('Person', 'Number')), function ( $f ) use ( $fs, $finite ) {
			return lxv_combos($fs, $finite, array($f)) > 1; }));
		// keep the column features that split the forms most, as long as the columns stay readable
		while ( $colf && lxv_combos($fs, $finite, $colf) > 10 ) array_pop($colf);
		$o .= lxv_grid($forms, $fs, $finite, array('Person', 'Number'), $colf, $base, array('Number', 'Person'));
		if ( $other ) { list($ov) = lxv_varying($fs, $other); $o .= "<div class='lxv-cap'><b>{%other forms}</b></div>" . lxv_flat($forms, $fs, $other, $ov, $base); };
		return $o;
	};
	$row = in_array('Case', $vary) ? 'Case' : $vary[0];
	$rest = array_values(array_diff($vary, array($row)));
	$col = in_array('Number', $rest) ? 'Number' : ($rest[0] ?? null);
	$groupby = array_values(array_diff($rest, array($col)));
	if ( lxv_combos($fs, $idx, $groupby) > 6 ) return $o . lxv_flat($forms, $fs, $idx, $vary, $base);
	// one table per combination of the other features (pw_dict's order of dimensions: verb form, mood, tense first),
	// the tables in the standard order of the values
	usort($groupby, function ( $a, $b ) { return lxv_dim_rank($a) <=> lxv_dim_rank($b) ?: strcmp($a, $b); });
	$groups = array(); $gvals = array();
	foreach ( $idx as $i ) {
		$g = array(); $v = array(); foreach ( $groupby as $k ) { $v[] = $fs[$i][$k] ?? ''; if ( isset($fs[$i][$k]) ) $g[] = "$k=" . $fs[$i][$k]; };
		$groups[implode(', ', $g)][] = $i; $gvals[implode(', ', $g)] = $v;
	};
	uksort($groups, function ( $a, $b ) use ( $gvals, $groupby ) {
		foreach ( $groupby as $n => $k ) { $va = $gvals[$a][$n]; $vb = $gvals[$b][$n]; if ( $va === $vb ) continue; return lxv_order($k, array($va, $vb))[0] === $va ? -1 : 1; };
		return 0;
	});
	foreach ( $groups as $gname => $gi ) {
		if ( $gname !== '' ) $o .= "<div class='lxv-cap'><b>" . lx_h($gname) . "</b></div>";
		$o .= lxv_grid($forms, $fs, $gi, array($row), $col ? array($col) : array(), $base);
	};
	return $o;
}

// ── senses ──
function lxv_texts ( $u, $types ) {
	$o = '';
	foreach ( $u['texts'] as $t ) if ( in_array($t['type'], $types, true) ) $o .= ($o ? '; ' : '') . lx_h($t['value']);
	return $o;
}
function lxv_translations ( $units ) {
	$by = array();
	foreach ( $units as $t ) {
		if ( $t['kind'] != 'translation' ) continue;
		$w = isset($t['props']['lemma']) ? lx_h(lxv_val($t['props']['lemma'])) : lxv_texts($t, array('text', 'definition', 'gloss'));   // escaped
		$lang = lxv_first($t['props']['lang'] ?? ($t['texts'][0]['lang'] ?? ''));
		if ( $w !== '' ) $by[$lang][] = $w;
	};
	$o = array();
	foreach ( $by as $lang => $ws ) $o[] = "<span class='lxv-tr'>" . ($lang !== '' ? "<i>" . lx_h($lang) . "</i>" : "") . implode(', ', $ws) . "</span>";
	return implode(' &nbsp; ', $o);
}
function lxv_example ( $x ) {
	// what the example shows (a construction, the roles, the auxiliary) and for which form, when the source says so
	$lab = array();
	foreach ( array('construction', 'roles', 'auxiliary', 'lemma') as $k ) if ( isset($x['props'][$k]) ) $lab[] = lx_h(lxv_val($x['props'][$k]));
	if ( ($x['props']['status'] ?? '') == 'made-up' ) $lab[] = 'made-up';
	$o = "<div class='lxv-ex'>" . ( $lab ? "<span class='lxv-label'>" . implode(' · ', $lab) . "</span>" : "" ) . "<q>" . lxv_texts($x, array('text', 'example')) . "</q>";
	foreach ( $x['units'] as $t ) if ( $t['kind'] == 'translation' ) {
		$tt = lxv_texts($t, array('text', 'translation')) ?: lx_h(lxv_val($t['props']['lemma'] ?? ''));
		if ( $tt !== '' ) $o .= " <span class='tr'>— $tt</span>";
	};
	$src = lxv_val($x['props']['source'] ?? ($x['props']['bibl'] ?? ''));
	if ( $src !== '' ) $o .= " <span class='lxv-note'>(" . lx_h($src) . ")</span>";
	return $o . "</div>";
}
function lxv_frame ( $slots ) {
	$o = "<div class='lxv-frame'>"; $marks = false;
	foreach ( $slots as $s ) {
		if ( !empty($s['props']['added']) || !empty($s['props']['uncertain']) ) $marks = true;
		$p = $s['props']; $ob = lxv_val($p['oblig'] ?? '');
		// forms marked by the source as added (DeriVallex: not in the base verb's frame) or uncertain
		$added = (array)($p['added'] ?? array()); $unsure = (array)($p['uncertain'] ?? array());
		$fs = array();
		foreach ( (array)($p['forms'] ?? array()) as $f ) {
			$t = lx_h($f) . (in_array($f, $unsure, true) ? "?" : "");
			$fs[] = in_array($f, $added, true) ? "<span class='add' title='{%added}'>$t</span>" : $t;
		};
		// the slot's counterpart in another lexicon (CzEngVallex cs_functor): EFF→SUBS
		$cp = ''; foreach ( $p as $k => $v ) if ( substr($k, -8) == '_functor' && lxv_val($v) !== lxv_val($p['functor'] ?? '') ) $cp .= "→" . lx_h(lxv_val($v));
		$o .= "<span class='lxv-slot " . lx_h($ob) . "' title='" . lx_h($ob) . "'><b>" . lx_h(lxv_val($p['functor'] ?? ($p['role'] ?? '?'))) . "$cp</b>"
			. ($fs ? "(" . implode(', ', $fs) . ")" : "") . "</span>";
	};
	if ( $marks ) $o .= " <span class='lxv-note'><span class='add' style='color:#1a7f37;font-weight:600'>{%green}</span>: {%added to the base frame} · ?: {%uncertain}</span>";
	return $o . "</div>";
}
// properties that read as labels before a definition (usage, domain, register); others as small chips
// how a field is shown, as the dictionary's display settings say ($GLOBALS['lxv_fields'], from lexadmin): its name
// for people, or hidden; without settings, the field name
function lxv_fcfg ( $k ) { return (array)($GLOBALS['lxv_fields'][$k] ?? array()); }
function lxv_hidden ( $k ) { return !empty(lxv_fcfg($k)['hide']); }
function lxv_fname ( $k ) { $c = lxv_fcfg($k); return ($c['label'] ?? '') !== '' ? $c['label'] : $k; }
// one property as text: a flag (true) is its name alone; a labelled field "name: value"; else "field value"
function lxv_prop ( $k, $v ) {
	if ( $v === true || $v === 'true' ) return lx_h(lxv_fname($k));
	if ( $v === false || $v === 'false' ) return '';
	$c = lxv_fcfg($k);
	return ($c['label'] ?? '') !== '' ? lx_h($c['label']) . ": " . lx_h(lxv_val($v)) : lx_h($k) . " " . lx_h(lxv_val($v));
}
function lxv_labels ( $props ) {
	$o = ''; $chips = '';
	foreach ( $props as $k => $v ) {
		if ( substr($k, 0, 2) == 'x_' || $k == 'lemma' || $k == 'lang' || lxv_hidden($k) ) continue;
		if ( $v === true || $v === 'true' ) $o .= "<span class='lxv-label'>" . lx_h(lxv_fname($k)) . "</span>";   // a flag: idiom
		elseif ( in_array($k, array('usage', 'domain', 'register', 'style', 'region', 'time')) ) $o .= "<span class='lxv-label'>" . lx_h(lxv_val($v)) . "</span>";
		elseif ( $v !== false && $v !== 'false' ) $chips .= "<span class='lxv-chip'>" . lxv_prop($k, $v) . "</span>";
	};
	return array($o, $chips);
}
// an etymology unit in one line: its text, else the source language (source_lang, x_etym) and other values
function lxv_etym ( $et ) {
	$t = lxv_texts($et, array('text', 'note', 'definition'));
	if ( $t !== '' ) return $t;
	$p = $et['props'] ?? array();
	if ( isset($p['source_lang']) ) return "from " . lx_h(implode(', ', array_map('lxv_langname', (array)$p['source_lang'])));
	return lx_h(implode(', ', array_map('lxv_val', $p)));
}
// forms that belong to one sense (complex forms, realisations): a paradigm when they have standard features,
// otherwise one line each (form, gloss, labels, note); a long list folds away
function lxv_sense_forms ( $forms ) {
	// UD features (Case, Number: capitalised names); resource fields such as frequency or struct_type are labels
	$feat = false; foreach ( $forms as $f ) foreach ( array_keys(lxv_feats($f)) as $k ) if ( ctype_upper(substr($k, 0, 1)) ) $feat = true;
	if ( $feat ) $inner = lxv_paradigm($forms, array());
	else {
		$inner = "<ul class='lxv-sforms'>";
		foreach ( $forms as $f ) {
			$p = $f['props']; unset($p['form']);
			list($labels, $chips) = lxv_labels($p);
			$gl = lxv_texts($f, array('gloss', 'definition'));
			$nt = lxv_texts($f, array('note'));
			$inner .= "<li><b>" . lx_h(lxv_val($f['props']['form'] ?? '')) . "</b>" . ($gl !== '' ? " <span class='tr'>— $gl</span>" : "")
				. " $labels$chips" . ($nt !== '' ? " <span class='lxv-note'>$nt</span>" : "") . "</li>";
		};
		$inner .= "</ul>";
	};
	$n = count($forms);
	if ( $n > 8 ) return "<details class='lxv-sfd'><summary>{%Forms} <span class='lxv-note'>($n)</span></summary>$inner</details>";
	return "<div class='lxv-sfd'><i>{%Forms}</i>$inner</div>";
}
function lxv_sense ( $s, $num, $skey ) {
	list($labels, $chips) = lxv_labels($s['props']);
	$body = $labels;
	$def = lxv_texts($s, array('definition', 'gloss'));
	if ( $def !== '' ) $body .= "<span class='lxv-def'>$def</span> ";
	$tr = lxv_translations($s['units']);
	if ( $tr !== '' ) $body .= ($def !== '' ? "<br>" : "") . $tr;
	if ( $chips ) $body .= "<div>$chips</div>";
	$notes = lxv_texts($s, array('note'));
	if ( $notes !== '' ) $body .= "<div class='lxv-note'>$notes</div>";
	foreach ( $s['units'] as $u ) if ( $u['kind'] == 'etymology' ) $body .= "<div class='lxv-rel'><i>etymology</i>" . lxv_etym($u) . "</div>";
	$slots = array_filter($s['units'], function ( $u ) { return $u['kind'] == 'slot'; });
	if ( $slots ) $body .= lxv_frame($slots);
	$comps = array_values(array_filter($s['units'], function ( $u ) { return $u['kind'] == 'component'; }));
	if ( $comps ) $body .= lxv_morphbar($comps);
	$sforms = array_values(array_filter($s['units'], function ( $u ) { return $u['kind'] == 'form'; }));
	if ( $sforms ) $body .= lxv_sense_forms($sforms);
	// the examples; those of a negated form (Polarity = Neg, NomVallex neg-example) after the others, under their own heading
	$exneg = array();
	foreach ( $s['units'] as $u ) if ( $u['kind'] == 'example' ) {
		if ( lxv_val($u['props']['Polarity'] ?? '') == 'Neg' ) { $exneg[] = $u; continue; }
		$body .= lxv_example($u);
	};
	if ( $exneg ) {
		$nf = array();
		foreach ( $sforms as $f ) if ( lxv_val($f['props']['Polarity'] ?? '') == 'Neg' && isset($f['props']['form']) ) $nf[] = lx_h(lxv_val($f['props']['form']));
		$body .= "<div class='lxv-exhead'>{%negation}" . ( $nf ? ": " . implode(', ', $nf) : "" ) . "</div>";
		foreach ( $exneg as $u ) $body .= lxv_example($u);
	};
	$bytype = array(); foreach ( $s['links'] as $l ) $bytype[$l['type']][] = lxv_target($l, $skey);
	foreach ( $bytype as $t => $ws ) $body .= "<div class='lxv-rel'><i>" . lx_h($t) . "</i>" . implode(' ', $ws) . "</div>";
	$subs = array_values(array_filter($s['units'], function ( $u ) { return $u['kind'] == 'sense'; }));
	if ( $subs ) {
		$body .= "<ol>";
		foreach ( $subs as $j => $sub ) $body .= lxv_sense($sub, $sub['n'] ?? ($num . '.' . ($j + 1)), $skey);
		$body .= "</ol>";
	};
	return "<li class='lxv-sense'><span class='lxv-num'>" . lx_h($num) . "</span><div>$body</div></li>";
}

// ── links ──
function lxv_target ( $l, $skey ) {
	if ( $l['target'] ) return lxv_wordlink($skey, $l['target'], $l['target_lemma'] ?? lxv_word($l['target_id']))
		. ( !empty($l['ambiguous']) ? " <span class='lxv-note'>(one of several candidates)</span>" : "" );
	return "<span class='lxv-w out' title='{%not in this resource}'>" . lx_h($l['label'] ?? '?') . "</span>";
}
function lxv_family ( $e, $skey ) {
	$bases = array_filter($e['links'], function ( $l ) { return $l['type'] == 'derived-from'; });
	$derivs = array();   // one per entry, also when several of its senses link here
	foreach ( $e['incoming'] ?? array() as $l ) if ( $l['type'] == 'derived-from' ) $derivs[$l['source']] = $l;
	if ( !$bases && !$derivs ) return '';
	$o = "<h3>{%Word family}</h3><div class='lxv-fam'>";
	if ( $bases ) {
		$o .= "<div class='lxv-col'>"; foreach ( $bases as $l ) $o .= "<div>" . lxv_target($l, $skey) . "</div>"; $o .= "</div><span class='lxv-arrow'>→</span>";
	};
	$o .= "<span class='lxv-w cur'>" . lx_h(isset($e['props']['lemma']) ? lxv_headword(lxv_first($e['props']['lemma']), $e['props'], $e['headword_fields'] ?? array('lemma')) : lxv_word($e['id'])) . "</span>";
	if ( $derivs ) {
		$o .= "<span class='lxv-arrow'>→</span><div class='" . (count($derivs) > 4 ? 'lxv-many' : 'lxv-col') . "'>";
		foreach ( $derivs as $l ) $o .= "<div>" . lxv_wordlink($skey, $l['source'], $l['source_lemma'] ?? lxv_word($l['source_id'])) . "</div>";
		$o .= "</div>";
	};
	$o .= "</div>";
	if ( array_filter($bases, function ( $l ) { return !$l['target']; }) )
		$o .= "<div class='lxv-note'>Dashed: the word is named in the source but has no entry in this resource.</div>";
	return $o;
}
function lxv_related ( $e, $skey ) {
	static $names = array('subentry' => 'subentries', 'main-entry' => 'main entry', 'see' => 'see also', 'synonym' => 'synonyms',
		'antonym' => 'antonyms', 'hypernym' => 'broader', 'hyponym' => 'narrower', 'translation-of' => 'translation of');
	static $inverse = array('main-entry' => 'subentry', 'subentry' => 'main-entry');
	$rows = array(); $shown = array();
	foreach ( $e['links'] as $l ) {
		if ( $l['type'] == 'derived-from' ) continue;
		$rows[$names[$l['type']] ?? $l['type']][] = lxv_target($l, $skey);
		if ( $l['target'] ) $shown[$l['target']] = 1;
	};
	foreach ( $e['incoming'] ?? array() as $l ) {
		// links from the entry's own senses are shown at those senses; one word per relation
		if ( $l['type'] == 'derived-from' || isset($shown[$l['source']]) || $l['source'] == $e['uid'] ) continue;
		$shown[$l['source']] = 1;
		$t = $inverse[$l['type']] ?? null;
		$label = $t ? ($names[$t] ?? $t) : "← " . $l['type'];
		$rows[$label][] = lxv_wordlink($skey, $l['source'], $l['source_lemma'] ?? lxv_word($l['source_id']));
	};
	if ( !$rows ) return '';
	$o = "<h3>{%Related}</h3>";
	foreach ( $rows as $label => $ws ) $o .= "<div class='lxv-rel'><i>" . lx_h($label) . "</i>" . implode(' ', $ws) . "</div>";
	return $o;
}

// the headword as the resource declares it: its headword props in order, the lemma at its place ("nadchnout se",
// "se laver"); per resource, since dictionaries of one language differ (lexq.py headword_of does the same)
function lxv_headword ( $lemma, $p, $fields ) {
	$parts = array(); if ( !in_array('lemma', $fields, true) ) $parts[] = $lemma;
	foreach ( $fields as $f ) {
		if ( $f == 'lemma' ) { $parts[] = $lemma; continue; };
		foreach ( (array)($p[$f] ?? array()) as $x ) if ( !in_array((string)$x, array('', 'true', 'false'), true) ) $parts[] = (string)$x;
	};
	return implode(' ', array_filter($parts, 'strlen'));
}

// ── the article ──
// $raw: show the raw parts (technical view, $more, source record); the caller decides who may see them
function lxv_entry ( $e, $skey, $technical, $raw = true, $more = '' ) {
	$p = $e['props'];
	$hwf = $e['headword_fields'] ?? array('lemma');    // the props the resource's headword is made of (VALLEX: lemma, refl)
	$lemmas = isset($p['lemma']) ? array_map(function ( $l ) use ( $p, $hwf ) { return lxv_headword($l, $p, $hwf); }, (array)$p['lemma']) : array(lxv_word($e['id']));
	$o = lxv_css() . "<div class='lxv'><div class='lxv-head'>";
	$o .= "<span class='lxv-hw'>" . lx_h(array_shift($lemmas)) . "</span>";
	if ( $lemmas ) $o .= "<span class='lxv-alt'>" . lx_h(implode(', ', $lemmas)) . "</span>";
	if ( isset($p['pos']) ) $o .= "<span class='lxv-pos' title='" . lx_h(lxv_val($p['pos'])) . "'>" . lx_h(implode(', ', array_map('lxv_posname', (array)$p['pos']))) . "</span>";
	if ( isset($p['pron']) ) $o .= "<span class='lxv-pron'>/" . lx_h(lxv_val($p['pron'])) . "/</span>";
	if ( isset($p['lang']) ) $o .= "<span class='lxv-lang'>" . lx_h(implode(', ', array_map('lxv_langname', (array)$p['lang']))) . "</span>";
	$gram = array();
	foreach ( $p as $k => $v ) if ( !in_array($k, array_merge(array('lemma', 'pos', 'pron', 'lang', 'segmentation', 'structure', 'hom'), $hwf), true) && substr($k, 0, 2) != 'x_' && !lxv_hidden($k) && lxv_prop($k, $v) !== '' ) $gram[] = lxv_prop($k, $v);
	if ( $gram ) $o .= "<div class='lxv-gram'>" . implode(' · ', $gram) . "</div>";
	$ri = $e['resource_info'] ?? array();
	// the line under the head: what the resource asks to be shown (the page builds it: lx_resline), else its name
	$o .= "<div class='lxv-src'>" . ($e['resource_line'] ?? lx_h($ri['short_name'] ?? $ri['title'] ?? preg_replace('#^.*/#', '', $e['resource']))) . "</div></div>";
	$o .= lxv_texts($e, array('definition', 'gloss')) !== '' ? "<p>" . lxv_texts($e, array('definition', 'gloss')) . "</p>" : "";
	$o .= lxv_texts($e, array('note')) !== '' ? "<p class='lxv-note'>" . lxv_texts($e, array('note')) . "</p>" : "";

	$kinds = array();
	foreach ( $e['units'] as $u ) $kinds[$u['kind']][] = $u;

	if ( !empty($kinds['component']) ) $o .= "<h3>{%Structure}</h3>" . lxv_morphbar($kinds['component'], $skey);
	$senses = $kinds['sense'] ?? array();
	if ( $senses || !empty($kinds['translation']) || !empty($kinds['example']) ) {
		$o .= "<h3>" . ($senses ? "{%Senses}" : "{%Meaning}") . "</h3>";
		if ( !empty($kinds['translation']) ) $o .= "<p>" . lxv_translations($kinds['translation']) . "</p>";
		if ( $senses ) {
			$o .= "<ol class='lxv-senses'>";
			foreach ( $senses as $j => $s ) $o .= lxv_sense($s, $s['n'] ?? (string)($j + 1), $skey);
			$o .= "</ol>";
		};
		foreach ( $kinds['example'] ?? array() as $x ) $o .= lxv_example($x);
	};
	// a single form that only repeats the headword says nothing
	if ( count($kinds['form'] ?? array()) == 1 && !lxv_feats($kinds['form'][0])
	     && lxv_val($kinds['form'][0]['props']['form'] ?? '') === lxv_first($p['lemma'] ?? '') ) unset($kinds['form']);
	if ( !empty($kinds['form']) ) {
		$base = array(); foreach ( $kinds['component'] ?? array() as $c ) $base[] = lxv_val($c['props']['morph'] ?? '');
		$o .= "<h3>{%Forms} <span class='lxv-note'>(" . count($kinds['form']) . ")</span></h3>" . lxv_paradigm($kinds['form'], $base);
	};
	foreach ( $kinds['etymology'] ?? array() as $et ) {
		$o .= "<h3>{%Etymology}</h3><p>" . lxv_etym($et) . "</p>";
	};
	$o .= lxv_family($e, $skey) . lxv_related($e, $skey);
	if ( $raw ) $o .= lxv_raw_parts($e, $technical, $more);
	return $o . "</div>";
}

// the raw parts of an entry (administrators, unless the lexicon says otherwise): technical view, record, source
function lxv_raw_parts ( $e, $technical, $more = '' ) {
	$o = '';
	if ( $technical !== '' ) $o .= "<details><summary>{%All units and values (technical view)}</summary>$technical</details>";
	$o .= $more;
	if ( !empty($e['native']) ) $o .= "<details><summary>{%Source record}</summary><pre class='lx-native'>" . lx_h($e['native']) . "</pre></details>";
	return $o;
}

// an entry in a dictionary's own view (a view module, lexview-NAME.inc.php): its article from the source record,
// then what every entry page has (the dictionary line, word family and links, the raw parts). Null: the module
// could not read this record, use the standard view.
function lxv_entry_view ( $view, $e, $skey, $technical, $raw = true, $more = '' ) {
	$body = call_user_func($view['render'], $e, (string)($e['native'] ?? ''), $skey);
	if ( $body === null || $body === '' ) return null;
	$o = lxv_css() . "<div class='lxv'>" . $body;
	$o .= "<div class='lxv-src'>" . ($e['resource_line'] ?? '') . "</div>";
	$o .= lxv_family($e, $skey) . lxv_related($e, $skey);
	if ( $raw ) $o .= lxv_raw_parts($e, $technical, $more);
	return $o . "</div>";
}
