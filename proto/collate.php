<?php
// collate.php: the order of a list of words in a language, and the letter each is filed under (ICU, through PHP's intl).
// Called by headwords.py at build time: the Python side stays standard-library only, and the order is the one PHP's
// Collator gives on the server, where the pages compare "Go to" words with the same Collator.
//   stdin:  {"lang": "cs", "words": ["…", …]}          (lang: a language code, 2 or 3 letters; "" = ICU root)
//   stdout: {"locale": "cs", "icu": "74.2", "rank": [n, …], "initial": ["Č", …]}   rank: the place of each word, 0-based
// The letter rules are a copy of pw_dict's (parallel-worlds pw_dict-lib.php: pwd_initial, pwd_script, pwd_scripts; a
// small copy on purpose, the repositories stay independent): the first letter as the language's alphabet counts letters
// (č is a letter of its own in Czech, é is an e in Dutch, ch after h in Czech is one letter), "#" for what does not start
// with a letter, "*" for a word in a script that is not one of the language's own.
// Where ICU knows the language's alphabet (its exemplar characters), that alphabet is the letter row: a word is filed
// under the last letter that sorts at or before it, so a Czech Wiktionary's Ł, Æ or Ø words get no letters of their own.
// Leading punctuation is left out for sorting and filing: "-able" stands next to "able".

ini_set('memory_limit', '-1');
if ( !class_exists('Collator') ) { fwrite(STDERR, "collate.php: PHP has no intl (Collator)\n"); exit(3); }
$in = json_decode(stream_get_contents(STDIN), true);
if ( !is_array($in) || ( !isset($in['words']) && !isset($in['jobs']) ) ) { fwrite(STDERR, "collate.php: expected {\"lang\":…,\"words\":[…]} or {\"jobs\":[…]}\n"); exit(2); }
// the word as it is sorted and filed: without leading punctuation (affixes, reconstructions), unless nothing is left
function lx_sortform ( $w ) {
	$t = preg_replace('/^[^\p{L}\p{N}]+/u', '', $w); return $t === '' || $t === null ? $w : $t;
}
function lx_upper ( $c, $lang ) {
	if ( in_array($lang, array('tur', 'aze', 'crh', 'tr', 'az'), true) ) $c = strtr($c, array('i' => 'İ', 'ı' => 'I'));
	$u = mb_strtoupper($c, 'UTF-8'); return mb_strlen($u, 'UTF-8') > mb_strlen($c, 'UTF-8') ? mb_substr($u, 0, 1, 'UTF-8') : $u;
}
function lx_initial ( $w, $lang, $prim ) {
	$c = mb_substr($w, 0, 1, 'UTF-8');
	if ( $c === '' || !preg_match('/^\p{L}$/u', $c) ) return '#';
	$cp = mb_ord($c, 'UTF-8'); if ( $cp >= 0x1200 && $cp <= 0x135F ) return mb_chr($cp & ~7, 'UTF-8');   // Ethiopic: the seven forms of a consonant are one letter
	$low = mb_strtolower($c, 'UTF-8'); $base = $low;
	$d = Normalizer::normalize($low, Normalizer::FORM_D);
	if ( $d !== false ) { $b = preg_replace('/\p{M}+/u', '', $d); if ( $b !== '' && preg_match('/^\p{L}/u', $b) ) $base = mb_substr($b, 0, 1, 'UTF-8'); }
	if ( $lang === '' ) return lx_upper($base, $lang);    // no language: accents folded onto the base letter
	$c2 = mb_substr($w, 1, 1, 'UTF-8');
	if ( $c2 !== '' && preg_match('/^\p{L}$/u', $c2) ) { $pair = $low . mb_strtolower($c2, 'UTF-8'); if ( $prim->compare($pair, $low . "\u{FFFF}") > 0 ) return lx_upper($c, $lang) . mb_strtolower($c2, 'UTF-8'); }   // a contraction: Czech ch sorts after h
	return lx_upper($prim->compare($low, $base) === 0 ? $base : $low, $lang);
}
function lx_script ( $w ) {
	$c = preg_match('/\p{L}/u', $w, $m) ? $m[0] : mb_substr($w, 0, 1, 'UTF-8');    // the first letter: "-ost" is Latin
	foreach ( array('Latin', 'Cyrillic', 'Greek', 'Arabic', 'Hebrew', 'Ethiopic', 'Devanagari', 'Bengali', 'Gurmukhi', 'Gujarati', 'Tamil', 'Telugu', 'Kannada', 'Malayalam', 'Sinhala', 'Thai', 'Lao', 'Khmer', 'Myanmar', 'Georgian', 'Armenian', 'Tibetan', 'Hangul', 'Hiragana', 'Katakana', 'Han') as $s )
		if ( preg_match('/^\p{' . $s . '}/u', $c) ) return $s;
	return 'Other';
}

// the language's alphabet from ICU (its exemplar characters): the letters a dictionary is filed under, in order,
// with letters the language sorts as one merged (Czech á is an a, č is its own letter, ch is one letter)
function lx_alphabet ( $lang, $prim ) {
	if ( $lang === '' || !class_exists('ResourceBundle') ) return null;
	$rb = @ResourceBundle::create($lang, NULL); $ex = $rb ? $rb['ExemplarCharacters'] : null;
	if ( !is_string($ex) || !preg_match('/^\[(.*)\]$/su', trim($ex), $m) ) return null;
	preg_match_all('/\{([^}]*)\}|(\X)/u', $m[1], $mm, PREG_SET_ORDER);
	$cand = array();
	foreach ( $mm as $x ) {
		$t = isset($x[1]) && $x[1] !== '' ? mb_strtolower($x[1], 'UTF-8') : mb_strtolower($x[2] ?? '', 'UTF-8');
		if ( $t === '' || !preg_match('/^\p{L}/u', $t) ) continue;
		if ( mb_strlen($t, 'UTF-8') > 1 ) {    // a sequence (Czech ch): a letter only where it sorts as one
			$f = mb_substr($t, 0, 1, 'UTF-8'); if ( $prim->compare($t, $f . "\u{FFFF}") <= 0 ) continue;
		};
		$cand[] = $t;
	};
	usort($cand, function ( $a, $b ) use ( $prim ) { return $prim->compare($a, $b); });
	$out = array();
	foreach ( $cand as $t ) if ( !$out || $prim->compare(end($out), $t) !== 0 ) $out[] = $t;
	if ( count($out) < 2 ) return null;
	$scripts = array(); foreach ( $out as $t ) $scripts[lx_script($t)] = 1;
	return array('letters' => $out, 'scripts' => $scripts);
}
// the letter a word is filed under: the last letter of the alphabet that sorts at or before it (so Ł is under L in
// Czech, and "-ost" under O, punctuation being ignored); "#" before the first letter, "*" for another script
function lx_filed ( $w, $alpha, $lang, $prim ) {
	if ( !preg_match('/\p{L}/u', $w) ) return '#';
	if ( !isset($alpha['scripts'][lx_script($w)]) ) return '*';
	$l = $alpha['letters']; $lo = 0; $hi = count($l) - 1; $at = -1;
	while ( $lo <= $hi ) { $mid = ($lo + $hi) >> 1; if ( $prim->compare($l[$mid], $w) <= 0 ) { $at = $mid; $lo = $mid + 1; } else $hi = $mid - 1; };
	if ( $at < 0 ) return '#';
	$t = $l[$at]; return lx_upper(mb_substr($t, 0, 1, 'UTF-8'), $lang) . mb_substr($t, 1, null, 'UTF-8');
}

function lx_collate_job ( $in ) {
	$lang = preg_replace('/[-_].*$/', '', (string)($in['lang'] ?? ''));
	$words = array_map('strval', $in['words']);

	$col = collator_create($lang !== '' ? $lang : 'root');
	$prim = collator_create($lang !== '' ? $lang : 'root'); $prim->setStrength(Collator::PRIMARY);

	// the order: ICU sort keys (tertiary), the word itself breaking ties so that the order is total
	// leading punctuation does not count ("-able" sorts as "able", "*kъnędzь" as "kъnędzь"); spaces inside do
	$keys = array();
	foreach ( $words as $i => $w ) $keys[$i] = $col->getSortKey(lx_sortform($w)) . "\x00" . $w;
	asort($keys, SORT_STRING);
	$rank = array(); $r = 0; foreach ( $keys as $i => $k ) $rank[$i] = $r++;
	unset($keys);

	// filed under the language's alphabet where ICU has it; else the first letter as before (pw_dict's rules)
	$alpha = lx_alphabet($lang, $prim);
	if ( $alpha ) return array('locale' => $col->getLocale(Locale::VALID_LOCALE), 'icu' => defined('INTL_ICU_VERSION') ? INTL_ICU_VERSION : '',
		'rank' => array_values(array_replace(array_fill(0, count($words), 0), $rank)),
		'initial' => array_map(function ( $w ) use ( $alpha, $lang, $prim ) { return lx_filed(lx_sortform($w), $alpha, $lang, $prim); }, $words));
	$initial = array(); $scripts = array(); $tot = 0;
	foreach ( $words as $i => $w ) {
		$initial[$i] = lx_initial(lx_sortform($w), $lang, $prim);
		if ( $initial[$i] !== '#' ) { $s = lx_script($w); $scripts[$s] = ($scripts[$s] ?? 0) + 1; $tot++; }
	}
	// the language's own scripts: those of at least a tenth of the words; a word in another one is filed under "*"
	$own = array(); foreach ( $scripts as $s => $n ) if ( $n >= 0.1 * max(1, $tot) ) $own[$s] = 1;
	if ( count($scripts) > 1 ) foreach ( $words as $i => $w ) if ( $initial[$i] !== '#' && !isset($own[lx_script($w)]) ) $initial[$i] = '*';

	return array('locale' => $col->getLocale(Locale::VALID_LOCALE), 'icu' => defined('INTL_ICU_VERSION') ? INTL_ICU_VERSION : '',
		'rank' => array_values(array_replace(array_fill(0, count($words), 0), $rank)), 'initial' => array_values($initial));

}

// one job, or several in one call (headwords.py: all resources of a store at once, instead of one PHP start each)
if ( isset($in['jobs']) ) print json_encode(array_map('lx_collate_job', $in['jobs']), JSON_UNESCAPED_UNICODE) . "\n";
else print json_encode(lx_collate_job($in), JSON_UNESCAPED_UNICODE) . "\n";
