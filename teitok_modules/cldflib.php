<?php
/*
cldflib.php
===========

(c) 2026 -- written for the morpho-ufal / TEITOK integration

A generic, framework-independent PHP reader/writer for CLDF
(https://cldf.clld.org) datasets: parses a CSVW/JSON-LD "*-metadata.json"
file (LanguageTable, ParameterTable, ValueTable, ... or any custom table a
dataset adds) and gives you table listing, search, single-record lookup
with resolved foreign keys, and in-place edit/insert/delete that writes
straight back to the CSV files the CLDF dataset is made of.

This file has NO TEITOK dependency -- no $settings, no getset(), no
Smarty. It only touches the filesystem inside the CLDF directory it's
given. That's deliberate: the point of this module (per the brief -- "a
module that could handle CLDF files in general") is that it should work
for *any* CLDF dataset, not just morpho-ufal, so it's written and tested
standalone (see test_cldflib.php) and wired into TEITOK's action-based
routing by the much thinner cldf.php next to it.

Usage:
    require_once("cldflib.php");
    $ds = new CLDFDataset("/path/to/cldf/StructureDataset-metadata.json");
    $tables   = $ds->tables();                       // table_url => info
    $rows     = $ds->find("values.csv", ["Value" => "yes"]);
    $row      = $ds->get("languages.csv", "stan1293");
    $resolved = $ds->resolve("values.csv", $row);     // + _ref_* joined rows
    $ds->update("languages.csv", "stan1293", ["Name" => "English"]);
    $ds->insert("exponents.csv", [...]);
    $ds->delete("exponents.csv", "stan1293-eng-suf-ish");

Known limitations (kept deliberately simple for a first integration --
see teitok-cldf/README.md for the fuller list and how to extend):
  - CSVW `dialect` support covers delimiter/quoteChar/header/commentPrefix/
    trim, which covers every CLDF dataset seen in practice (CLDF mandates
    RFC 4180-ish CSV); more exotic dialects (e.g. non-CSV `tabular-data`)
    are not handled.
  - No datatype coercion: every cell is a string, as in the source CSV.
    Good enough for search/display; a caller wanting typed values (int,
    boolean, list via `separator`) should cast after reading.
  - `update`/`insert`/`delete` rewrite the whole CSV file. Fine up to
    several tens of thousands of rows (typical CLDF dataset size); a
    dataset with e.g. a multi-million-row ValueTable would want streaming
    writes instead.
  - Concurrent edits are not locked. Add file locking (flock) at the
    cldf.php level if multiple editors are expected.
*/

class CLDFException extends Exception {}

class CLDFDataset {

    public $dir;                 // directory containing the metadata file
    public $metadataPath;
    public $metadata;            // decoded JSON
    public $tablesByUrl = [];    // url => table schema (from metadata)
    public $tablesByType = [];   // dc:conformsTo component name => url

    private $rowCache = [];      // url => [ pk_tuple_string => row ]
    private $rowsCache = [];     // url => [ row, row, ... ] in file order

    const CLDF_NS = "http://cldf.clld.org/v1.0/terms.rdf#";

    function __construct($metadataPath) {
        if (is_dir($metadataPath)) {
            $metadataPath = $this->locateMetadata($metadataPath);
        }
        if (!$metadataPath || !file_exists($metadataPath)) {
            throw new CLDFException("CLDF metadata file not found: $metadataPath");
        }
        $this->metadataPath = $metadataPath;
        $this->dir = dirname($metadataPath);
        $json = file_get_contents($metadataPath);
        $this->metadata = json_decode($json, true);
        if ($this->metadata === null) {
            throw new CLDFException("CLDF metadata file is not valid JSON: $metadataPath");
        }
        foreach ((array)($this->metadata['tables'] ?? []) as $table) {
            $url = $table['url'];
            $this->tablesByUrl[$url] = $table;
            if (!empty($table['dc:conformsTo'])) {
                $type = preg_replace('/^.*#/', '', $table['dc:conformsTo']);
                $this->tablesByType[$type] = $url;
            }
        }
    }

    // Look for the first *-metadata.json in a directory (StructureDataset-
    // metadata.json, Wordlist-metadata.json, Generic-metadata.json, ...)
    private function locateMetadata($dir) {
        foreach (glob(rtrim($dir, '/') . "/*-metadata.json") as $f) {
            return $f;
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Introspection
    // ------------------------------------------------------------------

    // List every table with a human-friendly summary: url, component type
    // (LanguageTable/ValueTable/... or null for a custom table), columns,
    // primary key, row count.
    function tables() {
        $out = [];
        foreach ($this->tablesByUrl as $url => $table) {
            $out[$url] = [
                'url' => $url,
                'component' => !empty($table['dc:conformsTo'])
                    ? preg_replace('/^.*#/', '', $table['dc:conformsTo']) : null,
                'columns' => array_map(fn($c) => $c['name'], $table['tableSchema']['columns']),
                'primaryKey' => $table['tableSchema']['primaryKey'] ?? [],
                'foreignKeys' => $table['tableSchema']['foreignKeys'] ?? [],
                'rowCount' => count($this->rows($url)),
            ];
        }
        return $out;
    }

    // A human-friendly display name for a table, e.g. "Languages" instead
    // of "languages.csv" or "LanguageTable" -- used anywhere a table name
    // becomes a page heading. Resolved in order of preference:
    //   1. This table's own "dc:title" in the metadata, if the dataset
    //      author set one (works for any CLDF dataset, standard or custom
    //      table alike -- this is the only source a custom table can rely
    //      on for something better than its raw filename).
    //   2. A built-in mapping for the standard CLDF/CLDF-derived
    //      components (LanguageTable -> "Languages", etc.), so a dataset
    //      that never bothered to set dc:title still gets a decent label
    //      for its standard tables.
    //   3. The filename with ".csv" stripped and separators turned into
    //      spaces (title-cased) -- a best-effort fallback for a custom
    //      table with neither a title nor a recognized component.
    private static $STANDARD_TABLE_LABELS = [
        'LanguageTable' => 'Languages',
        'ParameterTable' => 'Parameters',
        'CodeTable' => 'Codes',
        'ValueTable' => 'Values',
        'ExampleTable' => 'Examples',
        'FormTable' => 'Forms',
        'FormSlices' => 'Form Slices',
        'CognateTable' => 'Cognates',
        'CognatesetTable' => 'Cognate Sets',
        'CognatesetReference' => 'Cognate Set References',
        'BorrowingTable' => 'Borrowings',
        'FunctionalEquivalenceSetTable' => 'Functional Equivalence Sets',
        'MediaTable' => 'Media',
        'ContributionTable' => 'Contributions',
        'SourceTable' => 'Sources',
        'EntryTable' => 'Entries',
        'SenseTable' => 'Senses',
        'ExampleSlices' => 'Example Slices',
    ];

    function tableLabel($url) {
        $url = $this->resolveTableName($url);
        $table = $this->tablesByUrl[$url];
        if (!empty($table['dc:title'])) return $table['dc:title'];
        $component = !empty($table['dc:conformsTo'])
            ? preg_replace('/^.*#/', '', $table['dc:conformsTo']) : null;
        if ($component && isset(self::$STANDARD_TABLE_LABELS[$component])) {
            return self::$STANDARD_TABLE_LABELS[$component];
        }
        if ($component) {
            // An unrecognized-but-standard-shaped component name, e.g. a
            // future CLDF module this list hasn't caught up with yet:
            // "FooBarTable" -> "Foo Bar".
            $pretty = preg_replace('/Table$/', '', $component);
            $pretty = preg_replace('/(?<!^)(?=[A-Z])/', ' ', $pretty);
            return $pretty;
        }
        $pretty = preg_replace('/\.csv$/i', '', $url);
        $pretty = preg_replace('/[_-]+/', ' ', $pretty);
        $pretty = preg_replace('/(?<!^)(?=[A-Z])/', ' ', $pretty);
        return ucwords(trim($pretty));
    }

    // Resolve a table by either its exact CSV url ("languages.csv") or its
    // CLDF component name ("LanguageTable"). Throws if unknown -- callers
    // MUST go through this (never build a filesystem path from raw user
    // input) so a request like ?tid=../../etc/passwd is rejected outright
    // rather than merely sanitized.
    function resolveTableName($nameOrUrl) {
        if (isset($this->tablesByUrl[$nameOrUrl])) return $nameOrUrl;
        if (isset($this->tablesByType[$nameOrUrl])) return $this->tablesByType[$nameOrUrl];
        throw new CLDFException("Unknown CLDF table: " . $nameOrUrl);
    }

    function schema($url) {
        $url = $this->resolveTableName($url);
        return $this->tablesByUrl[$url];
    }

    function primaryKey($url) {
        $schema = $this->schema($url);
        return $schema['tableSchema']['primaryKey'] ?? ['ID'];
    }

    // ------------------------------------------------------------------
    // Semantic roles (propertyUrl), not just structural foreign keys.
    // ------------------------------------------------------------------
    //
    // Every CLDF column that means something standard (the language a row
    // is about, the parameter it codes, the code/example it references,
    // its display name, its value...) declares that meaning via a
    // propertyUrl pointing at CLDF's own terms vocabulary
    // (http://cldf.clld.org/v1.0/terms.rdf#languageReference etc.) --
    // that's part of the CLDF spec itself, not a per-dataset convention.
    // Reading it (rather than only the structural foreignKeys, or assuming
    // a column is literally named "Language_ID") is what lets a caller
    // recognize "this is the language-pivot column" on *any* CLDF dataset,
    // without that dataset having to tell us its own column names.

    private $rolesByUrl = [];

    // propertyUrl suffix ("languageReference", "name", "value", "id", ...)
    // => column name, for one table. Memoized per table.
    private function roles($url) {
        $url = $this->resolveTableName($url);
        if (!isset($this->rolesByUrl[$url])) {
            $map = [];
            foreach ($this->schema($url)['tableSchema']['columns'] as $col) {
                if (!empty($col['propertyUrl'])) {
                    $role = preg_replace('/^.*#/', '', $col['propertyUrl']);
                    if (!isset($map[$role])) $map[$role] = $col['name']; // first wins
                }
            }
            $this->rolesByUrl[$url] = $map;
        }
        return $this->rolesByUrl[$url];
    }

    // The column on $url that plays semantic role $role (e.g.
    // "languageReference", "parameterReference", "codeReference",
    // "exampleReference", "name", "value", "primaryText",
    // "translatedText"), or null if this table doesn't declare that role.
    // This is the generic hook a caller should reach for instead of
    // hardcoding a column name like "Language_ID" -- it works for any
    // CLDF dataset's own naming, since it's driven by propertyUrl, not by
    // this dataset's conventions.
    function roleColumn($url, $role) {
        return $this->roles($url)[$role] ?? null;
    }

    // Every table that is shaped like a CLDF ValueTable -- i.e. declares
    // BOTH a languageReference and a parameterReference column -- no
    // matter what it's called or whether it conforms to the standard
    // ValueTable component. In most datasets this is just "values.csv",
    // but nothing requires that; a caller wanting "the language x
    // parameter pivot table(s)" should ask this instead of assuming a url.
    function pivotTables() {
        $out = [];
        foreach ($this->tablesByUrl as $url => $schema) {
            $r = $this->roles($url);
            if (isset($r['languageReference']) && isset($r['parameterReference'])) $out[] = $url;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    function rows($url) {
        $url = $this->resolveTableName($url);
        if (!isset($this->rowsCache[$url])) {
            $this->rowsCache[$url] = $this->readCsv($url);
        }
        return $this->rowsCache[$url];
    }

    // O(1) lookup by primary key, backed by a lazily-built index -- get()
    // and resolve() are the hot path once a UI starts cross-linking every
    // foreign key it renders (browsing a few dozen ValueTable rows means a
    // few hundred lookups against LanguageTable/ParameterTable/CodeTable),
    // so this matters in practice, not just in theory.
    private function index($url) {
        $url = $this->resolveTableName($url);
        if (!isset($this->rowCache[$url])) {
            $pk = $this->primaryKey($url);
            $idx = [];
            foreach ($this->rows($url) as $row) {
                $key = implode("\t", array_map(fn($c) => $row[$c] ?? "", $pk));
                $idx[$key] = $row;
            }
            $this->rowCache[$url] = $idx;
        }
        return $this->rowCache[$url];
    }

    function get($url, $id) {
        $url = $this->resolveTableName($url);
        return $this->index($url)[$id] ?? null;
    }

    // $filters: [ column => needle, ... ]. A needle is matched
    // case-insensitively as a substring unless $exact is true, in which
    // case it must match exactly. Every filter must match (AND).
    function find($url, $filters = [], $exact = false, $limit = null, $offset = 0) {
        $url = $this->resolveTableName($url);
        $out = [];
        $i = 0;
        foreach ($this->rows($url) as $row) {
            $ok = true;
            foreach ($filters as $col => $needle) {
                if ($needle === "" || $needle === null) continue;
                $val = $row[$col] ?? "";
                if ($exact) {
                    if (strcasecmp($val, $needle) !== 0) { $ok = false; break; }
                } else {
                    if (stripos($val, $needle) === false) { $ok = false; break; }
                }
            }
            if (!$ok) continue;
            if ($i++ < $offset) continue;
            $out[] = $row;
            if ($limit !== null && count($out) >= $limit) break;
        }
        return $out;
    }

    // Resolve every foreignKey on $row to its target row, added under
    // "_ref_<Column>" (e.g. _ref_Language_ID => the full languages.csv
    // row). Missing/blank (nullable) FKs are simply omitted.
    function resolve($url, $row) {
        $schema = $this->schema($url);
        foreach (($schema['tableSchema']['foreignKeys'] ?? []) as $fk) {
            $cols = $fk['columnReference'];
            $refUrl = $fk['reference']['resource'];
            $refCols = $fk['reference']['columnReference'];
            $key = implode("\t", array_map(fn($c) => $row[$c] ?? "", $cols));
            if (trim($key, "\t") === "") continue; // nullable FK, unset
            if (!isset($this->tablesByUrl[$refUrl])) continue; // reference outside this dataset
            if ($refCols === $this->primaryKey($refUrl)) {
                // Common case (every FK in this dataset): reference the
                // whole primary key of the target table -> O(1) via index().
                $refRow = $this->get($refUrl, $key);
                if ($refRow) $row['_ref_' . implode('_', $cols)] = $refRow;
                continue;
            }
            // Rare case: FK references some other unique column combination
            // that isn't the target's primary key -- index() doesn't cover
            // that, so fall back to a linear scan.
            foreach ($this->rows($refUrl) as $refRow) {
                $refKey = implode("\t", array_map(fn($c) => $refRow[$c] ?? "", $refCols));
                if ($refKey === $key) {
                    $row['_ref_' . implode('_', $cols)] = $refRow;
                    break;
                }
            }
        }
        return $row;
    }

    // Every row in another table that references $row via a foreign key
    // (the reverse of resolve()) -- used to (a) show e.g. "examples that
    // illustrate this exponent" on a detail page and (b) block delete()
    // when something still points at the row being deleted.
    function referencingRows($url, $row) {
        $url = $this->resolveTableName($url);
        $pk = $this->primaryKey($url);
        $out = [];
        foreach ($this->tablesByUrl as $otherUrl => $schema) {
            foreach (($schema['tableSchema']['foreignKeys'] ?? []) as $fk) {
                if ($fk['reference']['resource'] !== $url) continue;
                $refCols = $fk['reference']['columnReference'];
                if ($refCols !== $pk) continue; // only whole-PK references, simplest/most common case
                $cols = $fk['columnReference'];
                $key = implode("\t", array_map(fn($c) => $row[$c] ?? "", $pk));
                foreach ($this->rows($otherUrl) as $otherRow) {
                    $otherKey = implode("\t", array_map(fn($c) => $otherRow[$c] ?? "", $cols));
                    if ($otherKey === $key) {
                        $out[$otherUrl][] = $otherRow;
                    }
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Writing
    // ------------------------------------------------------------------

    function update($url, $id, $fields) {
        $url = $this->resolveTableName($url);
        $pk = $this->primaryKey($url);
        $rows = $this->rows($url);
        $found = false;
        foreach ($rows as &$row) {
            if ($this->pkMatches($row, $pk, $id)) {
                $this->validateFields($url, array_merge($row, $fields));
                $row = array_merge($row, $fields);
                $found = true;
                break;
            }
        }
        unset($row);
        if (!$found) throw new CLDFException("No such row in $url: $id");
        $this->writeCsv($url, $rows);
        $this->rowsCache[$url] = $rows;
        unset($this->rowCache[$url]); // invalidate the pk index built by index()
        return true;
    }

    function insert($url, $fields) {
        $url = $this->resolveTableName($url);
        $pk = $this->primaryKey($url);
        $schema = $this->schema($url);
        $columns = array_map(fn($c) => $c['name'], $schema['tableSchema']['columns']);
        $row = [];
        foreach ($columns as $col) $row[$col] = $fields[$col] ?? "";
        $pkId = implode("\t", array_map(fn($c) => $row[$c] ?? "", $pk));
        if ($pkId === "" || trim($pkId, "\t") === "") {
            throw new CLDFException("Cannot insert into $url: primary key (" . implode(",", $pk) . ") is empty");
        }
        $rows = $this->rows($url);
        foreach ($rows as $existing) {
            if ($this->pkMatches($existing, $pk, $pkId)) {
                throw new CLDFException("Row already exists in $url with ID $pkId");
            }
        }
        $this->validateFields($url, $row);
        $rows[] = $row;
        $this->writeCsv($url, $rows);
        $this->rowsCache[$url] = $rows;
        unset($this->rowCache[$url]); // invalidate the pk index built by index()
        return $row;
    }

    function delete($url, $id, $force = false) {
        $url = $this->resolveTableName($url);
        $pk = $this->primaryKey($url);
        $row = $this->get($url, $id);
        if (!$row) throw new CLDFException("No such row in $url: $id");
        if (!$force) {
            $refs = $this->referencingRows($url, $row);
            if ($refs) {
                $summary = [];
                foreach ($refs as $refUrl => $refRows) $summary[] = count($refRows) . " row(s) in $refUrl";
                throw new CLDFException("Refusing to delete $id from $url: still referenced by " . implode(", ", $summary) . " (pass \$force=true to delete anyway and leave dangling references)");
            }
        }
        $rows = array_values(array_filter($this->rows($url), fn($r) => !$this->pkMatches($r, $pk, $id)));
        $this->writeCsv($url, $rows);
        $this->rowsCache[$url] = $rows;
        unset($this->rowCache[$url]); // invalidate the pk index built by index()
        return true;
    }

    // Foreign keys must resolve, and required columns must be non-empty.
    // Not a full CLDF/CSVW validator (see teitok-cldf/README.md) -- just
    // enough to stop a web form from corrupting referential integrity.
    private function validateFields($url, $row) {
        $schema = $this->schema($url);
        foreach ($schema['tableSchema']['columns'] as $col) {
            if (!empty($col['required']) && trim($row[$col['name']] ?? "") === "") {
                throw new CLDFException("$url: column '{$col['name']}' is required");
            }
        }
        foreach (($schema['tableSchema']['foreignKeys'] ?? []) as $fk) {
            $cols = $fk['columnReference'];
            $key = implode("\t", array_map(fn($c) => $row[$c] ?? "", $cols));
            if (trim($key, "\t") === "") continue; // nullable
            $refUrl = $fk['reference']['resource'];
            if (!isset($this->tablesByUrl[$refUrl])) continue;
            $refCols = $fk['reference']['columnReference'];
            $ok = false;
            foreach ($this->rows($refUrl) as $refRow) {
                if (implode("\t", array_map(fn($c) => $refRow[$c] ?? "", $refCols)) === $key) { $ok = true; break; }
            }
            if (!$ok) {
                throw new CLDFException("$url: " . implode(",", $cols) . "=" . str_replace("\t", ",", $key) . " does not exist in $refUrl");
            }
        }
    }

    private function pkMatches($row, $pk, $id) {
        // $id may be the plain string ID (single-column PK, the common
        // case throughout this dataset) or a "\t"-joined composite key.
        $key = implode("\t", array_map(fn($c) => $row[$c] ?? "", $pk));
        return $key === $id;
    }

    // ------------------------------------------------------------------
    // CSV I/O respecting the table's CSVW dialect
    // ------------------------------------------------------------------

    private function dialect($url) {
        $schema = $this->schema($url);
        $d = array_merge(
            ['delimiter' => ',', 'quoteChar' => '"', 'header' => true,
             'commentPrefix' => '#', 'trim' => true, 'encoding' => 'utf-8'],
            $this->metadata['dialect'] ?? [],
            $schema['dialect'] ?? []
        );
        return $d;
    }

    private function readCsv($url) {
        $path = $this->dir . '/' . $url;
        if (!file_exists($path)) return [];
        $d = $this->dialect($url);
        $columns = array_map(fn($c) => $c['name'], $this->schema($url)['tableSchema']['columns']);
        $fh = fopen($path, 'r');
        $rows = [];
        $header = null;
        while (($data = fgetcsv($fh, 0, $d['delimiter'], $d['quoteChar'], '\\')) !== false) {
            if ($data === [null] || $data === false) continue;
            if ($header === null) {
                $header = $d['header'] ? $data : $columns;
                if (!$d['header']) {
                    // no header row in the file: this first line is already data
                    $rows[] = array_combine($columns, array_pad($data, count($columns), ""));
                }
                continue;
            }
            $row = [];
            foreach ($header as $i => $colName) {
                $row[$colName] = $data[$i] ?? "";
            }
            $rows[] = $row;
        }
        fclose($fh);
        return $rows;
    }

    private function writeCsv($url, $rows) {
        $path = $this->dir . '/' . $url;
        $d = $this->dialect($url);
        $columns = array_map(fn($c) => $c['name'], $this->schema($url)['tableSchema']['columns']);
        $tmpPath = $path . '.tmp-' . getmypid();
        $fh = fopen($tmpPath, 'w');
        if ($d['header']) fputcsv($fh, $columns, $d['delimiter'], $d['quoteChar'], '\\');
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $col) $line[] = $row[$col] ?? "";
            fputcsv($fh, $line, $d['delimiter'], $d['quoteChar'], '\\');
        }
        fclose($fh);
        // Atomic-ish replace so a reader never sees a half-written file.
        rename($tmpPath, $path);
    }
}
