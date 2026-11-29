# Mappings: from source formats to lexjsonl (draft)

Status: draft, 2026-11-25. This document says how each reader turns a source
format into lexjsonl (`LEXJSONL-SPEC.md`).

- **UniSeg** has a reader (`proto/useg2lex.py`), run on all 62 datasets.
- **VALLEX** (with DeriVallex) has a reader (`proto/vallex2lex.py`).
- **XDXF** has a reader (`proto/xdxf2lex.py`), tried on one real dictionary
  (§4).

## 1. Rules for every reader

1. **Readers normalise print structure.** Nesting is kept only for lexical
   structure (senses, subsenses, frames, slots, citations). Conventions of the
   printed page become units and links:
   - **Nested articles** (XDXF `<ar>` in `<ar>`, TEI `re` and nested
     `entry`): each becomes its own entry, linked by `main-entry` /
     `subentry`. No relation type is inferred from the position, because
     nesting is used too unsystematically for that. A typed relation
     (compound, phrase, derivative) appears only when the source marks it
     (TEI `re/@type`).
   - **The headword tilde** (`~ food`) in keys, examples and run-ons is
     expanded to the headword.
   - **Optional parts in keys** (`cat<opt>s</opt>`) are indexed as every
     variant (*cat*, *cats*).
   - **Homographs grouped in one article** become one entry per homograph,
     with `hom`.
   - **Pure cross-reference entries** ("colour → see color") become a `see`
     link, not an entry with empty content.
   - The printed form stays in `native`.
2. **Canonical names and values where a standard exists.** UD for `pos` and
   features, IPA in `pron`, BCP 47 in `lang`, FGD functors in `functor`. The
   source value is kept as `x_<name>`, unless it is identical to the
   canonical value (`x_type: stem` next to `position: stem`); the whole
   source record stays in `native` anyway. A value that cannot be mapped is
   left out, never guessed.
3. **Source data is not repaired.** Oddities go into the entry's `notes` and
   into the reader's report for the maintainers. Exact duplicates are the one
   exception: they are dropped and counted.
4. **Ids** follow the spec, §6: the source's own ids where it has them,
   otherwise content keys. Every reader states its recipe in the header.
5. **Shared tables, not per-resource code.** Tag mappings (UniMorph→UD, and
   later MorfFlex positional tags→UD) and language codes live in tables that
   every reader uses (§2).

## 2. Shared tables

### 2.1 Language codes

ISO 639-3 becomes the shortest BCP 47 tag: `ces`→`cs`, `deu`→`de`,
`nbl`→`nr`. Codes without a two-letter tag stay as they are (`kpv`, `mdf`,
`myv`, `mhr`, `udm`, `nso`). `hbs` stays `hbs`, because BCP 47's `sh` is
deprecated. Current table: `BCP47` in `proto/useg2lex.py`.

### 2.2 UniMorph → UD features

The table is `UNIMORPH` / `PSOR` in `proto/useg2lex.py`.

- **Composite local cases are looked up whole, before splitting on `+`:**
  `IN+ESS`→`Ine`, `IN+ABL`→`Ela`, `IN+ALL`→`Ill`, `AT+ESS`→`Ade`,
  `AT+ABL`→`Abl`, `AT+ALL`→`All`. `PRIV`→`Abe`. Splitting first turned the
  Finnish inessive into `Case=Loc` (a bug, found through the report and
  fixed 2026-11-25).
- **Plain `ESS` depends on the language:** `Case=Loc` for the Slavic
  Morphynet data (Czech, Polish, Russian, …), `Case=Ess` elsewhere.
- **Possessor:** `PSS1S`→`Person[psor]=1|Number[psor]=Sing`, and so on.
- **POS tags inside feature strings** (`N`, `V`, `ADJ`, `PRO`, …) are
  skipped, since POS comes from the UPOS column.
- **Tags joined with `;`, `|` or `+`** are all split.
- **Unmapped tags** are counted in the report, per tag and dataset.

### 2.3 Morph types: two axes

| canonical | values |
|---|---|
| `position` | `prefix` `root` `stem` `suffix` `interfix` `infix` `ending` `clitic` |
| `function` | `derivational` `inflectional` |

Source values that are not listed stay only in `x_type`. Examples: `X`, and
WFL's `sf` / `sm1` / `sm2`.

Note that `stem` and `root` are kept apart. A query for `position == root`
does not find Morphynet's `stem`. Whether `root` should also match `stem` is
an open point for the query layer.

## 3. UniSegments 1.5 (`proto/useg2lex.py`)

**Input:** `form TAB lemma TAB UPOS TAB "a + b" TAB JSON`, 62 datasets. One
lexjsonl file per dataset. The licence comes from the collection README
table.

### 3.1 Entries and forms

| rule | detail |
|---|---|
| entry key | (lemma, UPOS) within a dataset; id `lemma#UPOS` (`~2` … on a collision) |
| no lemma (`_`, empty, `UNK`, `NULL`) | a word-form entry: `lemma` = form, `x_lemma_missing: true` (Sadilar, Slounik, Greek, thuuymorph, some kcis) |
| the entry's own segmentation | the first row with form = lemma and no feature information; its morphs become the entry's components |
| every other row | a `form` unit `<entry>/f:<form>\|<UD feats>`, with its own components |
| UPOS `X` rows | attached to the lemma's only other UPOS, when there is exactly one (Morphynet puts number in the POS column there: `N;SG`); the original is kept as `x_upos` |
| duplicate rows | dropped and counted |
| `annot_name` | dropped when it is the same on every row of the dataset (recorded in the header), else `x_annot_name` |

### 3.2 Values

| source | target |
|---|---|
| segmentation `span` | component `span`; the surface `morph` is taken from the source or built from the span |
| `morpheme` | `morpheme` |
| `type` | `position` / `function` (§2.3), plus `x_type` |
| Morphynet `source` (deriv / infl) | `x_source` only: it says which segmentation produced the boundary, not what the morph is |
| `UD_feats` | UD features as they are, plus `x_UD_feats` |
| `morphynet_feats`, `morphynet_pos` | UD features via §2.2, plus `x_…` |
| other keys that are UD feature names with UD-shaped values (Greek `Case`, `Gender`, …) | that UD feature, plus `x_…` |
| `PPM` | `frequency` (number) |
| Uniparser `morpho_tags` (`["N", "inanim", "sg", "nom", "def"]`) | **not mapped yet**: kept only as `x_morpho_tags`, so the forms carry no UD features. To do: map them through §2.2 (lower-case UniMorph-like tags plus `def`, `poss`, `obl`) |
| `trans_en`, `trans_ru` (Uniparser) | a `translation` unit whose `texts` hold that language |
| `parent_lemma` | `derived-from` link, resolved by lemma within the dataset: one candidate gives a target; several give `ambiguous` links; none gives an `unresolved` link with `label` |
| everything else | `x_<key>` |

A computed `segmentation` value (`učit|el`) is added by the store, not by
the reader.

### 3.3 Results of the full run (first run, 2026-11-25)

After the UniMorph fix, the run took 182 s and 3.8 GB of RAM, and wrote
4.5 GB of lexjsonl. Unmapped UniMorph tags went down from 524 111 to 42 (the
language-specific `LGSPEC` tags).

| | |
|---|---|
| rows read | 4 841 346 |
| entries | 1 595 976 |
| duplicate rows (35 datasets) | 200 486 |
| UPOS X groups attached (22 datasets) | 96 180 |
| derived-from unresolved / ambiguous | 287 859 / 45 542 |

### 3.4 For the UniSeg maintainers (to report, not to fix)

- **Morphynet data:**
  - exact duplicate rows;
  - singular forms with UPOS `X` and number in the POS column.
- **Noise rows:**
  - kcis: `%`, `(`, `--`, `(7087)…`;
  - eng-Morphynet: `"softly`.
- **Uniparser lemmas:**
  - capitalised differently from the form;
  - one with a Latin `C` (`Cамарқанд`).
- **PerSegLex lemmas holding two stems** (`آراست#آرا`). The current reader
  keeps the string as it is. Splitting it into two lemma values is still to
  do.
- **`parent_lemma` without POS.** It is ambiguous wherever a lemma has
  several POS.

## 4. XDXF (`proto/xdxf2lex.py`)

Tried on the hand-written `examples/xdxf-en-cs-light.xdxf` (the output equals
the hand-written lexjsonl apart from the conversion notes) and on
`~/flexitools/dev/dict-vic1910.xml`. That file is Vicuña Cifuentes 1910, a
Chilean slang vocabulary transcribed by the TLEAM-Chile project: 641
articles, 15 nested. It is another project's data, so it is a local test
only (`teitok/lexicons-test`).

**Wiktionary** is the same reader. `proto/wiktextract2xdxf.py` turns a
Kaikki.org Wiktextract JSONL file into this logical XDXF (one `<ar>` per
part of speech, glosses as senses, IPA in `<tr>`, etymology in `<etm>`,
redirects as `<kref>`, translations as `<dtrn xml:lang>`). The demo is the
Simple English extract, in `work/wiktionary/` (62 239 entries). Tools that
write HTML inside `<def>` (pbdt, and the PocketBook converters) are not this
shape: this reader would keep the headword and drop the article.

| XDXF | lexjsonl |
|---|---|
| `<ar>` | entry. A nested `<ar>` becomes its own entry with `main-entry` / `subentry` links (§1) |
| `<k>` (several) | `lemma` (a list when there are several). `<opt>` gives every variant; `~` is expanded |
| `<tr>` | `pron` |
| `<gr><abbr>n.</abbr></gr>` | `pos` through the dictionary's own `<abbreviations>` list (n. = noun → `NOUN`), and `x_gr` keeps `n.` |
| `<def>` nested in `<def>` | sense, then subsense. The outermost `<def>` that carries only `<gr>` is not a sense of its own |
| `<dtrn>` | `translation` unit with `lemma` and `lang` (`xml:lang` on the element, otherwise `lang_to`) |
| `<ex><ex_orig>` / `<ex_tran>` | `example` unit with a text in `lang_from`, holding a `translation` unit with a text in `lang_to` |
| `<abbr>` labels such as `fig.` | `usage` (expanded through the abbreviation list) plus `x_abbr` |
| `<kref>` | a `refs` entry in the text, pointing to the target entry |
| `<etm>` | `etymology` unit |
| `<info>`, `<co>` | `note` texts |
| `<note>` inside `<deftext>` | `note` text; the definition is the rest |
| `<k reg="…">` | `reg`: the dictionary's regularised form (`afirmar la chapa` → `chapa`, `arvertido` → `advertido`) |
| `<gr val="…">` (attribute form) | as `<gr>`: `pos` through a label table (Spanish `sustantivo`, `locución verbal`, …), `x_gr`; a `locución` also gets `phrase: true`. `pos` moves to the entry when all senses agree |
| `<geo val="Chile,Argentina">` | `region` (list) |
| `<categ val="…">` | `domain` |
| `<etym val="mapudungún">` | `etymology` unit with `source_lang` (ISO 639: `arn`) and `x_etym` |
| `<kref>` | `see` link to the entry whose headword or `reg` matches; several matches give one link each with `ambiguous` |

**Open:**
- `<co>` (comments) and `<deftext>` without `<dtrn>`: do they become
  `definition` or `note`?
- How systematic real XDXF files are about `lang_from` / `lang_to`. The
  1910 file has neither; the language is given with `--lang es`.
- Definitions start with the dictionary's grammar abbreviation (`m. La
  víctima…`, `a. Herir…`). It stays in the text: splitting it off would be a
  rule for this dictionary.
- Reported for the 1910 file: 5 `kref`s match no headword; 10 match several
  entries (homographs as separate articles).

### 4.x Dictionary description (`meta_info`)

`title` → `short_name`; `full_title` → `title` (its `<i>` kept); `authors/author`
→ `authors`; `original_date` → `year`; `publishing_date` → `published` (when
it differs); `publishing_place` → `place`; `publisher`; `dict_edition` →
`edition`; `geo` → `region` (`@iso` → `region_code`); `project_name` →
`project`; `transcription_*` / `revision_*` → `contributors`; `remarks`;
`description`; `dict_src_url/a` → `url` + `url_label`. Empty elements are left
out; no licence is invented (XDXF has none).

## 5. VALLEX 4.5 (`proto/vallex2lex.py`)

**Input:** `vallex-verbs-4.5.xml` and `vallex-lvc-nouns-4.5.xml` (vallex.dtd, namespace
vallex-2.0; LINDAT 11234/1-4756). One lexjsonl file per XML file:
`vallex-4.5/verbs` (2772 lexemes, 6741 basic + 118 light-verb units) and
`vallex-4.5/lvc-nouns` (278 lexemes, 353 units). The JSON files in the
package carry the same data and are not read.

| VALLEX | lexjsonl |
|---|---|
| `lexeme` | entry; source id; `pos` from `@pos` (v/n/adj/adv → UD), `x_pos` |
| `mlemma` (also inside `mlemma_variants`) | every m-lemma in `lemma`; one `form` unit each, with `Aspect` (pf → Perf, impf → Imp, iter → Iter; biasp and no-aspect only in `x_aspect`), `hom`, `x_optrefl` |
| `commonrefl` | `refl` (se / si) |
| `blu`, `llu`, `nlu` (`Nlu`, `dlu` do not occur) | sense; source id; `n` = `@order`; `x_lu` = the element |
| `lu_cluster/@idiom="1"` | `idiom: true` |
| `gloss` | `definition` texts (one per coindexed part) |
| `class`, `control` | `class`, `control` |
| `slot` | slot: `functor`, `oblig`; `forms` in VALLEX notation (`1`, `na+6`, `že`, `inf`, `adj-1`, `poss`, `být+…`, phraseme parts); for searching also `Case` (UD names from the case numbers), `prep`, `conj` |
| `example` | example units; a coindexed part becomes its own example with `lemma` = the m-lemmas of that coindex; `x_lvc_coindex` |
| `diat` | sense `diathesis` (types with value yes; `x_diathesis_no` for no); each `diatexample` is an example with `construction` (subtype), `auxiliary`, `status` |
| `reflex`, `recipr` | sense `reflexivity`, `reciprocity` (the role pairs); their texts are examples with `construction` reflexive / reciprocal and `roles` |
| `reflexverb` | sense `reflexverb` (types); `flink` → `derived-from` link to the source unit; its examples with `construction` = the type |
| `alter` | sense `alternation` (`type:subtype`); `flink` → `alternation` link |
| `full_blu` (llu) | `full-verb` link |
| `lvc` | `lvc` links to units of the other file (cross-resource) |
| `functor_mapping` | `functor_mapping` |
| the lexeme's XML | `native` |

**Not repaired, reported** (`work/vallex/report-*.tsv`):
- **Link targets that combine units** (`blu-v-dostat-dostávat1-12+6.1+6.3`):
  6 `full_blu`, 288 `lvc`. They stay unresolved links with the label.
- **`lvc` lists in the verb file name nouns by lemma** (`ohled`, `zřetel`),
  not by unit id. 343 of them have no unit in the nouns file, so they stay
  unresolved. In all, 2960 of 3591 `lvc` links resolve.
- **Example texts hold several examples joined by `;`.** The noun examples
  carry inline role marks (`lékařů.ACT`). Both are kept as they are.

**Open:**
- Slot `Case` / `prep` / `conj` are lists per slot. `slot[ prep == na AND
  Case is Dat ]` can therefore match two different forms of one slot. One
  unit per realisation would be exact, but it needs a unit kind for it.
- PDT-Vallex and NomVallex use related but different DTDs: check whether
  this reader covers them. DeriVallex: see §5.1.
- Licence: to be read from the LINDAT item. The header now says "see the
  LINDAT item".

### 5.1 DeriVallex 1.0 (same reader)

**Input:** `DeriVallex-1.0.xml` (the VALLEX DTD and namespace): 8622 lexemes
(2741 nouns, 5881 adjectives), 17 288 units (`Nlu`), each derived from one
VALLEX lexical unit. Resource `derivallex-1.0`, built into one store with
VALLEX 4.5, so that its links resolve.

| DeriVallex | lexjsonl |
|---|---|
| `derivedFromSynt` | `derived-from` link from the sense to the base unit, cross-resource (`--derived-resource vallex-4.5/verbs`) |
| `valdiff` | `valdiff`, in the source notation (`=ACT(>:1->2,7,pos;+:?od+2)`) |
| `type` | `derivation` (`N-DV-1-stem`, `A-DV-1` … `A-DV-5-2`, `N-DA`) |
| `semcategory` | `semcategory` (action, passive action, potentiality, …) |
| `form/@diff="add"` | the form is also listed in the slot's `added` |
| `form/@uncertain="1"` | the form is also listed in the slot's `uncertain` |
| `form/@type="systemic_ellipsis"` | `ellipsis` in `forms` |

`derived-from` resolves for 17 900 of 18 380 links (VALLEX's own
`reflexverb` links included). **Not repaired, reported:**
- 290 targets that combine units (`blu-v-proměnit-proměňovat-2+3`);
- bases that are not in VALLEX 4.5: adjectives (`blu-a-bázlivý-1`, the base
  of the N-DA nouns) and some verb units. They stay unresolved with the label.

**Open:** `alter/@locatumtype` and `@primary` are not mapped. The licence is
not checked.

## 6. CLDF Wordlist (`proto/cldf2lex.py`)

Generic: tables and columns are found by their CLDF terms (`dc:conformsTo`, `propertyUrl`), so any CLDF
Wordlist reads (Lexibank and others), not only ours. First run on the rebuilt Swadesh lists
(`concepts/swadesh`, 2026-11-28). No pycldf: the reader is standard-library Python.

- **ParameterTable → `concept`**, in a resource of its own (`<ID>/concepts`):
  - id = the parameter ID;
  - `gloss` text = Name;
  - `concepticon` = the Concepticon reference;
  - a column holding another parameter's ID (e.g. `Same_As`) → a `related` link;
  - other columns → `x_`.
- **FormTable rows → one `sense` per entry per concept.** Rows are attestations, not senses: every row that gives a form for a concept attests the same sense, and they are merged into it (the user, 2026-11-28: "keeping multiple copies around is the wrong model").
  - **Concept identity:** parameters that are one concept in different schemes are joined through `--same-concept COLUMN` (default: the Concepticon reference where filled; for the Swadesh rebuild `Swadesh_207`). The first parameter of a group, in table order, stands for it.
  - **The sense:** id `<entry>/<concept>`; one `gloss` text (that concept's name); one `concept` link.
  - **Searchable values on the sense:** only what is searched, as lists without repeats. Sources add values only where they disagree:
    - `x_doculect_name`;
    - `pron` (an IPA column, or Segments);
    - other columns as `x_`, except the `--drop` and `--native` ones (Swadesh: `x_pronunciation_asjp`, `x_transliteration`, `x_transcription`);
    - `x_source` (the source's title).

    A list of one value is written as that value.
  - **Provenance in `native`:** the CLDF rows behind an entry are its `native` record (CSV with header): form IDs, doculect IDs, raw values, every parameter it was listed under, source keys. The store keeps it compressed, not as searchable values. The first Swadesh store, with all of that as values, was 1 GB, and simple queries took seconds.
  - **Notes and sources:** Comment → `note` texts, without repeats. A sense with one source gets the unit's `source`.
  - **`--drop COL,COL`:** leaves out per-row columns that mean nothing on a merged sense (Swadesh: `Alternative`, `Form_ID_In_Source`). **`--native COL,COL`:** columns kept only in the native record (Swadesh: `Other`).
  - **Pronunciation is IPA in `pron`.** A pronunciation in another notation stays in its own field, named after the notation (`x_pronunciation_asjp` for ASJP code), and is never put in `pron`. Converting ASJP to IPA (approximate, after ASJP's published code table) is still to do.
- **LanguageTable (the language)** → resource-level props (LEXJSONL-SPEC §2.2) when a resource is one language (`--split language` or `doculect`):
  - `lang` (ISO 639-3), `glottocode`, `macroarea`;
  - with `--resource-props NAME=COLUMN,…`, further columns; a value with ` / ` becomes a list (Swadesh: `family=Family`, `lineage=Classification_Names`, from Glottolog's classification).

  Entries then carry only their word. With `--split none`, the entry keeps `lang` and `x_glottocode`.
- **Doculect and source names are traces:** they stay in the native record and are not searchable values (the user: "tracking the sources is relevant, but they are only traces, not of primary importance in the DB").
- **Resources (`--split`):**
  - `language` (default): one resource per Glottocode, else per doculect, so the headword list sorts in that language's order;
  - `doculect`: one resource per doculect;
  - `none`: one resource.

  All parts share `resource.parent`, with the dataset as the `collection`.
- **Not done:** CLDF Dictionary module (EntryTable/SenseTable), cognate tables, borrowings.
