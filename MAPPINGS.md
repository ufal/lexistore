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
| `mlemma` (also inside `mlemma_variants`) | every m-lemma in `lemma`; one `form` unit each, with `Aspect` (pf → Perf, impf → Imp, iter → Iter, no-aspect → `None`, which is not a UD value; biasp only in `x_aspect`), `hom`, `x_optrefl` |
| `commonrefl` | `refl` (se / si) |
| `blu`, `llu`, `nlu` (`Nlu`, `dlu` do not occur) | sense; source id; `n` = `@order`; `x_lu` = the element |
| `lu_cluster/@idiom="1"` | `idiom: true` |
| `gloss` | `definition` texts (one per coindexed part) |
| `class`, `control` | `class`, `control` |
| `slot` | slot: `functor`, `oblig`; `forms` in VALLEX notation (`1`, `na+6`, `že`, `inf`, `adj-1`, `poss`, `být+…`, phraseme parts); for searching also `Case` (UD names from the case numbers of bare case forms only: `z+2` gives `prep = z` and no `Case`), `prep`, `conj` |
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

- **NomVallex part of speech:** NomVallex 2.5 marks every lexeme `pos="n"`, adjectives included. The id has the real
  one (`lxm-a-…` adjective, `lxm-n-…` noun), so an `lxm-a-` lexeme gets `pos = ADJ`; `x_pos` keeps the source value.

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

### 5.2 NomVallex 2.5 (same reader)

NomVallex 2.5 (Kolářová et al., CC BY-NC-SA 4.0, http://hdl.handle.net/11234/1-5826;
`repositories/NomVallex-2.5.xml`): 730 lexemes (nouns and adjectives), 1,337 units. Same DTD as DeriVallex
plus three things, all ties to one unit, so they use forms in senses (spec §4):

| NomVallex | lexjsonl |
|---|---|
| `derivedFrom` | `derived-from` link: `blu-v-…` → VALLEX verbs; `v-w…` (old PDT-Vallex frame ids) → PDT-Vallex 4.5 through `--id-map vallex.changes` (24 of 26); other ids → NomVallex itself. 1,140 of 1,187 resolve (34 combined targets, `blu-n-nárok-1`-type ids not in the file) |
| `neg-type` | sense `negation` (direct negation, lexicalized negation, negativum tantum, inapplicable) |
| `neg-lemmas` | forms of the sense with `Polarity=Neg` (id `<neg_id>/f:<lemma>`), `commonness` from `neg-commonness` |
| `neg-example`, `neg-reflex`, `neg-recipr` | examples with `Polarity=Neg` (reflexive / reciprocal with `construction`, `roles`) |
| `neg-lvc` | `neg-lvc` links |
| `shortform` ("bohat; example; …") | a form of the sense with `Variant=Short`, its examples with `Variant=Short` |

`vallex.db` (2026-12-04) holds, in this order: VALLEX verbs, VALLEX LVC nouns, DeriVallex, NomVallex,
PDT-Vallex 4.5, EngVallex 2.0, CzEngVallex. The first three keep their entry numbers.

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
- **CognateTable → `x_cognateset`** on the sense, the set id the dataset records for that form (a doubtful judgement is left out). When the cognate set records a root, the sense also gets `x_cognate`: the root form, with the root's language in parentheses. First use: IE-CoR, whose cognate sets are expert judgements. Borrowings are not read.
- **Not done:** CLDF Dictionary module (EntryTable/SenseTable), borrowing tables.

## 7. SynSemClass 5.x (`proto/ssc2lex.py`)

SynSemClass 5.5 (Urešová et al., CC BY-NC-ND 4.0, http://hdl.handle.net/11234/1-5915): a multilingual
class lexicon of verbs (and a sample of Czech deverbal nouns). Read from `synsemclass_main.xml`,
`synsemclass_hierarchy.xml` and `synsemclass_<lang>_cms.xml` (ces, eng, deu, spa); first run 2026-12-03,
store `teitok/lexicons/Lexicons/synsemclass.db` (4 s).

- **One collection, five parts** (as CLDF's concepts resource, §6): `synsemclass-5.5/classes` holds only
  concepts; `synsemclass-5.5/{ces,eng,deu,spa}` hold the words.
- **Concepts** (`x_kind`):
  - `class` (vec00002): the main file's class_definition is the English definition; each language file's
    class_definition is a definition in that language, its class `lemma` ("čekat (v41mtC)") a gloss.
    commonroles → `roles` (short labels) and `role` links; `hi_concept` → `hypernym` link.
  - `role` (vecroleCognizer): shortlabel → gloss, label → definition.
  - `hierarchy` (hic_2_2_5): a node of the class hierarchy; name → gloss, definition → definition,
    parent → `hypernym`.
- **Words:** one entry per lemma + POS (V → VERB, N → NOUN); each class member is a sense with a `concept`
  link to its class. Only members with status `yes` and `rather_yes` (the latter as `x_status`); members
  marked `no`, `rather_no` or `deleted` are counted in the report, not read.
- **Slots:** one per argument pair (id `<member>/<argument>`, repeats `~2`): `x_arg` is the argument as the
  member's lexicon names it (ACT, A0, SA1, #sth); `functor` only where that lexicon uses FGD functors
  (PDT-Vallex, EngVallex: `vecargpdt…`, `vecargeng…`); `role` = the role's short label, plus a `role` link.
  An argument may map to more than one role. `form` / `spec` → `x_form` / `x_spec`.
- **Links to other lexicons:** one link type per lexicon (`pdtvallex`, `vallex`, `engvallex`, `czengvallex`,
  `fn`, `vn`, `pb`, `on`, `wn`, `valbu`, …), target `{resource, id}`. PDT-Vallex is `pdt-vallex-4.5` and
  VALLEX `vallex-4.5/verbs`, so a store that holds those resolves them; the others stay unresolved, labelled
  (lemma, or FrameNet frame: LU). `no_mapping="1"` is counted, not linked.
- **Corpus examples** (PDT-C / PCEDT node ids) → `x_examples` on the sense, `corpref:nodeid`.
- **First use:** the PDT-C 2.0 valency view (`teitok/pdtc20`, `Scripts/ssc2tsv.py`) takes a frame's class,
  definitions and role names from the Czech part.

## 8. VisDic wordnets (`proto/visdic2lex.py`)

VisDic / DEBVisDic XML (EuroWordNet-style tags: SYNSET, ID, POS, SYNONYM/LITERAL/SENSE, ILR/TYPE, DEF,
USAGE, SNOTE, BASE, STAMP). The encoding is taken from the XML declaration; a file without a root element
(bare SYNSETs) is read too. First run 2026-12-04 on `nas_anotacni_slovnik.xml` (a Czech-WordNet-based sense
inventory, ISO-8859-2, 23,094 synsets; provenance and licence not stated in the file), store
`teitok/lexicons-test/Lexicons/nas.db` (2 s).

- **One resource, concepts and entries.** Each SYNSET is a concept (source id); each LITERAL is a sense of
  the entry `lemma#UPOS` (POS from its synset), id `<entry>/<SENSE>`, `x_sense`, `concept` link.
- **POS:** n NOUN, v VERB, a ADJ, b ADV (`x_pos` keeps the letter). Other values (e = the annotation's
  pseudo-synsets EXCEPTION-n and `none`; one i) get no `pos`; pseudo-synsets make no entries.
- **Texts:** DEF → definition, USAGE → text (example body), SNOTE/NOTE → note. BASE → `x_base`,
  STAMP → `x_stamp`, the literals → `x_literals` on the concept.
- **Relations** on the concept: ILR by TYPE with GWA names (near_antonym → antonym; hypernym, hyponym,
  holo_member, holo_part, mero_part as they are; anything else kept and reported, e.g. one `partonym`).
  INVOLVED_*, SUBEVENT, EQ_* → links named by the lower-cased tag. Targets missing from the file stay
  `unresolved` links.
- **Not repaired, reported:** the same literal+sense number in two synsets (gets `~2`), ID suffix ≠ POS,
  unresolved targets (`work/visdic/report.tsv`).

## 9. CzeDLex (`proto/czedlex2lex.py`)

CzeDLex (CC BY-NC-SA 4.0): the Lexicon of Czech Discourse Connectives, one PML file (`PML/czedlex<v>.pml`,
schema `czedlex_schema.xml`). Read: 0.7 (http://hdl.handle.net/11234/1-3421; 218 lemmas) and, since
2026-12-04, **1.0** (Mírovský et al., http://hdl.handle.net/11234/1-4595; 200 lemmas, all manually checked,
838 usages, 1800 examples). Source copies in `/Volumes/Corpus/Corpora/repositories/`. Store
`teitok/lexicons/Lexicons/czedlex.db` (key `czedlex`) holds CzeDLex 1.0 and GeCzLex 1.0 (§10), so that
GeCzLex's links to CzeDLex resolve. 1.0 adds a `source` attribute on parts (→ `x_source`) and `is_negated` on
examples and realizations (→ `negated`); header data per release in the reader's `VERSIONS`.

| CzeDLex | lexjsonl |
|---|---|
| `lemma` | entry; source id (`l-a`); `text` → `lemma`, followed by the variants; `english` → gloss (en); `note` → note |
| `type` / `struct` / `struct/@type` | `connective_type` (primary / secondary), `struct` (single / complex), `struct_type` |
| `@pdt_count` (everywhere) / `@pdt_intra` | `frequency` / `pdt_intra` |
| `is_checked` | entry status `reviewed`; unchecked lemmas `automatic` (they are the lexicon's automatic extractions) |
| `variant` | form unit `<entry>/f:<form>`: `form`, `frequency`, `pdt_intra`, `register`, `integration`; `@english` → gloss, `@note` → note |
| `usage` | sense; source id (`c-a-conj`, `n-a-J`); `connective` true (conn-usages) / false (non-conn-usages) |
| `sense` | `relation` (the discourse relation: concession, reason-result, …); not `sense`, which is a part name in LQL |
| `gloss` / `english` | gloss (cs) / gloss (en) |
| `pos` + `@subpos` | `pos` in UD (conjunction coordinating → CCONJ, subordinating → SCONJ, noun NOUN, adverb ADV, preposition ADP, particle PART, …); source values `x_pos`, `x_subpos`. A conjunction without subpos and `unknown` get no `pos` |
| `arg_semantics`, `ordering`, `integration`, `register`, `syntax`, `schema` | props of the same name; register formal / informal also → `usage` |
| `is_rare`, `complex_forms_exclusive` | `rare`, `complex_forms_exclusive` (true) |
| `pdt/discourse_type`, `pdt/pos_list` | `discourse_type` (PDT tag: conc, reason, …), `x_pdt_pos` |
| `source` | `x_source` (PCEDT) |
| `example` | example unit: text (cs) with the source's `>>…<<` marks around the connective, as they are; `english` → translation unit; `@type` → `example_type` (intra / inter); `mark` → `x_mark` |
| `complex_form`, `realization`, `modification` | form units of the sense (`<sense>/f:<text>`): `form`, `form_kind` (complex form / realization / modification), `english` → gloss (en), complex_form `@type` → `struct_type`, modification `@type` → `modification_type`, `frequency`, `pdt_intra`, `exclusive`, note |
| `comment`, `move-to`, `src` | not mapped: annotators' working notes (Czech, e.g. "delete or move to …") and initials; they stay in `native` |

Forms in a sense: CzeDLex ties its complex forms ("a také"), realizations ("argumentují, že") and
modifications ("právě proto") to one usage of a connective. They were the reason lexjsonl allows `form`
in `sense` (spec §4, 2026-12-04): `sense[ relation == conjunction AND form[ struct_type == correlative ] ]`.

**Open:**
- The `>>…<<` marks could become a span on the example (the connective's offsets) instead of text.

## 10. GeCzLex 1.0 (`proto/geczlex2lex.py`)

Czech–German Lexicon of Anaphoric Connectives 1.0 (K. Rysová et al., CC BY-NC-SA 4.0,
http://hdl.handle.net/11234/1-3075; `repositories/geczlex1.0.zip`). Published **only as HTML pages**
(generated, regular): 42 Czech and 56 German connectives, each with its PDTB 3 senses and the translation
equivalents found in InterCorp. Built into `czedlex.db` after CzeDLex 1.0 (2026-12-04).

| GeCzLex | lexjsonl |
|---|---|
| page `connectives/c-*.html` | entry, id = page name; `lang` cs / de from `list_cz.html` / `list_ge.html` |
| `span.lemma` | `lemma` |
| `span.lexlink` CL | `czedlex` link to the CzeDLex entry (`index-<x>.html` → `l-<x>`); 40 of 42 resolve in CzeDLex 1.0 (`k tomu`, `vzhledem k tomu` were 0.6 entries) |
| `div.conn_usage_div` | sense: `span.conn_usage` → `relation` (PDTB 3 sense), `span.usage_note` → note |
| `span.complex_form` | translation unit: `lemma`, `lang` (the other language), `x_pos` as printed, `pos` (UD) where all tags map (DiMLex konj CCONJ, subj SCONJ, konnadv/padv ADV, praep/postp ADP; CzeDLex words); its own page → `translation` link |

**Not mapped:** the DiMLex links (DL, `span.exlink`) are word searches on connective-lex.info; lexjsonl stores
no URI targets yet, so they stay in `native`. POS tags without a UD value (prepositional phrase, other,
einzel, v2emb) only in `x_pos`.

## 11. PDT-Vallex format: PDT-Vallex 4.5, EngVallex 2.0 (`proto/pdtvallex2lex.py`)

TrEd's `valency_lexicon` format: word → valency_frames → frame → frame_elements → element → form. Czech forms
are `<node>` trees (case, lemma, pos), English forms strings (`sub`, `obj1`, `to+inf`). Run 2026-12-04 on
PDT-Vallex 4.5 (`PDT-C-2.0/dictionaries/pdtvallex-4.5.xml` = LINDAT 11234/1-5814; 12,998 words, 20,320
frames) and EngVallex 2.0 (11234/1-3526; 4,508 words, 7,391 frames). Both CC BY-NC-SA 4.0; both in `vallex.db`.

| source | lexjsonl |
|---|---|
| `word` | entry; source id; Czech "živit se" → `lemma` živit + `refl` se (headword lemma + refl, as VALLEX); English "act_out" → "act out" (`x_lemma`); POS V/N/A/D → UD (`x_pos`); note → note; words marked deleted left out |
| `frame` | sense; source id; `n` = place in the word; status → `x_status` (deleted / obsolete frames left out: 550 in EngVallex); `used` → `frequency`, `pdt_used`, `pcedt_used`, `faust_used`, `pdtsc_used` as named; PDT-Vallex `note` (a synonym: "odstoupit") → gloss; EngVallex `roleset_name` → gloss, `note` → note, PB roleset → `propbank` |
| `example(s)` | example units, text as it is |
| `element` | slot: `functor`, `oblig` (obl / opt), `forms`, `Case` / `prep` / `conj` for searching; EngVallex PB role → `x_pb_arg`, vnrole → `vn_role` (`x_vn_class`) |
| `element_alternation` | its elements as slots with `alternation` = group number |
| `<typical/>`, `<state/>` | `typical` / `state` true on the slot |

**Czech form notation** (VALLEX-like): case `4`; preposition + case `na+4`; conjunction `že`; pos u `poss`,
f `inf`, a `adj[-case]`, c `cont`, s `speech` (direct speech), d `adv`, v `v`, i `intj`; a word form as itself
(`nechtě`); only tag positions `tag:AC-NS`; unrestricted `*`; phraseme trees nest: `na[poplach-4]`,
`jako[na[drátek-6]]`. PDT lemma suffixes (`na-1`) are dropped. Other node features (agreement, number,
gender, degree) only in `native`.

## 12. CzEngVallex (`proto/czengvallex2lex.py`)

CzEngVallex (Urešová et al., CC BY-NC-SA 4.0, http://hdl.handle.net/11234/1-1512; `repositories/czengvallex.zip`):
Czech–English valency frame pairs with the correspondence of their arguments. The package has the pairs
(`frames_pairs.xml`) and the copies of PDT-Vallex and EngVallex they were made on.

**Linked to the current lexicons, not to the copies:** the resource holds only the pairs; English frames are
linked to EngVallex 2.0 (all 5,072 ids exist there; 2 are frames EngVallex 2.0 marks deleted or obsolete),
Czech frames to PDT-Vallex 4.5 through its own `vallex.changes` (old id → new id | delete): 22,135 of 22,138
pairs resolve (1 deleted, 2 not in the mapping; kept unresolved with the old id). Lemmas come from the
current lexicons, else from the copies.

| CzEngVallex | lexjsonl |
|---|---|
| `valency_word` | entry (id vw1); `lemma` = the English verb, `lang` en |
| `en_frame` | sense: `engvallex` link; the PB roleset name → gloss |
| `frame_pair` | subsense: `x_status` (joined, reviewed, added; deleted pairs left out), `x_cs_id`; translation unit with the Czech verb; `pdtvallex` link |
| `slot` | slot: `functor` (English), `cs_functor` (Czech); `---` = no counterpart. The entry view shows `EFF→SUBS` |

Query: `sense[ translation == opustit AND slot[ functor == EFF AND cs_functor == SUBS ] ]`,
`pdtvallex[ lemma == opustit ]` (the pairs whose Czech frame belongs to *opustit*).

## 13. DeriNet 2.x (`proto/derinet2lex.py`)

DeriNet 2.3 (Olbrich et al., 2025, CC BY-NC-SA 4.0, http://hdl.handle.net/11234/1-5846; `dev/DeriNet 2.3.zip`):
a network of Czech derivation and compounding, 1,042,751 lexemes in trees (derivational families). The
DeriNet 2 TSV has ten columns per lexeme; blank lines separate the trees. Store: `teitok/lexicons/Lexicons/derinet.db`.

| DeriNet | lexjsonl |
|---|---|
| LEMID (`učitel#NNM??-----A---?`) | entry id: stable across releases, unlike the tree.node ID; 23 repeated LEMIDs get `#2` |
| LEMMA, POS | `lemma`, `lang` cs; `pos` for UD values, else `x_pos` (NeoCon, Affixoid: the fictitious roots `-agog-` of neoclassical compounds) |
| FEATS | as they are: Gender, Animacy, Aspect, Poss, PossGender, NameType, Style, Loanword, ConjugClass, Fictitious |
| SEGMENTATION | component units in order: `morph`, `x_type` R/D/I. R → `position` root; I → ending, `function` inflectional; D → derivational, `position` prefix before the first root, suffix after the last, interfix between roots |
| PARENT_ID + PARENT_RELATION | link to the parent: `variant-of` for Type=Variant, else `derived-from`; Compounding has one `derived-from` per source (Sources=). On the entry: Type → `formation` (Derivation, Compounding, Conversion, Univerbisation, Variant), SemanticLabel → `semantic_label` (Possessive, Female, Aspect, Iterative, Diminutive) |
| MISC | corpus_stats.absolute_count → `frequency` (a number), its other keys → `x_percentile`, `x_relative_frequency`, `x_sparsity` (since 2026-12-05); is_compound → `compound`; unmotivated → `unmotivated`; techlemma → `x_techlemma` where it differs; Etymology (ISO 639-3 languages) → etymology unit with `lang` |
| OTHER_RELATIONS | empty in 2.3 |

The whole row is `native`. Children are not stored: `^derived-from[ … ]` finds them through the index.
Query: `derived-from[ lemma == učit ]` (the words formed directly from *učit*), `semantic_label == Diminutive AND
derived-from[ pos is NOUN ]`, `morph[ position == prefix AND morph == pře ]`.

Since 2026-12-05 the same reader also maps what UDer datasets add: other PARENT_RELATION keys (Rule, Process,
Prefix, Suffix) → `x_<key>`; MISC `other_parents` ("id&Rule=…|id…", further bases) → `other-parent` links; any
other MISC key → `x_<key>`.

## 14. Universal Derivations 1.1 (`proto/uder2lex.py`)

UDer 1.1 (Kyjánek, Žabokrtský, Vidra, Ševčíková 2021, http://hdl.handle.net/11234/1-3247;
`repositories/UDer-1.1.tgz`): 31 harmonised word-formation networks in the DeriNet 2 format, read by
`derinet2lex.convert()` (§13). Store: `teitok/lexicons/Lexicons/uder.db`, collection `uder-1.1`.

- **Each dataset has its own licence** (UDer's licence table: CC BY-SA 3.0/4.0, CC BY-NC-SA 3.0/4.0,
  CC BY-NC 4.0, OSL-1.1 for CatVar, Apache-2.0 for DErivBase.RU); it is in each resource header.
- **Left out:** cs-DeriNet (DeriNet has its own store in a newer version, §13) and the three CELEX datasets
  (de-GCelex, en-ECelex, nl-DCelex: build scripts only, CELEX itself is not free). 27 datasets, 20 languages,
  1,775,490 lexemes.
- Resource id `uder-1.1/<lang>-<name>`; `lang` from the folder name (sh → hbs); name and version as DeriSearch
  gives them; description (Summary + Introduction) and citation (References) from each README.
- Several datasets have no POS (the Etymological WordNets, DeriNet.ES, DeriNet.FA, Polish WFN): their LEMID is
  just the lemma, so repeated lemmas get `#2` (DeriNet.FA: 7,622).
- What the datasets add on top of the DeriNet format: DErivBase / DErivBase.RU `x_rule` (and `x_process`),
  WFL `x_prefix` / `x_suffix`, Démonette `semantic_label` (RES+ACT, AGM …) and `x_suffix`, DerIvaTario
  `x_segmentation` (its own analysis, a list), Golden Compound Analyses `x_dataset`.
- **Word Formation Latin writes vowel length on homographs** as `a\"` (long) and `a\'` (short):
  `acci\"do` (accīdo, "cut") against `acci\'do` (accĭdo, "fall"). `lemma` gets the vowels with macron / breve
  (184 lemmas, NFC), the WFL spelling stays in `x_wfl_lemma`, and the entry id stays WFL's LEMID. The other
  datasets have no such notation. `lemma ==/ignoreAccents accido` finds both (2026-12-05).
- **Only cs-DeriNet has a segmentation**: the SEGMENTATION column is empty in the 27 datasets, so UDer
  entries have no morphs (UniSegments has them for many of these languages).


## 15. Sinemorph (`proto/sinemorph2lex.py`)

Sinemorph: a Neo4j graph (Aura) of Chinese words (205,777) and morphemes (12,687) with 483k edges. Provenance and licence
are not given, so the store is **local only** (not in `teitok/lexicons`); the lexjsonl and `sinemorph.db` are in
`corpus-projects/sinemorph/`. The reader takes five JSON files exported from Neo4j with Cypher (words, morphemes, and the
edges per type; the 100k row limit of Aura Workspace needs `contains_morph` in one export of 376,723 rows or batches).

| Sinemorph | lexjsonl |
|---|---|
| `:word`, `:morpheme` | entries. `word_id` and `morpheme_id` collide in 6,070 cases, so ids are `w:<word_id>`, `m:<morpheme_id>`; the 66 words without a `word_id` (abbreviations and their full forms) are `w:<headword>`. `entry_type` = word \| morpheme |
| `headword`, `morph` (+ `headword_simp`, `morph_simp`) | `lemma`; a list when the simplified form differs |
| `pinyin` | `transcription` (a list for "di1 / di2 / di4"); the placeholder `#AMBIGUOUS` is left out |
| `main_pos` | `pos` where UD; `#AMBIGUOUS` left out (34,822 umbrella entries) |
| `is_ambiguous` | `ambiguous` |
| other properties | `x_freq_ppm`, `x_pos_weight`, `x_pos_distrib`, `x_is_bound`, `x_bound_type`, … |
| `contains_morph` | component units of the word in `position` order, each with a `morpheme` link; `morpheme_type` → `position` (bound_root → root, kept in `x_morpheme_type`) |
| `combines_into` | the other way round: the target morpheme gets the source morphemes as components |
| `derived_from`, `compound_of`, `abbreviation_of`, `word_ambiguity`, `pos_ambiguity`, `morph_ambiguity` | links `derived-from` … from the source entry; the edge's own properties on the source entry as `x_affix`, `x_rule_reason`, … (one such edge per word in the data) |

Not kept: `compound` and `base` on the edges (they repeat the two headwords) and `pos`/`weight` on `pos_ambiguity`
(they repeat the target word's `main_pos` and `pos_weight`; checked on all 80,029). The `#AMBIGUOUS` entries are
umbrellas whose readings are the targets of `word-ambiguity` / `pos-ambiguity` / `morph-ambiguity`.
Query: `morpheme[ lemma == 本 ] AND pos is NOUN`, `derived-from[ lemma == 我 ]`.
