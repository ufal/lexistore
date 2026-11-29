# lexfcs prototype

This is a prototype of the lexicon store, from 2026-11-25. Everything here is
stdlib Python 3 except `../validate.py`, which needs `jsonschema`. None of it
is production code.

| file | does |
|---|---|
| `useg2lex.py` | UniSegments `.useg` → lexjsonl, one file per dataset, plus `report.tsv` (data notes for the maintainers) |
| `vallex2lex.py` | VALLEX 4.x and DeriVallex XML → lexjsonl, one file per XML file, plus a report |
| `xdxf2lex.py` | XDXF → lexjsonl, plus a report |
| `wiktextract2xdxf.py` | Kaikki.org Wiktextract JSONL → logical XDXF, for `xdxf2lex.py` |
| `lexstore.py` | lexjsonl files → one SQLite store (units with subtree ranges, values, tokens, FTS5 texts, links) |
| `lexq.py` | LQL → SQL over the store; CLI. Also `--stats`, `--entry UID`, `--record UID`, `--schema` (for the query builder), `--browse` / `--probe` / `--neighbours UID` / `--letters` (the headword list), `--parse` / `--suggest` (the query builder) |
| `lexfcs.py` | the LexFCS side for an FCS endpoint (FQS): strict LexCQL search with entries flattened into LexFCS fields, the available fields, a `settings.fcs` block |
| `headwords.py` | the headword list (table `hw`) in each resource's language order, and the letter row; run by `lexstore.py`, or on an existing store |
| `collate.php` | ICU order and letters through PHP's intl, for `headwords.py` (pw_dict's letter rules) |
| `test_examples.py` | builds a store from `../examples/` and checks 38 queries |
| `bench.py` | times 17 queries (each twice) on a store; the results for UniSeg are in `../work/bench.tsv` |
| `../teitok_modules/lexsearch.php`, `lexentry.php` | draft TEITOK pages on top of `lexq.py` (`--json`, `--entry UID`, `--stats`); `lexfcs-search.php` is the first draft |

```bash
python3 -I proto/useg2lex.py UniSegments-1.5-public.tar.gz work/uniseg
python3 -I proto/lexstore.py work/uniseg.db work/uniseg/*.lex.jsonl
python3 -I proto/vallex2lex.py vallex-verbs-4.5.xml work/vallex/vallex-verbs.lex.jsonl --resource vallex-4.5/verbs --lvc-resource vallex-4.5/lvc-nouns \
    --parent vallex-4.5 --part verbs --collection-name "VALLEX 4.5" --url http://hdl.handle.net/11234/1-4756
python3 -I proto/vallex2lex.py vallex-lvc-nouns-4.5.xml work/vallex/vallex-lvc-nouns.lex.jsonl --resource vallex-4.5/lvc-nouns --lvc-resource vallex-4.5/verbs \
    --parent vallex-4.5 --part "nouns in light verb constructions" --collection-name "VALLEX 4.5" --url http://hdl.handle.net/11234/1-4756
python3 -I proto/vallex2lex.py DeriVallex-1.0.xml work/vallex/derivallex.lex.jsonl --resource derivallex-1.0 --derived-resource vallex-4.5/verbs \
    --short-name "DeriVallex 1.0"
# this order (verbs, nouns, DeriVallex): the entry numbers (uid) in links depend on it
python3 -I proto/lexstore.py ~/flexitools/teitok/lexicons/Lexicons/vallex.db \
    work/vallex/vallex-verbs.lex.jsonl work/vallex/vallex-lvc-nouns.lex.jsonl work/vallex/derivallex.lex.jsonl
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
