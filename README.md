# lexistore: a generic backend for lexical resources

**Idea.** Do for lexica what pando + FQS do for corpora:

- convert each lexical resource from its own format into one canonical format;
- index it with a store we control;
- serve it through one query language and several front ends.

LexFCS (Text+/CLARIN, v1.0, 2026-09-16, `lexfcs-specification.pdf`) is one
front end. Direction (2026-11-26): the backend gets its own query language
(QUERY-SPEC.md §10), and LexFCS becomes one client of it. That client
translates LexCQL into the native language and produces the LexFCS XML
itself.

**Name (2026-12-04): lexistore.** The concept was called "lexfcs" after LexFCS, its first motivation;
LexFCS is the CLARIN protocol and only one of its front ends, so the tool got a name of its own.
Names that stay: `lexfcs.py` and FQS's `/lexfcs` endpoint (they are the LexFCS side),
and the TEITOK pages `lexsearch` / `lexentry` / `lexbrowse` / `lexadmin`. The first draft search page is
`lexcql-search.php` (was lexfcs-search: it searches in LexCQL). The git repo on teitok-dev is
still `lexfcs.git`.

**What it is (the user, 2026-12-04):** a tool of its own, not a TEITOK thing. TEITOK is used for its
framework (settings, users, layout, integration with corpora) and because it makes integrating the lexica
easy; lexistore itself is converter → store → query language → front ends (TEITOK pages, LexFCS via FQS).

The coverage target is the standard lexicon formats, LINDAT's first. UniSegments 1.5
(`UniSegments-1.5-public.tar.gz`, ÚFAL) was the first resource.

| (a) works? | (b) home | (c) stable? |
|---|---|---|
| prototype runs on all of UniSeg (62 datasets, 1.6 M entries), the valency family (VALLEX 4.5, DeriVallex, NomVallex, PDT-Vallex, EngVallex, CzEngVallex), SynSemClass, CzeDLex + GeCzLex, DeriNet 2.3 (1.04 M lexemes) and Universal Derivations 1.1 (27 datasets, 20 languages, 1.78 M lexemes; 2026-12-05), CLDF (Swadesh), XDXF and VisDic | proposed: readers in flexiconv → lexjsonl → own SQLite store; FQS serves it (native API + LexFCS) | no: file format and query language are drafts |

## Documents

| file | what |
|---|---|
| [LEXJSONL-SPEC.md](LEXJSONL-SPEC.md) | the canonical file format (draft 0.1) + `lexjsonl.schema.json`, `validate.py` |
| [QUERY-SPEC.md](QUERY-SPEC.md) | LQL, the lexicon query language, with LexCQL and DCQL as dialects (draft 0.1) |
| [MAPPINGS.md](MAPPINGS.md) | per source format: how a reader maps it; shared tag tables; data notes for the maintainers |
| [proto/README.md](proto/README.md) | the prototype: reader, store builder, query compiler, tests |
| [dev/CLDF-INTEGRATION.md](dev/CLDF-INTEGRATION.md) | how CLDF and lexistore fit together: the CLDF browser in this repo, searchable stores built from CLDF, links back, structure datasets, CLLD |
| `teitok_modules/cldf.php`, `cldflib.php` | the generic CLDF browser and editor (tables, records with references, matrix, maps, row editing) for TEITOK; `cldflib.php` is plain PHP with no TEITOK dependency. Pulled in from the morpho-ufal project 2026-12-11 (its dataset-specific parts, `cldf-uder.php` and the questionnaire, stay there). Notes: `dev/cldf-closing-clld-gaps.md`, `dev/cldf-generic-vs-dataset-ui.md` |
| [dev/XDXF.md](dev/XDXF.md) | what TEITOK's `xdxf.php` does and how lexistore would take it over |
| `examples/` | small entries for the regression test: three hand-written next to their sources (UniSeg `učitel`, an XDXF article, a VALLEX-shaped lexeme), and CzeDLex `a` trimmed (forms inside a sense) |
| `lindat-lexical-survey.tsv` | LINDAT's lexical resources with their files (fetched 2026-11-25) |

## Inputs

- **LexFCS.**
  - LexCQL: CQL with lexical indexes and the relations `=` (tokenised),
    `==` (exact), `<>` and `is` (UD vocabulary). Modifiers: case, accents,
    regexp, `lang=`.
  - A flat data model: Entry → Field → Value.
  - Per-resource field lists in `explain`.
  - `cat` means `lemma = cat`; `lemma` is the headword.
- **LINDAT.** 256 items are typed as lexical resources. 114 have no files
  (catalogue links to online dictionaries). The 103 current items with files
  fall into these families:
  - **A. Tabular** (~25): MorfFlex, Majka, DeriNet/UDer, UniSeg, CzEtyL,
    MWE lists, … One reader with mapping files.
  - **B. Valency/class XML** (~10): the Vallex family, SynSemClass,
    CzEngClass, CzeDLex.
  - **C. LMF** (Arabic dictionaries).
  - **D. RDF**: lemon (Arabic WordNet), SKOS thesauri.
  - **E. Out of scope:** embeddings, PDFs, research spreadsheets.

  Beyond LINDAT, the readers should cover TEI Lex-0, GWN-LMF, XDXF, UniMorph
  and Wiktextract.

## Model (short)

The spec has the details.

- **Core: entry → sense (recursive) → example / translation.** Properties
  with standard names, searchable texts. This is enough for XDXF.
- **Additions the LINDAT resources need:**
  - `form` (paradigms);
  - `component` (ordered morphs or MWE words);
  - typed `links` (derivation, wordnet relations, see / main-entry);
  - `concept` (synsets, classes);
  - `slot` (valency frames);
  - `etymology`.
- **Readers normalise print structure.** Nested articles are lifted out,
  tildes and optional parts are expanded, homographs are split, see-entries
  become links. Readers do not repair data; they report it (MAPPINGS.md §1).

## Decisions and why

| decision | why |
|---|---|
| **Convert, then index; no direct search on source formats** | as with CoNLL-U → pando: one canonical format, standard keys, any format behind it |
| **Own SQLite store, not pando** | lexica are small documents queried with "has a part such that"; pando's strengths (positions, sequences, huge corpora) are not needed, and its gaps (one `having`, regions as hits) are exactly what is needed. Pando stays for links to corpora (frequencies, examples, lemma lists → corpus queries) |
| **Not SPARQL** | powerful but unusable: every query depends on each dataset's own labels, and there is no standard. Here labels are fixed once, at conversion |
| **Not PML-TQ, not an invented "LexQL"** | PML-TQ is better but not ideal. LexQL's CQL-looking brackets with another meaning would confuse CQL users |
| **LQL** | the lexicon query language of these pages: `= word` whole value with wildcards, `= "…"` regular expression, `==` literal; LexCQL is a dialect. Brackets name one part (`sense[ … ]`), descendants rather than children, and a value is inherited from above |
| **Standard JSON query languages only as execution or expert routes** | jq, JSONPath (RFC 9535), SQL/JSON path (PostgreSQL `.**` with GIN indexes) and Mongo `$elemMatch` can do nesting, but none has LexCQL's text semantics (tokenised `=`, accent folding) or inheritance. jq stays useful for checking files |

## Prototype results (2026-11-25)

**Conversion.** All 62 UniSeg datasets became 1.6 M entries in 182 s, using
3.8 GB of RAM and writing 4.5 GB of lexjsonl. A sampled validation (3000
entries per file) passed for 62/62. The report found a mapping bug: composite
UniMorph cases had been split, which turned Finnish inessives into `Loc`.
After the fix, 42 tags remain unmapped, down from 524k (MAPPINGS.md §2.2).

**Store.** Built in 471 s with 5.9 GB of RAM. The file is 10.8 GB (first
build: 19 GB, see Open questions): 16.7 M units, 53 M values, 14 M tokens.

**Queries.** All 17 benchmark queries are in `work/bench.tsv`. Second-run
times:

| query | entries | time |
|---|---|---|
| headword lookups (`učitel`, `==`, `/ignoreAccents`) | 1 | ≤ 2 ms |
| `segmentation = ost AND pos is NOUN` | 41 | 0.04 s |
| `morph[ position == suffix AND morph == ost ] AND pos is NOUN` | 32 | 0.09 s |
| `form[ Case is Loc AND Number is Plur AND segmentation = ích ]` | 3021 | 0.09 s |
| `form[ Case is Ine AND Number is Plur ] AND lang = fi` | 15 028 | 0.25 s |
| `pos is NOUN AND lang = cs` (two broad conditions) | 25 435 | 0.14 s |
| `pos is ADJ AND lang = cs AND NOT morph[ position == suffix ]` | 631 | 0.7 s |
| `^derived-from[ lemma == učitelka ]` | 1 | 0.3 s |
| `lemma =/regexp "^nej.*ší$"` (no index: scans the lemmas) | 127 | 1.9 s |
| `lang = fi ; count by Case` | | 0.3 s |
| `pos is NOUN ; count by lang` (counts 695k entries) | | 0.6 s |

**How it got there.** The first build took 26 s for `pos is NOUN` and more
than 10 minutes for nested queries. The fixes, in `proto/README.md`:

- covering indexes;
- AND driven by its most selective condition;
- recounting with a higher cap when the estimates tie at the cap;
- intersecting sets when every condition is broad;
- estimates and `count by` read only indexed columns, never table rows.
  On a cold cache, a table read in an estimate cost up to 9 s.

**VALLEX 4.5.** This is the second, unlike resource: frames, slots,
diatheses, alternations, light-verb constructions, and links across its two
files. Conversion takes 2 s and the store build 3 s; the store is 89 MB.
Queries take milliseconds, for example:
- `slot[ functor == ADDR AND Case is Dat ] AND slot[ functor == PAT AND conj == že ]`:
  222 entries, 0.25 s;
- `sense[ class = communication ] ; count by functor`.

**DeriVallex 1.0** (2026-11-26) is read by the same reader, with five more
fields (MAPPINGS.md §5.1). It is in one store with VALLEX 4.5, so a noun or
adjective links to the verb sense it comes from, and the verb lists its
derivatives:
- `derived-from[ lemma == absolvovat ]`: 5 entries;
- `pos is ADJ AND derived-from[ sense[ class = communication ] ] ; count by derivation`.

The store has three resources and is 126 MB; it builds in 6 s. A link query
had to change: `derived-from[ … ]` assumed the link points to an entry. A
DeriVallex link points to a sense, so the query now tests the target's entry.

No change to the format, the store or the query language was needed. The
reader added only field names: `construction`, `diathesis`, `reflexivity`,
`alternation`, `refl`, `idiom`, and the link types `full-verb`, `lvc`,
`alternation`.

**Front end.** Draft TEITOK pages in `teitok_modules/`, linked into the
local test bed (`/teitok/flexitools/<project>/index.php?action=…`). They call
`proto/lexq.py` (no shell).

| module | what |
|---|---|
| `lexsearch.php` | search page in the look of flexicorp (toolbar with lexicon choice and tabs Search / Browse / Lexicons / Help; panels). It has a search form with examples and the list of fields, and results and `count by` tables. Entries open in `lexentry`. |
| `lexsearch-builder.js` | the query builder on the search page (inlined by `lexsearch.php`): it offers only what the lexicon has — unit kinds, their fields, the values of closed fields with counts, texts and links — and writes the query into the search box |
| `lexbrowse.inc.php` | the Browse tab of `lexsearch`: the headword list page by page, with a letter row and a resource choice |
| `lexlist.inc.php` | the Lexicons tab: the dictionary list and a page per dictionary |
| `lexadmin.php` | administrators: how each dictionary is described, what is shown under its entries, and what its fields are called (or hidden); saved in `STORE.db.display.json` |
| `../views/lexview-vallex.inc.php` | a view module (not installed: copied into a project's `Sources/`): VALLEX entries shown as VALLEX's own interface shows them |
| `lexentry.php` | one entry on a page of its own, with a way back to the results or the list, and the previous and next headword |
| `lexentry-view.inc.php` | the dictionary-article layout, used by both entry pages |
| `lexexport.php`, `lexexport.inc.php` | the Export tab and its download; off until the author allows it (EXPORT-SPEC.md) |
| `lex.inc.php` | shared: which lexicons a project has, running `lexq.py`, page frame, technical view |
| `lexcql-search.php` | the first draft (form, results and entry on one page), kept as it was; not installed |
| `install-lexistore.pl` | the installer (below) |

**Where lexicons live** (2026-11-26). As everything else in TEITOK, per
project:

- **The project.** Its `Lexicons/*.db`, plus what its settings declare:
  `<lexicons><item key="vallex" path="vallex.db" title="VALLEX 4.5"/></lexicons>`.
  A relative path is in `Lexicons/`.
- **The group and site shared projects.** Only what their settings declare
  in `<lexicons>`. Those lexicons are searchable in every project, with the
  files in the shared project's `Lexicons/`.

The project wins on equal keys. The LINDAT lexicons have their own project,
`~/flexitools/teitok/lexicons` (`/teitok/flexitools/lexicons/`). It holds
`uniseg.db` and `vallex.db`; `work/uniseg.db` and `work/vallex.db` are
symlinks to them. The prototype's hand-written `examples.db` stays in
`work/`.

**Query builder** (2026-11-26). `lexq.py STORE --schema` lists per unit kind
its fields, texts, parts and links; a field with at most 100 distinct values
comes with its values and counts. The structure comes from the resource
headers, the values from the data. On UniSeg this reads every field index
(2 minutes cold), so `lexstore.py` writes it next to the store at build time
(`STORE.db.schema.json`), and `--schema` reads that file when it is newer
than the store.

**Lexicon selector** (2026-12-16). For a store with two or more resources the builder opens with a "Lexicon" row of check
boxes (none checked = any, several = any of them). It writes `resource == "ID"` (several: `(resource == "A" OR resource ==
"B")`) in front of the other conditions, and reads the same back out of a typed query. A wildcard (`resource = vallex*`)
stays as typed. `lexsearch.php` passes the resources as `LXB_RESOURCES`.

**A slow query** (2026-12-16). `lexq.py STORE.db --profile 'QUERY' [--budget SECONDS]` prints the program and store
(versions, size, indexes, planner statistics), the estimated and real size and the seconds of every top-level condition,
the whole query, and SQLite's plan; each step stops after the budget (default 30 s).

**Old Python/SQLite on a server** (2026-12-16). Queries are checked against Python 3.9 with SQLite 3.43 (macOS system Python, like
LINDAT's): two things failed there and are fixed in `lexq.py`. (1) A value set on a parent unit (`forms` on a sense) applied to its
slots was joined by scanning every slot per row: SQLite 3.43 took minutes where 3.54 took 0.2 s; the join now uses the range on
the unit number only (`+kind`). (2) Text passed to SQL functions was separated with NUL, which Python 3.9 cuts: every regular
expression failed; the separator is now `\x1f`. Building stores (`lexstore.py`) was not run on 3.9: do it on a current Python.

The builder follows flexicorp's and BlueSE's (2026-11-26, third version):
- **A pop-up** over the search page, with the query it writes shown live in
  its top bar, and Search / Close (or Escape, or a click beside it).
- **Every level a section, every field a row.** The entry, then its parts,
  then theirs (for VALLEX: lexical unit > valency slot, example), each with
  all of its fields; deeper sections start folded. What is filled in one
  section is one unit: `sense[ class == communication AND slot[ functor ==
  ADDR ] AND slot[ functor == PAT ] ]`. "+ another" repeats a section (a
  second slot). Fields with a list of values get the list with counts; a
  field that is only ever true (VALLEX's idiom) gets yes / any. An empty row
  says nothing.
- **Suggestions while typing.** An open field proposes values from the index,
  most frequent first (`lexq.py --suggest FIELD PREFIX`, through
  `lexsearch&act=suggest`; 0.04 s on UniSeg).
- **Two-way text.** A query typed or pasted into the search box is read back
  into the form while the builder is open (`lexq.py --parse`, through
  `lexsearch&act=parse`). Where the form cannot show a query (brackets mixing
  AND and OR, modifiers such as `/ignoreCase`), it says so and keeps the text.
- **Names and explanations, per dictionary.** Which fields exist comes from
  the data; what they are called, what they mean and what the levels are
  called is written per dictionary in its display settings (Settings tab:
  "Levels" and "Fields", each with a name and a line of explanation). The
  builder shows the names, the explanation of a level under its title and of
  a field on its name. A part folds to a one-line summary. The LINDAT
  project has draft names and explanations for VALLEX and DeriVallex in
  VALLEX's terms (semantic class, valency slot, …), for its authors to
  correct.

**Example queries** (2026-11-26) are written per project, in flexicorp's
format (`cql-example.txt`): `Resources/lex-example.txt` (then
`lex-example.generated.txt`, and the group's and shared project's), with
`# title`, `## note: what it finds`, `## lexicon: KEY` for one dictionary
only, and the query. The search page lists them with their notes; the LINDAT
lexicons project has 25 (VALLEX/DeriVallex and UniSeg), each checked to give
results. They used to be hard-coded in `lexsearch.php`.

**Browsing** (2026-11-26). Small dictionaries are read as much as searched,
so `lexsearch` has a Browse tab: the headwords in order, page by page
(`lexq.py --browse`), with a "Go to" box, a letter row, and a choice of
resource. Every lemma of an entry is a place in the list, so variants are
listed too; an entry without a lemma (a language without lemmatisation) is
listed by its first form. The entry page shows the previous and next headword
of its resource, and its Browse tab opens the list a few rows above the
entry, which is marked.
- **Order: the language's own** (ICU), taken over from pw_dict
  (parallel-worlds). `proto/headwords.py` builds table `hw` with the store:
  per resource the order of its first language (Czech č after c and ch after
  h, Spanish ñ after n), and for "all resources" the ICU root order. ICU
  comes from PHP's intl (`proto/collate.php`, called by the build), so the
  Python side stays standard-library only, and the order is the one PHP's
  Collator gives on the server. Without php/intl the build falls back to
  case and accents folded. Pages are read by place from an index (0.02–0.2 s
  on UniSeg); building the list takes 6 minutes on UniSeg, 1 s on VALLEX.
- **Go to** finds the exact place with the page's Collator, narrowing the
  list with two to four `lexq.py --probe` calls. `--start WORD` on the
  command line is an approximation (accents folded).
- **Letter row** (`STORE.db.letters.json`, written with the list): pw_dict's
  rules (`pwd_initial`, copied into `collate.php`). A letter is what the
  language's alphabet counts as one (Č, Ch, Ñ; é is an E in Dutch);
  "0–9, symbols" and "other scripts" are groups of their own; above 80
  letters there is no row.
- Existing stores get the list with `python3 proto/headwords.py STORE.db`;
  the three local stores have it.
- **Per language** (2026-12-04, the user: "nice to have all Czech valency
  dictionaries under one view"). Every headword is also filed under a
  language: the entry's own `lang`, else its resource's first language. A
  language has its own order over all resources (`hw.lrank`), its own place
  within one resource (`rlrank`), and its own letter row (`"@cs"` in the
  letters file). The Browse tab gets a Language choice when a store has
  more than one language. With a language chosen, the Resource choice shows
  only the resources that have it. Go to uses that language's Collator.
  vallex.db's Czech list (30,810 headwords) mixes VALLEX, DeriVallex,
  NomVallex and PDT-Vallex in Czech order. GeCzLex can be browsed in German
  only. From a language list, the entry page steps through that list
  (VALLEX "dát" → PDT-Vallex "dát"). `lexq.py --languages` gives the counts.
  Every selection (store, resource, language, resource + language) has
  places without gaps, which paging and Go to rely on.
  Massively multilingual stores (UniSeg) get the same: one list per language.

**Also from pw_dict** (2026-11-26):
- **Inflection tables:** features that say how a word is used or written
  rather than how it inflects (`ExtPos`, `Typo`, `Foreign`, `Abbr`, `Style`)
  are not table dimensions. When forms are split into several tables, the
  tables come in the standard order of the values (Masc before Fem, not
  alphabetical), split first by verb form, mood and tense. Lists are sorted
  the same way.
- **Labels** of the pages are written `{%…}`, so a project translates them
  in `Resources/i18n_<lang>.txt` (TEITOK shows the text itself when there is
  no translation). The query builder's labels (JavaScript) are not done yet.

**Dictionaries are described, not labelled** (2026-11-26). Visitors never
see a resource's code: pages use its name (`short_name`, else its title),
with the language added where a store mixes languages, and languages are
named (Czech, not `cs`). The Lexicons tab is a dictionary list as
lexicographers expect one (modelled on TLEAM's: author, title, year, region,
entries; a column only when some dictionary has a value), with a page per
dictionary showing everything it says about itself (LEXJSONL-SPEC §2.1) and
links to browse it. Under each entry is the dictionary's name, linked to that
page, plus whatever its `show` asks for. The XDXF reader keeps the whole
`meta_info` (full title, author, original date, place, publisher, edition,
region, project, transcription, remarks, source link). Our own placeholder
licences ("not checked", "see source", "unknown") are gone from the readers
and from the local stores; a licence is stated only when known. The field
list moved out of the Lexicons tab (it is under the search box).

**One list, collections with their parts** (2026-11-26). The Lexicons tab
lists the dictionaries of all of the project's stores in one table, so there
is no need to switch lexicons at the top first. A dictionary in several files
is a collection (`parent`, `part`, `collection` in the header): one row, with
its parts under it ("VALLEX 4.5 — Parts: verbs · nouns in light verb
constructions"; UniSegments 1.5 with its 62 parts folded). A collection has a
page of its own with its parts; a part's page links to its collection and
repeats only what differs from it. Parts are named "VALLEX 4.5: verbs", or
by the part alone where a store holds one collection only, with the language
added where the collection has several ("Morphynet (Czech)"). The readers
write these fields (`vallex2lex.py --parent --part --collection-name`,
`useg2lex.py` always); the local VALLEX and UniSeg stores have been given
them. The Settings tab describes a collection as well as each part.

**Display settings per dictionary** (2026-11-26). Field names such as
`reg` or `phrase` mean nothing to a reader, and no rule of ours can name them:
the people responsible for a dictionary say what a field is called on the
entry pages ("forma regularizada: chapa", "locución") or that it is not
shown, and can correct or complete its description and choose what is shown
under each entry. The Settings tab (`lexadmin`, administrators only) saves
this in a file next to the store, `STORE.db.display.json`, so it travels
with the store and the store is never changed. Order: the header, then the
display file, then the project's `settings.xml` (by hand). A field that is
true is shown by its name alone, a labelled field as "name: value". The web
server needs write access to the `Lexicons/` folder; without it the page
shows the file's content to save by hand. Store-wide field settings
(`"fields"` at the top of the file) are read but not yet editable.

**A dictionary's own view** (2026-11-26). A dictionary can be shown the way
its own interface shows it, built from the entry's source record: a view
module `lexview-NAME.inc.php` registers itself (`$GLOBALS['lx_views']`). Such
modules are particular to one dictionary, so they are not installed with the
pages: the repository keeps them in `views/`, and a project that needs one
copies it into its own `Sources/` (also found in the group's or shared
project's `Sources/`; the project's copy wins). A dictionary chooses it in the Settings tab
("Display of entries", saved as `view` in the display file). The entry page
then uses that module. The standard view is used wherever the module cannot
read the record. Navigation, the dictionary line, word family and links, and
the raw parts stay the same. The first module is `lexview-vallex` for VALLEX
4.5, its light-verb nouns and DeriVallex:
- numbered lexical units with their gloss;
- the valency frame as VALLEX draws it: functors with their type, and forms
  as VALLEX writes them (`4`, `pro+4`, `inf`, `že`, `cont`, `poss`), with
  DeriVallex's added forms marked;
- the examples, and folded under "more of N" the rest (diatheses,
  reflexivity, reciprocity, control, class, anything else in the record);
- functors and classes linking to a search for them.

To compare, the entry page takes `&view=standard` or `&view=NAME` in its URL
(kept while stepping through entries), and shows a switch ("View: VALLEX ·
standard") wherever a dictionary has a view of its own.

VALLEX's own web interface has no search route and ids of its own (`nadch1`),
so linking out would need a mapping built from their site; a local view
avoids that.

**Raw parts are for administrators** (2026-11-26). An entry's source record,
its technical view and its lexjsonl record (`lexq.py --record UID`: rebuilt
from the store; one-item lists come back as single values, resolved links name
their target by id) are shown to administrators only, with a download of the
record (`action=lexentry&…&act=record`). A lexicon's declaration can open them
up: `raw="users"` (anyone logged in) or `raw="public"`. Search may be allowed
where redistribution is not.

**Installing on a server** (2026-11-26). `teitok_modules/install-lexistore.pl`
follows the installer convention of the other repos (a copy of flexocr's):
modules layer (`TT_MODULES`) when set, else the shared project; `--modules`,
`--shared`, `--user`, `--dry-run`, `--remove-old`, `--keep-old`; manifest
`Resources/lex-teitok.json`. It copies the pages (`*.php` → `Sources/`, the
builder → `Scripts/`) and `proto/lexq.py` → `Sources/lexq.py`, and checks
python3 for SQLite ≥ 3.35 with FTS5. The lexicons are data and are not
installed: copy the project folder with its `Lexicons/*.db`,
`*.db.schema.json`, `*.db.letters.json` and `*.db.display.json`, and give the web server a writable `tmp/`. Tested into a
scratch modules layer and into `teitok/lexicons-test` (removed again after
the test).

The article layout (`lexentry-view.inc.php`) has:

- a headword line;
- a coloured morph bar;
- numbered senses with labels, definitions, translations, valency frames
  and examples;
- a paradigm table whose axes come from the features that vary (Case ×
  Number; for verbs, Person+Number × Mood+Tense);
- the word family (base → entry → derivatives) and related entries;
- the unit-by-unit technical view and the source record, folded away.

The view knows no resource: it works from unit kinds and standard field
names only.

**Found while testing:**

- `derived-from[ lemma == učit ]` finds nothing, because *učit* is not an
  entry of ces-Morphynet: its 13 links stay unresolved and keep only the
  label. Should a link query also match unresolved labels?
- Feature names were shown lower-cased, because the store lower-cases field
  names. Fixed: the entry data restores the declared names from the
  resource header.
- **Uniparser datasets** keep their feature tags only in `x_morpho_tags`
  (`["N", "inanim", "sg", "nom", "def"]`), so their forms have no UD
  features. The reader needs this mapping (MAPPINGS.md §3.2), followed by a
  reconversion.

## Plan

1. **UniSeg end to end** (prototype done). Next:
   - the measured second build;
   - a LexFCS SRU front end on FQS: **first version built** (2026-11-26, FQS
     branch `lexfcs`, not merged), at its own endpoint `/lexfcs` (`/fcs` stays
     corpora only): `queryType=lex`, the Lex view and the Hits
     view with `kind`, `SupportedLexFields` / `AvailableLexFields`,
     `x-fcs-lex-fields`, SRU diagnostics from the store's errors. The store
     side is `proto/lexfcs.py` (strict LexCQL, LexFCS field names, entries
     flattened: senses → definition values with `xml:id`, examples and
     translations pointing to their sense with `idRefs`, UD `vocabRef`s,
     `ref` to our entry page; `config` writes FQS's `settings.fcs`). Not
     yet: `entryId` and the relation fields (synonym, related, …) as
     search fields, collections as FCS sub-resources, PIDs for parts and for
     DeriVallex, a check against the LexFCS XSDs.
2. **Prove it is generic on unlike data:**
   - VALLEX 4.5 and DeriVallex 1.0 (done: frames, slots, constructions,
     cross-file and cross-resource links);
   - DeriNet 2.3 (trees, ~1 M lemmas);
   - CLDF: Wordlist module done (`proto/cldf2lex.py`, generic, no pycldf; first run on the rebuilt Swadesh lists, MAPPINGS.md §6); Dictionary module still to do;
   - one sense-rich dictionary (LMF Arabic, TEI, or XDXF from `pw_dict`).
     XDXF reader done, tried on a Chilean slang vocabulary of 1910 (local
     test project `teitok/lexicons-test`);
   - the generic tabular reader with mapping files for family A.
3. **Front ends:**
   - native JSON API with a contract;
   - TEITOK and KonText lookups (`token_connect`);
   - corpus⇄lexicon;
   - flexipipe using lexica.

## Open questions

- **Word-form entries.** LexFCS has no `form` field; this is feedback for the
  spec authors.
- **Morph types in the LexFCS view.** LexFCS `segmentation` is one string,
  so morph types are lost in that view.
- **Licences.** NC and "Free for Research" datasets: are they fine in a
  public endpoint, or do they need an availability restriction?
- **Majka `.fsa`-only datasets.** Dumping them needs the majka tool; is that
  worth it?
- **Placement on LINDAT.** Central FQS, or a separate instance first
  ([[lindat-server-roles]])?
- **Store size.** The UniSeg tarball is 70 MB, but it compresses 1.44 GB
  of very repetitive text: every inflected form repeats its whole
  segmentation. The first store was 19 GB. Changes made on 2026-11-25:
  - `fold` is kept only where it differs from `norm`;
  - only multi-word values go into `tok`;
  - `native` is compressed;
  - the `lid` index is dropped after link resolution;
  - source values identical to their canonical value are not repeated.

  The store is now **10.8 GB**, built in 471 s, with the same query results
  and times.

  | part | before | now |
  |---|---|---|
  | `val` + `val_norm` | 6.8 GB | 5.7 GB |
  | `val_fold` | 2.9 GB | 0.2 GB |
  | `tok` + indexes | 3.9 GB | 0.6 GB |
  | `unit` + indexes | 2.7 GB | 1.7 GB |
  | `val_eid` | 1.3 GB | 1.2 GB |
  | `native` | 1.6 GB | 0.4 GB |

  **Next cut:** `val_norm` repeats the whole `val` table. Making `val` a
  WITHOUT ROWID table ordered like `val_norm` would save about 2.5–3 GB,
  but `tok` would then have to point at values by their key instead of by
  `vid`.
- **Unresolved links in queries.** Should `derived-from[ lemma == X ]` also
  match a link whose target is not in the resource, by its label?
- **Proposing the nesting extension to the LexFCS authors.**
