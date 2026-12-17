<?php
// lex (DRAFT): shared code of the lexicon pages lexsearch.php and lexentry.php. Defines functions only.
// Stores are SQLite files built by proto/lexstore.py; queries run in proto/lexq.py, called without a shell.
// Settings: <lexicons python="/opt/homebrew/bin/python3" lexq="/path/proto/lexq.py" login=""> with the lexicons
// as <item> children (see lx_stores). Without python/lexq, the lexq.py next to these pages (as installed) or proto/lexq.py of the repository is used.

function lx_h ( $s ) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function lx_home () { return dirname(__DIR__); }     # the repository folder (these files are in its teitok_modules/)
// the query program: settings first; else lexq.py next to these modules (as installed), else proto/lexq.py of the repository
function lx_python () {
	if ( getset('lexicons/python') ) return getset('lexicons/python');
	foreach ( array('/opt/homebrew/bin/python3', '/usr/local/bin/python3', '/usr/bin/python3') as $p ) if ( is_executable($p) ) return $p;
	return 'python3';
}
function lx_lexq () {
	if ( getset('lexicons/lexq') ) return getset('lexicons/lexq');
	return is_file(__DIR__ . '/lexq.py') ? __DIR__ . '/lexq.py' : lx_home() . "/proto/lexq.py";
}

// the export program (proto/lexexport.py), next to lexq.py wherever that is
function lx_lexexport () { return dirname(lx_lexq()) . '/lexexport.py'; }
// what the author allows to be exported, for a resource: the resource's own settings, else its collection's, else the store's
// (lexadmin: Export). Nothing is exported until the author allows it.
// is format $fmt, judged $verdict, offered under settings $set? A format the author has ticked is offered when it fits at all
// (yes or partly); with nothing ticked only those that fit completely (yes) are
function lx_export_offers ( $set, $fmt, $verdict ) {
	if ( in_array($fmt, $set['formats'], true) ) return in_array($verdict, array('yes', 'partly'), true);
	return in_array('@yes', $set['formats'], true) && $verdict === 'yes';
}
function lx_export_settings ( $store, $resname, $info = array() ) {
	$d = lx_display($store);
	$cid = (string)($info['collection']['id'] ?? $info['parent'] ?? '');
	// resource, then collection, then store: a level that is set decides allow; what it leaves out (uri_base, formats) comes from
	// the next level out, so {"allow": false} alone is enough to switch one dictionary off
	$levels = array($d['resources'][$resname]['export'] ?? null, $cid !== '' ? ($d['collections'][$cid]['export'] ?? null) : null, $d['export'] ?? null);
	$out = array('allow' => false, 'uri_base' => '', 'formats' => array()); $set = false; $excluded = false;
	foreach ( $levels as $e ) {
		if ( !is_array($e) ) continue;
		foreach ( (array)($e['exclude'] ?? array()) as $g ) if ( is_string($g) && fnmatch($g, $resname) ) $excluded = true;   // "exclude": ["uder-1.1/*Etym*"]
		if ( !$set ) { $out['allow'] = !empty($e['allow']); $set = true; };
		if ( $out['uri_base'] === '' && trim((string)($e['uri_base'] ?? '')) !== '' ) $out['uri_base'] = trim((string)$e['uri_base']);
		if ( !$out['formats'] && !empty($e['formats']) ) $out['formats'] = array_values(array_filter((array)$e['formats'], 'is_string'));
	};
	if ( $excluded ) $out['allow'] = false;
	if ( !$out['formats'] ) $out['formats'] = array('@yes');   // nothing chosen: the formats that fit completely
	return $out;
}

// the pages' URLs; entry links in the article view go to lexentry
function lx_url ( $params, $action = 'lexsearch' ) { return "index.php?action=$action&" . http_build_query($params); }
function lx_entry_url ( $skey, $uid, $back = array() ) { return lx_url(array_merge(array('store' => $skey, 'uid' => $uid), $back), 'lexentry'); }
$GLOBALS['lxv_entry_url'] = function ( $skey, $uid ) { return lx_entry_url($skey, $uid); };

// The lexicons a project can search. They live where TEITOK keeps everything else, per layer:
//   project   ./Lexicons/*.db, plus those declared in its own Resources/settings.xml
//   group     declared in the group project's settings (TT_GROUP), files in its Lexicons/
//   site      declared in the site's shared project (TT_SHARED), files in its Lexicons/: searchable everywhere
// A declaration: <lexicons><item key="vallex" path="vallex.db" title="VALLEX 4.5" raw="admin"/></lexicons>; a relative
// path is in that layer's Lexicons/ folder. The most specific layer wins on equal keys. Shared folders
// contribute only what they declare, so a shared Lexicons/ can hold stores that are not offered everywhere.
// raw: who sees an entry's source record, its technical view and its lexjsonl record: admin (the default),
// users (anyone logged in) or public. The licence of a resource may allow search but not redistribution.
function lx_layer_decl ( $dir ) {
	$f = "$dir/Resources/settings.xml";
	if ( !is_file($f) ) return array();
	$x = @simplexml_load_file($f);
	$flat = $x ? xmlflatten($x) : array();
	return is_array($flat['lexicons'] ?? null) ? $flat['lexicons'] : array();
}
function lx_stores () {
	global $groupfolder, $sitefolder;
	$layers = array('project' => '.');
	if ( $groupfolder ) $layers['group'] = $groupfolder;
	if ( $sitefolder && realpath($sitefolder) != realpath('.') ) $layers['site'] = $sitefolder;
	$out = array();
	foreach ( $layers as $layer => $dir ) {
		foreach ( lx_layer_decl($dir) as $k => $s ) {
			if ( !is_array($s) || empty($s['path']) || isset($out[$s['key'] ?? $k]) ) continue;
			$path = $s['path'][0] == '/' ? $s['path'] : "$dir/Lexicons/" . $s['path'];
			if ( !is_file($path) ) continue;
			// what the project says about each resource in the store: <resource id="…" short_name="…" show="…"/> (over the display file)
			$over = array(); foreach ( $s as $v ) if ( is_array($v) && !empty($v['id']) ) $over[$v['id']] = $v;
			$out[$s['key'] ?? $k] = array('path' => $path, 'title' => $s['title'] ?? ($s['key'] ?? $k), 'layer' => $layer, 'raw' => $s['raw'] ?? 'admin', 'resources' => $over);
		};
		if ( $layer == 'project' ) foreach ( glob("$dir/Lexicons/*.db") ?: array() as $path ) {
			$key = basename($path, '.db');
			$known = false; foreach ( $out as $s ) if ( realpath($s['path']) == realpath($path) ) $known = true;
			if ( !$known && !isset($out[$key]) ) $out[$key] = array('path' => $path, 'title' => $key, 'layer' => $layer, 'raw' => 'admin', 'resources' => array());
		};
	};
	return $out;
}
// ── how a resource is named and described (LEXJSONL-SPEC §2.1) ──
// The code of a resource (its id) is for the store and for administrators; people see its name. The header gives what
// the resource says about itself; the project's settings can override any of it per resource:
//   <item key="vallex" path="vallex.db"><resource id="vallex-4.5/verbs" short_name="VALLEX 4.5" show="title authors url"/></item>
// Shown under an entry is what `show` names (by default only the name); nothing else is added, no remarks of ours.
// The display file next to a store (STORE.db.display.json, edited in lexadmin): what the people responsible for the
// dictionaries say, over the headers: {"resources": {ID: {metadata…, "fields": {…}}}, "collections": {ID: {metadata…}},
// "fields": {FIELD: {"label", "hide"}}}
function lx_display_path ( $store ) { return $store['path'] . '.display.json'; }
function lx_display ( $store ) {
	static $cache = array();
	$f = lx_display_path($store);
	if ( !isset($cache[$f]) ) { $d = is_file($f) ? json_decode(file_get_contents($f), true) : null; $cache[$f] = is_array($d) ? $d : array(); };
	return $cache[$f];
}
// how the fields of a resource are shown: the store's settings, with the resource's own over them
function lx_fields ( $store, $resid ) {
	$d = lx_display($store);
	$f = (array)($d['fields'] ?? array());
	foreach ( (array)($d['resources'][$resid]['fields'] ?? array()) as $k => $v ) $f[$k] = array_merge((array)($f[$k] ?? array()), (array)$v);
	return $f;
}
function lx_resinfo ( $store, $st ) {
	$out = array();
	$disp = lx_display($store);
	foreach ( ($st['resources'] ?? array()) as $r ) {
		$i = $r['info'] ?? array();
		foreach ( (array)($disp['resources'][$r['name']] ?? array()) as $k => $v ) if ( $k != 'fields' && $v !== '' && $v !== array() ) $i[$k] = $v;
		foreach ( (array)($store['resources'][$r['name']] ?? array()) as $k => $v ) if ( $k != 'id' ) $i[$k] = $v;
		// in the settings, lists are written as text: names separated by ";", show and langs by spaces or commas
		foreach ( array('authors', 'editors') as $k ) if ( isset($i[$k]) && is_string($i[$k]) ) $i[$k] = preg_split('/\s*;\s*/', trim($i[$k]));
		foreach ( array('show', 'langs') as $k ) if ( isset($i[$k]) && is_string($i[$k]) ) $i[$k] = preg_split('/[\s,]+/', trim($i[$k]));
		// the collection it is a part of: its description from the header, with the display file over it
		$cid = (string)($i['collection']['id'] ?? $i['parent'] ?? '');
		if ( $cid !== '' ) {
			$c = (array)($i['collection'] ?? array()); $c['id'] = $cid;
			foreach ( (array)($disp['collections'][$cid] ?? array()) as $k => $v ) if ( $v !== '' && $v !== array() ) $c[$k] = $v;
			$i['collection'] = $c;
		};
		$i['entries'] = $r['entries'] ?? 0;
		if ( !empty($r['props']) ) $i['props'] = $r['props'];   // resource-level fields (a language's family, coordinates): not part of the description
		$out[$r['name']] = $i;
	};
	return $out;
}
// the dictionaries of a store as they are listed: a collection once, with its parts; a resource on its own as itself.
// Returns ID => array('info' => …, 'parts' => array(ID, …)) (parts empty for a resource on its own)
function lx_toplevel ( $infos ) {
	$out = array();
	foreach ( $infos as $id => $i ) {
		$cid = (string)($i['collection']['id'] ?? '');
		if ( $cid === '' ) { $out[$id] = array('info' => $i, 'parts' => array()); continue; };
		if ( !isset($out[$cid]) ) $out[$cid] = array('info' => $i['collection'] + array('entries' => 0, 'langs' => array()), 'parts' => array());
		$out[$cid]['parts'][] = $id;
		$out[$cid]['info']['entries'] += $i['entries'];
		foreach ( (array)($i['langs'] ?? array()) as $l ) if ( !in_array($l, $out[$cid]['info']['langs'], true) ) $out[$cid]['info']['langs'][] = $l;
	};
	return $out;
}
// Example queries, written by the people who know the dictionaries: Resources/lex-example.txt in the project (and
// lex-example.generated.txt after it), then in the group's and shared project's Resources/. The format is
// flexicorp's (cql-example.txt; a small copy of its reader, so the two stay independent):
//   # Title of the example
//   ## note: what it finds and how
//   ## lexicon: vallex            (optional: only for these lexicons, by their key; comma-separated)
//   the query (one or more lines)
//   (a blank line ends an example)
// Returns [ ['title', 'query', 'note'], … ] for lexicon KEY.
function lx_examples ( $skey ) {
	global $groupfolder, $sitefolder;
	$out = array(); $seen = array();
	foreach ( array('.', $groupfolder ?: '', $sitefolder ?: '') as $dir ) {
		if ( $dir === '' ) continue;
		foreach ( array('lex-example.txt', 'lex-example.generated.txt') as $name ) {
			$f = rtrim($dir, '/') . "/Resources/$name";
			if ( !is_file($f) || !is_readable($f) ) continue;
			$title = ''; $note = ''; $only = array(); $lines = array(); $ql = 'lql';
			$flush = function () use ( &$out, &$seen, &$title, &$note, &$only, &$lines, &$ql, $skey ) {
				$q = trim(implode("\n", $lines));
				if ( $title !== '' && $q !== '' && !isset($seen["$ql:$q"]) && ( !$only || in_array($skey, $only, true) ) ) { $out[] = array($title, $q, $note, $ql); $seen["$ql:$q"] = 1; }
				$title = ''; $note = ''; $only = array(); $lines = array(); $ql = 'lql';
			};
			foreach ( preg_split('/\r\n|\r|\n/', (string)file_get_contents($f)) as $line ) {
				if ( trim($line) === '' ) { $flush(); continue; }
				if ( substr($line, 0, 2) === '##' ) {
					if ( preg_match('/^##\s*note:\s*(.+?)\s*$/', $line, $m) ) $note = $m[1];
					if ( preg_match('/^##\s*lexicon:\s*(.+?)\s*$/', $line, $m) ) $only = preg_split('/\s*,\s*/', $m[1]);
					if ( preg_match('/^##\s*language:\s*(lql|lexcql|dcql)\s*$/i', $line, $m) ) $ql = strtolower($m[1]);    // the query language (lexq --ql)
					continue;
				};
				if ( $line[0] === '#' ) { $flush(); $title = trim(substr($line, 1)); continue; }
				$lines[] = $line;
			};
			$flush();
		};
	};
	return $out;
}

// View modules: a dictionary can be shown in a view of its own, built from its source record (`view` in its
// display settings, chosen in lexadmin). A module is a file lexview-NAME.inc.php that registers itself:
// $GLOBALS['lx_views']['NAME'] = array('label' => '…', 'short' => '…', 'render' => function ($e, $native, $skey)
// { return html, or null when it cannot read the record });
// Modules are particular to a dictionary, so they are not installed with these pages: a project puts the ones it
// needs in its own Sources/ (the repository keeps them in views/). They are found, as TEITOK finds pages, in the
// project's Sources/, then the group's and the shared project's, then next to this file; a module in several of
// these is loaded once, from the first.
function lx_views () {
	static $done = false;
	global $groupfolder, $sitefolder;
	if ( !$done ) {
		$done = true;
		$GLOBALS['lx_views'] = $GLOBALS['lx_views'] ?? array();
		$seen = array();
		foreach ( array('Sources', $groupfolder ? "$groupfolder/Sources" : '', $sitefolder ? "$sitefolder/Sources" : '', __DIR__) as $dir ) {
			if ( $dir === '' || !is_dir($dir) ) continue;
			foreach ( glob("$dir/lexview-*.inc.php") ?: array() as $f ) {
				if ( isset($seen[basename($f)]) ) continue;
				$seen[basename($f)] = 1;
				require_once $f;
			};
		};
	};
	return $GLOBALS['lx_views'];
}

// the name of a resource: its short name, else its title, else the last part of its code
function lx_resname ( $info, $id = '' ) {
	if ( !empty($info['short_name']) ) return (string)$info['short_name'];
	// a part of a collection: "VALLEX 4.5: verbs"
	if ( !empty($info['part']) && !empty($info['collection']) ) return lx_resname($info['collection'], $info['collection']['id'] ?? '') . ": " . $info['part'];
	if ( !empty($info['title']) ) return trim(html_entity_decode(strip_tags((string)$info['title']), ENT_QUOTES, 'UTF-8'));
	return preg_replace('#^.*/#', '', $id);
}
// a text from a resource header that may carry inline markup (XDXF titles: <i>COA</i>): escaped, with <i> <b> <em> kept
function lx_rich ( $s ) {
	$h = lx_h((string)$s);
	return preg_replace('#&lt;(/?)(i|b|em)&gt;#i', '<$1$2>', $h);
}
// names of resources for a list where they stand side by side: with the language when the store has several
function lx_resnames ( $infos ) {
	$langs = array(); $colls = array();
	foreach ( $infos as $i ) { $langs[implode(',', (array)($i['langs'] ?? array()))] = 1; $colls[(string)($i['collection']['id'] ?? '')] = 1; };
	$onecoll = count($colls) == 1 && array_key_first($colls) !== '';    // all parts of one collection: the part says enough
	$out = array();
	foreach ( $infos as $id => $i ) {
		$n = ( $onecoll && !empty($i['part']) && empty($i['short_name']) ) ? (string)$i['part'] : lx_resname($i, $id);
		if ( count($langs) > 1 && !empty($i['langs']) ) $n .= " (" . implode(', ', array_map('lx_langname', (array)$i['langs'])) . ")";
		$out[$id] = $n;
	};
	return $out;
}
// a language code as a name (Czech for cs or ces), through intl when the server has it
function lx_langname ( $code ) {
	$code = (string)$code; if ( $code === '' ) return '';
	if ( class_exists('Locale') ) { $n = Locale::getDisplayLanguage($code, 'en'); if ( $n && $n !== $code ) return $n; };
	// codes ICU has no name for (macrolanguages in our stores)
	$more = array('hbs' => 'Serbo-Croatian');
	return $more[$code] ?? $code;
}
// a link pattern a lexicon declares (entry_url, query_url): {name} becomes the URL-encoded value of VARS[name];
// a name it has no value for becomes empty. Nothing about any particular resource lives in the tool.
function lx_pattern ( $pat, $vars ) {
	return preg_replace_callback('/\{(\w+)\}/', function ( $m ) use ( $vars ) { return rawurlencode((string)($vars[$m[1]] ?? '')); }, (string)$pat);
}
// links to the same search on the resources' own sites: the infos' query_url patterns with {q} (the query) and {ql} (its language), no repeats
function lx_query_links ( $infos, $q, $ql ) {
	$out = array();
	foreach ( $infos as $id => $i ) {
		if ( empty($i['query_url']) ) continue;
		$href = lx_pattern($i['query_url'], array('q' => $q, 'ql' => $ql));
		$out[$href] = "<a class='lx-tab' href='" . lx_h($href) . "' rel='noopener'>" . lx_h($i['url_label'] ?? lx_resname($i, $id)) . " ↗</a>";
	};
	return count($out) > 5 ? array() : array_values($out);
}
// the line under an entry: the name, and what `show` asks for, in that order
// (the name links to the dictionary's page in the Lexicons tab)
function lx_resline ( $info, $id, $skey = '', $lemma = '', $vars = array() ) {
	$name = lx_h(lx_resname($info, $id));
	if ( $skey !== '' ) $name = "<a href='" . lx_h(lx_url(array('store' => $skey, 'tab' => 'lexicons', 'res' => $id))) . "'>$name</a>";
	$parts = array();
	foreach ( (array)($info['show'] ?? array('name')) as $f ) {
		if ( $f == 'name' ) { $parts[] = $name; continue; };
		$v = $info[$f] ?? null;
		if ( $v === null || $v === '' || $v === array() ) continue;
		if ( $f == 'url' ) {
			// entry_url (the lexicon's own pattern): this entry on the resource's site, rather than the whole edition
			// {name}: the entry's own values first, then the resource's (glottocode, lang, …), so `{glottocode}-{pattern}` can be built
			$rp = array_map(function ( $x ) { return is_array($x) ? (string)reset($x) : (string)$x; }, (array)($info['props'] ?? array()));
			$href = ( $lemma !== '' && !empty($info['entry_url']) ) ? lx_pattern($info['entry_url'], array('lemma' => str_replace(' ', '_', $lemma)) + $vars + $rp) : $v;
			$parts[] = "<a href='" . lx_h($href) . "' rel='noopener'>" . lx_h($info['url_label'] ?? '{%source}') . "</a>"; continue;
		};
		if ( $f == 'title' ) { $parts[] = lx_rich($v); continue; };
		if ( $f == 'contributors' ) continue;
		$parts[] = lx_h(is_array($v) ? implode('; ', $v) : $v);
	};
	if ( !$parts ) $parts[] = $name;
	return implode(' · ', $parts);
}

// may the current visitor see the raw parts of this store's entries (source record, technical view, record)?
function lx_can_raw ( $store ) {
	global $user, $username;
	$who = $store['raw'] ?? 'admin';
	if ( $who == 'public' ) return true;
	if ( $who == 'users' ) return !empty($username);
	return ($user['permissions'] ?? '') == 'admin';
}
// the store key from the request, or the first store
function lx_store_key ( $stores ) {
	$k = $_GET['store'] ?? '';
	return isset($stores[$k]) ? $k : (array_key_first($stores) ?? '');
}

// run lexq.py with ARGS (after the store path); returns the decoded JSON, or array('error' => …)
function lx_run ( $store, $args, $timeout = 120, $script = '' ) {
	@set_time_limit($timeout + 30);   // PHP's own limit (often 30 s) must not stop the page before our own timeout does
	$cmd =array_merge(array(lx_python(), '-I', '-B', $script !== '' ? $script : lx_lexq(), $store), $args);
	$proc = @proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if ( !is_resource($proc) ) return array('error' => 'the query program could not be started');
	stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
	$out = ''; $err = ''; $t0 = microtime(true);
	while ( true ) {
		$out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
		$st = proc_get_status($proc);
		if ( !$st['running'] ) break;
		if ( microtime(true) - $t0 > $timeout ) { proc_terminate($proc); return array('error' => "the query took longer than $timeout seconds and was stopped"); };
		usleep(20000);
	};
	$out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
	$j = json_decode($out, true);
	if ( !is_array($j) ) return array('error' => 'no answer from the query program' . ($err !== '' ? ': ' . trim(substr($err, -600)) : ''));
	$j['_ms'] = round((microtime(true) - $t0) * 1000);
	return $j;
}

// what a store holds (resources, fields), cached per store file version
function lx_stats ( $spath ) {
	$cache = "tmp/lex-stats3-" . md5($spath . @filemtime($spath)) . ".json";   // 3: with resource props
	$st = is_file($cache) ? json_decode(file_get_contents($cache), true) : null;
	if ( !$st ) { $st = lx_run($spath, array('--stats')); if ( !isset($st['error']) && is_dir('tmp') ) @file_put_contents($cache, json_encode($st)); };
	return $st;
}

// what a query builder needs (kinds, fields, values), cached per store file version
// the hover hint script of flexitools core (FX.tip, flexitools-ui-tip.js) as a <script> tag, when this install has it (project, shared or any layer's Scripts/)
function lx_fx_tip_script () {
	global $sharedfolder, $ttlayers;
	$dirs = array('.');
	foreach ( (array)($ttlayers ?: array('shared' => $sharedfolder)) as $l => $d ) if ( $d && $l != 'common' ) $dirs[] = $d;
	foreach ( $dirs as $d ) if ( is_file("$d/Scripts/flexitools-ui-tip.js") ) return "<script src='" . htmlspecialchars(getjsurl('flexitools-ui-tip'), ENT_QUOTES) . "'></script>";
	return '';
}
function lx_schema_cache ( $spath ) { return "tmp/lex-schema-" . md5($spath . @filemtime($spath)) . ".json"; }
// the schema if it is at hand (cached here, or the file lexstore.py wrote next to the store, if that is current): nothing is run
function lx_schema_cached ( $spath ) {
	$c = lx_schema_cache($spath);
	if ( is_file($c) ) { $j = json_decode(file_get_contents($c), true); if ( is_array($j) ) return $j; };
	$rp = realpath($spath);
	$side = $rp !== false ? $rp . '.schema.json' : '';
	if ( $side !== '' && is_file($side) && filesize($side) > 2 && filemtime($side) >= filemtime($spath) ) { $j = json_decode(file_get_contents($side), true); if ( is_array($j) ) return $j; };
	return null;
}
function lx_schema ( $spath ) {
	$sc = lx_schema_cached($spath);
	if ( !$sc ) { $sc = lx_run($spath, array('--schema'), 600); if ( !isset($sc['error']) && is_dir('tmp') ) @file_put_contents(lx_schema_cache($spath), json_encode($sc)); };
	return $sc;
}

// the page frame, in the look of flexicorp: a toolbar (title, store, tabs) above panels
function lx_css () {
	return "<style>
.lx-shell{font-family:system-ui,-apple-system,'Segoe UI',sans-serif;font-size:14.5px;border:1px solid #e1e4e8;border-radius:4px}
.lx-toolbar{display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.5rem .75rem;border-bottom:1px solid #ddd;background:#f8f9fa;flex-wrap:wrap}
.lx-toolbar-left,.lx-tabs{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap}
.lx-title{font-weight:600}
.lx-meta{font-size:.85rem;color:#666}
.lx-tab{border:1px solid #d7dce1;background:#fff;border-radius:4px;padding:.35rem .75rem;color:#000;text-decoration:none;font-size:13px}
.lx-tab:hover{border-color:#8ab4f8}
.lx-tab.on{background:#e9f2ff;border-color:#8ab4f8;font-weight:600}
.lx-toolbar select{font:inherit;padding:2px 4px}
.lx-content{display:flex;flex-direction:column;gap:.75rem;padding:.75rem}
.lx-panel{border:1px solid #e1e4e8;border-radius:4px;padding:.75rem;background:#fff}
.lx-panel-title-row{display:flex;align-items:baseline;justify-content:space-between;gap:.75rem;margin-bottom:.5rem;flex-wrap:wrap}
.lx-panel-title{margin:0;font-size:1rem;font-weight:600;color:#900}
.lx-panel textarea{width:100%;box-sizing:border-box;font-family:monospace;font-size:14px;padding:6px;border:1px solid #bbb;border-radius:3px}
.lx-row{display:flex;gap:.75rem;align-items:center;margin:.5rem 0;flex-wrap:wrap}
.lx-btn{border:1px solid #1a73e8;background:#1a73e8;color:#fff;border-radius:4px;padding:.35rem .9rem;font:inherit;cursor:pointer}
.lx-btn:hover{background:#1765cc}
.lx-hint{color:#666;font-size:12px}
.lx-hint code{background:#f1f3f4;border-radius:3px;padding:0 3px}
.lx-chips{display:flex;flex-wrap:wrap;gap:4px 6px;margin-top:4px}
.lx-chip{font-family:monospace;font-size:12px;border:1px solid #d7dce1;border-radius:12px;padding:1px 8px;text-decoration:none;color:#1a4d8f;background:#fff}
.lx-chip:hover{background:#e9f2ff}
.lx-err{background:#fde8e8;border:1px solid #e0a0a0;padding:6px 10px;border-radius:4px}
.lx-tbl{border-collapse:collapse;width:100%;font-size:14px}
.lx-tbl th{font-weight:600;text-align:left;border-bottom:2px solid #e1e4e8;padding:4px 10px;background:#fafbfc}
.lx-tbl td{border-bottom:1px solid #eee;padding:4px 10px;vertical-align:top}
.lx-tbl tr:hover td{background:#f6f9fe}
.lx-tbl td.mono{font-family:monospace;color:#555}
.lx-tbl td.num{text-align:right;font-variant-numeric:tabular-nums}
.lx-tbl td.id{font-family:monospace;font-size:11px;color:#999}
.lx-res{margin:0 0 14px;padding:0 0 10px;border-bottom:1px solid #eee}.lx-res h3{margin:6px 0 2px;font-size:16px}
.lx-meta{border-collapse:collapse;font-size:14px}.lx-meta th{text-align:left;font-weight:normal;color:#777;background:none;border:0;padding:3px 16px 3px 0;vertical-align:top;white-space:nowrap}.lx-meta td{padding:3px 0;vertical-align:top}.lx-code{font-family:monospace;font-size:12px;color:#999}
.lx-ok{padding:6px 10px;background:#e6f4ea;border:1px solid #b7dfc3;border-radius:4px;margin:6px 0}
.lx-form input[type=text],.lx-form textarea{width:100%;box-sizing:border-box;font:inherit;padding:3px 5px}.lx-meta.lx-form td{min-width:24em;max-width:40em}
.lx-parts{font-size:12px;color:#555;margin-top:3px}.lx-parts summary{cursor:pointer}.lx-list td{vertical-align:top}
.lx-examples{margin:8px 0 2px;font-size:13px}.lx-examples summary{cursor:pointer;color:#555}.lx-examples ul{margin:6px 0 0;padding-left:18px}
.lx-examples li{margin:0 0 6px}.lx-examples code{font-size:12px;color:#555;background:#f6f8fa;padding:0 4px;border-radius:3px}.lx-exnote{color:#666;font-size:12px}
.lx-pager{display:flex;gap:.5rem;margin-top:.5rem;align-items:center}
.lx-letters{display:flex;flex-wrap:wrap;gap:2px;margin:0 0 8px}.lx-letters a{min-width:1.6em;text-align:center;padding:2px 4px;border:1px solid #ddd;border-radius:3px;text-decoration:none}
.lx-letters.long{max-height:5.6em;overflow-y:auto;padding:2px;border:1px solid #eee;border-radius:3px}.lx-letters a:hover{background:#e8f0fe}.lx-letters a.on{background:#1a73e8;color:#fff;border-color:#1a73e8}.lx-tbl tr.lx-mark td{background:#fff6d6}
.lx-nav{display:flex;justify-content:space-between;gap:1rem;margin:0 0 .5rem;font-size:.95em}
.lx-fields a{font-family:monospace;font-size:12px;margin-right:8px}
/* query builder */
/* the query builder: a pop-up over the page (a click beside it or Escape closes it) */
.lxb{position:fixed;inset:0;background:rgba(20,30,40,.28);z-index:1000;display:flex;align-items:flex-start;justify-content:center;padding:4vh 12px}
.lxb[hidden]{display:none}
.lxb-dialog{background:#fff;border-radius:6px;box-shadow:0 8px 30px rgba(0,0,0,.25);width:min(920px,100%);max-height:90vh;display:flex;flex-direction:column}
.lxb-bar{display:flex;gap:8px;align-items:center;padding:8px 12px;border-bottom:1px solid #e1e4e8;background:#fafbfc;border-radius:6px 6px 0 0}
.lxb-live{flex:1;font-size:12px;color:#333;white-space:pre-wrap;word-break:break-word;max-height:4.5em;overflow:auto}
.lxb-panel{overflow:auto;padding:8px 12px}
.lxb-kdesc{font-size:12px;color:#777;margin:0 0 4px}
.lxb-label.has-desc{text-decoration:underline dotted #aab;cursor:help}
.lxb .lxb-again{font-size:11px;padding:0 6px;color:#567}
.lxb .lxb-bar .lx-btn{background:#1a73e8;color:#fff;border-color:#1a73e8;font-size:13px;padding:3px 12px}
.lxb-group{border-left:3px solid #8ab4f8;padding:2px 0 2px 8px;margin:4px 0}
.lxb-group.root{border-left:0;padding-left:0}
.lxb-group .lxb-group .lxb-group{border-color:#c6a0e8}
.lxb-head,.lxb-row,.lxb-add{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:3px 0}
.lxb-title{font-weight:600}
.lxb-lexicons{border-left:0;padding-left:0;margin-bottom:8px;padding-bottom:6px;border-bottom:1px solid #e3e6ea}
.lxb-lexlist{display:flex;flex-wrap:wrap;gap:2px 14px;max-height:7.5em;overflow:auto;margin:2px 0}
.lxb-lex{display:inline-flex;gap:4px;align-items:center;font-size:13px;white-space:nowrap}.lxb-lex small{color:#777}
.lxb-lexhint{font-size:12px;color:#777}
.lxb-body{margin-left:10px}
.lxb select,.lxb input{font:inherit;font-size:13px;padding:2px 4px;max-width:100%}
.lxb input[type=text]{width:14em}
.lxb button{font:inherit;font-size:12px;border:1px solid #d7dce1;background:#fff;border-radius:4px;padding:1px 8px;cursor:pointer}
.lxb button:hover{border-color:#8ab4f8}
.lxb .lxb-x{border:0;color:#999;font-size:16px;padding:0 4px}
.lxb-count{margin-top:6px;border-top:1px solid #e1e4e8;padding-top:6px}
.lxb-label{display:inline-block;min-width:9em;font-size:13px;color:#444}
.lxb .lxb-fold{border:0;background:none;padding:0 2px;color:#567;font-size:12px}
.lxb-group.folded .lxb-head{margin:2px 0}.lxb-sum{font-size:12px;color:#555;background:#f1f3f5;padding:1px 6px;border-radius:3px}
.lxb-note{font-size:12px;color:#8a5a00;background:#fff8e1;border:1px solid #f0d99a;border-radius:3px;padding:3px 6px;margin:0 0 6px}
.lx-tab.on{background:#e9f2ff;border-color:#8ab4f8;font-weight:600}
.lx-help dt{font-family:monospace;margin-top:6px}.lx-help dd{margin:0 0 0 1.5em;color:#444}
/* technical view (all units and values) */
.lx-note{color:#666;font-size:12px}
.lx-unit{border-left:3px solid #ccd;margin:4px 0 4px 6px;padding:2px 0 2px 10px}
.lx-unit.k-sense{border-color:#7a9}.lx-unit.k-form{border-color:#99c}.lx-unit.k-component{border-color:#c96}
.lx-unit.k-example,.lx-unit.k-translation{border-color:#c9c}.lx-unit.k-slot{border-color:#cc6}
.lx-kind{font-weight:bold;font-size:12px;text-transform:uppercase;color:#456}
.lx-id{font-family:monospace;font-size:11px;color:#999;margin-left:6px}
.lx-p{display:inline-block;background:#eef2f7;border-radius:3px;padding:0 5px;margin:1px 3px 1px 0;font-size:13px}
.lx-p.x{background:#f4f4f4;color:#888}.lx-p b{font-weight:normal;color:#567}
.lx-text{margin:2px 0;font-size:14px}.lx-text i{color:#888;font-size:12px}
pre.lx-native{background:#f8f8f8;border:1px solid #ddd;padding:6px;font-size:12px;white-space:pre-wrap;max-height:300px;overflow:auto}
</style>";
}
// toolbar: TITLE, the store choice (kept on the same page), and TABS as label => url (the current one: $on)
function lx_toolbar ( $title, $stores, $skey, $tabs, $on, $keep = array() ) {
	$o = "<div class='lx-toolbar'><div class='lx-toolbar-left'><span class='lx-title'>" . lx_h($title) . "</span>";
	if ( count($stores) > 1 ) {
		$o .= "<form method='get' action='index.php' style='margin:0'>";
		foreach ( $keep as $k => $v ) $o .= "<input type='hidden' name='" . lx_h($k) . "' value='" . lx_h($v) . "'>";
		$o .= "<select name='store' onchange='this.form.submit()' aria-label='{%Lexicon}'>";
		foreach ( $stores as $k => $s ) $o .= "<option value='" . lx_h($k) . "'" . ($k == $skey ? " selected" : "") . ">" . lx_h($s['title']) . "</option>";
		$o .= "</select></form>";
	} elseif ( $stores ) $o .= "<span class='lx-meta'>" . lx_h($stores[$skey]['title']) . "</span>";
	$o .= "</div><div class='lx-tabs'>";
	// labels through TEITOK's translation ({%…}; the text itself when the project has none); an arrow stays outside
	foreach ( $tabs as $label => $url ) $o .= "<a class='lx-tab" . ($label == $on ? " on" : "") . "' href='" . lx_h($url) . "'>"
		. preg_replace('/^(← )?(.+)$/u', '$1{%$2}', lx_h($label)) . "</a>";
	return $o . "</div></div>";
}

// technical view of an entry: every unit with all its values
function lx_morphs ( $units ) {
	$parts = array();
	foreach ( $units as $m ) {
		$p = $m['props'];
		$label = $p['position'] ?? ($p['function'] ?? ($p['x_type'] ?? ''));
		$parts[] = "<span style='font-family:monospace'>" . lx_h(is_array($p['morph'] ?? '?') ? implode('|', $p['morph']) : ($p['morph'] ?? '?'))
			. ($label !== '' ? "<sub style='color:#888'>" . lx_h(is_array($label) ? implode('|', $label) : $label) . "</sub>" : "") . "</span>";
	};
	return implode(" · ", $parts);
}
function lx_technical ( $u, $skey, $top = true ) {
	$o = "<div class='lx-unit k-" . lx_h($u['kind']) . "'>";
	if ( !$top ) $o .= "<span class='lx-kind'>" . lx_h($u['kind']) . (isset($u['n']) ? " " . lx_h($u['n']) : "") . "</span><span class='lx-id'>" . lx_h($u['id']) . "</span><br>";
	$props = $u['props']; ksort($props);
	foreach ( $props as $k => $v ) {
		$v = is_array($v) ? implode(' | ', $v) : $v;
		$o .= "<span class='lx-p" . (substr($k, 0, 2) == 'x_' ? " x" : "") . "'><b>" . lx_h($k) . "</b> " . lx_h($v === true ? 'true' : $v) . "</span>";
	};
	foreach ( $u['texts'] as $t ) $o .= "<div class='lx-text'><i>" . lx_h($t['type']) . ($t['lang'] ? " (" . lx_h($t['lang']) . ")" : "") . ":</i> " . lx_h($t['value']) . "</div>";
	foreach ( $u['links'] as $l ) {
		$tgt = $l['target'] ? "<a href='" . lx_h(lx_entry_url($skey, $l['target'])) . "'>" . lx_h($l['target_id']) . "</a>"
			: lx_h($l['label'] ?? '?') . " <span class='lx-note'>(not in this resource)</span>";
		$o .= "<div class='lx-text'>→ <i>" . lx_h($l['type']) . "</i> $tgt</div>";
	};
	$kids = $u['units']; $i = 0; $nk = count($kids);
	while ( $i < $nk ) {
		$run = array();
		while ( $i < $nk && $kids[$i]['kind'] == 'component' && !$kids[$i]['units'] ) $run[] = $kids[$i++];
		if ( $run ) { $o .= "<div class='lx-text'><span class='lx-kind'>morphs</span> " . lx_morphs($run) . "</div>"; continue; };
		$o .= lx_technical($kids[$i++], $skey, false);
	};
	return $o . "</div>";
}
?>
