# lexistore prototype

This is a prototype of the lexicon store, from 2026-11-25. Everything here is
stdlib Python 3 except `../validate.py`, which needs `jsonschema`. None of it
is production code.

| file | does |
|---|---|
| `useg2lex.py` | UniSegments `.useg` → lexjsonl, one file per dataset, plus `report.tsv` (data notes for the maintainers) |
| `vallex2lex.py` | VALLEX 4.x, DeriVallex and NomVallex XML → lexjsonl, one file per XML file, plus a report |
| `ssc2lex.py` | SynSemClass 5.x XML → lexjsonl: a classes resource (classes, roles, hierarchy as concepts) and one resource per language (members as senses, slots with roles, links to PDT-Vallex, VALLEX, FrameNet …) |
| `geczlex2lex.py` | GeCzLex (HTML pages) → lexjsonl: Czech and German connectives, senses with translation equivalents, links to CzeDLex |
| `pdtvallex2lex.py` | PDT-Vallex-format valency lexicons (PDT-Vallex, EngVallex) → lexjsonl: words, frames as senses, slots with VALLEX-like form notation |
| `derinet2lex.py` | DeriNet 2.x (TSV) → lexjsonl: lexemes with segmentation into morphs, derivation/compounding/variant links, semantic labels, corpus frequency |
| `uder2lex.py` | Universal Derivations 1.1 → lexjsonl, one file per dataset (through `derinet2lex.py`), with each dataset's licence |
| `czengvallex2lex.py` | CzEngVallex frame pairs → lexjsonl, linked to PDT-Vallex 4.5 (ids through vallex.changes) and EngVallex 2.0 |
| `czedlex2lex.py` | CzeDLex (PML lexicon of Czech discourse connectives) → lexjsonl: lemmas as entries, variants as forms, usages as senses with examples and complex forms |
| `visdic2lex.py` | VisDic / DEBVisDic wordnet XML → lexjsonl: synsets as concepts, literals as senses of `lemma#UPOS` entries, ILR and other relations as links, plus a report |
| `xdxf2lex.py` | XDXF → lexjsonl, plus a report |
| `wiktextract2xdxf.py` | Kaikki.org Wiktextract JSONL → logical XDXF, for `xdxf2lex.py` |
| `lexstore.py` | lexjsonl files → one SQLite store (units with subtree ranges, values, tokens, FTS5 texts, links) |
| `dcql.py` | DCQL (DeriSearch's query language) front end: its own parser, the same query tree as LQL; `lexq.py … --ql dcql` (QUERY-SPEC.md §11) |
| `lexexport.py`, `exporters/` | export to SKOS, OntoLex-Lemon, TEI Lex-0, XDXF, RDF, lexjsonl through definitions (`exporters/defs/`); no lexicon-specific code (../EXPORT-SPEC.md) |
| `lexq.py` | LQL → SQL over the store; CLI. `--ql dcql` for DCQL. Also `--stats`, `--entry UID`, `--record UID`, `--schema` (for the query builder), `--browse` / `--probe` / `--neighbours UID` / `--letters` (the headword list; `--resource` and/or `--lang`), `--languages`, `--parse` / `--suggest` (the query builder) |
| `countby.py` | `; count by A, B`: entries per pair of values |
| `lexfcs.py` | the LexFCS side for an FCS endpoint (FQS): strict LexCQL search with entries flattened into LexFCS fields, the available fields, a `settings.fcs` block |
| `headwords.py` | the headword list (table `hw`) in each resource's language order and per language over all resources, and the letter rows; run by `lexstore.py`, or on an existing store |
| `collate.php` | ICU order and letters through PHP's intl, for `headwords.py` (pw_dict's letter rules) |
| `test_examples.py` | builds a store from `../examples/` and checks 49 queries |
| `bench.py` | times 17 queries (each twice) on a store; the results for UniSeg are in `../work/bench.tsv` |
| `../teitok_modules/lexsearch.php`, `lexentry.php` | draft TEITOK pages on top of `lexq.py` (`--json`, `--entry UID`, `--stats`); `lexcql-search.php` is the first draft |

```bash
python3 -I proto/useg2lex.py UniSegments-1.5-public.tar.gz work/uniseg
python3 -I proto/lexstore.py work/uniseg.db work/uniseg/*.lex.jsonl
L=/Volumes/Corpus/Corpora/LINDAT; R=/Volumes/Corpus/Corpora/repositories; D=/Volumes/Corpus/Corpora/PDT-C-2.0/dictionaries
LIC="CC BY-NC-SA 4.0"
python3 -I proto/vallex2lex.py $L/7d261781-1e23-4ac2-92ab-62bc423c5bd5/vallex-verbs-4.5.xml work/vallex/vallex-verbs.lex.jsonl --resource vallex-4.5/verbs \
    --lvc-resource vallex-4.5/lvc-nouns --parent vallex-4.5 --part verbs --collection-name "VALLEX 4.5" --url http://hdl.handle.net/11234/1-4756 --licence "$LIC"
python3 -I proto/vallex2lex.py $L/7d261781-1e23-4ac2-92ab-62bc423c5bd5/vallex-lvc-nouns-4.5.xml work/vallex/vallex-lvc-nouns.lex.jsonl --resource vallex-4.5/lvc-nouns \
    --lvc-resource vallex-4.5/verbs --parent vallex-4.5 --part "nouns in light verb constructions" --collection-name "VALLEX 4.5" \
    --url http://hdl.handle.net/11234/1-4756 --licence "$LIC"
python3 -I proto/vallex2lex.py $L/ea75df0e-2f93-4279-a953-7f67c4b641bf/DeriVallex-1.0.xml work/vallex/derivallex.lex.jsonl --resource derivallex-1.0 \
    --derived-resource vallex-4.5/verbs --short-name "DeriVallex 1.0" --licence "$LIC" --url http://hdl.handle.net/11234/1-6109
python3 -I proto/vallex2lex.py $R/NomVallex-2.5.xml work/nomvallex/nomvallex.lex.jsonl --resource nomvallex-2.5 --derived-resource vallex-4.5/verbs \
    --id-map $D/vallex.changes --short-name "NomVallex 2.5" --title "NomVallex 2.5: Valency Lexicon of Czech Nouns and Adjectives" \
    --licence "$LIC" --url http://hdl.handle.net/11234/1-5826
python3 -I proto/pdtvallex2lex.py $D/pdtvallex-4.5.xml work/pdtvallex/pdtvallex.lex.jsonl --resource pdt-vallex-4.5 --lang cs \
    --title "PDT-Vallex: Czech Valency lexicon linked to treebanks 4.5" --short-name "PDT-Vallex 4.5" --version 4.5 --licence "$LIC" \
    --url http://hdl.handle.net/11234/1-5814 --published 2024-12-30 \
    --authors "Urešová, Zdeňka; Bémová, Alevtina; Fučíková, Eva; Hajič, Jan; Kolářová, Veronika; Mikulová, Marie; Pajas, Petr; Panevová, Jarmila; Štěpánek, Jan"
python3 -I proto/pdtvallex2lex.py work/engvallex/EngVallex-2.0/data/engvallex.xml work/engvallex/engvallex.lex.jsonl --resource engvallex-2.0 --lang en \
    --title "EngVallex - English Valency Lexicon 2.0" --short-name "EngVallex 2.0" --version 2.0 --licence "$LIC" \
    --url http://hdl.handle.net/11234/1-3526 --published 2021-02-25 --authors "Cinková, Silvie; Fučíková, Eva; Šindlerová, Jana; Hajič, Jan"
python3 -I proto/czengvallex2lex.py work/czengvallex work/czengvallex/czengvallex.lex.jsonl --cs-lexicon $D/pdtvallex-4.5.xml \
    --en-lexicon work/engvallex/EngVallex-2.0/data/engvallex.xml --id-map $D/vallex.changes
# this order: the entry numbers (uid) of the first three stay as they were
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons/Lexicons/vallex.db work/vallex/vallex-verbs.lex.jsonl \
    work/vallex/vallex-lvc-nouns.lex.jsonl work/vallex/derivallex.lex.jsonl work/nomvallex/nomvallex.lex.jsonl \
    work/pdtvallex/pdtvallex.lex.jsonl work/engvallex/engvallex.lex.jsonl work/czengvallex/czengvallex.lex.jsonl
python3 -I proto/ssc2lex.py /Volumes/Corpus/Corpora/LINDAT/synsemclass-5.5/unpacked work/synsemclass --report work/synsemclass/report.tsv
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons/Lexicons/synsemclass.db \
    work/synsemclass/classes.lex.jsonl work/synsemclass/{ces,eng,deu,spa}.lex.jsonl
python3 -I proto/czedlex2lex.py work/czedlex1.0/czedlex1.0/PML/czedlex1.0.pml work/czedlex1.0/czedlex.lex.jsonl --report work/czedlex1.0/report.tsv
python3 -I proto/geczlex2lex.py work/geczlex/geczlex1.0/HTML work/geczlex/geczlex.lex.jsonl --report work/geczlex/report.tsv
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons/Lexicons/czedlex.db work/czedlex1.0/czedlex.lex.jsonl work/geczlex/geczlex.lex.jsonl
python3 -I proto/derinet2lex.py work/derinet/derinet-2-3.tsv work/derinet/derinet-2.3.lex.jsonl --report work/derinet/report.tsv
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons/Lexicons/derinet.db work/derinet/derinet-2.3.lex.jsonl
python3 -I proto/uder2lex.py work/uder/UDer-1.1 work/uder/lex     # from repositories/UDer-1.1.tgz
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons/Lexicons/uder.db work/uder/lex/*.lex.jsonl
python3 -I proto/visdic2lex.py ~/flexitools/teitok/lexicons-test/tmp/nas_anotacni_slovnik.xml work/visdic/nas_anotacni_slovnik.lex.jsonl \
    --resource nas-anotacni-slovnik --lang cs --title nas_anotacni_slovnik --report work/visdic/report.tsv
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons-test/Lexicons/nas.db work/visdic/nas_anotacni_slovnik.lex.jsonl
python3 -I proto/xdxf2lex.py ~/flexitools/dev/dict-vic1910.xml work/xdxf/vic1910.lex.jsonl --resource tleam-chile/vic1910 --lang es
# Wiktionary: Kaikki.org JSONL -> logical XDXF -> the same reader. The Simple English
# extract is the demo (no translations); the English dump's <dtrn xml:lang> keeps its language.
python3 -I proto/wiktextract2xdxf.py simple-extract.jsonl.gz work/wiktionary/simple-en.xdxf
python3 -I proto/xdxf2lex.py work/wiktionary/simple-en.xdxf work/wiktionary/simple-en.lex.jsonl \
    --resource wiktionary/simple-en --lang en --licence "CC BY-SA 4.0" \
    --url https://simple.wiktionary.org/ --source https://kaikki.org/dictionary/downloads/simple/simple-extract.jsonl.gz
python3 -I proto/lexstore.py work/wiktionary/simple-en.db work/wiktionary/simple-en.lex.jsonl
python3 -I proto/lexfcs.py work/wiktionary/simple-en.db search 'lemma == cat'
python3 -I proto/lexq.py work/uniseg.db 'morph[ position == suffix AND morph == ost ] AND pos is NOUN'
python3 -I proto/test_examples.py
```

## How queries become SQL

- **Units are numbered in document order.** Each unit stores the last id of
  its subtree (`last`):
  - *d below a* is `a.uid < d.uid <= a.last`;
  - *inherited from a* is `a.uid <= u.uid <= a.last`.

  Both are range lookups on the primary key.
- **Value rows carry their unit's entry, kind and `last`.** The covering
  indexes `(field, norm|fold, eid, uid, kind, last)` answer a field condition
  without touching the main table. `val(eid, field)` serves per-entry checks.
- **Nothing is stored twice where it can be avoided** (2026-11-25, after the
  first UniSeg store came out at 19 GB):
  - `fold` is NULL where it equals `norm`. Accent-insensitive conditions test
    `fold = x OR norm = x`, which is exact: a folded term can equal `norm`
    only when there is nothing to fold.
  - A one-word value is its own token. Only longer values go into `tok`, so
    a word condition is `norm = w OR vid IN (tok …)`.
  - `native` is zlib-compressed.
  - The `lid` index exists only while links are resolved.
- **Every node compiles in two modes:**
  - **set mode** (`gen`): SQL that yields the ids of units of the current kind
    satisfying it. It is used for the *one* condition that drives a query.
  - **predicate mode** (`pred`): an `EXISTS` check for one candidate unit,
    scoped to that unit's entry. It is used for everything else.
- **AND / binary NOT.** The conjuncts are flattened, and the driver is the
  positive conjunct with the smallest estimate. Estimates are capped counts
  on the indexes (≤ 50 000). Regexp, leading wildcards, `<>` and `NOT part`
  never drive. OR is a `UNION` of set modes.
- **Field resolution** reads the resource headers (`declares`), not the
  data.
- **Top level:** a field matches anywhere in the entry (flat LexFCS).
  **Inside brackets:** on the unit itself or inherited from above;
  `translation` and `citation` look down into the unit.
- **Links:** `link[ … ]` follows a link from the unit's subtree to the
  target entry; `^link[ … ]` follows it backwards.

The semantics are specified in `../QUERY-SPEC.md`.
