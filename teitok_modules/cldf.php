<?php
/*
Sources/cldf.php -- generic CLDF browser/editor module for TEITOK
(c) 2026, written for the morpho-ufal integration

Drop this file (and cldflib.php next to it) into a project's Sources/
folder as Sources/cldf.php, and add an item to templates/settings.xml's
<menu><itemlist> to link to it, e.g.:

    <item key="cldf" display="CLDF Data"/>

which (per TEITOK's own menu.php convention) links to
index.php?action=cldf. Like every TEITOK action script, this file is
`include`d directly by common/Sources/main.php -- it runs in main.php's
variable scope (not a function/class), and is expected to build up
$maintext (a string of HTML) rather than `echo`/`print` or `return`
anything; main.php hands $maintext to Smarty afterwards. That's also why
this file, unlike cldflib.php, is *not* meant to be reusable outside
TEITOK: it's the thin routing/rendering glue, following the same
convention as e.g. Sources/stats.php or Sources/noteedit.php.

Sub-actions, via the standard TEITOK "?act=" parameter (see menu.php):
  (none)          list every table in the dataset, with row counts
  act=table       browse/search one table (tid=<table>, plus q=<search>)
  act=view        view one record with resolved foreign keys + back-refs
  act=inventory   full morphology inventory for one parameter (tid & id;
                  optional cldf_lang= filters to one language) -- driven by
                  display.json "morphology" / "parameterView"
  act=settings    read-only display.json + CLDF metadata overview -- admin only
  (maps)         Leaflet language / feature maps when LanguageTable has
                  Latitude+Longitude, else Glottolog lookup by Glottocode
                  (same map stack as Sources/swadesh.php)
  act=edit        edit form for one record (tid & id) -- logged-in local user
  act=new         blank "create" form for one table (tid) -- logged-in local user
  act=save        (POST) apply act=edit/act=new's form -- logged-in local user
  act=delete      delete one record (tid & id), refuses to orphan
                  references unless act=delete&force=1 -- logged-in local user

Dataset-specific acts (e.g. UDer/DeriNet browse) are NOT inlined here.
Register them via display.json "plugins" (Sources/cldf-*.php) which bind
customActs / viewBlocks / cellEnrichers hooks -- see cldf_load_plugins().

Which CLDF dataset this points at is configured in the project's
settings.xml (read through TEITOK's own getset() -- see functions.php):

    <cldf folder="cldf" metadata="StructureDataset-metadata.json"/>

`folder` is relative to the project root (same level as xmlfiles/). If
your project holds several CLDF datasets, register this file more than
once under different action keys (copy it to Sources/cldf-<name>.php and
adjust the getset() calls below to a distinct settings.xml path), or
extend the routing to take the dataset folder from $_GET too -- not done
here because letting a URL parameter pick an arbitrary filesystem path is
exactly the kind of thing check_login()/sanitize_filename() exists to
prevent elsewhere in TEITOK, so a dataset switch should go through a
short, admin-curated whitelist rather than a raw GET value.
*/

require_once(dirname(__FILE__) . "/cldflib.php");

$cldfFolder = getset('cldf/folder', 'cldf');
$cldfMetaFile = getset('cldf/metadata', ''); // "" => auto-locate *-metadata.json

try {
	if ( $cldfMetaFile ) {
		$cldf = new CLDFDataset("$cldfFolder/$cldfMetaFile");
	} else {
		$cldf = new CLDFDataset($cldfFolder);
	}
} catch ( CLDFException $e ) {
	$maintext = "<h1>{%CLDF Data}</h1><p class=wrong>Could not open the CLDF dataset in <tt>" . htmlspecialchars($cldfFolder) . "</tt>: " . htmlspecialchars($e->getMessage()) . "</p>";
	return;
}

// Optional per-dataset DISPLAY config: everything cldflib.php resolves
// from CLDF's own propertyUrl vocabulary (which column is the language,
// the parameter, the code, the example...) works for any CLDF dataset
// with zero configuration -- see cldflib.php's roleColumn()/pivotTables().
// What CLDF's spec does NOT define is purely editorial: how to split a
// ParameterTable into named sub-grids ("word-formation" vs "semantic
// category" here), which coded value counts as "positive" for a coloured
// pill, which LanguageTable columns to group languages by, and how to
// render this dataset's own custom join-table chains (exponents ->
// functions -> examples here). A dataset can describe all of that in a
// small JSON file read here; with none present, every guided view below
// still works, just less curated (one flat parameter list instead of
// grouped sub-grids, an uncoloured value pill, an ungrouped language
// list, and the generic reverse-reference dump instead of a custom
// drilldown). See docs/teitok-cldf/README.md for the file's shape.
if ( !function_exists('cldf_load_display') ) {
function cldf_load_display($cldf, $displayFile) {
	$defaults = [
		'positiveValues' => [],       // lowercased Value/Code-Name strings that render as the "positive" pill colour
		'languageGrouping' => [],     // LanguageTable columns to group the landing page / matrix filter by
		'exampleSourceColumn' => null,// optional non-CLDF-standard column on the example table holding a "formed from" base word
		'grids' => [],                // named sub-views of the Parameter x Language pivot -- see docs
		'drilldowns' => [],           // table url => custom multi-hop "list every child, grouped" view spec
		'drilldownPreview' => [       // scalable defaults for drilldown / reverse-drilldown views
			'maxExamples' => 5,       // inline sample size per group; remainder links to the group record
			'layout' => 'table',      // "table" (default) or "list" for a heading + bullet layout
			'rowPer' => 'group',      // "group" (one row per via-FK) or "example" (one row per child)
		],
		'matrix' => [                 // language-as-columns comparison table
			'maxColumnsDefault' => 12,// when no explicit column pick, show at most this many (alphabetically)
		],
		'map' => [                    // CLDF Leaflet maps (light basemap so value colours read clearly)
			'enabled' => true,
			'height' => 420,
			// Esri Light Gray: pale canvas, no API key (Carto/Mapbox often show "API key required" in-browser).
			'tileLayer' => 'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}',
			'tileAttribution' => 'Tiles &copy; Esri &mdash; Esri, DeLorme, NAVTEQ',
			// If true, fall back to settings.xml <geomap osmlayer> when tileLayer is unset.
			'useProjectGeomap' => false,
		],
		'morphology' => null,         // optional join-table chain -- see display.json; else first drilldown
		'functions' => null,          // semantic functions layer: functions.csv + function_values.csv
		'parameterView' => [          // ParameterTable guided view (Languages section)
			'rowPer' => 'example',      // "example" | "exponent" | "language"
			'inventoryLinkLabel' => '{%All %inventory for this parameter »}',
			'codingExampleColumn' => '{%Coding example}', // ValueTable Example_ID (one per language)
			'inventoryColumn' => null,    // defaults to morphology.inventoryLabel / table label
			'wordsColumn' => null,        // defaults to morphology.wordsColumnLabel
		],
		'plugins' => [],               // Sources/ basename plugins (e.g. "cldf-uder.php")
		'hooks' => [                   // filled by plugins; do not put dataset logic in cldf.php
			'customActs' => [],
			'viewBlocks' => [],
			'landingBlocks' => [],
			'cellEnrichers' => [],
			'linkHref' => [],
			'linkLabel' => [],
			'languageLexemesHtml' => null,
		],
	];
	$path = rtrim($cldf->dir, '/') . '/' . ($displayFile ?: 'display.json');
	if ( !file_exists($path) ) return $defaults;
	$json = json_decode(file_get_contents($path), true);
	if ( !is_array($json) ) return $defaults; // malformed config degrades to the generic default, never a fatal error
	$config = array_merge($defaults, $json);
	$config['positiveValues'] = array_map('strtolower', $config['positiveValues']);
	// Key drilldowns by their *resolved* table url so lookups by $table
	// downstream don't have to re-resolve component-name-vs-url each time.
	$drilldowns = [];
	foreach ( $config['drilldowns'] as $d ) {
		try { $drilldowns[$cldf->resolveTableName($d['table'])] = $d; } catch ( CLDFException $e ) { /* ignore unknown table in config */ }
	}
	$config['drilldowns'] = $drilldowns;
	if ( isset($config['parameterView']) && is_array($config['parameterView']) ) {
		$config['parameterView'] = array_merge($defaults['parameterView'], $config['parameterView']);
	}
	if ( isset($config['map']) && is_array($config['map']) ) {
		$config['map'] = array_merge($defaults['map'], $config['map']);
	}
	$config['plugins'] = $config['plugins'] ?? [];
	$config['hooks'] = array_merge($defaults['hooks'], is_array($config['hooks'] ?? null) ? $config['hooks'] : []);
	foreach ( ['customActs', 'viewBlocks', 'landingBlocks', 'cellEnrichers', 'linkHref', 'linkLabel'] as $hk ) {
		if ( !isset($config['hooks'][$hk]) || !is_array($config['hooks'][$hk]) ) $config['hooks'][$hk] = [];
	}
	return $config;
}
}
$cldfDisplayFile = getset('cldf/display', ''); // "" => auto-locate cldf/display.json next to the metadata
$cldfDisplay = cldf_load_display($cldf, $cldfDisplayFile);

// Local TEITOK login ($username = session email). Guests / ext-id-only sessions cannot edit.
if ( !function_exists('cldf_can_edit') ) {
	function cldf_can_edit() {
		global $username;
		return !empty($username);
	}
}
// Dataset / display.json settings UI -- TEITOK project admins only.
if ( !function_exists('cldf_is_admin') ) {
	function cldf_is_admin() {
		global $user;
		return ( ($user['permissions'] ?? '') === 'admin' );
	}
}
$act = $_GET['act'] ?? '';

// tid ("table id", matching TEITOK's own cid/tid GET-var naming) may be a
// CSV url (values.csv) or a CLDF component name (ValueTable) -- both are
// accepted by cldflib and validated against the dataset's own table list,
// never used to build a filesystem path directly.
// POST takes priority over GET, matching TEITOK's own convention for
// cid/tid/id elsewhere (e.g. noteedit.php: "$_POST['cid'] or $_GET['cid']")
// -- act=save's form submits tid/id as hidden POST fields.
$tid = ($_POST['tid'] ?? '') ?: ($_GET['tid'] ?? '');
$id = ($_POST['orig_id'] ?? '') ?: ($_GET['id'] ?? '');
// Friendly view (default): foreign-key columns render as links to the
// referenced record's human-readable label. Raw view (&raw=1): every
// column shows exactly what's in the CSV cell, nothing resolved -- useful
// when you specifically want to see/copy the actual ID values, e.g. while
// filling in another raw/<glottocode>.csv by hand.
$raw = ( ($_GET['raw'] ?? '') == '1' );

// Guarded because, unlike a real TEITOK request (one action script include
// per process), a test harness or a future caller might include this file
// more than once in the same process.
if ( !function_exists('cldf_tablelink') ) {
function cldf_tablelink($tid, $extra = "") {
	return "index.php?action=cldf&act=table&tid=" . urlencode($tid) . $extra;
}
function cldf_viewlink($tid, $id) {
	return "index.php?action=cldf&act=view&tid=" . urlencode($tid) . "&id=" . urlencode($id);
}
// Project display title from settings.xml <defaults><title display="…"/>,
// falling back to the CLDF dc:title / a generic label.
function cldf_project_title($cldf = null) {
	$t = trim((string)getset('defaults/title/display', ''));
	if ( $t !== '' ) return $t;
	if ( $cldf && !empty($cldf->metadata['dc:title']) ) return (string)$cldf->metadata['dc:title'];
	return 'CLDF Data';
}
function cldf_cell($val, $truncate = true) {
	if ( is_array($val) ) return ""; // resolved _ref_* rows: not shown in a plain cell
	$val = (string)$val;
	if ( $truncate && mb_strlen($val) > 80 ) $val = mb_substr($val, 0, 77) . "...";
	return htmlspecialchars($val);
}
function cldf_field_is_empty($val) {
	return trim((string)( is_array($val) ? "" : $val )) === "";
}
function cldf_group_label_visible($label) {
	return $label !== null && trim((string)$label) !== "";
}
// Pick a human-readable label for a row when linking to it: most CLDF
// tables have a Name column (LanguageTable, ParameterTable, CodeTable),
// but e.g. ExampleTable identifies itself by Primary_Text and a custom
// table might use Form (ExponentTable) instead -- fall back through the
// columns actually used across this dataset before giving up and just
// showing the ID.
function cldf_label($row, $id) {
	foreach ( ["Name", "Primary_Text", "Form", "Value"] as $col ) {
		if ( !empty($row[$col]) ) return $row[$col];
	}
	return $id;
}

// Map "column name" -> the (single-column) foreignKey it participates in,
// for one table's schema. Built once per table per request and passed into
// cldf_render_cell() so a whole page of rows doesn't re-derive this per
// cell. Multi-column FKs aren't resolved here (none exist in this dataset;
// they'd just render as a plain cell, same as before this feature existed).
function cldf_fk_map($cldf, $table) {
	$schema = $cldf->schema($table);
	$map = [];
	foreach ( ($schema['tableSchema']['foreignKeys'] ?? []) as $fk ) {
		if ( count($fk['columnReference']) == 1 ) {
			$map[$fk['columnReference'][0]] = $fk;
		}
	}
	return $map;
}

// The single place that decides how one table cell is displayed: a plain
// value normally, OR -- when this column is a foreign key and $raw is
// false -- a link to the referenced record showing its human-readable
// label instead of the bare ID (e.g. a Parameter_ID column shows "Suffixation
// (Class maintaining, N>N)" linked to that parameter, not the string
// "wf-suffixation-cm-n2n"). This is what turns the table/search views from
// a plain CSV dump into something navigable; used identically by act=table
// and act=view's reverse-reference lists so the two don't drift apart.
function cldf_render_cell($cldf, $table, $col, $row, $raw, $fkmap, $display = null) {
	$val = $row[$col] ?? "";
	if ( !$raw && isset($fkmap[$col]) && trim((string)$val) !== "" ) {
		$fk = $fkmap[$col];
		$refTable = $fk['reference']['resource'];
		$refRow = $cldf->get($refTable, $val);
		if ( $refRow ) {
			if ( $display === null ) { global $cldfDisplay; $display = $cldfDisplay ?? []; }
			$exTable = $cldf->tablesByType['ExampleTable'] ?? null;
			$linkText = ( $exTable && $refTable === $exTable )
				? cldf_example_text($cldf, $display, $refTable, $refRow, true)
				: cldf_cell(cldf_label($refRow, $val));
			return "<a href='" . cldf_viewlink($refTable, $val) . "' title='" . htmlspecialchars($val) . "'>" . $linkText . "</a>";
		}
	}
	return cldf_cell($val);
}

// A small "{%Friendly view} / {%Raw view}" toggle, appended to whatever
// controls a page already shows. $extraParams is the query string (without
// leading &) needed to get back to the current page, e.g.
// "tid=values.csv&q=foo".
function cldf_raw_toggle($extraParams, $raw) {
	$base = "index.php?action=cldf&" . $extraParams;
	if ( $raw ) return " &bull; <a href='$base'>{%Friendly view}</a>";
	return " &bull; <a href='$base&raw=1'>{%Raw view}</a>";
}

// ------------------------------------------------------------------
// Guided views: driven by CLDF's own semantic roles (see cldflib.php's
// roleColumn()/pivotTables()) plus the optional $cldfDisplay config
// loaded above -- NOT by hardcoded table/column names. Everything here
// works for any CLDF StructureDataset that has a LanguageTable and/or
// ParameterTable and a ValueTable-shaped pivot table; with no
// $cldfDisplay config at all it still renders (one flat parameter list,
// an uncoloured value pill, an ungrouped language list, no custom
// drilldowns), it's just not curated into the dataset's own sub-
// categories. See docs/teitok-cldf/README.md for the display.json shape
// this reads.
// ------------------------------------------------------------------

// Fill "{Column}" placeholders in a label template from a row, e.g.
// "{Source_POS}>{Target_POS}" -> "VERB>ADJ". Each substitution is escaped;
// the template's own literal characters (">", punctuation) are trusted
// static config, not user data, so they pass through unescaped. A
// placeholder may name a "|filter" to apply first, e.g. "{Process|ucfirst}"
// -- a small, generic set of cosmetic text tweaks (not dataset-specific
// logic) for display.json authors who want tidier labels than a raw
// column value gives them.
function cldf_template($tpl, $row) {
	return preg_replace_callback('/\{([A-Za-z0-9_]+)(?:\|([a-z]+))?\}/', function($m) use ($row) {
		$val = $row[$m[1]] ?? '';
		switch ( $m[2] ?? '' ) {
			case 'ucfirst': $val = ucfirst($val); break;
			case 'lower': $val = strtolower($val); break;
			case 'upper': $val = strtoupper($val); break;
		}
		return htmlspecialchars($val);
	}, $tpl);
}

// Render one resolved example row as "source -> derived 'translation'"
// when a configured source column is on record, falling back to just the
// derived form when it isn't (not every example has an obvious single
// base word, and plenty of CLDF datasets have no such column at all --
// Source_Text is morpho-ufal's own addition, with no CLDF-standard
// propertyUrl, so it can only be found via $cldfDisplay, not cldflib.php).
// Optional display.json plugin cellEnrichers.exampleWord may wrap forms
// (e.g. DeriSearch links); without a plugin, plain text is shown.
function cldf_example_word_html($cldf, $display, $langId, $word, $bold = false) {
	$enricher = $display['hooks']['cellEnrichers']['exampleWord'] ?? null;
	if ( $enricher && is_callable($enricher) ) {
		return $enricher($cldf, $display, $langId, $word, $bold);
	}
	$cell = cldf_cell($word);
	return $bold ? "<b>" . $cell . "</b>" : $cell;
}

function cldf_example_text($cldf, $display, $exTable, $ex, $withTranslation = false) {
	$primaryCol = $cldf->roleColumn($exTable, 'primaryText') ?: 'Primary_Text';
	$translatedCol = $cldf->roleColumn($exTable, 'translatedText') ?: 'Translated_Text';
	if ( !$ex || empty($ex[$primaryCol]) ) return "";
	$langCol = $cldf->roleColumn($exTable, 'languageReference');
	$langId = ( $langCol && !empty($ex[$langCol]) ) ? $ex[$langCol] : null;
	$html = "";
	$sourceCol = $display['exampleSourceColumn'];
	if ( $sourceCol && !empty($ex[$sourceCol]) ) {
		$html .= ( $langId
			? cldf_example_word_html($cldf, $display, $langId, $ex[$sourceCol])
			: cldf_cell($ex[$sourceCol]) ) . " &rarr; ";
	}
	$html .= $langId
		? cldf_example_word_html($cldf, $display, $langId, $ex[$primaryCol], true)
		: "<b>" . cldf_cell($ex[$primaryCol]) . "</b>";
	if ( $withTranslation && !empty($ex[$translatedCol]) ) {
		$html .= " <span style='color:#888'>&lsquo;" . cldf_cell($ex[$translatedCol]) . "&rsquo;</span>";
	}
	return $html;
}

// One coded-value cell: a small pill linking to the underlying pivot-
// table record, coloured "positive" only if $display['positiveValues']
// says so (unconfigured => neutral, no colour implied), labelled with the
// resolved Code's Name when there is one (any CLDF dataset's codes.csv
// already carries a proper display name -- WALS/Grambank included, not
// just morpho-ufal's "Yes"/"No") or the raw value text otherwise, with
// its example (if any) shown alongside. $table is the pivot table $v came
// from (usually "values.csv", but never assumed).
function cldf_value_cell($cldf, $display, $table, $v, $showExample = true) {
	if ( !$v ) return "<span style='color:#bbb'>&ndash;</span>";
	$resolved = $cldf->resolve($table, $v);
	$valueCol = $cldf->roleColumn($table, 'value') ?: 'Value';
	$codeCol = $cldf->roleColumn($table, 'codeReference');
	$exampleCol = $cldf->roleColumn($table, 'exampleReference');
	$codeRow = $codeCol ? ($resolved['_ref_' . $codeCol] ?? null) : null;
	$label = trim($codeRow['Name'] ?? ($v[$valueCol] ?? ''));

	$isPositive = $display['positiveValues'] && in_array(strtolower($label), $display['positiveValues'], true);
	if ( !$display['positiveValues'] ) {
		$style = "background:#eef3f8; color:#345; border:1px solid #cdd8e3;"; // unconfigured: neutral, no yes/no implied
	} else {
		$style = $isPositive
			? "background:#dff0d8; color:#2d6a2d; border:1px solid #bcd9bc;"
			: "background:#f4f4f4; color:#888; border:1px solid #ddd;";
	}
	$pk = $cldf->primaryKey($table);
	$vid = implode("\t", array_map(fn($c) => $v[$c] ?? '', $pk));
	$html = "<a href='" . cldf_viewlink($table, $vid) . "' style='text-decoration:none'>"
		. "<span style='display:inline-block; padding:1px 7px; border-radius:3px; font-size:90%; $style'>" . cldf_cell($label !== '' ? $label : '{%(no value)}') . "</span></a>";
	if ( $showExample && $exampleCol ) {
		$ex = $resolved['_ref_' . $exampleCol] ?? null;
		if ( $ex ) {
			$html .= " <i>" . cldf_example_text($cldf, $display, cldf_fk_target($cldf, $table, $exampleCol), $ex) . "</i>";
		}
	}
	return $html;
}

// The table a given column on $table foreign-keys to, or null. Small
// helper so callers holding only a column name (from roleColumn()) can
// still reach the *resolved row's own table* generically, without
// assuming its url (needed by cldf_example_text() to resolve ITS
// propertyUrl-based columns on whatever table examples happen to live in).
function cldf_fk_target($cldf, $table, $col) {
	foreach ( ($cldf->schema($table)['tableSchema']['foreignKeys'] ?? []) as $fk ) {
		if ( $fk['columnReference'] === [$col] ) return $fk['reference']['resource'];
	}
	return null;
}

// Every ValueTable-shaped pivot row (joined to its resolved Parameter)
// for one language, across every table cldflib.php recognizes as a
// language x parameter pivot -- in practice almost always just one table,
// but never assumed to be named "values.csv".
function cldf_pivot_rows_for_language($cldf, $langId) {
	$out = [];
	foreach ( $cldf->pivotTables() as $table ) {
		$langCol = $cldf->roleColumn($table, 'languageReference');
		$paramCol = $cldf->roleColumn($table, 'parameterReference');
		foreach ( $cldf->find($table, [$langCol => $langId], true) as $v ) {
			$resolved = $cldf->resolve($table, $v);
			$p = $resolved['_ref_' . $paramCol] ?? null;
			if ( !$p ) continue;
			$out[] = ['table' => $table, 'param' => $p, 'value' => $v];
		}
	}
	return $out;
}

// The reverse pivot: every row for one Parameter, joined to its resolved
// Language.
function cldf_pivot_rows_for_parameter($cldf, $paramId) {
	$out = [];
	foreach ( $cldf->pivotTables() as $table ) {
		$langCol = $cldf->roleColumn($table, 'languageReference');
		$paramCol = $cldf->roleColumn($table, 'parameterReference');
		foreach ( $cldf->find($table, [$paramCol => $paramId], true) as $v ) {
			$resolved = $cldf->resolve($table, $v);
			$lang = $resolved['_ref_' . $langCol] ?? null;
			if ( !$lang ) continue;
			$out[] = ['table' => $table, 'lang' => $lang, 'value' => $v];
		}
	}
	return $out;
}

// Sort + group a list of Parameter rows per one grid spec from
// $display['grids'] (or the implicit single-grid default when none is
// configured). Returns rows in display order, each annotated with
// 'groupLabel' (only set on the first row of a new group, already
// escaped, or null when this grid doesn't group) and 'rowLabel' (the
// spec's rowLabel template filled in, already escaped, or the Parameter's
// own Name when no template is configured).
function cldf_grid_order($params, $spec) {
	$sortCols = $spec['sort'] ?? ($spec['groupBy'] ?? []);
	usort($params, function($a, $b) use ($sortCols) {
		foreach ( $sortCols as $c ) {
			$cmp = strcasecmp($a[$c] ?? '', $b[$c] ?? '');
			if ( $cmp !== 0 ) return $cmp;
		}
		return strcasecmp($a['Name'] ?? '', $b['Name'] ?? '');
	});
	$groupBy = $spec['groupBy'] ?? [];
	// A grid spec may give its own 'groupLabel' template (e.g. to format
	// as "{Process|ucfirst} ({Subtype})"); otherwise fall back to the
	// generic "{Col1} / {Col2}" join of the groupBy columns themselves.
	$groupTpl = $groupBy ? ( $spec['groupLabel'] ?? ('{' . implode('} / {', $groupBy) . '}') ) : null;
	$rowLabelTpl = $spec['rowLabel'] ?? '{Name}';
	$out = [];
	$lastGroup = null;
	foreach ( $params as $p ) {
		$groupKey = implode(' / ', array_map(fn($c) => $p[$c] ?? '', $groupBy));
		$groupLabel = ( $groupTpl && $groupKey !== $lastGroup ) ? cldf_template($groupTpl, $p) : null;
		if ( !cldf_group_label_visible($groupLabel) ) $groupLabel = null;
		$out[] = [
			'param' => $p,
			'groupLabel' => $groupLabel,
			'rowLabel' => cldf_template($rowLabelTpl, $p),
		];
		$lastGroup = $groupKey;
	}
	return $out;
}

// Join dimension-table names onto a pattern row for display templates
// (e.g. Argument_Role from argument_roles.csv).
function cldf_enrich_pattern_row($cldf, $display, $row) {
	$dims = $display['dimensions'] ?? [];
	$joins = [
		'Argument_Role_ID' => ['argumentRole', 'Argument_Role'],
		'Formation_Type_ID' => ['formation', 'Formation_Type'],
		'Class_Profile_ID' => ['classProfile', 'Class_Profile'],
		'Productivity_ID' => ['productivity', 'Productivity'],
	];
	foreach ( $joins as $idCol => [$dimKey, $nameCol]) {
		if ( empty($dims[$dimKey]) || empty($row[$idCol]) ) continue;
		try {
			$dimTable = $cldf->resolveTableName($dims[$dimKey]);
			$dimRow = $cldf->get($dimTable, $row[$idCol]);
			if ( $dimRow ) $row[$nameCol] = $dimRow['Name'] ?? ($row[$idCol] ?? '');
		} catch ( CLDFException $e ) { /* ignore unknown dimension table */ }
	}
	return $row;
}

// The Parameter rows belonging to one grid spec's filter (or every
// Parameter, when unfiltered / no grids configured at all).
function cldf_grid_params($cldf, $display, $spec) {
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	if ( !$paramTable ) return [];
	$filter = $spec['filter'] ?? [];
	$params = array_values(array_filter($cldf->rows($paramTable), function($p) use ($filter) {
		foreach ( $filter as $col => $val ) if ( ($p[$col] ?? null) !== $val ) return false;
		return true;
	}));
	return array_map(fn($p) => cldf_enrich_pattern_row($cldf, $display, $p), $params);
}

// The configured grids, or a single implicit "every parameter, ungrouped"
// grid when $display['grids'] is empty -- the generic fallback for a
// dataset with no display.json.
function cldf_grid_specs($display) {
	if ( $display['grids'] ) return $display['grids'];
	return [ [ 'id' => 'all', 'label' => '{%Parameters}', 'filter' => [], 'groupBy' => [], 'rowLabel' => '{Name}' ] ];
}

function cldf_functions_config($display) {
	return ( isset($display['functions']) && is_array($display['functions']) ) ? $display['functions'] : null;
}

function cldf_functions_table($cldf, $display) {
	$cfg = cldf_functions_config($display);
	if ( !$cfg || empty($cfg['table']) ) return null;
	try {
		return $cldf->resolveTableName($cfg['table']);
	} catch ( CLDFException $e ) {
		return null;
	}
}

function cldf_function_values_table($cldf, $display) {
	$cfg = cldf_functions_config($display);
	if ( !$cfg || empty($cfg['values']) ) return null;
	try {
		return $cldf->resolveTableName($cfg['values']);
	} catch ( CLDFException $e ) {
		return null;
	}
}

function cldf_function_grid_specs($display) {
	$cfg = cldf_functions_config($display);
	if ( !$cfg ) return [];
	return [[
		'id' => 'functions',
		'label' => '{%Semantic functions}',
		'groupBy' => $cfg['groupBy'] ?? ['Function_ID'],
		'rowLabel' => $cfg['rowLabel'] ?? '{Process}',
		'sort' => $cfg['sort'] ?? ['Function_ID', 'Process'],
	]];
}

function cldf_function_grid_rows($cldf, $display) {
	$fvTable = cldf_function_values_table($cldf, $display);
	$fnTable = cldf_functions_table($cldf, $display);
	if ( !$fvTable ) return [];
	$rows = $cldf->rows($fvTable);
	$seen = [];
	$out = [];
	foreach ( $rows as $r ) {
		$key = ($r['Function_ID'] ?? '') . "\0" . ($r['Process'] ?? '');
		if ( isset($seen[$key]) ) continue;
		$seen[$key] = true;
		$fn = ( $fnTable && !empty($r['Function_ID']) ) ? $cldf->get($fnTable, $r['Function_ID']) : null;
		$out[] = [
			'Function_ID' => $r['Function_ID'] ?? '',
			'Process' => $r['Process'] ?? '',
			'Name' => $fn['Name'] ?? ($r['Function_ID'] ?? ''),
			'ProcessLabel' => $r['Process'] ?? '',
		];
	}
	return $out;
}

function cldf_function_grid_order($rows, $spec) {
	$sortCols = $spec['sort'] ?? ($spec['groupBy'] ?? []);
	usort($rows, function($a, $b) use ($sortCols) {
		foreach ( $sortCols as $c ) {
			$cmp = strcasecmp($a[$c] ?? '', $b[$c] ?? '');
			if ( $cmp !== 0 ) return $cmp;
		}
		return 0;
	});
	$groupBy = $spec['groupBy'] ?? [];
	$groupTpl = $groupBy ? ( $spec['groupLabel'] ?? ('{' . implode('} / {', $groupBy) . '}') ) : null;
	$rowLabelTpl = $spec['rowLabel'] ?? '{Process}';
	$out = [];
	$lastGroup = null;
	foreach ( $rows as $r ) {
		$tplRow = array_merge($r, ['Process' => $r['ProcessLabel'] ?? ($r['Process'] ?? '')]);
		$groupKey = implode(' / ', array_map(fn($c) => $r[$c] ?? '', $groupBy));
		$groupLabel = ( $groupTpl && $groupKey !== $lastGroup ) ? cldf_template($groupTpl, $tplRow) : null;
		if ( !cldf_group_label_visible($groupLabel) ) $groupLabel = null;
		$out[] = [
			'row' => $r,
			'groupLabel' => $groupLabel,
			'rowLabel' => cldf_template($rowLabelTpl, $tplRow),
		];
		$lastGroup = $groupKey;
	}
	return $out;
}

function cldf_pivot_rows_for_function_process($cldf, $display, $functionId, $process) {
	$fvTable = cldf_function_values_table($cldf, $display);
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	if ( !$fvTable || !$langTable ) return [];
	$out = [];
	foreach ( $cldf->find($fvTable, ['Function_ID' => $functionId, 'Process' => $process], true) as $v ) {
		$langCol = $cldf->roleColumn($fvTable, 'languageReference');
		$lang = $langCol ? $cldf->get($langTable, $v[$langCol]) : null;
		if ( !$lang ) continue;
		$out[] = ['table' => $fvTable, 'lang' => $lang, 'value' => $v];
	}
	return $out;
}

function cldf_function_value_cell($cldf, $display, $fvTable, $v, $showExample = true) {
	$resolved = $cldf->resolve($fvTable, $v);
	$codeCol = $cldf->roleColumn($fvTable, 'codeReference');
	$codeRow = $codeCol ? ($resolved['_ref_' . $codeCol] ?? null) : null;
	$valueCol = $cldf->roleColumn($fvTable, 'value') ?: 'Value';
	$label = strtolower(trim($codeRow['Name'] ?? ($v[$valueCol] ?? '')));
	$positive = in_array($label, $display['positiveValues'], true);
	$html = $positive ? "<span class=good>" . cldf_cell($codeRow['Name'] ?? $v[$valueCol]) . "</span>"
		: "<span class=bad>" . cldf_cell($codeRow['Name'] ?? $v[$valueCol]) . "</span>";
	if ( $showExample ) {
		$exCol = $cldf->roleColumn($fvTable, 'exampleReference');
		$ex = $exCol ? ($resolved['_ref_' . $exCol] ?? null) : null;
		$exTable = $exCol ? cldf_fk_target($cldf, $fvTable, $exCol) : null;
		if ( $ex && $exTable ) {
			$exId = $ex[$cldf->primaryKey($exTable)[0]];
			$html .= " <span style='font-size:90%'>&mdash; <a href='" . cldf_viewlink($exTable, $exId) . "'>"
				. cldf_example_text($cldf, $display, $exTable, $ex, true) . "</a></span>";
		}
	}
	return $html;
}

function cldf_function_inventory_url($functionId, $process, $langId = null) {
	$url = "index.php?action=cldf&act=inventory&tid=functions.csv&id=" . urlencode($functionId)
		. "&process=" . urlencode($process);
	if ( $langId ) $url .= "&cldf_lang=" . urlencode($langId);
	return $url;
}

// How many example words to show inline in a drilldown group before linking
// out for the rest (overridable per drilldown spec or in display.json).
function cldf_drilldown_max_examples($display, $spec) {
	return max(0, (int)( $spec['maxExamplePreview'] ?? ($display['drilldownPreview']['maxExamples'] ?? 5) ));
}

function cldf_drilldown_layout($display, $spec) {
	return $spec['layout'] ?? ($display['drilldownPreview']['layout'] ?? 'table');
}

function cldf_drilldown_row_per($display, $spec) {
	return $spec['rowPer']
		?? ($display['morphology']['drilldownRowPer'] ?? null)
		?? ($display['drilldownPreview']['rowPer'] ?? 'group');
}

// Expand grouped drilldown entries to one row per child example.
function cldf_drilldown_example_rows($entries) {
	$rows = [];
	foreach ( $entries as $e ) {
		if ( $e['children'] ) {
			foreach ( $e['children'] as $child ) {
				$rows[] = ['group' => $e, 'child' => $child];
			}
		} else {
			$rows[] = ['group' => $e, 'child' => null];
		}
	}
	usort($rows, function($a, $b) {
		$cmp = strcasecmp($a['group']['sortKey'], $b['group']['sortKey']);
		if ( $cmp !== 0 ) return $cmp;
		$la = cldf_label($a['child'] ?? [], '');
		$lb = cldf_label($b['child'] ?? [], '');
		return strcasecmp($la, $lb);
	});
	return $rows;
}

// Render up to $max example links inline; link to $moreHref when truncated.
function cldf_drilldown_examples_preview($cldf, $display, $childTable, $children, $max, $moreHref = null) {
	if ( !$children ) return "<span style='color:#bbb'>&ndash;</span>";
	usort($children, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
	$total = count($children);
	$shown = ( $max > 0 ) ? array_slice($children, 0, $max) : [];
	$parts = [];
	$childPk = $cldf->primaryKey($childTable)[0];
	foreach ( $shown as $child ) {
		$parts[] = "<a href='" . cldf_viewlink($childTable, $child[$childPk]) . "'>"
			. cldf_example_text($cldf, $display, $childTable, $child, true) . "</a>";
	}
	$html = implode("; ", $parts);
	$rest = $total - count($shown);
	if ( $rest > 0 ) {
		$html .= " <span style='color:#888; white-space:nowrap'>&hellip; ";
		if ( $moreHref ) $html .= "<a href='" . htmlspecialchars($moreHref) . "'>+" . $rest . " {%more}</a>";
		else $html .= "+" . $rest . " {%more}";
		$html .= " ({$total})</span>";
	}
	return $html;
}

// Guided drilldown: via-table rows grouped by a resolved FK, optional child
// examples sampled per group. Table layout by default so parameter pages with
// many exponents (or exponent pages with many parameters) stay scannable.
function cldf_drilldown_html($cldf, $display, $table, $row, $spec = null) {
	$spec = $spec ?? ($display['drilldowns'][$table] ?? null);
	if ( !$spec ) return null;
	try {
		$viaTable = $cldf->resolveTableName($spec['via']);
	} catch ( CLDFException $e ) {
		return null;
	}
	$linkCol = $spec['linkColumn'] ?? cldf_fk_column_to($cldf, $viaTable, $table);
	if ( !$linkCol ) return null;
	$pk = $cldf->primaryKey($table);
	$rowId = implode("\t", array_map(fn($c) => $row[$c] ?? '', $pk));
	$midRows = $cldf->find($viaTable, [$linkCol => $rowId], true);
	if ( !$midRows ) return "";

	$groupCol = $spec['groupByResolved'] ?? null;
	$childSpec = $spec['children'] ?? null;
	$childTable = $childSpec ? $cldf->resolveTableName($childSpec['via']) : null;
	$childLinkCol = $childSpec ? ($childSpec['linkColumn'] ?? cldf_fk_column_to($cldf, $childTable, $viaTable)) : null;
	$maxExamples = cldf_drilldown_max_examples($display, $spec);
	$layout = cldf_drilldown_layout($display, $spec);
	$rowPer = cldf_drilldown_row_per($display, $spec);

	// Collapse join-table rows that share the same grouped FK (same exponent
	// or same parameter) and merge their example lists.
	$grouped = [];
	foreach ( $midRows as $mid ) {
		$gk = $groupCol ? ($mid[$groupCol] ?? '') : implode("\t", array_map(fn($c) => $mid[$c] ?? '', $cldf->primaryKey($viaTable)));
		$grouped[$gk][] = $mid;
	}

	$groupTargetTable = $groupCol ? cldf_fk_target($cldf, $viaTable, $groupCol) : null;
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	$langCol = $groupTargetTable ? $cldf->roleColumn($groupTargetTable, 'languageReference') : null;

	$entries = [];
	foreach ( $grouped as $gk => $mids ) {
		$groupRow = null;
		if ( $groupCol && $groupTargetTable ) {
			$groupRow = $cldf->resolve($viaTable, $mids[0])['_ref_' . $groupCol] ?? null;
		}
		$children = [];
		if ( $childTable && $childLinkCol ) {
			foreach ( $mids as $mid ) {
				$midPk = implode("\t", array_map(fn($c) => $mid[$c] ?? '', $cldf->primaryKey($viaTable)));
				foreach ( $cldf->find($childTable, [$childLinkCol => $midPk], true) as $child ) {
					$children[$child[$cldf->primaryKey($childTable)[0]]] = $child;
				}
			}
			$children = array_values($children);
		}
		$groupId = $groupRow ? $groupRow[$cldf->primaryKey($groupTargetTable)[0]] : $gk;
		$groupLabel = $groupRow ? cldf_label($groupRow, $groupId) : cldf_cell($gk);
		$groupHref = ( $groupRow && $groupTargetTable ) ? cldf_viewlink($groupTargetTable, $groupId) : null;
		$langLabel = "";
		$langHref = null;
		if ( $langCol && $groupRow && $langTable && !empty($groupRow[$langCol]) ) {
			$langId = $groupRow[$langCol];
			$lang = $cldf->get($langTable, $langId);
			if ( $lang ) $langLabel = $lang['Name'] ?? $langId;
			$langHref = cldf_viewlink($langTable, $langId);
		}
		$entries[] = [
			'label' => $groupLabel,
			'href' => $groupHref,
			'lang' => $langLabel,
			'langHref' => $langHref,
			'children' => $children,
			'sortKey' => strtolower($groupLabel . "\t" . $langLabel),
		];
	}
	usort($entries, fn($a, $b) => strcasecmp($a['sortKey'], $b['sortKey']));

	$html = "<h2>" . htmlspecialchars($spec['label'] ?? '{%Related records}') . "</h2>";
	$totalExamples = array_sum(array_map(fn($e) => count($e['children']), $entries));
	if ( $rowPer === 'example' && $childTable ) {
		$html .= "<p style='color:#666; font-size:90%'>" . $totalExamples . " {%word pairs}";
		if ( count($entries) > 1 ) $html .= " &bull; " . count($entries) . " {%functions}";
		$html .= "</p>";
	} else {
		$html .= "<p style='color:#666; font-size:90%'>" . count($entries) . " {%entries}"
			. ( $childTable ? " &bull; $totalExamples {%example words}" : "" ) . "</p>";
	}

	if ( $layout === 'table' && $groupCol ) {
		$groupHeader = htmlspecialchars($cldf->tableLabel($groupTargetTable));
		$wordsColLabel = $childTable ? cldf_morphology_col_label($display, $cldf, cldf_morphology_chain($display) ?? ['inventory' => $table], 'words') : '';
		$html .= "<table><tr><th>$groupHeader";
		if ( $langCol ) $html .= "<th>{%Language}";
		if ( $childTable ) $html .= "<th>" . cldf_cell($wordsColLabel);
		$html .= "</tr>\n";

		if ( $rowPer === 'example' && $childTable ) {
			$flatRows = cldf_drilldown_example_rows($entries);
			$groupCounts = [];
			foreach ( $flatRows as $fr ) {
				$gk = $fr['group']['sortKey'];
				$groupCounts[$gk] = ($groupCounts[$gk] ?? 0) + 1;
			}
			$groupShown = [];
			$childPk = $cldf->primaryKey($childTable)[0];
			foreach ( $flatRows as $fr ) {
				$e = $fr['group'];
				$gk = $e['sortKey'];
				$html .= "<tr>";
				if ( empty($groupShown[$gk]) ) {
					$span = $groupCounts[$gk];
					$html .= "<td rowspan='$span'>";
					if ( $e['href'] ) $html .= "<a href='" . $e['href'] . "'><b>" . cldf_cell($e['label']) . "</b></a>";
					else $html .= cldf_cell($e['label']);
					$html .= "</td>";
					if ( $langCol ) {
						$html .= "<td rowspan='$span'>";
						if ( $e['langHref'] ) $html .= "<a href='" . $e['langHref'] . "'>" . cldf_cell($e['lang']) . "</a>";
						else $html .= cldf_cell($e['lang']);
						$html .= "</td>";
					}
					$groupShown[$gk] = true;
				}
				$html .= "<td>";
				if ( $fr['child'] ) {
					$child = $fr['child'];
					$html .= "<a href='" . cldf_viewlink($childTable, $child[$childPk]) . "'>"
						. cldf_example_text($cldf, $display, $childTable, $child, true) . "</a>";
				} else {
					$html .= "<span style='color:#bbb'>&ndash;</span>";
				}
				$html .= "</td></tr>\n";
			}
		} else {
			foreach ( $entries as $e ) {
				$html .= "<tr><td>";
				if ( $e['href'] ) $html .= "<a href='" . $e['href'] . "'><b>" . cldf_cell($e['label']) . "</b></a>";
				else $html .= cldf_cell($e['label']);
				$html .= "</td>";
				if ( $langCol ) {
					$html .= "<td>";
					if ( $e['langHref'] ) $html .= "<a href='" . $e['langHref'] . "'>" . cldf_cell($e['lang']) . "</a>";
					else $html .= cldf_cell($e['lang']);
					$html .= "</td>";
				}
				if ( $childTable ) {
					$html .= "<td>" . cldf_drilldown_examples_preview($cldf, $display, $childTable, $e['children'], $maxExamples, $e['href']) . "</td>";
				}
				$html .= "</tr>\n";
			}
		}
		$html .= "</table>";
	} else {
		foreach ( $entries as $e ) {
			$html .= "<h3>";
			if ( $e['href'] ) $html .= "<a href='" . $e['href'] . "'>" . cldf_cell($e['label']) . "</a>";
			else $html .= cldf_cell($e['label']);
			if ( $e['lang'] ) $html .= " <span style='font-weight:normal; color:#888'>&mdash; " . cldf_cell($e['lang']) . "</span>";
			$n = count($e['children']);
			if ( $childTable && $n ) $html .= " <span style='font-weight:normal; color:#888; font-size:85%'>({$n} {%example word(s)})</span>";
			$html .= "</h3>";
			if ( $childTable && $e['children'] ) {
				$html .= "<ul>";
				$preview = ( $maxExamples > 0 ) ? array_slice($e['children'], 0, $maxExamples) : $e['children'];
				usort($preview, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
				$childPk = $cldf->primaryKey($childTable)[0];
				foreach ( $preview as $child ) {
					$html .= "<li><a href='" . cldf_viewlink($childTable, $child[$childPk]) . "'>"
						. cldf_example_text($cldf, $display, $childTable, $child, true) . "</a></li>";
				}
				$rest = $n - count($preview);
				if ( $rest > 0 ) {
					$html .= "<li style='color:#888'>&hellip; ";
					if ( $e['href'] ) $html .= "<a href='" . $e['href'] . "'>+" . $rest . " {%more}</a>";
					else $html .= "+" . $rest . " {%more}";
					$html .= "</li>";
				}
				$html .= "</ul>";
			}
		}
	}
	return $html;
}

// The column on $table whose foreign key points at $targetTable, or null.
// The reverse of cldf_fk_target(), used to auto-discover a drilldown's
// join columns from the CLDF metadata instead of requiring them spelled
// out in display.json every time.
function cldf_fk_column_to($cldf, $table, $targetTable) {
	foreach ( ($cldf->schema($table)['tableSchema']['foreignKeys'] ?? []) as $fk ) {
		if ( $fk['reference']['resource'] === $targetTable && count($fk['columnReference']) === 1 ) return $fk['columnReference'][0];
	}
	return null;
}

// Tables omitted from the per-language "owned rows" dump -- pivot tables
// (already in the questionnaire grids), plus morphology chain tables whose
// content is shown in curated form (exponents with one sample example each,
// not a flat examples.csv dump).
function cldf_language_profile_skip_tables($cldf, $display) {
	$skip = array_fill_keys($cldf->pivotTables(), true);
	$chain = cldf_morphology_chain($display);
	if ( $chain ) {
		$skip[$chain['via']] = true;
		if ( $chain['examplesTable'] ) $skip[$chain['examplesTable']] = true;
	}
	// Large lexeme graphs get a compact sample block instead.
	if ( isset($cldf->tablesByUrl['lexemes.csv']) ) $skip['lexemes.csv'] = true;
	return $skip;
}

// Optional lexemes.csv sample for a language (large graphs stay compact).
// Plugins may replace this via hooks.languageLexemesHtml (e.g. DeriNet chips).
function cldf_language_lexemes_html($cldf, $display, $langId, $sampleSize = 8) {
	$plugin = $display['hooks']['languageLexemesHtml'] ?? null;
	if ( is_callable($plugin) ) return $plugin($cldf, $display, $langId, $sampleSize);

	$lexTable = 'lexemes.csv';
	if ( !isset($cldf->tablesByUrl[$lexTable]) ) return "";
	$langCol = $cldf->roleColumn($lexTable, 'languageReference');
	if ( !$langCol ) return "";
	$rows = $cldf->find($lexTable, [$langCol => $langId], true);
	if ( !$rows ) return "";
	$pk = $cldf->primaryKey($lexTable)[0];
	usort($rows, fn($a, $b) => strcasecmp($a['Lemma'] ?? '', $b['Lemma'] ?? ''));
	$sample = array_slice($rows, 0, $sampleSize);
	$html = "<h2>" . htmlspecialchars($cldf->tableLabel($lexTable)) . " (" . count($rows) . ")</h2>";
	$html .= "<p><i>{%Lexical graph for this language (sample rows).}</i></p>";
	$html .= "<table><tr><th>{%Lemma}<th>POS<th>{%Parent}<th>RelType\n";
	foreach ( $sample as $row ) {
		$rid = $row[$pk];
		$lemma = $row['Lemma'] ?? $rid;
		$enriched = cldf_example_word_html($cldf, $display, $langId, $lemma, true);
		if ( !str_contains($enriched, '<a ') ) {
			$enriched = "<a href='" . cldf_viewlink($lexTable, $rid) . "'>" . $enriched . "</a>";
		}
		$html .= "<tr><td>" . $enriched;
		$html .= "<td>" . cldf_cell($row['POS'] ?? '');
		$parentId = $row['Parent_ID'] ?? '';
		if ( $parentId !== '' ) {
			$html .= "<td><a href='" . cldf_viewlink($lexTable, $parentId) . "'>" . cldf_cell($parentId) . "</a>";
		} else {
			$html .= "<td><span style='color:#bbb'>&ndash;</span>";
		}
		$html .= "<td>" . cldf_cell($row['RelType'] ?? '');
	}
	$html .= "</table>";
	if ( count($rows) > $sampleSize ) {
		$html .= "<p style='font-size:90%'><a href='" . cldf_tablelink($lexTable) . "'>{%Browse all} " . count($rows) . " {%lexemes} &raquo;</a></p>";
	}
	return $html;
}

// Every example word linked to one exponent (via exponent_patterns).
function cldf_examples_for_exponent($cldf, $display, $expId) {
	$chain = cldf_morphology_chain($display);
	if ( !$chain || !$chain['examplesTable'] || !$chain['examplesLinkCol'] ) return [];
	$viaTable = $chain['via'];
	$invLinkCol = $chain['inventoryLinkCol'];
	$exTable = $chain['examplesTable'];
	$exLinkCol = $chain['examplesLinkCol'];
	$exPk = $cldf->primaryKey($exTable)[0];
	$byId = [];
	foreach ( $cldf->find($viaTable, [$invLinkCol => $expId], true) as $mid ) {
		$midId = $mid[$cldf->primaryKey($viaTable)[0]];
		foreach ( $cldf->find($exTable, [$exLinkCol => $midId], true) as $ex ) {
			$byId[$ex[$exPk]] = $ex;
		}
	}
	$examples = array_values($byId);
	usort($examples, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
	return $examples;
}

// Exponent inventory for one language: one sample word pair per row, link
// out to the exponent record (or examples table) for the full set.
function cldf_language_exponents_html($cldf, $display, $langId) {
	$chain = cldf_morphology_chain($display);
	if ( !$chain ) return "";
	$invTable = $chain['inventory'];
	$langCol = $cldf->roleColumn($invTable, 'languageReference');
	if ( !$langCol ) return "";
	$owned = $cldf->find($invTable, [$langCol => $langId], true);
	if ( !$owned ) return "";
	usort($owned, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
	$pk = $cldf->primaryKey($invTable)[0];
	$exTable = $chain['examplesTable'];
	$invLabel = cldf_morphology_col_label($display, $cldf, $chain, 'inventory');
	$wordsLabel = cldf_morphology_col_label($display, $cldf, $chain, 'words');
	$totalExamples = 0;
	foreach ( $owned as $exp ) $totalExamples += count(cldf_examples_for_exponent($cldf, $display, $exp[$pk]));

	$html = "<h2>" . htmlspecialchars($cldf->tableLabel($invTable)) . " (" . count($owned) . ")</h2>";
	$html .= "<p><i>{%One sample word pair per exponent; open an exponent for all patterns and examples.}</i></p>";
	$ftCol = 'Formation_Type_ID';
	$ftTable = cldf_fk_target($cldf, $invTable, $ftCol);
	$ftFkmap = $ftTable ? cldf_fk_map($cldf, $invTable) : [];
	$html .= "<table><tr><th>" . cldf_cell($invLabel) . "<th>{%Formation type}<th>" . cldf_cell($wordsLabel) . "\n";
	foreach ( $owned as $exp ) {
		$eid = $exp[$pk];
		$examples = cldf_examples_for_exponent($cldf, $display, $eid);
		$html .= "<tr><td><a href='" . cldf_viewlink($invTable, $eid) . "'><b>" . cldf_cell(cldf_label($exp, $eid)) . "</b></a>";
		$html .= "<td>" . ( $ftCol && isset($exp[$ftCol]) && $exp[$ftCol] !== ''
			? cldf_render_cell($cldf, $invTable, $ftCol, $exp, false, $ftFkmap)
			: "<span style='color:#bbb'>&ndash;</span>" );
		$html .= "<td>";
		if ( $examples && $exTable ) {
			$ex = $examples[0];
			$exId = $ex[$cldf->primaryKey($exTable)[0]];
			$html .= "<a href='" . cldf_viewlink($exTable, $exId) . "'>"
				. cldf_example_text($cldf, $display, $exTable, $ex, true) . "</a>";
			$rest = count($examples) - 1;
			if ( $rest > 0 ) {
				$html .= " <span style='font-size:85%; color:#888'>"
					. "<a href='" . cldf_viewlink($invTable, $eid) . "'>(+" . $rest . " {%more})</a></span>";
			}
		} else {
			$html .= "<span style='color:#bbb'>&ndash;</span>";
		}
		$html .= "</tr>";
	}
	$html .= "</table>";
	if ( $exTable ) {
		$langColEx = $cldf->roleColumn($exTable, 'languageReference');
		$allForLang = $langColEx ? count($cldf->find($exTable, [$langColEx => $langId], true)) : $totalExamples;
		if ( $allForLang > count($owned) ) {
			$html .= "<p style='font-size:90%'><a href='" . cldf_tablelink($exTable) . "'>{%Browse all} $allForLang {%example words} &raquo;</a></p>";
		}
	}
	return $html;
}

// Guided per-language profile: every configured grid (or the generic
// flat fallback) joined to this language's coded values, plus (if this
// dataset happens to have a table whose own languageReference makes it
// "belong to" this language and ISN'T one of the pivot tables already
// shown -- e.g. morpho-ufal's exponents.csv) a simple inventory table of
// those rows. Appended after act=view's generic property table when
// viewing a LanguageTable record.
function cldf_language_profile_html($cldf, $display, $langRow) {
	$langId = $langRow['ID'];
	$html = "";
	$pivotRows = cldf_pivot_rows_for_language($cldf, $langId);
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$gridSpecs = cldf_grid_specs($display);
	if ( $gridSpecs && count($gridSpecs) > 1 ) {
		$html .= "<p><i>{%Questionnaire overview (generated from coded patterns in this dataset -- not a separate questionnaire table).}</i></p>";
	}

	// Questionnaire grids first -- the core typological content for this language.
	foreach ( $gridSpecs as $spec ) {
		$params = cldf_grid_params($cldf, $display, $spec); // already filter-restricted per the spec
		$byParam = [];
		foreach ( $pivotRows as $r ) $byParam[$r['param']['ID']] = $r;
		$ordered = cldf_grid_order($params, $spec);
		$ordered = array_values(array_filter($ordered, fn($o) => isset($byParam[$o['param']['ID']])));
		if ( !$ordered ) continue;

		$html .= "<h2>" . htmlspecialchars($spec['label'] ?? $spec['id'] ?? '{%Parameters}') . "</h2>";
		$showGroupCol = (bool) array_filter($ordered, fn($o) => cldf_group_label_visible($o['groupLabel'] ?? null));
		$html .= "<table><tr>" . ( $showGroupCol ? "<th>{%Group}" : "" ) . "<th>{%Parameter}<th>{%Available}\n";
		foreach ( $ordered as $o ) {
			$p = $o['param'];
			$pivot = $byParam[$p['ID']];
			$html .= "<tr>";
			if ( $showGroupCol ) $html .= "<td>" . ( cldf_group_label_visible($o['groupLabel'] ?? null) ? "<b>" . $o['groupLabel'] . "</b>" : "" );
			// Language-scoped pattern link when the parameter view supports cldf_lang.
			$paramHref = function_exists('cldf_parameter_lang_url')
				? cldf_parameter_lang_url($paramTable, $p['ID'], $langId)
				: cldf_viewlink($paramTable, $p['ID']);
			$html .= "<td><a href='" . $paramHref . "'>" . $o['rowLabel'] . "</a>";
			$html .= "<td>" . cldf_value_cell($cldf, $display, $pivot['table'], $pivot['value']);
		}
		$html .= "</table>";
	}

	// Affix inventory next (still questionnaire-adjacent).
	$skipTables = cldf_language_profile_skip_tables($cldf, $display);
	$morphChain = cldf_morphology_chain($display);
	$invTable = $morphChain ? $morphChain['inventory'] : null;
	if ( $invTable ) {
		$invHtml = cldf_language_exponents_html($cldf, $display, $langId);
		if ( $invHtml ) $html .= $invHtml;
	}
	foreach ( $cldf->tablesByUrl as $ownTable => $schema ) {
		if ( isset($skipTables[$ownTable]) ) continue;
		if ( $invTable && $ownTable === $invTable ) continue;
		$langCol = $cldf->roleColumn($ownTable, 'languageReference');
		if ( !$langCol ) continue;
		$owned = $cldf->find($ownTable, [$langCol => $langId], true);
		if ( !$owned ) continue;
		usort($owned, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
		$fkmap = cldf_fk_map($cldf, $ownTable);
		$cols = array_keys($owned[0]);
		$html .= "<h2>" . htmlspecialchars($cldf->tableLabel($ownTable)) . " (" . count($owned) . ")</h2>";
		if ( isset($display['drilldowns'][$ownTable]) ) {
			$html .= "<p><i>{%Click one to see every pattern it realizes and its example words.}</i></p>";
		}
		$html .= "<table><tr>"; foreach ( $cols as $c ) $html .= "<th>" . htmlspecialchars($c); $html .= "\n";
		foreach ( $owned as $row ) {
			$rid = $row[$cldf->primaryKey($ownTable)[0]];
			$html .= "<tr>";
			foreach ( $cols as $i => $c ) {
				$html .= "<td>";
				if ( $i == 0 ) $html .= "<a href='" . cldf_viewlink($ownTable, $rid) . "'><b>" . cldf_cell(cldf_label($row, $rid)) . "</b></a>";
				else $html .= cldf_render_cell($cldf, $ownTable, $c, $row, false, $fkmap);
			}
		}
		$html .= "</table>";
	}

	// External lexical resources + local lexeme attestations last.
	$html .= cldf_language_external_resources_html($cldf, $display, $langId);
	if ( function_exists('cldf_uder_language_derisearch_hint_html') ) {
		$html .= cldf_uder_language_derisearch_hint_html($cldf, $display, $langId);
	}
	$html .= cldf_language_lexemes_html($cldf, $display, $langId);

	return $html;
}

// Normalized morphology chain from display.json (set in cldf_enrich_display).
function cldf_morphology_chain($display) {
	return $display['morphologyChain'] ?? null;
}

function cldf_morphology_parse_config($cldf, $m) {
	try {
		$inventory = $cldf->resolveTableName($m['inventory'] ?? $m['table'] ?? '');
		$via = $cldf->resolveTableName($m['via'] ?? '');
	} catch ( CLDFException $e ) {
		return null;
	}
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	if ( !$inventory || !$via || !$paramTable ) return null;
	$inventoryLinkCol = $m['inventoryLink'] ?? $m['inventoryColumn'] ?? cldf_fk_column_to($cldf, $via, $inventory);
	$parameterLinkCol = $m['parameterLink'] ?? $m['parameterColumn'] ?? cldf_fk_column_to($cldf, $via, $paramTable);
	$examplesTable = null;
	$examplesLinkCol = null;
	$exCfg = $m['examples'] ?? null;
	if ( is_array($exCfg) && ( $exCfg['table'] ?? $exCfg['via'] ?? '' ) ) {
		try {
			$examplesTable = $cldf->resolveTableName($exCfg['table'] ?? $exCfg['via']);
			$examplesLinkCol = $exCfg['linkColumn'] ?? $exCfg['viaColumn'] ?? cldf_fk_column_to($cldf, $examplesTable, $via);
		} catch ( CLDFException $e ) { /* no example table */ }
	}
	if ( !$inventoryLinkCol || !$parameterLinkCol ) return null;
	return [
		'inventory' => $inventory,
		'via' => $via,
		'inventoryLinkCol' => $inventoryLinkCol,
		'parameterLinkCol' => $parameterLinkCol,
		'examplesTable' => $examplesTable,
		'examplesLinkCol' => $examplesLinkCol,
		'labels' => [
			'drilldown' => $m['drilldownLabel'] ?? null,
			'reverse' => $m['reverseLabel'] ?? null,
			'inventory' => $m['inventoryLabel'] ?? null,
		],
	];
}

function cldf_morphology_from_drilldown($cldf, $inventory, $d) {
	try {
		$via = $cldf->resolveTableName($d['via']);
	} catch ( CLDFException $e ) {
		return null;
	}
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$inventoryLinkCol = $d['linkColumn'] ?? cldf_fk_column_to($cldf, $via, $inventory);
	$parameterLinkCol = $d['groupByResolved'] ?? ( $paramTable ? cldf_fk_column_to($cldf, $via, $paramTable) : null );
	$child = $d['children'] ?? null;
	$examplesTable = null;
	$examplesLinkCol = null;
	if ( $child ) {
		try {
			$examplesTable = $cldf->resolveTableName($child['via'] ?? '');
			$examplesLinkCol = $child['linkColumn'] ?? cldf_fk_column_to($cldf, $examplesTable, $via);
		} catch ( CLDFException $e ) { /* no examples */ }
	}
	if ( !$inventoryLinkCol || !$parameterLinkCol ) return null;
	return [
		'inventory' => $inventory,
		'via' => $via,
		'inventoryLinkCol' => $inventoryLinkCol,
		'parameterLinkCol' => $parameterLinkCol,
		'examplesTable' => $examplesTable,
		'examplesLinkCol' => $examplesLinkCol,
		'labels' => [
			'drilldown' => $d['label'] ?? null,
			'reverse' => $d['reverseLabel'] ?? null,
			'inventory' => null,
		],
	];
}

function cldf_build_morphology_chain($cldf, $display) {
	if ( !empty($display['morphology']) && is_array($display['morphology']) ) {
		$chain = cldf_morphology_parse_config($cldf, $display['morphology']);
		if ( $chain ) return $chain;
	}
	foreach ( $display['drilldowns'] ?? [] as $inventory => $d ) {
		$chain = cldf_morphology_from_drilldown($cldf, $inventory, $d);
		if ( $chain ) return $chain;
	}
	return null;
}

function cldf_sync_drilldown_from_morphology($cldf, &$display) {
	$chain = $display['morphologyChain'] ?? null;
	if ( !$chain || empty($display['morphology']) ) return;
	$inv = $chain['inventory'];
	if ( isset($display['drilldowns'][$inv]) ) return;
	$child = null;
	if ( $chain['examplesTable'] ) {
		$child = ['via' => $chain['examplesTable']];
		if ( $chain['examplesLinkCol'] ) $child['linkColumn'] = $chain['examplesLinkCol'];
	}
	$rowPer = $display['morphology']['drilldownRowPer'] ?? null;
	$display['drilldowns'][$inv] = [
		'table' => $inv,
		'via' => $chain['via'],
		'linkColumn' => $chain['inventoryLinkCol'],
		'groupByResolved' => $chain['parameterLinkCol'],
		'children' => $child,
		'label' => $chain['labels']['drilldown'] ?? null,
		'reverseLabel' => $chain['labels']['reverse'] ?? null,
		'rowPer' => $rowPer,
	];
}

function cldf_inventory_url($paramTable, $paramId, $langId = null) {
	$url = "index.php?action=cldf&act=inventory&tid=" . urlencode($paramTable) . "&id=" . urlencode($paramId);
	if ( $langId ) $url .= "&cldf_lang=" . urlencode($langId);
	return $url;
}

/** Pattern (parameter) record view, optionally scoped to one language. */
function cldf_parameter_lang_url($paramTable, $paramId, $langId = null) {
	$url = cldf_viewlink($paramTable, $paramId);
	if ( $langId ) $url .= "&cldf_lang=" . urlencode($langId);
	return $url;
}

function cldf_inventory_link_label($display, $cldf, $chain) {
	$tpl = $display['parameterView']['inventoryLinkLabel'] ?? '{%All %inventory for this parameter »}';
	$name = cldf_morphology_plain_label($chain['labels']['inventory'] ?? $cldf->tableLabel($chain['inventory']));
	return str_replace('%inventory', $name, $tpl);
}

function cldf_morphology_plain_label($label) {
	if ( preg_match('/^\{%(.+)\}$/', $label, $m) ) return $m[1];
	return $label;
}

// Column / section labels for morphology views -- driven by display.json.
function cldf_morphology_col_label($display, $cldf, $chain, $role) {
	$pv = $display['parameterView'] ?? [];
	$m = $display['morphology'] ?? [];
	if ( $role === 'inventory' ) {
		return $pv['inventoryColumn']
			?? $chain['labels']['inventory']
			?? $cldf->tableLabel($chain['inventory']);
	}
	if ( $role === 'words' ) {
		return $pv['wordsColumn']
			?? $m['wordsColumnLabel']
			?? '{%Word pairs}';
	}
	if ( $role === 'coding' ) {
		return $pv['codingExampleColumn'] ?? '{%Coding example}';
	}
	if ( $role === 'inventoryHeading' ) {
		return $m['inventoryHeadingLabel'] ?? '{%Realizations for this parameter}';
	}
	return '';
}

function cldf_pivot_coding_example_html($cldf, $display, $pivotRow) {
	$resolved = $cldf->resolve($pivotRow['table'], $pivotRow['value']);
	$exampleCol = $cldf->roleColumn($pivotRow['table'], 'exampleReference');
	$ex = $exampleCol ? ($resolved['_ref_' . $exampleCol] ?? null) : null;
	$exTable = $exampleCol ? cldf_fk_target($cldf, $pivotRow['table'], $exampleCol) : null;
	if ( !$ex || !$exTable ) return "<span style='color:#bbb'>&ndash;</span>";
	$exId = $ex[$cldf->primaryKey($exTable)[0]];
	return "<a href='" . cldf_viewlink($exTable, $exId) . "'>"
		. cldf_example_text($cldf, $display, $exTable, $ex, true) . "</a>";
}

// Collect exponent + example data via exponentfunctions (optional filters).
function cldf_morphology_collect($cldf, $display, $viaFilter, $langId = null) {
	$chain = cldf_morphology_chain($display);
	if ( !$chain ) return [];
	$viaTable = $chain['via'];
	$invTable = $chain['inventory'];
	$invLinkCol = $chain['inventoryLinkCol'];
	$exTable = $chain['examplesTable'];
	$exLinkCol = $chain['examplesLinkCol'];
	$langCol = $cldf->roleColumn($invTable, 'languageReference');
	$invPk = $cldf->primaryKey($invTable)[0];
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;

	$byKey = [];
	foreach ( $cldf->rows($viaTable) as $mid ) {
		foreach ( $viaFilter as $col => $val ) {
			if ( str_starts_with($col, '_') ) continue;
			if ( $val === '' || $val === null ) {
				if ( ($mid[$col] ?? '') !== '' ) { continue 2; }
			} else if ( ($mid[$col] ?? '') !== $val ) {
				continue 2;
			}
		}
		$invId = $mid[$invLinkCol] ?? '';
		if ( !$invId ) continue;
		$inv = $cldf->get($invTable, $invId);
		if ( !$inv ) continue;
		$rowLangId = $langCol ? ($inv[$langCol] ?? '') : '';
		if ( $langId && $rowLangId !== $langId ) continue;
		$lang = ( $langTable && $rowLangId ) ? $cldf->get($langTable, $rowLangId) : null;
		$key = $rowLangId . "\t" . $invId;
		if ( !isset($byKey[$key]) ) {
			$byKey[$key] = [
				'lang' => $lang,
				'langId' => $rowLangId,
				'inventory' => $inv,
				'invTable' => $invTable,
				'examples' => [],
			];
		}
		if ( $exTable && $exLinkCol ) {
			$midPk = implode("\t", array_map(fn($c) => $mid[$c] ?? '', $cldf->primaryKey($viaTable)));
			foreach ( $cldf->find($exTable, [$exLinkCol => $midPk], true) as $child ) {
				$byKey[$key]['examples'][$child[$cldf->primaryKey($exTable)[0]]] = $child;
			}
		}
	}
	$out = array_values($byKey);
	foreach ( $out as &$entry ) $entry['examples'] = array_values($entry['examples']);
	unset($entry);
	usort($out, function($a, $b) use ($cldf, $invPk) {
		$cmp = strcasecmp($a['lang']['Name'] ?? $a['langId'], $b['lang']['Name'] ?? $b['langId']);
		if ( $cmp !== 0 ) return $cmp;
		return strcasecmp(cldf_label($a['inventory'], $a['inventory'][$invPk]), cldf_label($b['inventory'], $b['inventory'][$invPk]));
	});
	return $out;
}

function cldf_morphology_by_exponent($cldf, $display, $paramId, $langId = null) {
	$paramCol = cldf_morphology_chain($display)['parameterLinkCol'] ?? 'Parameter_ID';
	return cldf_morphology_collect($cldf, $display, [$paramCol => $paramId], $langId);
}

function cldf_morphology_by_function($cldf, $display, $functionId, $process, $langId = null) {
	return cldf_morphology_collect($cldf, $display, [
		'Function_ID' => $functionId,
		'Process' => $process,
	], $langId);
}

// Flat rows for a parameter page -- granularity from parameterView.rowPer
// ("example", "exponent", or "language") when a morphology chain exists.
function cldf_parameter_detail_rows($cldf, $display, $paramId) {
	$pivotRows = cldf_pivot_rows_for_parameter($cldf, $paramId);
	usort($pivotRows, fn($a, $b) => strcasecmp($a['lang']['Name'] ?? '', $b['lang']['Name'] ?? ''));
	$chain = cldf_morphology_chain($display);
	$rowPer = $display['parameterView']['rowPer'] ?? 'example';
	$entries = $chain ? cldf_morphology_by_exponent($cldf, $display, $paramId) : [];
	$byLang = [];
	foreach ( $entries as $e ) $byLang[$e['langId']][] = $e;
	$rows = [];

	foreach ( $pivotRows as $pr ) {
		$langId = $pr['lang']['ID'];
		$langEntries = $byLang[$langId] ?? [];
		$added = false;

		if ( $chain && $langEntries ) {
			if ( $rowPer === 'language' ) {
				$rows[] = ['pivot' => $pr, 'inventory' => null, 'invTable' => $chain['inventory'], 'example' => null, 'exampleTable' => $chain['examplesTable']];
				$added = true;
			} else {
				foreach ( $langEntries as $entry ) {
					$invTable = $entry['invTable'];
					$exTable = $chain['examplesTable'];
					if ( $rowPer === 'exponent' || !$entry['examples'] ) {
						$rows[] = ['pivot' => $pr, 'inventory' => $entry['inventory'], 'invTable' => $invTable, 'example' => null, 'exampleTable' => $exTable];
						$added = true;
					} else {
						foreach ( $entry['examples'] as $ex ) {
							$rows[] = ['pivot' => $pr, 'inventory' => $entry['inventory'], 'invTable' => $invTable, 'example' => $ex, 'exampleTable' => $exTable];
							$added = true;
						}
					}
				}
			}
		}

		if ( !$added ) {
			$rows[] = ['pivot' => $pr, 'inventory' => null, 'invTable' => null, 'example' => null, 'exampleTable' => null];
		}
	}
	return $rows;
}

// Guided per-parameter view: languages with availability, exponents, and
// examples in one table -- one row per exponent-linked example (several
// rows per language when several exponents or example words apply).
function cldf_parameter_crosslang_html($cldf, $display, $paramRow) {
	$pid = $paramRow['ID'];
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$focusLang = trim((string)($_GET['cldf_lang'] ?? ''));
	$pivotRows = cldf_pivot_rows_for_parameter($cldf, $pid);
	$detailRows = cldf_parameter_detail_rows($cldf, $display, $pid);
	if ( $focusLang !== '' ) {
		$detailRows = array_values(array_filter($detailRows, fn($dr) => ($dr['pivot']['lang']['ID'] ?? '') === $focusLang));
		$pivotRows = array_values(array_filter($pivotRows, fn($pr) => ($pr['lang']['ID'] ?? '') === $focusLang));
	}
	$chain = cldf_morphology_chain($display);
	$hasMorph = (bool)$chain;

	$posCount = $display['positiveValues']
		? count(array_filter($pivotRows, function($r) use ($cldf, $display) {
			$resolved = $cldf->resolve($r['table'], $r['value']);
			$codeCol = $cldf->roleColumn($r['table'], 'codeReference');
			$codeRow = $codeCol ? ($resolved['_ref_' . $codeCol] ?? null) : null;
			$valueCol = $cldf->roleColumn($r['table'], 'value') ?: 'Value';
			$label = strtolower(trim($codeRow['Name'] ?? ($r['value'][$valueCol] ?? '')));
			return in_array($label, $display['positiveValues'], true);
		}))
		: null;

	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;

	// Single-language pattern view: skip the cross-language "Languages" block
	// (scope chrome already lives in lexical attestations / URL). Show only
	// coding + exponents + examples for this language.
	if ( $focusLang !== '' ) {
		if ( !$detailRows ) {
			return "<p><i>{%No rows for this language filter.}</i>"
				. ( $paramTable ? " <a href='" . cldf_parameter_lang_url($paramTable, $pid) . "'>{%Show all languages}</a>" : "" )
				. "</p>";
		}
		$chain = $chain ?: cldf_morphology_chain($display);
		$hasMorph = (bool)$chain;
		$invTable = $chain['inventory'] ?? null;
		$invPk = $invTable ? $cldf->primaryKey($invTable)[0] : null;
		$invColLabel = $hasMorph ? cldf_morphology_col_label($display, $cldf, $chain, 'inventory') : '';
		$wordsColLabel = $hasMorph ? cldf_morphology_col_label($display, $cldf, $chain, 'words') : cldf_morphology_col_label($display, $cldf, $chain, 'coding');
		$codingColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'coding');
		$rowPer = $display['parameterView']['rowPer'] ?? 'example';
		$invCounts = [];
		$invShown = [];
		if ( $hasMorph && $rowPer === 'example' && $invPk ) {
			foreach ( $detailRows as $dr ) {
				$iid = $dr['inventory'] ? ($dr['inventory'][$invPk] ?? '') : '';
				$invCounts[$iid] = ($invCounts[$iid] ?? 0) + 1;
			}
		}
		$pr0 = $detailRows[0]['pivot'];
		$html = "<h2>{%Coding and exponents}</h2>";
		$html .= "<p>{%Available}: " . cldf_value_cell($cldf, $display, $pr0['table'], $pr0['value'], false);
		if ( $hasMorph ) {
			$html .= " &bull; {%Coding example}: " . cldf_pivot_coding_example_html($cldf, $display, $pr0);
			if ( $paramTable ) {
				$html .= " &bull; <a href='" . cldf_inventory_url($paramTable, $pid, $focusLang) . "'>{%All exponents} &raquo;</a>";
			}
		}
		$html .= "</p>";
		if ( !$hasMorph ) return $html;

		$html .= "<table><tr><th>" . cldf_cell($invColLabel) . "<th>" . cldf_cell($wordsColLabel) . "\n";
		foreach ( $detailRows as $dr ) {
			$iid = $dr['inventory'] ? ($dr['inventory'][$invPk] ?? '') : '';
			$html .= "<tr>";
			if ( $rowPer === 'example' ) {
				if ( empty($invShown[$iid]) ) {
					$span = $invCounts[$iid] ?? 1;
					$html .= "<td rowspan='$span'>";
					if ( $dr['inventory'] ) {
						$html .= "<a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($dr['inventory'], $iid)) . "</b></a>";
					} else {
						$html .= "<span style='color:#bbb'>&ndash;</span>";
					}
					$html .= "</td>";
					$invShown[$iid] = true;
				}
			} else {
				$html .= "<td>";
				if ( $dr['inventory'] ) {
					$html .= "<a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($dr['inventory'], $iid)) . "</b></a>";
				} else {
					$html .= "<span style='color:#bbb'>&ndash;</span>";
				}
				$html .= "</td>";
			}
			$html .= "<td>";
			if ( $dr['example'] && $dr['exampleTable'] ) {
				$ex = $dr['example'];
				$exId = $ex[$cldf->primaryKey($dr['exampleTable'])[0]];
				$html .= "<a href='" . cldf_viewlink($dr['exampleTable'], $exId) . "'>"
					. cldf_example_text($cldf, $display, $dr['exampleTable'], $ex, true) . "</a>";
			} else {
				$html .= "<span style='color:#bbb'>&ndash;</span>";
			}
			$html .= "</td></tr>";
		}
		$html .= "</table>";
		return $html;
	}

	$html = "<h2>{%Languages}</h2>";
	$html .= "<p>" . count($pivotRows) . " {%languages coded}"
		. ( $posCount !== null && count($pivotRows) ? " &bull; <b>$posCount</b> {%have it}, <b>" . (count($pivotRows) - $posCount) . "</b> {%don't}" : "" ) . "</p>";
	$html .= cldf_parameter_map_html($cldf, $display, $pivotRows);
	if ( $hasMorph && $paramTable ) {
		$html .= "<p><a href='" . cldf_inventory_url($paramTable, $pid) . "'><b>" . cldf_inventory_link_label($display, $cldf, $chain) . "</b></a></p>";
	}
	if ( !$detailRows ) {
		$html .= "<p><i>{%No rows for this language filter.}</i></p>";
		return $html;
	}

	$langGrouping = $display['languageGrouping'];
	$invTable = $chain['inventory'] ?? null;
	$invPk = $invTable ? $cldf->primaryKey($invTable)[0] : null;

	$langCounts = [];
	foreach ( $detailRows as $dr ) {
		$lid = $dr['pivot']['lang']['ID'];
		$langCounts[$lid] = ($langCounts[$lid] ?? 0) + 1;
	}
	$langShown = [];
	$rowPer = $display['parameterView']['rowPer'] ?? 'example';
	$invCounts = [];
	$invShown = [];
	if ( $hasMorph && $rowPer === 'example' && $invPk ) {
		foreach ( $detailRows as $dr ) {
			$lid = $dr['pivot']['lang']['ID'];
			$iid = $dr['inventory'] ? ($dr['inventory'][$invPk] ?? '') : '';
			$ik = $lid . "\t" . $iid;
			$invCounts[$ik] = ($invCounts[$ik] ?? 0) + 1;
		}
	}

	$invColLabel = $hasMorph ? cldf_morphology_col_label($display, $cldf, $chain, 'inventory') : '';
	$wordsColLabel = $hasMorph ? cldf_morphology_col_label($display, $cldf, $chain, 'words') : cldf_morphology_col_label($display, $cldf, $chain, 'coding');
	$codingColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'coding');

	$html .= "<table><tr><th>{%Language}";
	if ( $langGrouping ) $html .= "<th>{%Group}";
	$html .= "<th>{%Available}";
	if ( $hasMorph ) $html .= "<th>" . cldf_cell($codingColLabel);
	if ( $hasMorph ) $html .= "<th>" . cldf_cell($invColLabel);
	$html .= "<th>" . cldf_cell($wordsColLabel) . "\n";

	foreach ( $detailRows as $dr ) {
		$pr = $dr['pivot'];
		$lang = $pr['lang'];
		$lid = $lang['ID'];
		$html .= "<tr>";

		if ( empty($langShown[$lid]) ) {
			$span = $langCounts[$lid];
			$html .= "<td rowspan='$span'><a href='" . cldf_viewlink($langTable, $lid) . "'>" . cldf_cell($lang['Name']) . "</a>";
			if ( $hasMorph && $paramTable ) {
				if ( $focusLang === '' ) {
					$html .= "<br><a href='" . cldf_parameter_lang_url($paramTable, $pid, $lid) . "' style='font-size:85%'><b>{%This pattern in this language} &raquo;</b></a>";
				}
				$html .= "<br><a href='" . cldf_inventory_url($paramTable, $pid, $lid) . "' style='font-size:85%'>{%Exponents in this language} &raquo;</a>";
			}
			$html .= "</td>";
			if ( $langGrouping ) {
				$html .= "<td rowspan='$span'>" . cldf_cell(implode(' / ', array_filter(array_map(fn($c) => $lang[$c] ?? '', $langGrouping)))) . "</td>";
			}
			$html .= "<td rowspan='$span'>" . cldf_value_cell($cldf, $display, $pr['table'], $pr['value'], false) . "</td>";
			if ( $hasMorph ) {
				$html .= "<td rowspan='$span'>" . cldf_pivot_coding_example_html($cldf, $display, $pr) . "</td>";
			}
			$langShown[$lid] = true;
		}

		if ( $hasMorph ) {
			$iid = $dr['inventory'] ? ($dr['inventory'][$invPk] ?? '') : '';
			$ik = $lid . "\t" . $iid;
			if ( $rowPer === 'example' ) {
				if ( empty($invShown[$ik]) ) {
					$span = $invCounts[$ik];
					$html .= "<td rowspan='$span'>";
					if ( $dr['inventory'] ) {
						$html .= "<a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($dr['inventory'], $iid)) . "</b></a>";
					} else {
						$html .= "<span style='color:#bbb'>&ndash;</span>";
					}
					$html .= "</td>";
					$invShown[$ik] = true;
				}
			} else {
				$html .= "<td>";
				if ( $dr['inventory'] ) {
					$html .= "<a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($dr['inventory'], $iid)) . "</b></a>";
				} else {
					$html .= "<span style='color:#bbb'>&ndash;</span>";
				}
				$html .= "</td>";
			}
		}

		$html .= "<td>";
		if ( $dr['example'] && $dr['exampleTable'] ) {
			$ex = $dr['example'];
			$exId = $ex[$cldf->primaryKey($dr['exampleTable'])[0]];
			$html .= "<a href='" . cldf_viewlink($dr['exampleTable'], $exId) . "'>"
				. cldf_example_text($cldf, $display, $dr['exampleTable'], $ex, true) . "</a>";
		} else if ( !$hasMorph ) {
			$html .= cldf_pivot_coding_example_html($cldf, $display, $pr);
		} else {
			$html .= "<span style='color:#bbb'>&ndash;</span>";
		}
		$html .= "</td>";
		$html .= "</tr>";
	}
	$html .= "</table>";
	return $html;
}

function cldf_function_detail_rows($cldf, $display, $functionId, $process) {
	$pivotRows = cldf_pivot_rows_for_function_process($cldf, $display, $functionId, $process);
	usort($pivotRows, fn($a, $b) => strcasecmp($a['lang']['Name'] ?? '', $b['lang']['Name'] ?? ''));
	$rowPer = $display['parameterView']['rowPer'] ?? 'example';
	$entries = cldf_morphology_by_function($cldf, $display, $functionId, $process);
	$chain = cldf_morphology_chain($display);
	$byLang = [];
	foreach ( $entries as $e ) $byLang[$e['langId']][] = $e;
	$rows = [];
	foreach ( $pivotRows as $pr ) {
		$langId = $pr['lang']['ID'];
		$langEntries = $byLang[$langId] ?? [];
		$added = false;
		if ( $chain && $langEntries ) {
			if ( $rowPer === 'language' ) {
				$rows[] = ['pivot' => $pr, 'inventory' => null, 'invTable' => $chain['inventory'], 'example' => null, 'exampleTable' => $chain['examplesTable']];
				$added = true;
			} else {
				foreach ( $langEntries as $entry ) {
					$invTable = $entry['invTable'];
					$exTable = $chain['examplesTable'];
					if ( $rowPer === 'exponent' || !$entry['examples'] ) {
						$rows[] = ['pivot' => $pr, 'inventory' => $entry['inventory'], 'invTable' => $invTable, 'example' => null, 'exampleTable' => $exTable];
						$added = true;
					} else {
						foreach ( $entry['examples'] as $ex ) {
							$rows[] = ['pivot' => $pr, 'inventory' => $entry['inventory'], 'invTable' => $invTable, 'example' => $ex, 'exampleTable' => $exTable];
							$added = true;
						}
					}
				}
			}
		}
		if ( !$added ) {
			$rows[] = ['pivot' => $pr, 'inventory' => null, 'invTable' => null, 'example' => null, 'exampleTable' => null];
		}
	}
	return $rows;
}

function cldf_function_process_crosslang_html($cldf, $display, $functionRow, $process) {
	$functionId = $functionRow['ID'];
	$fnTable = cldf_functions_table($cldf, $display);
	$pivotRows = cldf_pivot_rows_for_function_process($cldf, $display, $functionId, $process);
	$detailRows = cldf_function_detail_rows($cldf, $display, $functionId, $process);
	$chain = cldf_morphology_chain($display);
	$hasMorph = (bool)$chain;
	$fvTable = cldf_function_values_table($cldf, $display);

	$html = "<h2>{%Languages} &mdash; " . cldf_cell($process) . "</h2>";
	$html .= "<p>" . count($pivotRows) . " {%languages coded}</p>";
	if ( $hasMorph && $fnTable ) {
		$label = $display['functions']['inventoryHeadingLabel'] ?? '{%Realizations for this function}';
		$html .= "<p><a href='" . cldf_function_inventory_url($functionId, $process) . "'><b>" . cldf_cell($label) . " &raquo;</b></a></p>";
	}
	if ( !$detailRows ) return $html;

	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	$langGrouping = $display['languageGrouping'];
	$invTable = $chain['inventory'] ?? null;
	$invPk = $invTable ? $cldf->primaryKey($invTable)[0] : null;
	$langCounts = [];
	foreach ( $detailRows as $dr ) $langCounts[$dr['pivot']['lang']['ID']] = ($langCounts[$dr['pivot']['lang']['ID']] ?? 0) + 1;
	$langShown = [];
	$rowPer = $display['parameterView']['rowPer'] ?? 'example';
	$invCounts = [];
	$invShown = [];
	if ( $hasMorph && $rowPer === 'example' && $invPk ) {
		foreach ( $detailRows as $dr ) {
			$ik = $dr['pivot']['lang']['ID'] . "\t" . ($dr['inventory'][$invPk] ?? '');
			$invCounts[$ik] = ($invCounts[$ik] ?? 0) + 1;
		}
	}
	$invColLabel = $hasMorph ? cldf_morphology_col_label($display, $cldf, $chain, 'inventory') : '';
	$wordsColLabel = $hasMorph ? cldf_morphology_col_label($display, $cldf, $chain, 'words') : '{%Coding example}';

	$html .= "<table><tr><th>{%Language}";
	if ( $langGrouping ) $html .= "<th>{%Group}";
	$html .= "<th>{%Available}";
	if ( $hasMorph ) $html .= "<th>" . cldf_cell($invColLabel) . "<th>" . cldf_cell($wordsColLabel) . "\n";

	foreach ( $detailRows as $dr ) {
		$pr = $dr['pivot'];
		$lang = $pr['lang'];
		$lid = $lang['ID'];
		$html .= "<tr>";
		if ( empty($langShown[$lid]) ) {
			$span = $langCounts[$lid];
			$html .= "<td rowspan='$span'><a href='" . cldf_viewlink($langTable, $lid) . "'>" . cldf_cell($lang['Name']) . "</a>";
			if ( $hasMorph ) {
				$html .= "<br><a href='" . cldf_function_inventory_url($functionId, $process, $lid) . "' style='font-size:85%'>{%All in this language} &raquo;</a>";
			}
			$html .= "</td>";
			if ( $langGrouping ) {
				$html .= "<td rowspan='$span'>" . cldf_cell(implode(' / ', array_filter(array_map(fn($c) => $lang[$c] ?? '', $langGrouping)))) . "</td>";
			}
			$html .= "<td rowspan='$span'>" . cldf_function_value_cell($cldf, $display, $fvTable, $pr['value'], false) . "</td>";
			$langShown[$lid] = true;
		}
		if ( $hasMorph ) {
			$iid = $dr['inventory'] ? ($dr['inventory'][$invPk] ?? '') : '';
			$ik = $lid . "\t" . $iid;
			if ( $rowPer === 'example' ) {
				if ( empty($invShown[$ik]) ) {
					$html .= "<td rowspan='" . $invCounts[$ik] . "'>";
					if ( $dr['inventory'] ) {
						$html .= "<a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($dr['inventory'], $iid)) . "</b></a>";
					} else $html .= "<span style='color:#bbb'>&ndash;</span>";
					$html .= "</td>";
					$invShown[$ik] = true;
				}
			} else {
				$html .= "<td>";
				if ( $dr['inventory'] ) {
					$html .= "<a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($dr['inventory'], $iid)) . "</b></a>";
				} else $html .= "<span style='color:#bbb'>&ndash;</span>";
				$html .= "</td>";
			}
		}
		$html .= "<td>";
		if ( $dr['example'] && $dr['exampleTable'] ) {
			$exId = $dr['example'][$cldf->primaryKey($dr['exampleTable'])[0]];
			$html .= "<a href='" . cldf_viewlink($dr['exampleTable'], $exId) . "'>"
				. cldf_example_text($cldf, $display, $dr['exampleTable'], $dr['example'], true) . "</a>";
		} else $html .= "<span style='color:#bbb'>&ndash;</span>";
		$html .= "</td></tr>";
	}
	$html .= "</table>";
	return $html;
}

function cldf_function_profile_html($cldf, $display, $functionRow) {
	$functionId = $functionRow['ID'];
	$processes = [];
	$fvTable = cldf_function_values_table($cldf, $display);
	if ( !$fvTable ) return "";
	foreach ( $cldf->find($fvTable, ['Function_ID' => $functionId], true) as $v ) {
		$p = $v['Process'] ?? '';
		if ( $p !== '' ) $processes[$p] = true;
	}
	$processes = array_keys($processes);
	sort($processes, SORT_FLAG_CASE | SORT_STRING);
	if ( !$processes ) return "";
	$html = "<h2>{%Processes}</h2><p><i>{%Each process type links to a cross-language view with exponents and examples.}</i></p>";
	$html .= "<table><tr><th>{%Process}<th>{%Languages coded}<th>{%View}\n";
	foreach ( $processes as $process ) {
		$pivotRows = cldf_pivot_rows_for_function_process($cldf, $display, $functionId, $process);
		$url = cldf_viewlink(cldf_functions_table($cldf, $display), $functionId) . "&process=" . urlencode($process);
		$html .= "<tr><td>" . cldf_cell($process) . "<td align=right>" . count($pivotRows)
			. "<td><a href='$url'>{%Details} &raquo;</a>";
	}
	$html .= "</table>";
	return $html;
}

function cldf_function_inventory_html($cldf, $display, $functionId, $process, $langId = null) {
	$chain = cldf_morphology_chain($display);
	if ( !$chain ) return "";
	$entries = cldf_morphology_by_function($cldf, $display, $functionId, $process, $langId);
	$invTable = $chain['inventory'];
	$invPk = $cldf->primaryKey($invTable)[0];
	$exTable = $chain['examplesTable'];
	$fnTable = cldf_functions_table($cldf, $display);
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	$fn = $fnTable ? $cldf->get($fnTable, $functionId) : null;
	$langName = null;
	if ( $langId && $langTable ) {
		$lang = $cldf->get($langTable, $langId);
		$langName = $lang['Name'] ?? $langId;
	}
	$html = "<h2>" . cldf_cell($fn['Name'] ?? $functionId) . " &mdash; " . cldf_cell($process) . "</h2>";
	if ( $langName ) {
		$html .= "<p>{%for} <a href='" . cldf_viewlink($langTable, $langId) . "'>" . cldf_cell($langName) . "</a>"
			. " &bull; <a href='" . cldf_function_inventory_url($functionId, $process) . "'>{%Show all languages}</a></p>";
	} else {
		$html .= "<p>" . count($entries) . " {%realization(s)} {%across all coded languages}</p>";
	}
	if ( !$entries ) return $html . "<p class=wrong>{%No linked exponents for this function and process.}</p>";
	$wordsColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'words');
	$html .= "<table><tr><th>{%Language}<th>" . cldf_cell(cldf_morphology_col_label($display, $cldf, $chain, 'inventory'))
		. "<th>" . cldf_cell($wordsColLabel) . "\n";
	foreach ( $entries as $e ) {
		$lang = $e['lang'];
		$html .= "<tr><td>";
		if ( $lang && $langTable ) {
			$html .= "<a href='" . cldf_viewlink($langTable, $e['langId']) . "'>" . cldf_cell($lang['Name'] ?? $e['langId']) . "</a>";
		} else $html .= cldf_cell($e['langId'] ?: '–');
		$html .= "<td><a href='" . cldf_viewlink($invTable, $e['inventory'][$invPk]) . "'>"
			. cldf_cell(cldf_label($e['inventory'], $e['inventory'][$invPk])) . "</a><td>";
		if ( $e['examples'] && $exTable ) {
			$parts = [];
			foreach ( $e['examples'] as $ex ) {
				$exId = $ex[$cldf->primaryKey($exTable)[0]];
				$parts[] = "<a href='" . cldf_viewlink($exTable, $exId) . "'>" . cldf_example_text($cldf, $display, $exTable, $ex, true) . "</a>";
			}
			$html .= implode("<br>", $parts);
		} else $html .= "<span style='color:#bbb'>&ndash;</span>";
		$html .= "</tr>";
	}
	$html .= "</table>";
	return $html;
}

// Full inventory list for one parameter (all exponents + examples, no preview cap).
function cldf_parameter_inventory_html($cldf, $display, $paramRow, $langId = null) {
	$pid = $paramRow['ID'];
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$chain = cldf_morphology_chain($display);
	if ( !$chain || !$paramTable ) return "";

	$entries = cldf_morphology_by_exponent($cldf, $display, $pid, $langId);
	$invTable = $chain['inventory'];
	$exTable = $chain['examplesTable'];
	$invPk = $cldf->primaryKey($invTable)[0];
	$invLabel = $chain['labels']['inventory'] ?? $cldf->tableLabel($invTable);
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	$langName = null;
	if ( $langId && $langTable ) {
		$lang = $cldf->get($langTable, $langId);
		$langName = $lang['Name'] ?? $langId;
	}

	$heading = cldf_morphology_col_label($display, $cldf, $chain, 'inventoryHeading');
	$invColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'inventory');
	$wordsColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'words');
	$html = "<h2>" . cldf_cell($heading) . "</h2>";
	if ( $langName ) {
		$html .= "<p>{%for} <a href='" . cldf_viewlink($langTable, $langId) . "'>" . cldf_cell($langName) . "</a>"
			. " &bull; <a href='" . cldf_inventory_url($paramTable, $pid) . "'>{%Show all languages}</a></p>";
	} else {
		$html .= "<p>" . count($entries) . " {%realization(s)} {%across all coded languages}</p>";
	}
	if ( !$entries ) {
		$html .= "<p><i>{%None recorded yet.}</i></p>";
		return $html;
	}

	$html .= "<table><tr><th>{%Language}";
	$html .= "<th>" . cldf_cell($invColLabel);
	if ( $exTable ) $html .= "<th>" . cldf_cell($wordsColLabel);
	$html .= "\n";
	foreach ( $entries as $e ) {
		$lang = $e['lang'];
		$inv = $e['inventory'];
		$iid = $inv[$invPk];
		$html .= "<tr><td>";
		if ( $lang && $langTable ) {
			$html .= "<a href='" . cldf_viewlink($langTable, $e['langId']) . "'>" . cldf_cell($lang['Name'] ?? $e['langId']) . "</a>";
		} else {
			$html .= cldf_cell($e['langId'] ?: '–');
		}
		$html .= "<td><a href='" . cldf_viewlink($invTable, $iid) . "'><b>" . cldf_cell(cldf_label($inv, $iid)) . "</b></a>";
		if ( $exTable ) {
			$html .= "<td>";
			if ( $e['examples'] ) {
				$parts = [];
				foreach ( $e['examples'] as $ex ) {
					$exId = $ex[$cldf->primaryKey($exTable)[0]];
					$parts[] = "<a href='" . cldf_viewlink($exTable, $exId) . "'>"
						. cldf_example_text($cldf, $display, $exTable, $ex, true) . "</a>";
				}
				$html .= implode("; ", $parts);
			} else {
				$html .= "<span style='color:#bbb'>&ndash;</span>";
			}
		}
		$html .= "</tr>";
	}
	$html .= "</table>";
	return $html;
}

// Exponents (and their example words) that realize $paramId in $langId --
// the language-filtered slice of the parameter inventory.
function cldf_value_realizations_html($cldf, $display, $langId, $paramId) {
	$chain = cldf_morphology_chain($display);
	if ( !$chain || !$langId || !$paramId ) return "";
	$invTable = $chain['inventory'];
	$exTable = $chain['examplesTable'];
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$entries = cldf_morphology_by_exponent($cldf, $display, $paramId, $langId);
	if ( !$entries ) return "";

	$maxExamples = cldf_drilldown_max_examples($display, []);
	$invPk = $cldf->primaryKey($invTable)[0];
	$invColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'inventory');
	$wordsColLabel = cldf_morphology_col_label($display, $cldf, $chain, 'words');

	$html = "<h2>" . cldf_cell($invColLabel) . "</h2>";
	$html .= "<p style='color:#666; font-size:90%'>" . count($entries) . " {%in this language}";
	if ( $paramTable ) {
		$html .= " &bull; <a href='" . cldf_inventory_url($paramTable, $paramId, $langId) . "'>{%Show all with examples} &raquo;</a>";
	}
	$html .= "</p>";
	$html .= "<table><tr><th>" . cldf_cell($invColLabel);
	if ( $exTable ) $html .= "<th>" . cldf_cell($wordsColLabel);
	$html .= "\n";
	foreach ( $entries as $e ) {
		$iid = $e['inventory'][$invPk];
		$href = cldf_viewlink($invTable, $iid);
		$html .= "<tr><td><a href='$href'><b>" . cldf_cell(cldf_label($e['inventory'], $iid)) . "</b></a>";
		if ( $exTable ) {
			$html .= "<td>" . cldf_drilldown_examples_preview($cldf, $display, $exTable, $e['examples'], $maxExamples, $href);
		}
	}
	$html .= "</table>";
	return $html;
}

// Which pattern FK column points at a given dimension table (from display.json).
function cldf_dimension_pattern_fk($cldf, $display, $dimTable) {
	$map = [
		'argumentRole' => 'Argument_Role_ID',
		'formation' => 'Formation_Type_ID',
		'classProfile' => 'Class_Profile_ID',
		'productivity' => 'Productivity_ID',
	];
	foreach ( ($display['dimensions'] ?? []) as $key => $url ) {
		try {
			if ( $cldf->resolveTableName($url) === $dimTable ) return $map[$key] ?? null;
		} catch ( CLDFException $e ) { /* ignore */ }
	}
	return null;
}

function cldf_is_dimension_table($cldf, $display, $table) {
	return cldf_dimension_pattern_fk($cldf, $display, $table) !== null;
}

// Guided view for a questionnaire dimension (formation type, argument role, …):
 // related patterns, language yes/no coding, and morphological examples when present.
function cldf_dimension_profile_html($cldf, $display, $table, $row) {
	$fkCol = cldf_dimension_pattern_fk($cldf, $display, $table);
	if ( !$fkCol ) return '';
	$dimId = $row['ID'] ?? '';
	if ( $dimId === '' ) return '';

	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	if ( !$paramTable || !$langTable ) return '';

	$patterns = array_values(array_filter(
		$cldf->rows($paramTable),
		fn($p) => ($p[$fkCol] ?? '') === $dimId
	));
	usort($patterns, fn($a, $b) => strcasecmp($a['Name'] ?? $a['ID'], $b['Name'] ?? $b['ID']));

	$html = "<h2>{%Questionnaire patterns}</h2>";
	if ( !$patterns ) {
		$html .= "<p><i>{%No patterns use this dimension value.}</i></p>";
		return $html;
	}
	$html .= "<p>" . count($patterns) . " {%pattern(s) combine this with other dimensions into questionnaire rows.}</p>";
	$html .= "<ul>";
	foreach ( $patterns as $p ) {
		$html .= "<li><a href='" . cldf_viewlink($paramTable, $p['ID']) . "'>" . cldf_cell($p['Name'] ?? $p['ID']) . "</a>"
			. ( !empty($p['Questionnaire_Section']) ? " <span style='color:#888'>(" . cldf_cell($p['Questionnaire_Section']) . ")</span>" : "" )
			. "</li>";
	}
	$html .= "</ul>";

	// Language coding across those patterns (prefer positiveValues when set).
	$byLang = []; // langId => [ ['pattern'=>, 'pivot'=>, 'positive'=>bool, 'label'=>] ]
	foreach ( $patterns as $p ) {
		foreach ( cldf_pivot_rows_for_parameter($cldf, $p['ID']) as $pr ) {
			$lid = $pr['lang']['ID'] ?? '';
			if ( $lid === '' ) continue;
			$label = cldf_pivot_value_label($cldf, $display, $pr);
			$pos = false;
			if ( !empty($display['positiveValues']) ) {
				$pos = in_array(strtolower($label), $display['positiveValues'], true);
			} else {
				$pos = ( strtolower($label) === 'yes' );
			}
			$byLang[$lid][] = [
				'pattern' => $p,
				'pivot' => $pr,
				'positive' => $pos,
				'label' => $label,
			];
		}
	}

	$html .= "<h2>{%Languages}</h2>";
	if ( !$byLang ) {
		$html .= "<p><i>{%No language codings for these patterns yet.}</i></p>";
	} else {
		// Overall Yes if any related pattern is positive; sort Yes first, then by name.
		$sortLang = function($a, $b) use ($cldf, $langTable, $byLang) {
			$pa = (bool)array_filter($byLang[$a], fn($e) => $e['positive']);
			$pb = (bool)array_filter($byLang[$b], fn($e) => $e['positive']);
			if ( $pa !== $pb ) return $pa ? -1 : 1;
			$la = $cldf->get($langTable, $a);
			$lb = $cldf->get($langTable, $b);
			return strcasecmp($la['Name'] ?? $a, $lb['Name'] ?? $b);
		};
		uksort($byLang, $sortLang);
		$html .= "<p><i>{%Overall is Yes when at least one related pattern is coded available.}</i></p>";
		$html .= cldf_dimension_lang_coding_table($cldf, $display, $langTable, $paramTable, $byLang);
	}

	// Morphological inventory when exponents (or similar) carry the same FK.
	$html .= cldf_dimension_exponents_html($cldf, $display, $fkCol, $dimId);

	return $html;
}

function cldf_dimension_overall_badge($positive) {
	$label = $positive ? 'Yes' : 'No';
	$style = $positive
		? "background:#dff0d8; color:#2d6a2d; border:1px solid #bcd9bc;"
		: "background:#f4f4f4; color:#888; border:1px solid #ddd;";
	return "<span style='display:inline-block; padding:1px 7px; border-radius:3px; font-size:90%; font-weight:600; $style'>"
		. cldf_cell($label) . "</span>";
}

function cldf_dimension_lang_coding_table($cldf, $display, $langTable, $paramTable, $byLang) {
	$html = "<table><tr><th>{%Language}<th>{%Overall}<th>{%Patterns}<th>{%Coding example}\n";
	foreach ( $byLang as $lid => $entries ) {
		$lang = $cldf->get($langTable, $lid);
		$overallYes = (bool)array_filter($entries, fn($e) => $e['positive']);
		$nYes = count(array_filter($entries, fn($e) => $e['positive']));
		$n = count($entries);
		$html .= "<tr><td><a href='" . cldf_viewlink($langTable, $lid) . "'>" . cldf_cell($lang['Name'] ?? $lid) . "</a>"
			. "<td>" . cldf_dimension_overall_badge($overallYes) . "<td>";
		$bits = [];
		$firstEx = null;
		foreach ( $entries as $e ) {
			$p = $e['pattern'];
			$cell = cldf_value_cell($cldf, $display, $e['pivot']['table'], $e['pivot']['value'], false);
			$bits[] = "<a href='" . cldf_viewlink($paramTable, $p['ID']) . "'>" . cldf_cell($p['Name'] ?? $p['ID']) . "</a> "
				. $cell;
			if ( $firstEx === null && $e['positive'] ) {
				$exHtml = cldf_pivot_coding_example_html($cldf, $display, $e['pivot']);
				if ( strpos($exHtml, '&ndash;') === false ) $firstEx = $exHtml;
			}
		}
		$summary = $n . " {%pattern(s)}";
		if ( $nYes ) $summary .= " · " . $nYes . " {%yes}";
		else $summary .= " · {%none yes}";
		$html .= "<details style='margin:0'>"
			. "<summary style='cursor:pointer; color:#456; user-select:none'>" . $summary . "</summary>"
			. "<div style='margin-top:0.4em; line-height:1.6'>" . implode("<br>", $bits) . "</div>"
			. "</details>";
		$html .= "<td>" . ( $firstEx ?? "<span style='color:#bbb'>&ndash;</span>" );
	}
	$html .= "</table>";
	return $html;
}

function cldf_dimension_exponents_html($cldf, $display, $fkCol, $dimId) {
	// Prefer exponents.csv when it has the same FK (formation types).
	$invTable = null;
	foreach ( [ 'exponents.csv', $display['morphology']['inventory'] ?? null ] as $cand ) {
		if ( !$cand ) continue;
		try {
			$t = $cldf->resolveTableName($cand);
			$schema = $cldf->schema($t);
			$cols = array_map(fn($c) => $c['name'], $schema['tableSchema']['columns'] ?? []);
			if ( in_array($fkCol, $cols, true) ) { $invTable = $t; break; }
		} catch ( CLDFException $e ) { /* skip */ }
	}
	if ( !$invTable ) return '';

	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	$langCol = $cldf->roleColumn($invTable, 'languageReference') ?: 'Language_ID';
	$invPk = $cldf->primaryKey($invTable)[0];
	$items = array_values(array_filter(
		$cldf->rows($invTable),
		fn($r) => ($r[$fkCol] ?? '') === $dimId
	));
	if ( !$items ) {
		return "<h2>{%Exponents}</h2><p><i>{%No exponents recorded for this formation type.}</i></p>";
	}

	$byLang = [];
	foreach ( $items as $r ) $byLang[$r[$langCol] ?? ''][] = $r;
	uksort($byLang, function($a, $b) use ($cldf, $langTable) {
		$la = $langTable ? $cldf->get($langTable, $a) : null;
		$lb = $langTable ? $cldf->get($langTable, $b) : null;
		return strcasecmp($la['Name'] ?? $a, $lb['Name'] ?? $b);
	});

	$maxEx = (int)($display['drilldownPreview']['maxExamples'] ?? 5);
	$html = "<h2>{%Exponents and examples}</h2>";
	$html .= "<p>" . count($items) . " {%exponents in} " . count($byLang) . " {%languages.}</p>";
	$html .= "<table><tr><th>{%Language}<th>{%Exponent}<th>{%Word pairs}\n";
	foreach ( $byLang as $lid => $exps ) {
		usort($exps, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
		$lang = $langTable ? $cldf->get($langTable, $lid) : null;
		$langName = $lang['Name'] ?? $lid;
		$first = true;
		foreach ( $exps as $exp ) {
			$eid = $exp[$invPk];
			$examples = cldf_examples_for_exponent($cldf, $display, $eid);
			$exTable = $display['morphology']['examples']['table'] ?? 'examples.csv';
			try { $exTable = $cldf->resolveTableName($exTable); } catch ( CLDFException $e ) { $exTable = null; }
			$html .= "<tr>";
			if ( $first ) {
				$html .= "<td rowspan='" . count($exps) . "'>";
				$html .= $langTable
					? "<a href='" . cldf_viewlink($langTable, $lid) . "'>" . cldf_cell($langName) . "</a>"
					: cldf_cell($langName);
				$html .= "</td>";
				$first = false;
			}
			$html .= "<td><a href='" . cldf_viewlink($invTable, $eid) . "'><b>" . cldf_cell(cldf_label($exp, $eid)) . "</b></a></td><td>";
			if ( $exTable && $examples ) {
				$html .= cldf_drilldown_examples_preview($cldf, $display, $exTable, $examples, $maxEx, cldf_viewlink($invTable, $eid));
			} else {
				$html .= "<span style='color:#bbb'>&ndash;</span>";
			}
			$html .= "</td>";
		}
	}
	$html .= "</table>";
	return $html;
}

// Guided view for one ValueTable row: coding context, the linked example
// in full (source &rarr; derived), and any exponent inventory for this
// language + parameter.
function cldf_value_profile_html($cldf, $display, $table, $row) {
	if ( !in_array($table, $cldf->pivotTables(), true) ) return "";

	$resolved = $cldf->resolve($table, $row);
	$langCol = $cldf->roleColumn($table, 'languageReference');
	$paramCol = $cldf->roleColumn($table, 'parameterReference');
	$exampleCol = $cldf->roleColumn($table, 'exampleReference');
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;

	$lang = $langCol ? ($resolved['_ref_' . $langCol] ?? null) : null;
	$param = $paramCol ? ($resolved['_ref_' . $paramCol] ?? null) : null;
	$langId = $lang['ID'] ?? ($langCol ? ($row[$langCol] ?? '') : '');
	$paramId = $param['ID'] ?? ($paramCol ? ($row[$paramCol] ?? '') : '');

	$html = "<h2>{%Coding context}</h2><table>";
	if ( $lang && $langTable ) {
		$html .= "<tr><th style='text-align:right'>{%Language}<td><a href='" . cldf_viewlink($langTable, $lang['ID']) . "'>" . cldf_cell($lang['Name']) . "</a>";
	}
	if ( $param && $paramTable ) {
		$html .= "<tr><th style='text-align:right'>{%Parameter}<td><a href='" . cldf_viewlink($paramTable, $param['ID']) . "'>" . cldf_cell(cldf_label($param, $param['ID'])) . "</a>";
		$descCol = $cldf->roleColumn($paramTable, 'description');
		if ( $descCol && trim($param[$descCol] ?? '') !== '' ) {
			$html .= "<tr><th style='text-align:right; vertical-align:top'>{%Question}<td style='max-width:40em'>" . cldf_cell($param[$descCol], false);
		}
	}
	$html .= "<tr><th style='text-align:right'>{%Available}<td>" . cldf_value_cell($cldf, $display, $table, $row, false);
	$html .= "</table>";

	$chain = cldf_morphology_chain($display) ?? ['inventory' => ''];
	$html .= "<h2>" . cldf_cell(cldf_morphology_col_label($display, $cldf, $chain, 'coding')) . "</h2>";
	$exTable = $exampleCol ? cldf_fk_target($cldf, $table, $exampleCol) : null;
	$ex = $exampleCol ? ($resolved['_ref_' . $exampleCol] ?? null) : null;
	if ( $ex && $exTable ) {
		$exId = $ex[$cldf->primaryKey($exTable)[0]];
		$html .= "<p style='font-size:110%'><a href='" . cldf_viewlink($exTable, $exId) . "'>"
			. cldf_example_text($cldf, $display, $exTable, $ex, true) . "</a></p>";
	} else {
		$html .= "<p style='color:#888'><i>{%No example linked on this value record.}</i></p>";
	}

	$html .= cldf_value_realizations_html($cldf, $display, $langId, $paramId);
	return $html;
}

// Languages grouped by the configured $display['languageGrouping']
// columns (e.g. Family/Subfamily), for the guided landing page and the
// matrix view's "filter by group" links. With no grouping configured,
// every language falls into one flat, alphabetically-sorted group.
function cldf_language_groups($cldf, $display) {
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	if ( !$langTable ) return [];
	$cols = $display['languageGrouping'];
	$groups = [];
	foreach ( $cldf->rows($langTable) as $lang ) {
		if ( $cols ) {
			$parts = array_filter(array_map(fn($c) => $lang[$c] ?? '', $cols));
			$label = $parts ? implode(' / ', $parts) : '{%Unclassified}';
		} else {
			$label = '{%Languages}';
		}
		$groups[$label][] = $lang;
	}
	ksort($groups);
	foreach ( $groups as &$langs ) usort($langs, fn($a, $b) => strcasecmp($a['Name'] ?? '', $b['Name'] ?? ''));
	unset($langs);
	return $groups;
}

// Latitude/Longitude from a LanguageTable row; if blank, fall back to
// Glottolog via Glottocode (CLDF datasets often omit coords and rely on this).
function cldf_lang_coords($lang, $cldf = null) {
	$lat = trim((string)($lang['Latitude'] ?? ''));
	$lng = trim((string)($lang['Longitude'] ?? ''));
	if ( $lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng) ) {
		return [ (float)$lat, (float)$lng ];
	}
	$gc = trim((string)($lang['Glottocode'] ?? ($lang['ID'] ?? '')));
	if ( $gc === '' || !$cldf ) return null;
	return cldf_glottolog_coords($gc, $cldf);
}

// Cached Glottolog languoid coordinates (https://glottolog.org/.../id/{gc}.json).
function cldf_glottolog_coords($glottocode, $cldf) {
	static $mem = null;
	static $dirty = false;
	static $cachePath = null;
	if ( !preg_match('/^[a-z]{4}\d{4}$/', $glottocode) ) return null;

	if ( $mem === null ) {
		$cachePath = rtrim($cldf->dir, '/') . '/.cache/glottolog-coords.json';
		$mem = [];
		if ( is_readable($cachePath) ) {
			$loaded = json_decode(file_get_contents($cachePath), true);
			if ( is_array($loaded) ) $mem = $loaded;
		}
		register_shutdown_function(function() use (&$mem, &$dirty, &$cachePath) {
			if ( !$dirty || !$cachePath ) return;
			$dir = dirname($cachePath);
			if ( !is_dir($dir) ) @mkdir($dir, 0775, true);
			@file_put_contents($cachePath, json_encode($mem, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
		});
	}

	if ( array_key_exists($glottocode, $mem) ) {
		$hit = $mem[$glottocode];
		if ( !is_array($hit) || !isset($hit['lat'], $hit['lng']) ) return null;
		return [ (float)$hit['lat'], (float)$hit['lng'] ];
	}

	$url = 'https://glottolog.org/resource/languoid/id/' . rawurlencode($glottocode) . '.json';
	$ctx = stream_context_create([
		'http' => [ 'timeout' => 4, 'header' => "Accept: application/json\r\nUser-Agent: TEITOK-cldf/1.0\r\n" ],
		'ssl' => [ 'verify_peer' => true, 'verify_peer_name' => true ],
	]);
	$raw = @file_get_contents($url, false, $ctx);
	$lat = null; $lng = null;
	if ( $raw !== false ) {
		$data = json_decode($raw, true);
		if ( is_array($data) && isset($data['latitude'], $data['longitude'])
			&& $data['latitude'] !== null && $data['longitude'] !== null
			&& is_numeric($data['latitude']) && is_numeric($data['longitude']) ) {
			$lat = (float)$data['latitude'];
			$lng = (float)$data['longitude'];
		}
	}
	$mem[$glottocode] = ( $lat !== null ) ? [ 'lat' => $lat, 'lng' => $lng ] : null;
	$dirty = true;
	return $lat !== null ? [ $lat, $lng ] : null;
}

function cldf_pivot_value_label($cldf, $display, $pivot) {
	$table = $pivot['table'] ?? null;
	$row = $pivot['value'] ?? null;
	if ( !$table || !$row ) return '';
	$resolved = $cldf->resolve($table, $row);
	$codeCol = $cldf->roleColumn($table, 'codeReference');
	$codeRow = $codeCol ? ($resolved['_ref_' . $codeCol] ?? null) : null;
	$valueCol = $cldf->roleColumn($table, 'value') ?: 'Value';
	return trim((string)($codeRow['Name'] ?? ($row[$valueCol] ?? '')));
}

function cldf_map_value_color($display, $label) {
	$l = strtolower(trim((string)$label));
	if ( $l === '' ) return '#888888';
	if ( !empty($display['positiveValues']) && in_array($l, $display['positiveValues'], true) ) return '#1a7f37';
	return '#cf222e';
}

// Leaflet map for CLDF: pale basemap by default so coding colours stand out.
// Tile URL: display.json map.tileLayer → (optional) geomap/osmlayer → Positron.
// Points: id, lat, lng, location, color?, desc?, href?
function cldf_leaflet_map_html($points, $opts = []) {
	if ( !$points ) return '';
	static $mapSeq = 0;
	$mapSeq++;
	$mapId = $opts['id'] ?? ('cldfmap' . $mapSeq);
	$height = (int)($opts['height'] ?? 420);
	if ( $height < 200 ) $height = 200;
	$legend = $opts['legend'] ?? '';

	$tileDefault = 'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}';
	$tileAttrDefault = 'Tiles &copy; Esri &mdash; Esri, DeLorme, NAVTEQ';
	$tilelayer = trim((string)($opts['tileLayer'] ?? ''));
	$tiletit = trim((string)($opts['tileAttribution'] ?? ''));
	$tileId = trim((string)($opts['tileId'] ?? ''));
	if ( $tilelayer === '' && !empty($opts['useProjectGeomap']) && function_exists('getset') ) {
		$tilelayer = (string)getset('geomap/osmlayer', '');
		if ( $tiletit === '' ) $tiletit = (string)( getset('geomap/osmlayertit', '') ?: getset('/osmlayertit', '') );
		if ( $tileId === '' ) $tileId = (string)getset('geomap/osmlayerid', '');
	}
	if ( $tilelayer === '' ) $tilelayer = $tileDefault;
	if ( $tiletit === '' ) $tiletit = $tileAttrDefault;

	$safe = [];
	foreach ( $points as $p ) {
		if ( !isset($p['lat'], $p['lng']) ) continue;
		$safe[] = [
			'id' => (string)($p['id'] ?? ''),
			'lat' => (float)$p['lat'],
			'lng' => (float)$p['lng'],
			'location' => (string)($p['location'] ?? $p['id'] ?? ''),
			'color' => (string)($p['color'] ?? '#990000'),
			'desc' => (string)($p['desc'] ?? ''),
			'href' => (string)($p['href'] ?? ''),
		];
	}
	if ( !$safe ) return '';
	$json = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$tilelayerJs = json_encode((string)$tilelayer);
	$tiletitJs = json_encode((string)$tiletit);
	$tileIdJs = json_encode((string)$tileId);

	$html = "<div id='" . htmlspecialchars($mapId) . "' class='mapdiv' style='width:100%; height:{$height}px; margin:8px 0; border:1px solid #ddd;'></div>";
	if ( $legend !== '' ) $html .= "<p style='font-size:90%; color:#555; margin-top:0'>$legend</p>";
	$html .= "<link rel='stylesheet' href='https://unpkg.com/leaflet@1.3.1/dist/leaflet.css'/>"
		. "<script src='https://unpkg.com/leaflet@1.3.1/dist/leaflet.js'></script>"
		. "<script>(function(){\n"
		. "var points = $json;\n"
		. "var el = document.getElementById(" . json_encode($mapId) . ");\n"
		. "if (!el || typeof L === 'undefined' || !points.length) return;\n"
		. "var map = L.map(el);\n"
		. "var tileOpts = { maxZoom: 19, attribution: $tiletitJs };\n"
		. "var tileId = $tileIdJs; if (tileId) tileOpts.id = tileId;\n"
		. "L.tileLayer($tilelayerJs, tileOpts).addTo(map);\n"
		. "var markers = [];\n"
		. "points.forEach(function(p){\n"
		. "  var popup = '<div><b>' + (p.location||'') + '</b><br>' + (p.desc||'');\n"
		. "  if (p.href) popup += '<br><a href=\"' + p.href + '\">open &raquo;</a>';\n"
		. "  popup += '</div>';\n"
		. "  var m = L.circleMarker([p.lat, p.lng], {color: '#ffffff', fillColor: p.color||'#990000', fillOpacity: 0.95, weight: 2, radius: 8})\n"
		. "    .addTo(map).bindPopup(popup);\n"
		. "  markers.push(m);\n"
		. "});\n"
		. "if (markers.length) map.fitBounds(L.featureGroup(markers).getBounds().pad(0.35));\n"
		. "else map.setView([20,0], 2);\n"
		. "})();</script>";
	return $html;
}

function cldf_map_opts_from_display($display, $extra = []) {
	$m = is_array($display['map'] ?? null) ? $display['map'] : [];
	return array_merge([
		'height' => (int)($m['height'] ?? 420),
		'tileLayer' => $m['tileLayer'] ?? '',
		'tileAttribution' => $m['tileAttribution'] ?? '',
		'tileId' => $m['tileId'] ?? '',
		'useProjectGeomap' => !empty($m['useProjectGeomap']),
	], $extra);
}

// jQuery DataTables assets + init (same CDN stack as common/Sources/browser.php).
// Call once per page with one or more table element ids. Tables must have
// <thead> + <tbody> and no rowspan/colspan in the body.
function cldf_datatables_html($tableIds, $pageLength = 25) {
	if ( !$tableIds ) return '';
	if ( !is_array($tableIds) ) $tableIds = [ $tableIds ];
	$idsJs = json_encode(array_values($tableIds));
	$pageLength = (int)$pageLength;
	if ( $pageLength < 1 ) $pageLength = 25;
	return ""
		. "<link rel='stylesheet' href='https://cdn.datatables.net/1.13.7/css/jquery.dataTables.min.css'>"
		. "<script src='https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js'></script>"
		. "<script src='https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js'></script>"
		. "<script>(function(){\n"
		. "function boot(){\n"
		. "  var ids = $idsJs;\n"
		. "  ids.forEach(function(id){\n"
		. "    var el = document.getElementById(id);\n"
		. "    if (!el || typeof jQuery === 'undefined' || !jQuery.fn.DataTable) return;\n"
		. "    if (jQuery.fn.DataTable.isDataTable(el)) return;\n"
		. "    jQuery(el).DataTable({\n"
		. "      responsive: true,\n"
		. "      lengthMenu: [[10, 25, 100, -1], [10, 25, 100, 'All']],\n"
		. "      pageLength: $pageLength,\n"
		. "      order: []\n"
		. "    });\n"
		. "  });\n"
		. "}\n"
		. "if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);\n"
		. "else boot();\n"
		. "})();</script>";
}

function cldf_languages_map_html($cldf, $display, $languages = null) {
	if ( ($display['map']['enabled'] ?? true) === false ) return '';
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	if ( !$langTable ) return '';
	if ( $languages === null ) $languages = $cldf->rows($langTable);
	$points = [];
	foreach ( $languages as $lang ) {
		$xy = cldf_lang_coords($lang, $cldf);
		if ( !$xy ) continue;
		$lid = $lang['ID'];
		$fam = trim((string)($lang['Family'] ?? ''));
		$points[] = [
			'id' => $lid,
			'lat' => $xy[0],
			'lng' => $xy[1],
			'location' => $lang['Name'] ?? $lid,
			'color' => '#2060a0',
			'desc' => $fam !== '' ? htmlspecialchars($fam) : '',
			'href' => cldf_viewlink($langTable, $lid),
		];
	}
	return cldf_leaflet_map_html($points, cldf_map_opts_from_display($display, [
		'legend' => count($points) ? (count($points) . ' {%languages with coordinates}') : '',
	]));
}

// Feature-distribution map for one parameter (CLLD-style), coloured by coding.
function cldf_parameter_map_html($cldf, $display, $pivotRows) {
	if ( ($display['map']['enabled'] ?? true) === false ) return '';
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	if ( !$langTable || !$pivotRows ) return '';
	$points = [];
	$pos = 0; $neg = 0; $unk = 0;
	foreach ( $pivotRows as $pr ) {
		$lang = $pr['lang'] ?? null;
		if ( !$lang ) continue;
		$xy = cldf_lang_coords($lang, $cldf);
		if ( !$xy ) continue;
		$label = cldf_pivot_value_label($cldf, $display, $pr);
		$color = cldf_map_value_color($display, $label);
		$l = strtolower($label);
		if ( $label === '' ) $unk++;
		else if ( !empty($display['positiveValues']) && in_array($l, $display['positiveValues'], true) ) $pos++;
		else $neg++;
		$lid = $lang['ID'];
		$cell = cldf_value_cell($cldf, $display, $pr['table'] ?? null, $pr['value'] ?? null, false);
		$points[] = [
			'id' => $lid,
			'lat' => $xy[0],
			'lng' => $xy[1],
			'location' => $lang['Name'] ?? $lid,
			'color' => $color,
			'desc' => $cell,
			'href' => cldf_viewlink($langTable, $lid),
		];
	}
	$legendBits = [];
	if ( $pos ) $legendBits[] = "<span style='color:#1a7f37'>●</span> {%yes}/{%available} ($pos)";
	if ( $neg ) $legendBits[] = "<span style='color:#cf222e'>●</span> {%no}/{%other} ($neg)";
	if ( $unk ) $legendBits[] = "<span style='color:#888'>●</span> {%uncoded} ($unk)";
	return cldf_leaflet_map_html($points, cldf_map_opts_from_display($display, [
		'legend' => $legendBits ? implode(' &nbsp; ', $legendBits) : '',
	]));
}

// Build a matrix-view URL, optionally pinning the chosen language columns.
function cldf_matrix_url($gridId, $group, $langIds = null) {
	$url = "index.php?action=cldf&act=matrix&grid=" . urlencode($gridId);
	if ( $group !== '' ) $url .= "&group=" . urlencode($group);
	if ( $langIds !== null ) {
		if ( !$langIds ) $url .= "&cldf_lang=&picker=1";
		else foreach ( $langIds as $id ) $url .= "&cldf_lang[]=" . urlencode($id);
	}
	return $url;
}

// Language IDs from cldf_lang[]= GET parameters, or null when the URL does not
// specify a column selection (distinct from an explicit empty selection).
function cldf_matrix_selected_lang_ids() {
	if ( !array_key_exists('cldf_lang', $_GET) ) return null;
	$raw = $_GET['cldf_lang'];
	if ( $raw === '' || $raw === [] ) return [];
	if ( !is_array($raw) ) $raw = preg_split('/\s*,\s*/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
	$out = [];
	foreach ( $raw as $id ) {
		$id = trim((string)$id);
		if ( $id !== '' ) $out[$id] = true;
	}
	return array_keys($out);
}

// Decide which language columns to render: explicit URL pick, else all when
// the pool is small, else the first $maxColumnsDefault names alphabetically.
function cldf_matrix_visible_languages($pool, $display, $selectedIds) {
	if ( $selectedIds !== null ) {
		$pick = [];
		foreach ( $pool as $l ) {
			if ( in_array($l['ID'], $selectedIds, true) ) $pick[] = $l;
		}
		return $pick;
	}
	$max = max(1, (int)( $display['matrix']['maxColumnsDefault'] ?? 12 ));
	if ( count($pool) <= $max ) return $pool;
	return array_slice($pool, 0, $max);
}

// Checkbox picker for matrix language columns, grouped like the landing page.
function cldf_matrix_picker_html($groups, $poolById, $checkedIds, $gridId, $group, $visibleCount, $poolCount) {
	$checked = array_fill_keys($checkedIds, true);
	$allPoolIds = array_keys($poolById);
	sort($allPoolIds);

	$html = "<details" . ( $poolCount > ( $visibleCount + 2 ) ? " open" : "" ) . " style='margin: 12px 0; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; background: #fafafa'>";
	$html .= "<summary style='cursor:pointer; font-weight:bold'>{%Language columns} "
		. "($visibleCount / $poolCount {%shown}" . ( $poolCount !== $visibleCount ? " &mdash; {%pick columns to compare}" : "" ) . ")</summary>";
	$html .= "<form method=get action='index.php' style='margin-top:10px'>";
	$html .= "<input type=hidden name=action value=cldf><input type=hidden name=act value=matrix>";
	$html .= "<input type=hidden name=grid value='" . htmlspecialchars($gridId) . "'>";
	$html .= "<input type=hidden name=group value='" . htmlspecialchars($group) . "'>";
	$html .= "<input type=hidden name=picker value=1>";
	$html .= "<p style='margin:0 0 8px'><a href='" . cldf_matrix_url($gridId, $group, $allPoolIds) . "'>{%Select all in this group filter}</a>"
		. " &bull; <a href='" . cldf_matrix_url($gridId, $group, []) . "'>{%Clear selection}</a></p>";
	foreach ( $groups as $label => $langs ) {
		$inPool = array_values(array_filter($langs, fn($l) => isset($poolById[$l['ID']]) ));
		if ( !$inPool ) continue;
		$html .= "<p style='margin:6px 0 2px'><b>" . htmlspecialchars($label) . "</b></p>";
		$html .= "<div style='columns: 4 160px; column-gap: 12px; margin-bottom: 8px'>";
		foreach ( $inPool as $l ) {
			$id = $l['ID'];
			$isChecked = isset($checked[$id]);
			$html .= "<label style='display:block; break-inside:avoid; margin: 2px 0; font-size: 93%'>"
				. "<input type=checkbox name='cldf_lang[]' value='" . htmlspecialchars($id) . "'" . ( $isChecked ? " checked" : "" ) . "> "
				. cldf_cell($l['Name'] ?? $id) . "</label>";
		}
		$html .= "</div>";
	}
	$html .= "<p><input type=submit value='{%Update columns}'></p></form></details>";
	return $html;
}

// Optional cross-resource identifiers (UDer, UniSegments, DeriNet, …).
function cldf_external_links_table($cldf) {
	static $table = null;
	if ( $table !== null ) return $table;
	try {
		$table = $cldf->resolveTableName('external_links.csv');
	} catch ( CLDFException $e ) {
		$table = false;
	}
	return $table ?: null;
}

function cldf_language_external_resources_table($cldf) {
	static $table = null;
	if ( $table !== null ) return $table;
	try {
		$table = $cldf->resolveTableName('language_external_resources.csv');
	} catch ( CLDFException $e ) {
		$table = false;
	}
	return $table ?: null;
}

function cldf_external_resources_table($cldf) {
	static $table = null;
	if ( $table !== null ) return $table;
	try {
		$table = $cldf->resolveTableName('external_resources.csv');
	} catch ( CLDFException $e ) {
		$table = false;
	}
	return $table ?: null;
}

function cldf_external_links_for_entity($cldf, $entityTable, $entityId) {
	$linkTable = cldf_external_links_table($cldf);
	if ( !$linkTable ) return [];
	return $cldf->find($linkTable, ['Entity_Table' => $entityTable, 'Entity_ID' => $entityId], true);
}

// Named browser tab for off-site resource links. Reuses the same
// tab/window on each click instead of opening many tabs.
function cldf_external_link_attrs($display, $href) {
	if ( !$href || !preg_match('#^https?://#i', $href) ) return '';
	$target = $display['externalResources']['linkTarget'] ?? 'morphoufal-external';
	return ' target="' . htmlspecialchars($target) . '" rel="noopener noreferrer"';
}

// Resolve an external_links row to an href: URI column first, then plugin
// linkHref hooks, then the resource's Handle / Repository_URL.
function cldf_external_link_href($cldf, $linkRow, $entityTable = null, $entityId = null, $display = null) {
	if ( !empty($linkRow['URI']) ) return $linkRow['URI'];
	if ( $display === null ) { global $cldfDisplay; $display = $cldfDisplay ?? []; }
	foreach ( ($display['hooks']['linkHref'] ?? []) as $fn ) {
		if ( !is_callable($fn) ) continue;
		$href = $fn($cldf, $display, $linkRow, $entityTable, $entityId);
		if ( $href ) return $href;
	}
	$resTable = cldf_external_resources_table($cldf);
	if ( !$resTable || empty($linkRow['Resource_ID']) ) return null;
	$res = $cldf->get($resTable, $linkRow['Resource_ID']);
	return $res['Handle'] ?? ($res['Repository_URL'] ?? null);
}

function cldf_external_link_label($cldf, $display, $linkRow, $href) {
	foreach ( ($display['hooks']['linkLabel'] ?? []) as $fn ) {
		if ( !is_callable($fn) ) continue;
		$label = $fn($cldf, $display, $linkRow, $href);
		if ( $label ) return $label;
	}
	return $href ? '{%Open} &raquo;' : '';
}

function cldf_external_links_html($cldf, $entityTable, $entityId) {
	global $cldfDisplay;
	$links = cldf_external_links_for_entity($cldf, $entityTable, $entityId);
	if ( !$links ) return "";
	$resTable = cldf_external_resources_table($cldf);
	$html = "<h2>{%External identifiers}</h2>";
	$html .= "<p><i>{%Cross-resource identifiers attached to this record.}</i></p>";
	$html .= "<table><tr><th>{%Resource}<th>{%Role}<th>{%ID type}<th>{%External ID}<th>{%Link}\n";
	foreach ( $links as $link ) {
		$res = ( $resTable && !empty($link['Resource_ID']) ) ? $cldf->get($resTable, $link['Resource_ID']) : null;
		$href = cldf_external_link_href($cldf, $link, $entityTable, $entityId, $cldfDisplay);
		$html .= "<tr><td>" . cldf_cell($res['Name'] ?? ($link['Resource_ID'] ?? ''));
		$html .= "<td>" . cldf_cell($link['Role'] ?? '');
		$html .= "<td>" . cldf_cell($link['ID_Type'] ?? '');
		$html .= "<td><code>" . cldf_cell($link['External_ID'] ?? '', false) . "</code>";
		$html .= "<td>";
		if ( $href ) {
			$label = cldf_external_link_label($cldf, $cldfDisplay, $link, $href);
			$html .= "<a href='" . htmlspecialchars($href) . "'" . cldf_external_link_attrs($cldfDisplay, $href)
				. ">" . $label . "</a>";
		} else {
			$html .= "<span style='color:#bbb'>&ndash;</span>";
		}
	}
	$html .= "</table>";
	return $html;
}

function cldf_language_external_resources_html($cldf, $display, $langId) {
	$lerTable = cldf_language_external_resources_table($cldf);
	$resTable = cldf_external_resources_table($cldf);
	if ( !$lerTable ) return "";
	$rows = $cldf->find($lerTable, ['Language_ID' => $langId], true);
	if ( !$rows ) return "";
	$html = "<h2>{%External lexical resources}</h2>";
	$html .= "<p><i>{%Published datasets corresponding to this language.}</i></p>";
	$html .= "<table><tr><th>{%Collection}<th>{%Dataset}<th>{%Version}<th>{%Access}\n";
	foreach ( $rows as $r ) {
		$res = ( $resTable && !empty($r['Resource_ID']) ) ? $cldf->get($resTable, $r['Resource_ID']) : null;
		$href = $res['Handle'] ?? ($res['Repository_URL'] ?? null);
		$html .= "<tr><td>" . cldf_cell($res['Name'] ?? ($r['Resource_ID'] ?? ''));
		$html .= "<td><code>" . cldf_cell($r['Dataset_ID'] ?? '', false) . "</code>";
		$html .= "<td>" . cldf_cell($r['Version'] ?? ($res['Version'] ?? ''));
		$html .= "<td>";
		if ( $href ) {
			$html .= "<a href='" . htmlspecialchars($href) . "'" . cldf_external_link_attrs($display, $href)
				. ">{%Collection home} &raquo;</a>";
		} else {
			$html .= "<span style='color:#bbb'>&ndash;</span>";
		}
		if ( !empty($r['Notes']) ) $html .= "<br><span style='font-size:90%; color:#666'>" . cldf_cell($r['Notes']) . "</span>";
	}
	$html .= "</table>";
	return $html;
}

function cldf_landing_blocks_html($cldf, $display) {
	$html = "";
	foreach ( ($display['hooks']['landingBlocks'] ?? []) as $fn ) {
		if ( !is_callable($fn) ) continue;
		$html .= $fn($cldf, $display);
	}
	return $html;
}

function cldf_view_blocks_html($cldf, $display, $table, $row) {
	$html = "";
	foreach ( ($display['hooks']['viewBlocks'] ?? []) as $fn ) {
		if ( !is_callable($fn) ) continue;
		$html .= $fn($cldf, $display, $table, $row);
	}
	return $html;
}

// Load display.json "plugins": basename-only PHP files from Sources/.
// Each plugin defines cldf_<name>_register_hooks(&$display) (hyphens → underscores).
function cldf_load_plugins($cldf, &$display) {
	foreach ( ($display['plugins'] ?? []) as $plugin ) {
		$base = basename((string)$plugin);
		if ( !preg_match('/^[A-Za-z0-9._-]+\.php$/', $base) ) continue;
		$path = dirname(__FILE__) . '/' . $base;
		if ( !file_exists($path) ) continue;
		require_once $path;
		$register = str_replace('-', '_', basename($base, '.php')) . '_register_hooks';
		if ( function_exists($register) ) $register($display);
	}
}

// For every forward drilldown A -> via -> B (grouped), register the mirror
// view on B: find via-rows pointing at B, group by the A-side FK, list
// children. E.g. exponent -> functions -> parameter becomes parameter ->
// functions -> exponent + examples, without duplicating the chain in
// display.json.
function cldf_enrich_display($cldf, $display) {
	$display['morphologyChain'] = cldf_build_morphology_chain($cldf, $display);
	cldf_sync_drilldown_from_morphology($cldf, $display);
	$reverse = [];
	foreach ( $display['drilldowns'] as $anchorTable => $d ) {
		try {
			$viaTable = $cldf->resolveTableName($d['via']);
		} catch ( CLDFException $e ) {
			continue;
		}
		$linkCol = $d['linkColumn'] ?? cldf_fk_column_to($cldf, $viaTable, $anchorTable);
		$groupCol = $d['groupByResolved'] ?? null;
		if ( !$linkCol || !$groupCol ) continue;
		$targetTable = cldf_fk_target($cldf, $viaTable, $groupCol);
		if ( !$targetTable ) continue;
		$reverseSpec = [
			'via' => $d['via'],
			'linkColumn' => $groupCol,
			'groupByResolved' => $linkCol,
			'children' => $d['children'] ?? null,
			'label' => $d['reverseLabel'] ?? null,
		];
		if ( !$reverseSpec['label'] ) {
			$anchorLabel = $cldf->tableLabel($anchorTable);
			$reverseSpec['label'] = $anchorLabel . " ({%realizations and examples})";
		}
		$reverse[$targetTable][] = $reverseSpec;
	}
	$display['reverseDrilldowns'] = $reverse;
	return $display;
}

// Landing-page entry for morphology inventory tables (those with a forward
// drilldown config): exponents grouped by language, linking into each
// record's function/example drilldown.
function cldf_morphology_landing_html($cldf, $display) {
	$html = "";
	$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
	foreach ( $display['drilldowns'] as $table => $spec ) {
		$rows = $cldf->rows($table);
		if ( !$rows ) continue;
		$langCol = $cldf->roleColumn($table, 'languageReference');
		$pk = $cldf->primaryKey($table)[0];
		$html .= "<h2>" . htmlspecialchars($cldf->tableLabel($table)) . "</h2>";
		$html .= "<p><i>{%Browse affixes and other morphological exponents, grouped by language. Each links to the patterns it realizes and its example words.}</i></p>";
		if ( $langCol && $langTable ) {
			$byLang = [];
			foreach ( $rows as $r ) $byLang[$r[$langCol]][] = $r;
			uksort($byLang, function($a, $b) use ($cldf, $langTable) {
				$la = $cldf->get($langTable, $a);
				$lb = $cldf->get($langTable, $b);
				return strcasecmp($la['Name'] ?? $a, $lb['Name'] ?? $b);
			});
			foreach ( $byLang as $langId => $items ) {
				$lang = $cldf->get($langTable, $langId);
				$langName = $lang ? ($lang['Name'] ?? $langId) : $langId;
				usort($items, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
				$html .= "<p style='margin-bottom:4px'><b><a href='" . cldf_viewlink($langTable, $langId) . "'>" . cldf_cell($langName) . "</a></b> (" . count($items) . ")<br>";
				$links = [];
				foreach ( $items as $r ) {
					$rid = $r[$pk];
					$links[] = "<a href='" . cldf_viewlink($table, $rid) . "'>" . cldf_cell(cldf_label($r, $rid)) . "</a>";
				}
				$html .= implode(" &bull; ", $links) . "</p>";
			}
		} else {
			usort($rows, fn($a, $b) => strcasecmp(cldf_label($a, ''), cldf_label($b, '')));
			$links = [];
			foreach ( $rows as $r ) {
				$rid = $r[$pk];
				$links[] = "<a href='" . cldf_viewlink($table, $rid) . "'>" . cldf_cell(cldf_label($r, $rid)) . "</a>";
			}
			$html .= "<p>" . implode(" &bull; ", $links) . "</p>";
		}
		$html .= "<p><a href='" . cldf_tablelink($table) . "'>{%Browse all} " . htmlspecialchars($cldf->tableLabel($table)) . " &raquo;</a></p>";
	}
	return $html;
}

// Admin-facing overview of display.json + CLDF metadata (read-only for now;
// a guided editor can grow out of this later).
function cldf_settings_html($cldf, $display, $displayFile) {
	$displayPath = rtrim($cldf->dir, '/') . '/' . ($displayFile ?: 'display.json');
	$rawDisplay = null;
	if ( file_exists($displayPath) ) {
		$rawDisplay = json_decode(file_get_contents($displayPath), true);
	}
	$effective = $display;
	unset($effective['hooks']); // callables / runtime bindings -- not serializable config
	$hookSummary = [];
	foreach ( ($display['hooks'] ?? []) as $hk => $val ) {
		if ( $hk === 'languageLexemesHtml' ) {
			$hookSummary[$hk] = is_callable($val) ? '(callable)' : null;
		} else if ( is_array($val) ) {
			$hookSummary[$hk] = array_keys($val);
		} else {
			$hookSummary[$hk] = $val;
		}
	}

	$html = "<h1>{%CLDF settings}</h1>";
	$html .= "<p><a href='index.php?action=cldf'>&laquo; {%CLDF Data}</a></p>";
	$html .= "<p><i>{%Read-only overview of how this dataset is wired for TEITOK. Editing UI can come later; for now edit the JSON files on disk.}</i></p>";

	$html .= "<h2>{%Paths}</h2><table>";
	$html .= "<tr><th>{%CLDF folder}<td><tt>" . htmlspecialchars($cldf->dir) . "</tt>";
	$html .= "<tr><th>{%Metadata}<td><tt>" . htmlspecialchars(basename($cldf->metadataPath)) . "</tt>";
	$html .= "<tr><th>display.json<td><tt>" . htmlspecialchars($displayPath) . "</tt>"
		. ( file_exists($displayPath) ? "" : " <span class=wrong>({%missing})</span>" );
	$html .= "</table>";

	$html .= "<h2>{%Dataset metadata}</h2><table>";
	foreach ( ['dc:title', 'dc:conformsTo', 'dc:description', 'dc:creator', 'dc:bibliographicCitation', 'dc:source'] as $key ) {
		$val = $cldf->metadata[$key] ?? null;
		if ( $val === null || $val === '' ) continue;
		if ( is_array($val) ) $val = json_encode($val, JSON_UNESCAPED_UNICODE);
		$html .= "<tr><th>" . htmlspecialchars($key) . "<td>" . htmlspecialchars((string)$val);
	}
	$html .= "<tr><th>{%Tables}<td>" . count($cldf->tables());
	$html .= "</table>";

	$html .= "<h2>{%Tables in metadata}</h2><table><tr><th>{%File}<th>{%Component}<th>{%dc:title}<th>{%Columns}</tr>";
	foreach ( ($cldf->metadata['tables'] ?? []) as $t ) {
		$url = $t['url'] ?? '';
		$comp = $t['dc:conformsTo'] ?? '';
		if ( is_string($comp) && preg_match('/#([^#]+)$/', $comp, $m) ) $comp = $m[1];
		$cols = array_map(fn($c) => $c['name'] ?? '', $t['tableSchema']['columns'] ?? []);
		$html .= "<tr><td><tt>" . htmlspecialchars($url) . "</tt>"
			. "<td>" . htmlspecialchars((string)$comp)
			. "<td>" . htmlspecialchars((string)($t['dc:title'] ?? ''))
			. "<td style='font-size:90%'>" . htmlspecialchars(implode(', ', $cols)) . "</tr>";
	}
	$html .= "</table>";

	$html .= "<h2>{%display.json} ({%on disk})</h2>";
	if ( !is_array($rawDisplay) ) {
		$html .= "<p class=wrong>{%No display.json found (using built-in defaults only).}</p>";
	} else {
		$html .= "<pre style='max-height:28em; overflow:auto; background:#f7f7f7; padding:10px; border:1px solid #ddd; font-size:90%'>"
			. htmlspecialchars(json_encode($rawDisplay, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
			. "</pre>";
	}

	$html .= "<h2>{%Effective display config}</h2>";
	$html .= "<p><i>{%Defaults merged with display.json (plugins apply on top). Runtime hooks summarized separately.}</i></p>";
	$html .= "<pre style='max-height:28em; overflow:auto; background:#f7f7f7; padding:10px; border:1px solid #ddd; font-size:90%'>"
		. htmlspecialchars(json_encode($effective, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
		. "</pre>";

	$html .= "<h2>{%Plugin hooks}</h2>";
	$html .= "<pre style='background:#f7f7f7; padding:10px; border:1px solid #ddd; font-size:90%'>"
		. htmlspecialchars(json_encode($hookSummary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
		. "</pre>";

	return $html;
}
}
$cldfDisplay = cldf_enrich_display($cldf, $cldfDisplay);

cldf_load_plugins($cldf, $cldfDisplay);

// ------------------------------------------------------------------
// act=save : apply an edit or insert, then redirect back to act=view
// ------------------------------------------------------------------
if ( $act == "save" && $_SERVER['REQUEST_METHOD'] == "POST" ) {
	check_login();
	if ( !cldf_can_edit() ) { $maintext = "<p class=wrong>{%You need to be logged in as a local user to edit CLDF data}</p>"; return; }

	try {
		$table = $cldf->resolveTableName($tid);
		$fields = [];
		foreach ( $_POST as $key => $val ) {
			if ( substr($key, 0, 5) == "field" ) $fields[substr($key, 6)] = $val;
		}
		if ( $_POST['is_new'] ?? '' ) {
			$row = $cldf->insert($table, $fields);
			$newid = implode("\t", array_map(fn($c) => $row[$c] ?? "", $cldf->primaryKey($table)));
			header("location:" . cldf_viewlink($table, $newid));
		} else {
			$cldf->update($table, $id, $fields);
			header("location:" . cldf_viewlink($table, $id));
		}
		exit;
	} catch ( CLDFException $e ) {
		$maintext = "<p class=wrong>{%Could not save}: " . htmlspecialchars($e->getMessage()) . "</p>";
		$maintext .= "<p><a href='" . cldf_tablelink($tid) . "'>{%Back}</a></p>";
	}

// ------------------------------------------------------------------
// act=delete
// ------------------------------------------------------------------
} else if ( $act == "delete" ) {
	check_login();
	if ( !cldf_can_edit() ) { $maintext = "<p class=wrong>{%You need to be logged in as a local user to edit CLDF data}</p>"; return; }
	try {
		$table = $cldf->resolveTableName($tid);
		$cldf->delete($table, $id, ($_GET['force'] ?? '') == "1");
		header("location:" . cldf_tablelink($table));
		exit;
	} catch ( CLDFException $e ) {
		$maintext = "<h1>{%CLDF Data}</h1><p class=wrong>" . htmlspecialchars($e->getMessage()) . "</p>";
		if ( strpos($e->getMessage(), "still referenced by") !== false ) {
			$maintext .= "<p><a href='index.php?action=cldf&act=delete&tid=" . urlencode($tid) . "&id=" . urlencode($id) . "&force=1'>{%Delete anyway, leaving dangling references}</a></p>";
		}
		$maintext .= "<p><a href='" . cldf_viewlink($tid, $id) . "'>{%Back}</a></p>";
	}

// ------------------------------------------------------------------
// act=edit / act=new : show an edit form
// ------------------------------------------------------------------
} else if ( $act == "edit" || $act == "new" ) {
	check_login();
	if ( !cldf_can_edit() ) { $maintext = "<p class=wrong>{%You need to be logged in as a local user to edit CLDF data}</p>"; return; }

	try {
		$table = $cldf->resolveTableName($tid);
	} catch ( CLDFException $e ) {
		$maintext = "<p class=wrong>" . htmlspecialchars($e->getMessage()) . "</p>"; return;
	}
	$schema = $cldf->schema($table);
	$isNew = ( $act == "new" );
	$row = $isNew ? [] : $cldf->get($table, $id);
	if ( !$isNew && !$row ) { $maintext = "<p class=wrong>{%Not found}: $id</p>"; return; }

	$maintext = "<h1>" . ( $isNew ? "{%New record in}" : "{%Edit}" ) . " " . htmlspecialchars($cldf->tableLabel($table)) . "</h1>";
	$maintext .= "<form method=post action='index.php?action=cldf&act=save'>";
	$maintext .= "<input type=hidden name=tid value='" . htmlspecialchars($table) . "'>";
	$maintext .= "<input type=hidden name=is_new value='" . ( $isNew ? "1" : "" ) . "'>";
	if ( !$isNew ) $maintext .= "<input type=hidden name=orig_id value='" . htmlspecialchars($id) . "'>";
	$maintext .= "<table>";
	$pk = $cldf->primaryKey($table);
	foreach ( $schema['tableSchema']['columns'] as $col ) {
		$name = $col['name'];
		$val = htmlspecialchars($row[$name] ?? "");
		$req = !empty($col['required']) || in_array($name, $pk);
		$readonly = ( !$isNew && in_array($name, $pk) ) ? " readonly style='background: #eee'" : "";
		$maintext .= "<tr><th style='text-align: right'>" . htmlspecialchars($name) . ( $req ? " *" : "" ) . "<td>";
		$maintext .= "<input type=text name='field_" . htmlspecialchars($name) . "' value=\"$val\" size=60$readonly>";
	}
	$maintext .= "</table><p><input type=submit value='{%Save}'> <a href='" . ( $isNew ? cldf_tablelink($table) : cldf_viewlink($table, $id) ) . "'>{%Cancel}</a>";
	$maintext .= "</form>";

// ------------------------------------------------------------------
// act=inventory : full exponent list for one parameter
// ------------------------------------------------------------------
} else if ( $act == "inventory" ) {
	try {
		$table = $cldf->resolveTableName($tid);
	} catch ( CLDFException $e ) {
		$maintext = "<p class=wrong>" . htmlspecialchars($e->getMessage()) . "</p>"; return;
	}
	$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
	$fnTable = cldf_functions_table($cldf, $cldfDisplay);
	$process = $_GET['process'] ?? '';
	$langId = $_GET['cldf_lang'] ?? null;

	if ( $fnTable && $table === $fnTable && $process !== '' ) {
		$row = $cldf->get($table, $id);
		if ( !$row ) { $maintext = "<h1>{%CLDF Data}</h1><p class=wrong>{%Not found}: " . htmlspecialchars($id) . "</p>"; return; }
		$maintext = "<h1>" . htmlspecialchars($cldf->tableLabel($table)) . ": " . htmlspecialchars(cldf_label($row, $id)) . "</h1>";
		$maintext .= "<p><a href='" . cldf_viewlink($table, $id) . "&process=" . urlencode($process) . "'>&laquo; {%Back to function view}</a></p>";
		$maintext .= cldf_function_inventory_html($cldf, $cldfDisplay, $id, $process, $langId);
	} else if ( $table === $paramTable ) {
		$row = $cldf->get($table, $id);
		if ( !$row ) { $maintext = "<h1>{%CLDF Data}</h1><p class=wrong>{%Not found}: " . htmlspecialchars($id) . "</p>"; return; }
		$maintext = "<h1>" . htmlspecialchars($cldf->tableLabel($table)) . ": " . htmlspecialchars(cldf_label($row, $id)) . "</h1>";
		$maintext .= "<p><a href='" . cldf_viewlink($table, $id) . "'>&laquo; {%Back to parameter view}</a></p>";
		$maintext .= cldf_parameter_inventory_html($cldf, $cldfDisplay, $row, $langId);
	} else {
		$maintext = "<p class=wrong>{%Inventory view applies to parameters or semantic functions (with process=) only.}</p>";
	}

// ------------------------------------------------------------------
// act=view : one record, with resolved foreign keys and back-references
// ------------------------------------------------------------------
} else if ( $act == "view" ) {
	try {
		$table = $cldf->resolveTableName($tid);
	} catch ( CLDFException $e ) {
		$maintext = "<p class=wrong>" . htmlspecialchars($e->getMessage()) . "</p>"; return;
	}
	$row = $cldf->get($table, $id);
	if ( !$row ) { $maintext = "<h1>{%CLDF Data}</h1><p class=wrong>{%Not found}: " . htmlspecialchars($id) . "</p>"; return; }
	$resolved = $cldf->resolve($table, $row);
	$fkmap = cldf_fk_map($cldf, $table);

	$maintext = "<h1>" . htmlspecialchars($cldf->tableLabel($table)) . ": " . htmlspecialchars(cldf_label($row, $id)) . "</h1>";
	$maintext .= "<p><a href='" . cldf_tablelink($table) . "'>&laquo; {%Back to} " . htmlspecialchars($cldf->tableLabel($table)) . "</a>";
	if ( cldf_can_edit() ) $maintext .= " &bull; <a href='index.php?action=cldf&act=edit&tid=" . urlencode($table) . "&id=" . urlencode($id) . "'>{%Edit}</a>"
		. " &bull; <a href='index.php?action=cldf&act=delete&tid=" . urlencode($table) . "&id=" . urlencode($id) . "' onClick=\"return confirm('{%Delete this record?}')\">{%Delete}</a>";
	$maintext .= cldf_raw_toggle("act=view&tid=" . urlencode($table) . "&id=" . urlencode($id), $raw);

	$maintext .= "<table>";
	foreach ( $row as $col => $val ) {
		if ( !$raw && cldf_field_is_empty($val) ) continue;
		$isLong = !is_array($val) && mb_strlen((string)$val) > 80;
		$maintext .= "<tr><th style='text-align: right" . ( $isLong ? "; vertical-align: top" : "" ) . "'>" . htmlspecialchars($col)
			. "<td" . ( $isLong ? " style='max-width: 40em'" : "" ) . ">";
		if ( $raw || !isset($fkmap[$col]) ) {
			$maintext .= cldf_cell($val, false);
		} else {
			// Friendly view: show the resolved label AS the cell (not
			// "raw-id -> label"), with the raw ID kept in a hover title for
			// anyone who does need to see/copy it.
			$maintext .= cldf_render_cell($cldf, $table, $col, $row, false, $fkmap);
		}
	}
	$maintext .= "</table>";

	if ( !$raw ) {
		$maintext .= cldf_external_links_html($cldf, $table, $id);
		// Parameter pages: guided coding/exponents first; plugin blocks
		// (lexical attestations) come after. Other tables keep viewBlocks early.
		if ( $table !== ($cldf->tablesByType['ParameterTable'] ?? null) ) {
			$maintext .= cldf_view_blocks_html($cldf, $cldfDisplay, $table, $row);
		}
	}

	// Guided views take over from here, chosen by CLDF component type (any
	// LanguageTable, any ParameterTable -- works for any CLDF dataset that
	// declares them, not just this one) or, for a table with no standard
	// CLDF meaning at all, by an explicit $cldfDisplay drilldown config.
	// The raw view is explicitly about seeing the underlying rows
	// unresolved, and a table matching none of the above keeps the
	// generic reverse-reference dump below -- which is also the fallback
	// for a drilldown-shaped table when no config describes it.
	$drilldownHtml = ( !$raw && isset($cldfDisplay['drilldowns'][$table]) ) ? cldf_drilldown_html($cldf, $cldfDisplay, $table, $row) : null;
	if ( !$raw && $table === ($cldf->tablesByType['LanguageTable'] ?? null) ) {
		$maintext .= cldf_language_profile_html($cldf, $cldfDisplay, $row);
	} else if ( !$raw && $table === ($cldf->tablesByType['ParameterTable'] ?? null) ) {
		$maintext .= cldf_parameter_crosslang_html($cldf, $cldfDisplay, $row);
		$maintext .= cldf_view_blocks_html($cldf, $cldfDisplay, $table, $row);
	} else if ( !$raw && cldf_functions_table($cldf, $cldfDisplay) && $table === cldf_functions_table($cldf, $cldfDisplay) ) {
		$process = $_GET['process'] ?? '';
		if ( $process !== '' ) {
			$maintext .= cldf_function_process_crosslang_html($cldf, $cldfDisplay, $row, $process);
		} else {
			$maintext .= cldf_function_profile_html($cldf, $cldfDisplay, $row);
		}
	} else if ( !$raw && in_array($table, $cldf->pivotTables(), true) ) {
		$maintext .= cldf_value_profile_html($cldf, $cldfDisplay, $table, $row);
	} else if ( !$raw && cldf_is_dimension_table($cldf, $cldfDisplay, $table) ) {
		$maintext .= cldf_dimension_profile_html($cldf, $cldfDisplay, $table, $row);
	}
	if ( !$raw && $table !== ($cldf->tablesByType['ParameterTable'] ?? null) ) {
		foreach ( ($cldfDisplay['reverseDrilldowns'][$table] ?? []) as $revSpec ) {
			$revHtml = cldf_drilldown_html($cldf, $cldfDisplay, $table, $row, $revSpec);
			if ( $revHtml ) $maintext .= $revHtml;
		}
	}
	if ( !$raw && $drilldownHtml !== null ) {
		$maintext .= $drilldownHtml;
	} else if ( !$raw && $table !== ($cldf->tablesByType['LanguageTable'] ?? null) && $table !== ($cldf->tablesByType['ParameterTable'] ?? null) && !in_array($table, $cldf->pivotTables(), true) && !cldf_is_dimension_table($cldf, $cldfDisplay, $table) && $drilldownHtml === null ) {
		// Reverse references: e.g. on a ParameterTable record, show the
		// exponentfunctions.csv rows (and thus exponents) that realize it; on
		// an exponents.csv record, show its ExponentFunctionTable rows and
		// their examples. Every column goes through cldf_render_cell() too, so
		// e.g. an examples.csv back-reference list shows its Language_ID as a
		// link to "English", not the bare glottocode.
		// Dimension tables (formation types, …) use cldf_dimension_profile_html
		// instead of this raw dump.
		$refs = $cldf->referencingRows($table, $row);
		foreach ( $refs as $refTable => $refRows ) {
			$refFkmap = cldf_fk_map($cldf, $refTable);
			$maintext .= "<h3>" . htmlspecialchars($cldf->tableLabel($refTable)) . " (" . count($refRows) . ")</h3><table>";
			$cols = array_keys($refRows[0]);
			$maintext .= "<tr>"; foreach ( $cols as $c ) $maintext .= "<th>" . htmlspecialchars($c); $maintext .= "\n";
			foreach ( $refRows as $r ) {
				$rid = $r[$cldf->primaryKey($refTable)[0]];
				$maintext .= "<tr>";
				foreach ( $cols as $i => $c ) {
					$maintext .= "<td>";
					if ( $i == 0 ) $maintext .= "<a href='" . cldf_viewlink($refTable, $rid) . "'>" . cldf_cell(cldf_label($r, $rid)) . "</a>";
					else $maintext .= cldf_render_cell($cldf, $refTable, $c, $r, $raw, $refFkmap);
				}
			}
			$maintext .= "</table>";
		}
	}

// ------------------------------------------------------------------
// act=table : browse/search one table
// ------------------------------------------------------------------
} else if ( $act == "table" ) {
	try {
		$table = $cldf->resolveTableName($tid);
	} catch ( CLDFException $e ) {
		$maintext = "<p class=wrong>" . htmlspecialchars($e->getMessage()) . "</p>"; return;
	}
	$schema = $cldf->schema($table);
	$columns = array_map(fn($c) => $c['name'], $schema['tableSchema']['columns']);
	$pk = $cldf->primaryKey($table)[0];

	$q = trim($_GET['q'] ?? '');
	$dtMax = 5000; // client-side DataTables; above this fall back to PHP paging
	$perpage = 50;
	$page = max(0, intval($_GET['page'] ?? 0));

	// Optional ?q= still filters server-side (e.g. landing search forms); the
	// on-page search box is DataTables' own filter — no second form here.
	if ( $q !== "" ) {
		$allmatches = [];
		foreach ( $cldf->rows($table) as $row ) {
			foreach ( $row as $val ) {
				if ( is_string($val) && stripos($val, $q) !== false ) { $allmatches[] = $row; break; }
			}
		}
		$total = count($allmatches);
		$useDt = $total <= $dtMax;
		$rows = $useDt ? $allmatches : array_slice($allmatches, $page * $perpage, $perpage);
	} else {
		$allrows = $cldf->rows($table);
		$total = count($allrows);
		$useDt = $total <= $dtMax;
		$rows = $useDt ? $allrows : $cldf->find($table, [], false, $perpage, $page * $perpage);
	}

	$fkmap = cldf_fk_map($cldf, $table);

	$maintext = "<h1>" . htmlspecialchars($cldf->tableLabel($table)) . " <span style='font-weight:normal; font-size:70%; color:#888'>(" . htmlspecialchars($table) . ")</span></h1>";
	$maintext .= "<p><a href='index.php?action=cldf'>&laquo; {%All tables}</a>";
	if ( cldf_can_edit() ) $maintext .= " &bull; <a href='index.php?action=cldf&act=new&tid=" . urlencode($table) . "'>{%New record}</a>";
	$maintext .= cldf_raw_toggle("act=table&tid=" . urlencode($table) . "&q=" . urlencode($q), $raw);
	$maintext .= "</p>";
	$maintext .= "<p>$total {%records}" . ( $q !== "" ? " {%matching} \"" . htmlspecialchars($q) . "\"" : "" )
		. ( !$raw && $fkmap ? " &bull; <i>{%linked columns show the referenced record's name -- switch to Raw view to see the plain IDs}</i>" : "" ) . "</p>";

	$dtId = 'cldf-dt-table';
	$maintext .= "<table id='$dtId' class='display' style='width:100%'><thead><tr>";
	foreach ( $columns as $c ) $maintext .= "<th>" . htmlspecialchars($c);
	$maintext .= "</tr></thead><tbody>\n";
	foreach ( $rows as $row ) {
		$maintext .= "<tr>";
		foreach ( $columns as $i => $c ) {
			$maintext .= "<td>";
			if ( $i == 0 ) $maintext .= "<a href='" . cldf_viewlink($table, $row[$pk]) . "'>" . cldf_cell($row[$c]) . "</a>";
			else $maintext .= cldf_render_cell($cldf, $table, $c, $row, $raw, $fkmap);
		}
		$maintext .= "</tr>";
	}
	$maintext .= "</tbody></table>";

	if ( $useDt ) {
		$maintext .= cldf_datatables_html($dtId, 25);
	} else if ( $total > $perpage ) {
		$npages = ceil($total / $perpage);
		$maintext .= "<p>";
		for ( $p = 0; $p < $npages; $p++ ) {
			if ( $p == $page ) $maintext .= "<b>" . ($p+1) . "</b> ";
			else $maintext .= "<a href='" . cldf_tablelink($table, "&q=" . urlencode($q) . "&page=$p" . ($raw ? "&raw=1" : "")) . "'>" . ($p+1) . "</a> ";
		}
	}

// ------------------------------------------------------------------
// act=matrix : languages-as-columns comparison table. This has no direct
// equivalent among the standard CLDF/CLLD browsing patterns (WALS-style
// tools browse "by language" or "by parameter" one at a time, not both at
// once as a grid) -- it's the one guided view built specifically because
// nothing established already covers it.
// ------------------------------------------------------------------
} else if ( $act == "matrix" ) {
	// Which sub-grid to show is now "which configured grid id" instead of
	// a hardcoded word-formation/semantic switch -- generic over however
	// many (or few, or zero) grids $cldfDisplay defines.
	$gridSpecs = cldf_grid_specs($cldfDisplay);
	$gridIds = array_map(fn($g) => $g['id'] ?? ($g['label'] ?? 'all'), $gridSpecs);
	$gridId = in_array($_GET['grid'] ?? '', $gridIds, true) ? $_GET['grid'] : $gridIds[0];
	$spec = $gridSpecs[array_search($gridId, $gridIds, true)];
	$group = trim($_GET['group'] ?? '');

	$groups = cldf_language_groups($cldf, $cldfDisplay);
	$languages = [];
	foreach ( $groups as $label => $langs ) {
		if ( $group !== '' && stripos($label, $group) === false ) continue;
		foreach ( $langs as $l ) $languages[] = $l;
	}
	usort($languages, fn($a, $b) => strcasecmp($a['Name'] ?? '', $b['Name'] ?? ''));

	$poolById = [];
	foreach ( $languages as $l ) $poolById[$l['ID']] = $l;
	$selectedLangIds = cldf_matrix_selected_lang_ids();
	$pickerSubmitted = ( ($_GET['picker'] ?? '') === '1' );
	$visibleLanguages = cldf_matrix_visible_languages($languages, $cldfDisplay, $selectedLangIds );
	// When the user applied the picker with nothing checked, honour the empty set.
	if ( $pickerSubmitted && $selectedLangIds !== null && !$selectedLangIds ) $visibleLanguages = [];
	$langIdsForUrl = ( $selectedLangIds !== null ) ? array_map(fn($l) => $l['ID'], $visibleLanguages) : null;
	$checkedInPicker = ( $selectedLangIds !== null ) ? $selectedLangIds : array_map(fn($l) => $l['ID'], $visibleLanguages );

	$params = cldf_grid_params($cldf, $cldfDisplay, $spec);
	$ordered = cldf_grid_order($params, $spec);

	// Index every pivot table's rows once by "Parameter_ID|Language_ID"
	// instead of one find() scan per grid cell -- this loop is params x
	// languages calls. Covers however many pivot tables this dataset has
	// (almost always just one).
	$index = [];
	foreach ( $cldf->pivotTables() as $pt ) {
		$langCol = $cldf->roleColumn($pt, 'languageReference');
		$paramCol = $cldf->roleColumn($pt, 'parameterReference');
		foreach ( $cldf->rows($pt) as $v ) $index[$v[$paramCol] . '|' . $v[$langCol]] = ['table' => $pt, 'value' => $v];
	}

	$maintext = "<h1>{%Compare languages}</h1>";
	$maintext .= "<p><a href='index.php?action=cldf'>&laquo; {%CLDF Data}</a></p>";
	if ( count($gridSpecs) > 1 ) {
		$links = [];
		foreach ( $gridSpecs as $i => $g ) {
			$gid = $gridIds[$i];
			$label = htmlspecialchars($g['label'] ?? $gid);
			$links[] = ( $gid === $gridId ) ? "<b>$label</b>"
				: "<a href='" . cldf_matrix_url($gid, $group, $langIdsForUrl) . "'>$label</a>";
		}
		$maintext .= "<p><b>{%Show}:</b> " . implode(" &bull; ", $links) . "</p>";
	}

	if ( count($groups) > 1 ) {
		$maintext .= "<p><b>{%Group}:</b> "
			. ( $group === '' ? "<b>{%All}</b>" : "<a href='" . cldf_matrix_url($gridId, '', $langIdsForUrl) . "'>{%All}</a>" );
		foreach ( array_keys($groups) as $label ) {
			$maintext .= " &bull; " . ( $group !== '' && strcasecmp($group, $label) === 0
				? "<b>" . htmlspecialchars($label) . "</b>"
				: "<a href='" . cldf_matrix_url($gridId, $label, null) . "'>" . htmlspecialchars($label) . "</a>" );
		}
		$maintext .= "</p>";
	}

	if ( !$languages ) {
		$maintext .= "<p class=wrong>{%No languages match this filter}</p>";
	} else if ( !$ordered ) {
		$maintext .= "<p class=wrong>{%No parameters in this view}</p>";
	} else {
		if ( count($languages) > 1 ) {
			$maintext .= cldf_matrix_picker_html($groups, $poolById, $checkedInPicker, $gridId, $group, count($visibleLanguages), count($languages));
		}
		if ( !$visibleLanguages ) {
			$maintext .= "<p class=wrong>{%Select at least one language column above, then click Update columns.}</p>";
		} else if ( count($languages) > count($visibleLanguages) && $selectedLangIds === null ) {
			$maintext .= "<p style='color:#666; font-size:90%'><i>{%Showing the first} " . count($visibleLanguages) . " {%of} " . count($languages)
				. " {%languages alphabetically -- use Language columns above to choose a different set.}</i></p>";
		}
		$langTable = $cldf->tablesByType['LanguageTable'] ?? null;
		$paramTable = $cldf->tablesByType['ParameterTable'] ?? null;
		if ( $visibleLanguages ) {
			$maintext .= "<p><i>{%Click a cell to see the underlying value record; click a language name for its full profile; click a parameter for its cross-language comparison.}</i></p>";
			$maintext .= "<div style='overflow-x:auto'><table style='border-collapse:collapse'>";
			$maintext .= "<tr><th style='position:sticky; left:0; background:#fff; z-index:1'>{%Parameter}";
			foreach ( $visibleLanguages as $lang ) {
				$maintext .= "<th><a href='" . cldf_viewlink($langTable, $lang['ID']) . "'>" . htmlspecialchars($lang['Name']) . "</a>";
			}
			$maintext .= "\n";
			$colspan = count($visibleLanguages) + 1;
			foreach ( $ordered as $o ) {
				$p = $o['param'];
				if ( cldf_group_label_visible($o['groupLabel'] ?? null) ) {
					$maintext .= "<tr><td colspan='$colspan' style='background:#f0f0f0'><b>" . $o['groupLabel'] . "</b></td></tr>";
				}
				$maintext .= "<tr><td style='position:sticky; left:0; background:#fff; z-index:1'><a href='" . cldf_viewlink($paramTable, $p['ID']) . "' title='" . htmlspecialchars($p['Name']) . "'>" . $o['rowLabel'] . "</a>";
				foreach ( $visibleLanguages as $lang ) {
					$cell = $index[$p['ID'] . '|' . $lang['ID']] ?? null;
					$maintext .= "<td style='text-align:center'>" . cldf_value_cell($cldf, $cldfDisplay, $cell['table'] ?? null, $cell['value'] ?? null, false);
				}
			}
			$maintext .= "</table></div>";
		}
	}

// ------------------------------------------------------------------
// Admin: display.json + CLDF metadata (read-only for now)
// ------------------------------------------------------------------
} else if ( $act === 'settings' ) {
	if ( !cldf_is_admin() ) {
		$maintext = "<h1>{%CLDF settings}</h1><p class=wrong>{%You need admin permissions to view CLDF settings}</p>";
	} else {
		$maintext = cldf_settings_html($cldf, $cldfDisplay, $cldfDisplayFile);
	}

// ------------------------------------------------------------------
// Plugin customActs (dataset-specific; registered via display.json plugins)
// ------------------------------------------------------------------
} else if ( $act !== '' && isset($cldfDisplay['hooks']['customActs'][$act]) ) {
	$handler = $cldfDisplay['hooks']['customActs'][$act];
	$maintext = is_callable($handler) ? $handler($cldf, $cldfDisplay) : "<p class=wrong>{%Invalid plugin act handler}</p>";

// ------------------------------------------------------------------
// default: list every table in the dataset
// ------------------------------------------------------------------
} else {
	$projTitle = cldf_project_title($cldf);
	$maintext = "<h1>" . htmlspecialchars($projTitle) . "</h1>";
	$dcTitle = trim((string)($cldf->metadata['dc:title'] ?? ''));
	if ( $dcTitle !== '' && $dcTitle !== $projTitle ) {
		$maintext .= "<p>" . htmlspecialchars($dcTitle) . "</p>";
	}
	if ( cldf_is_admin() ) {
		$maintext .= "<p><a href='index.php?action=cldf&act=settings'><b>{%CLDF settings}</b></a>"
			. " <span style='color:#888'>({%display.json} + {%metadata})</span></p>";
	}

	$maintext .= cldf_landing_blocks_html($cldf, $cldfDisplay);

	// Guided entry points: every CLDF StructureDataset/Wordlist/etc. that
	// has a LanguageTable and/or ParameterTable is naturally browsed "by
	// language" or "by parameter/concept" (this is how WALS/Grambank/APICS
	// are organized) -- so lead with those instead of a flat list of raw
	// CSV tables. Purely generic: driven by which standard CLDF components
	// this dataset actually declares, nothing morpho-ufal-specific.
	// Languages: grouped by Family/Subfamily (not just an alphabetical
	// list) so "select by language family" is answered right on the
	// landing page, plus a way into the languages-as-columns matrix --
	// this dataset's own addition, since no standard CLDF component
	// covers either.
	if ( isset($cldf->tablesByType['LanguageTable']) ) {
		$langTable = $cldf->tablesByType['LanguageTable'];
		$maintext .= "<h2>{%Languages}</h2>";
		$maintext .= cldf_languages_map_html($cldf, $cldfDisplay);
		$maintext .= "<form method=get action='index.php' style='margin-bottom: 6px;'><input type=hidden name=action value=cldf><input type=hidden name=act value=table><input type=hidden name=tid value='" . htmlspecialchars($langTable) . "'>"
			. "<input type=text name=q placeholder='{%search} {%Languages}...'> <input type=submit value='{%Search}'></form>";
		$maintext .= "<p><a href='index.php?action=cldf&act=matrix'><b>{%Compare languages in a table} &raquo;</b></a></p>";

		$groups = cldf_language_groups($cldf, $cldfDisplay);
		foreach ( $groups as $label => $langs ) {
			$maintext .= "<p style='margin-bottom:2px'><b>" . htmlspecialchars($label) . "</b> (" . count($langs) . ")<br>";
			$links = array_map(fn($l) => "<a href='" . cldf_viewlink($langTable, $l['ID']) . "'>" . cldf_cell($l['Name']) . "</a>", $langs);
			$maintext .= implode(" &bull; ", $links) . "</p>";
		}
	}

	if ( !empty($cldfDisplay['dimensions']) ) {
		$maintext .= "<h2>{%Pattern dimensions}</h2>";
		$maintext .= "<p><i>{%Argument role, formation type, class change, and productivity are stored separately; patterns combine them into questionnaire rows.}</i></p>";
		foreach ( $cldfDisplay['dimensions'] as $key => $dimUrl ) {
			try {
				$dimTable = $cldf->resolveTableName($dimUrl);
			} catch ( CLDFException $e ) {
				continue;
			}
			$maintext .= "<p><a href='" . cldf_tablelink($dimTable) . "'><b>" . htmlspecialchars($cldf->tableLabel($dimTable)) . "</b></a>"
				. " <span style='color:#888'>(" . count($cldf->rows($dimTable)) . ")</span></p>";
		}
	}

	if ( isset($cldf->tablesByType['ParameterTable']) ) {
		$table = $cldf->tablesByType['ParameterTable'];
		$pk = $cldf->primaryKey($table)[0];
		$gridSpecs = cldf_grid_specs($cldfDisplay);
		$maintext .= "<h2>{%Patterns}</h2>";
		$maintext .= "<p><i>{%Each pattern is one questionnaire row, generated from structured dimensions and language codings. Browse by section or open a language profile for the full overview table.}</i></p>";
		$maintext .= "<form method=get action='index.php' style='margin-bottom: 6px;'><input type=hidden name=action value=cldf><input type=hidden name=act value=table><input type=hidden name=tid value='" . htmlspecialchars($table) . "'>"
			. "<input type=text name=q placeholder='{%search} {%Patterns}...'> <input type=submit value='{%Search}'></form>";

		foreach ( $gridSpecs as $spec ) {
			$params = cldf_grid_params($cldf, $cldfDisplay, $spec);
			$ordered = cldf_grid_order($params, $spec);
			$label = htmlspecialchars($spec['label'] ?? ($spec['id'] ?? '{%Patterns}'));
			$maintext .= "<h3>$label (" . count($ordered) . ")</h3>";
			if ( count($gridSpecs) > 1 ) {
				$gid = $spec['id'] ?? '';
				if ( $gid ) {
					$maintext .= "<p><a href='index.php?action=cldf&act=matrix&grid=" . urlencode($gid) . "'>{%Compare languages in a table} &raquo;</a></p>";
				}
			}
			$showMax = 40;
			$shown = array_slice($ordered, 0, $showMax);
			$maintext .= "<div style='columns: 3 200px; column-gap: 12px;'>";
			foreach ( $shown as $o ) {
				$p = $o['param'];
				$maintext .= "<div><a href='" . cldf_viewlink($table, $p[$pk]) . "' title='" . htmlspecialchars($p['Name'] ?? '') . "'>"
					. $o['rowLabel'] . "</a></div>";
			}
			$maintext .= "</div>";
			if ( count($ordered) > $showMax ) {
				$maintext .= "<p><i>{%Showing} $showMax {%of} " . count($ordered) . " &mdash; <a href='" . cldf_tablelink($table) . "'>{%browse all patterns} &raquo;</a></i></p>";
			}
		}
	}

	if ( $cldfDisplay['drilldowns'] ) {
		$maintext .= cldf_morphology_landing_html($cldf, $cldfDisplay);
	}

	$maintext .= "<h2>{%All tables}</h2><p><i>{%The complete list of tables in this CLDF dataset, including ones without their own guided view above.}</i></p>";
	$maintext .= "<table id='cldf-dt-alltables' class='display' style='width:100%'><thead><tr><th>{%Table}<th>{%CLDF component}<th>{%Rows}<th>{%Columns}</tr></thead><tbody>\n";
	foreach ( $cldf->tables() as $url => $info ) {
		// Friendly display name as the link text (e.g. "Exponent Functions"),
		// with the raw CSV filename kept alongside in a muted note -- worth
		// keeping visible here specifically, since this table doubles as a
		// map to the files on disk for anyone editing raw/*.csv by hand.
		$maintext .= "<tr><td><a href='" . cldf_tablelink($url) . "'>" . htmlspecialchars($cldf->tableLabel($url)) . "</a>"
			. " <span style='font-size:85%; color:#888'>(" . htmlspecialchars($url) . ")</span>";
		// Escape only a real component name -- the "<i>...</i>" fallback for a
		// custom table is markup, not data, and must NOT be run through
		// htmlspecialchars() or it renders as literal "&lt;i&gt;" text instead
		// of italics.
		$maintext .= "<td>" . ( $info['component'] ? htmlspecialchars($info['component']) : "<i>{%custom}</i>" );
		$maintext .= "<td align=right data-order='" . (int)$info['rowCount'] . "'>" . $info['rowCount'];
		$maintext .= "<td>" . htmlspecialchars(implode(", ", $info['columns']));
		$maintext .= "</tr>";
	}
	$maintext .= "</tbody></table>";
	$maintext .= cldf_datatables_html('cldf-dt-alltables', 25);
}

?>
