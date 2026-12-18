<?php
// lexview-vallex (DRAFT): a VALLEX lexeme shown as VALLEX's own web interface shows it
// (https://ufal.mff.cuni.cz/vallex/4.5/), built from the entry's source record (VALLEX 4.x / DeriVallex XML:
// lexeme > lexical_forms + lexical_units > lu_cluster > unit: blu for verbs, nlu for nouns, Nlu in DeriVallex). Chosen per dictionary in the Settings tab
// (display: "VALLEX"); without a readable record the standard view is used.
// Not installed with the lexicon pages: copy this file into the Sources/ of a project that has VALLEX.
//
// Per lexical unit: its number, the gloss, the valency frame (functors with their type above, the forms below,
// written as VALLEX writes them: 4, pro+4, inf, že, cont), the examples, and folded under "more of N" the rest
// (diatheses, reflexivity, reciprocity, control, class, and whatever else the record has). Functors and classes
// link to a search for them in this lexicon.

$GLOBALS['lx_views']['vallex'] = array(
	'label' => 'VALLEX (valency frames, as in VALLEX\'s web interface)',
	'short' => 'VALLEX',
	'render' => 'lexview_vallex',
);

function lexview_vallex ( $e, $native, $skey ) {
	if ( trim($native) === '' ) return null;
	$doc = new DOMDocument();
	if ( !@$doc->loadXML('<?xml version="1.0" encoding="UTF-8"?>' . $native) ) return null;
	$lx = $doc->documentElement;
	if ( !$lx || $lx->nodeName != 'lexeme' ) return null;
	$xp = new DOMXPath($doc);
	$txt = function ( $n ) { return trim(preg_replace('/\s+/u', ' ', $n->textContent)); };

	// the headword: each form with its aspect, the reflexive with it
	$refl = '';
	foreach ( $xp->query('lexical_forms/commonrefl', $lx) as $r ) $refl = ' ' . $txt($r);
	$heads = array();
	foreach ( $xp->query('lexical_forms/mlemma', $lx) as $m ) {
		$asp = $m->getAttribute('aspect');
		$heads[] = lx_h($txt($m) . $refl) . ($asp !== '' && $asp != 'no-aspect' ? "<sup>" . lx_h($asp) . "</sup>" : '');
	};
	if ( !$heads ) foreach ( $xp->query('lexical_forms/*', $lx) as $m ) $heads[] = lx_h($txt($m));
	$o = lexview_vallex_css() . "<div class='lxvx'><div class='lxvx-head'>" . implode(', ', $heads)
		. "<span class='lxvx-pos'>" . lx_h($lx->getAttribute('pos')) . "</span></div>";

	$units = array();
	foreach ( $xp->query('lexical_units/lu_cluster/*', $lx) as $b ) $units[] = $b;
	if ( !$units ) return null;
	usort($units, function ( $a, $b ) { return (float)$a->getAttribute('order') <=> (float)$b->getAttribute('order'); });
	$search = function ( $q ) use ( $skey ) { return lx_url(array('store' => $skey, 'q' => $q)); };
	foreach ( $units as $i => $b ) {
		$n = $b->getAttribute('order') !== '' ? $b->getAttribute('order') : $i + 1;
		$gloss = ''; $rows = array(); $more = array(); $negs = array(); $refl_n = 0;
		foreach ( $xp->query('reflex', $b) as $r ) $refl_n++;
		foreach ( $b->childNodes as $c ) {
			if ( $c->nodeType != XML_ELEMENT_NODE ) continue;
			$name = $c->nodeName;
			if ( $name == 'gloss' ) { $gloss = $txt($c); continue; }
			if ( $name == 'frame' ) { $rows[] = array('frame', lexview_vallex_frame($c, $search)); continue; }
			if ( $name == 'example' ) { $rows[] = array('example', lx_h($txt($c))); continue; }
			if ( $name == 'neg-example' ) { $negs[] = $txt($c); continue; }       // NomVallex: shown below, as the negation
			// the rest, folded: a type or value first (as VALLEX shows it), then the text
			$label = $name;
			if ( $name == 'reflex' && $refl_n > 1 && $c->getAttribute('reflex_coindex') !== '' ) $label .= $c->getAttribute('reflex_coindex');
			$val = $c->getAttribute('type');
			if ( $name == 'diat' && $c->getAttribute('value') == 'no' ) continue;    // VALLEX lists only the possible diatheses
			$body = '';
			if ( $name == 'class' || $name == 'control' ) {
				$t = $txt($c);
				$field = $name == 'class' ? 'class' : 'control';
				$body = "<a href='" . lx_h($search("sense[ $field = \"$t\" ]")) . "' class='lxvx-val'>" . lx_h($t) . "</a>";
			} else {
				$parts = array();
				foreach ( $c->childNodes as $cc ) if ( $cc->nodeType == XML_ELEMENT_NODE ) $parts[] = lx_h($txt($cc));
				$own = trim(preg_replace('/\s+/u', ' ', implode(' ', array_map(function ( $x ) { return $x->nodeType == XML_TEXT_NODE ? $x->textContent : ''; }, iterator_to_array($c->childNodes)))));
				if ( $own !== '' ) array_unshift($parts, lx_h($own));
				$body = ($val !== '' ? "<span class='lxvx-val'>" . lx_h($val) . "</span> " : '') . implode('; ', $parts);
			};
			$more[] = array($label, $body);
		};
		// the examples of the negated lemma (NomVallex neg-example) in their own row, headed "negation" with the negated lemma
		if ( $negs ) {
			$nl = array();
			foreach ( $xp->query('neg-lemmas/*', $b) as $x ) $nl[] = $txt($x);
			$rows[] = array('negation', ( $nl ? "<span class='lxvx-val'>" . lx_h(implode(', ', $nl)) . "</span> " : '' ) . lx_h(implode('; ', $negs)));
		};
		$o .= "<table class='lxvx-lu'><tr><td class='lxvx-n'><span>" . lx_h($n) . "</span></td><td colspan='3' class='lxvx-gloss'>" . lx_h($gloss) . "</td></tr>";
		$last = count($rows) - 1;
		foreach ( $rows as $k => $r ) {
			$o .= "<tr><td></td><td class='lxvx-an'>{%" . $r[0] . "}</td><td class='lxvx-av'>" . $r[1] . "</td>";
			// the fold toggle sits on the last always-shown row, as in VALLEX
			$o .= $k == $last && $more ? "<td class='lxvx-exp'><a href='#' onclick=\"var t=this.closest('table');t.classList.toggle('open');"
				. "this.firstChild.textContent=t.classList.contains('open')?'{%less of} ':'{%more of} ';return false;\"><span>{%more of} </span><b>" . lx_h($n) . "</b></a></td>" : "<td></td>";
			$o .= "</tr>";
		};
		if ( !$rows && $more ) $o .= "<tr><td></td><td colspan='2'></td><td class='lxvx-exp'><a href='#' onclick=\"this.closest('table').classList.toggle('open');return false;\"><span>{%more of} </span><b>" . lx_h($n) . "</b></a></td></tr>";
		foreach ( $more as $m ) $o .= "<tr class='lxvx-more'><td></td><td class='lxvx-an'>{%" . lx_h($m[0]) . "}</td><td colspan='2' class='lxvx-av'>" . $m[1] . "</td></tr>";
		$o .= "</table>";
	};
	return $o . "</div>";
}

// the frame: functors and their type in one row, their forms below
function lexview_vallex_frame ( $frame, $search ) {
	static $names = array('ACT' => 'actor', 'PAT' => 'patient', 'ADDR' => 'addressee', 'EFF' => 'effect', 'ORIG' => 'origin',
		'MEANS' => 'means', 'LOC' => 'location', 'DIR' => 'direction', 'DIR1' => 'direction from', 'DIR2' => 'direction through',
		'DIR3' => 'direction to', 'TWHEN' => 'time when', 'TFRWH' => 'time from when', 'TTILL' => 'time till', 'THL' => 'duration',
		'MANN' => 'manner', 'EXT' => 'extent', 'BEN' => 'benefactor', 'AIM' => 'aim', 'CAUS' => 'cause', 'COND' => 'condition',
		'REG' => 'regard', 'ACMP' => 'accompaniment', 'INTT' => 'intent', 'COMPL' => 'complement', 'DPHR' => 'dependent part of phraseme',
		'CPHR' => 'nominal part of complex predicate', 'DIFF' => 'difference', 'CRIT' => 'criterion', 'SUBS' => 'substitution');
	static $types = array('obl' => 'obligatory', 'opt' => 'optional', 'typ' => 'typical');
	$top = ''; $bottom = '';
	foreach ( $frame->childNodes as $s ) {
		if ( $s->nodeType != XML_ELEMENT_NODE || $s->nodeName != 'slot' ) continue;
		$f = $s->getAttribute('functor'); $t = $s->getAttribute('type');
		$title = isset($names[$f]) ? "functor: " . $names[$f] : "functor $f";
		$top .= "<td class='lxvx-f" . ($t == 'typ' ? ' typ' : '') . "' rowspan='2'><a href='" . lx_h($search("slot[ functor == $f ]")) . "' title='" . lx_h($title) . "'>" . lx_h($f) . "</a></td>"
			. "<td class='lxvx-t' title='" . lx_h($types[$t] ?? $t) . "'>" . lx_h($t) . "</td>";
		$forms = array();
		foreach ( $s->childNodes as $fm ) {
			if ( $fm->nodeType != XML_ELEMENT_NODE || $fm->nodeName != 'form' ) continue;
			$x = lx_h(lexview_vallex_form($fm));
			// DeriVallex: a form added to the base verb's frame, or an uncertain one
			if ( $fm->getAttribute('diff') == 'add' ) $x = "<span class='lxvx-add' title='{%added to the base frame}'>$x</span>";
			if ( $fm->getAttribute('uncertain') == '1' ) $x .= '?';
			$forms[] = $x;
		};
		$bottom .= "<td class='lxvx-forms'>" . implode(', ', $forms) . "</td>";
	};
	return "<table class='lxvx-frame'><tr>$top</tr><tr>$bottom</tr></table>";
}

// a form as VALLEX writes it: 4, pro+4, inf, že, cont, adj, …
function lexview_vallex_form ( $fm ) {
	$type = $fm->getAttribute('type');
	$case = $fm->getAttribute('case');
	switch ( $type ) {
		case 'direct_case': return $case;
		case 'prepos_case': return $fm->getAttribute('prepos_lemma') . '+' . $case;
		case 'infinitive': return 'inf';
		case 'subord_conj': return $fm->getAttribute('subord_conj_lemma');
		case 'cont': return 'cont';
		case 'adjective': return 'adj' . ($case !== '' ? '-' . $case : '');
		case 'possessive': return 'poss';
	};
	// anything else: its lemma attributes and case, else its type
	$bits = array();
	foreach ( $fm->attributes as $a ) if ( !in_array($a->name, array('type', 'case', 'diff', 'uncertain'), true) ) $bits[] = $a->value;
	return ($bits ? implode(' ', $bits) : $type) . ($case !== '' ? '+' . $case : '');
}

function lexview_vallex_css () {
	return "<style>
.lxvx-head{font-size:22px;font-weight:600;margin:2px 0 10px}.lxvx-head sup{font-size:11px;font-weight:normal;color:#789;margin-left:1px}
.lxvx-pos{font-size:12px;font-weight:normal;color:#789;margin-left:10px}
.lxvx-lu{border-collapse:collapse;margin:0 0 12px;width:100%}.lxvx-lu td{vertical-align:top;padding:3px 6px}
.lxvx-n{width:26px}.lxvx-n span{display:inline-block;width:22px;height:22px;border-radius:50%;background:#567;color:#fff;text-align:center;line-height:22px;font-size:12px}
.lxvx-gloss{font-weight:600}.lxvx-an{width:70px;color:#789;font-size:12px;white-space:nowrap}
.lxvx-more{display:none}.lxvx-lu.open .lxvx-more{display:table-row}
.lxvx-exp{width:90px;text-align:right;white-space:nowrap;font-size:12px}.lxvx-exp a{text-decoration:none;color:#1a73e8}
.lxvx-exp b{display:inline-block;min-width:16px;border-radius:8px;background:#e8eef5;color:#345;text-align:center;font-weight:normal}
.lxvx-frame{border-collapse:collapse}.lxvx-frame td{padding:1px 4px;text-align:center}
.lxvx-f{font-weight:600}.lxvx-f a{text-decoration:none;color:#1a4f9c}.lxvx-f.typ a{color:#6a7f99}
.lxvx-t{font-size:10px;color:#889;vertical-align:bottom!important}.lxvx-forms{font-size:12px;color:#333;border-top:1px solid #dde}
.lxvx-val{color:#1a4f9c;text-decoration:none;font-weight:600}.lxvx-add{color:#1a7f37;font-weight:600}
</style>";
}
