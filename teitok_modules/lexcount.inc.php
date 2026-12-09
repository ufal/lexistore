<?php
// The table of "; count by A, B" (lexsearch): a cross table when the second field has few values, else a list.
// Each number links to its entries: the query that was counted, with the two values added.

function lx_pair_table ( $res, $base, $show, $link ) {
	// $show($field, $value): the value as shown; $link($condition): the URL of a query with that condition
	list($fa, $fb) = $res['fields'];
	$quote = function ( $v ) { return '"' . addcslashes((string)$v, '\\"*?') . '"'; };
	$cell = function ( $a, $b, $text ) use ( $res, $fa, $fb, $quote, $link ) {
		if ( $a === '(none)' || $b === '(none)' ) return lx_h($text);
		$cond = "$fa == " . $quote($a) . " AND $fb == " . $quote($b);
		// values that belong to one part (a slot's functor and case) are asked of one part
		if ( !empty($res['part']) ) $cond = $res['part'] . "[ $cond ]";
		return "<a href='" . lx_h($link($cond)) . "'>" . lx_h($text) . "</a>";
	};
	$counts = array(); $as = array(); $bs = array();
	foreach ( $res['rows'] as $r ) {
		list($a, $b, $n) = $r;
		$counts[$a][$b] = $n;
		$as[$a] = ($as[$a] ?? 0) + $n;
		$bs[$b] = ($bs[$b] ?? 0) + $n;
	};
	arsort($as); arsort($bs);
	if ( count($bs) <= 15 ) {
		$out = "<div style='overflow-x:auto'><table class='lx-tbl' style='width:auto'><tr><th>" . lx_h($fa) . " \\ " . lx_h($fb) . "</th>";
		foreach ( $bs as $b => $x ) $out .= "<th>" . lx_h($show($fb, $b)) . "</th>";
		$out .= "</tr>";
		foreach ( $as as $a => $x ) {
			$out .= "<tr><td>" . lx_h($show($fa, $a)) . "</td>";
			foreach ( $bs as $b => $y ) $out .= "<td class='num'>" . (isset($counts[$a][$b]) ? $cell((string)$a, (string)$b, number_format($counts[$a][$b])) : "") . "</td>";
			$out .= "</tr>";
		};
		$out .= "</table></div>";
	} else {
		$out = "<table class='lx-tbl' style='width:auto'><tr><th>" . lx_h($fa) . "</th><th>" . lx_h($fb) . "</th><th>{%entries}</th></tr>";
		foreach ( $res['rows'] as $r ) $out .= "<tr><td>" . lx_h($show($fa, $r[0])) . "</td><td>" . lx_h($show($fb, $r[1])) . "</td><td class='num'>" . $cell((string)$r[0], (string)$r[1], number_format($r[2])) . "</td></tr>";
		$out .= "</table>";
	};
	if ( count($res['rows']) >= 500 ) $out .= "<p class='lx-hint'>{%Only the 500 most frequent pairs are listed.}</p>";
	return $out . "<p>{%total entries}: <b>" . number_format($res['total']) . "</b></p>"
		. "<p class='lx-hint'>{%The numbers need not add up to the total: an entry without one of the values is not in the table, and one with several is in each of them.}</p>";
}
