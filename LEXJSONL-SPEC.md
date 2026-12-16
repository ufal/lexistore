# lexjsonl 0.1: canonical file format for lexical resources (draft)

Status: draft, 2026-11-25. Nothing reads or writes it yet. Name provisional.
Validated by `lexjsonl.schema.json` and `validate.py`. Hand-written examples
are in `examples/`.

This is the format every reader writes (XDXF, UniSeg, VALLEX, TEI, LMF, …)
and every index reads. The model behind it is in `README.md` §3. This file
fixes the bytes.

## 1. File

- UTF-8, one JSON object per line, NFC-normalised strings.
- **Line 1 is the header** (`"type": "header"`). Then one line per entry
  (`"type": "entry"`) and, for wordnets, thesauri and class lexica, one line
  per concept (`"type": "concept"`). The order of entries carries no meaning.
- One file holds one resource. A collection (UniSegments) is several files
  whose headers share `resource.parent`.
- Suggested name: `<resource-id>.lex.jsonl`, optionally compressed (`.gz`, `.xz`).

## 2. Header

```json
{"type": "header", "format": "lexjsonl", "version": "0.1",
 "resource":   {"id": "unisegments-1.5/ces-Morphynet", "parent": "unisegments-1.5",
                "title": "…", "langs": ["cs"], "licence": "CC BY-SA 3.0",
                "source": "http://hdl.handle.net/11234/1-6130", "citation": "…"},
 "conversion": {"reader": "useg", "mapping": "uniseg-morphynet", "mapping_version": "0.1",
                "date": "2026-11-25"},
 "ids":        {"entry": "lemma#UPOS", "form": "form|UD feats", "component": "ordinal"},
 "vocab":      {"pos": "https://universaldependencies.org/u/pos/",
                "feats": "https://universaldependencies.org/u/feat/"},
 "declares":   {"entry": {"props": ["lemma", "pos", "lang"], "units": ["form", "component"],
                          "links": ["derived-from"]},
                "form":  {"props": ["form", "Case", "Number", "…"], "units": ["component"]}}}
```

- `resource.id` is unique across everything we serve and stable across
  re-imports. Required. It is a code for the store and for administrators,
  never shown to visitors: they see the resource's name (§2.1).
- `source` is what the file was converted from (a handle, URL or path; for
  the conversion record, not shown). `langs` holds BCP 47 codes.
- `conversion` records which reader and mapping produced the file, so a
  re-import can be compared with the previous one.
- `ids` documents the id recipe per kind (§6).
- `vocab` gives the vocabulary URI per property. It becomes LexFCS `vocabRef`.
- `declares` lists, per kind, the properties, text types, unit kinds and link
  types that actually occur. It is the discovery data (the per-resource field
  list, LexFCS `AvailableLexFields`), and a validator checks entries against
  it.

### 2.1 Describing the resource

The header says what the resource says about itself, for people: what a
dictionary list and an entry page show. Only what the source states (or the
people responsible for it add): no remarks of ours about quality, checks,
licences we have not confirmed, or local status. Those go in the
conversion report. An unknown value is left out, never filled with a note.

| field | what |
|---|---|
| `short_name` | the name the pages use (lists, selectors, the line under an entry); else the title |
| `title` | the full title as the source gives it; may carry `<i>` / `<b>` (titles of works) |
| `authors`, `editors` | lists of names, as the source writes them |
| `year` | the date of the original, as text (`1875 (circa)`, `1871-72`) |
| `published`, `place`, `publisher`, `edition`, `version` | the edition described |
| `region`, `region_code` | the area the dictionary covers (text; ISO 3166 code) |
| `project` | the project the resource belongs to |
| `contributors` | `[{"role": "transcription", "name": …, "date": …}, …]` |
| `description`, `remarks` | the source's own description and editorial remarks |
| `licence` | only a licence that is actually known (name or URL) |
| `citation` | how to cite |
| `url`, `url_label` | where the resource lives (a handle or web page) and the link text; a `source` that is a web address serves as `url` |
| `entry_url`, `query_url` | where this resource can be looked at on its own site: link patterns the resource declares, so the tool knows nothing about any site. `entry_url` is an entry's page, with `{prop}` for any entry property (`{lemma}`, `{pos}`), `{id}`, and the resource's own properties (§2.2: `{glottocode}`, `{lang}`), the entry's first; a page whose address is made of two such values is `…/valuesets/{glottocode}-{pattern}` (a CLLD valueset is `<language id>-<parameter id>`); the entry page then links to it (under the `url` text). `query_url` is the same search on the resource's site, with `{q}` (the query as typed) and `{ql}` (its language: `lql`, `dcql`, …); the results page shows it as a link (text: `url_label`). Values are URL-encoded; a name with no value is empty; no pattern, no link |
| `parent`, `part` | a dictionary in several files (a collection: VALLEX 4.5 = verbs + nouns in light verb constructions; UniSegments 1.5 = 62 datasets): the collection's id, and this part's name within it |
| `collection` | the collection's own description, with the same fields (`id`, `short_name`, `title`, `authors`, …); repeated in each part's header, the first one counts |
| `show` | what is shown under each entry, in order: `name` and any field above (default: `name` only) |

Beside these, a resource can say what its headword is made of:

| field | meaning |
|---|---|
| `index` | how the headword list is filed instead of by first letter, for scripts with thousands of characters: `{"field": "x_radical", "order": "x_radical_no"}`. The browse page files each entry under its own value of `field` (the Kangxi radical, say), the groups in the numeric order of `order` (the value itself if that is a number, else the language's order), and within a group in the language's order. Without it a script with more than 80 letters gets no letter row. A string is the same as `{"field": …}` |
| `headword` | the entry props that make up the headword, in the order shown (default `["lemma"]`). VALLEX gives `["lemma", "refl"]`: the headword is "nadchnout se", while `lemma` stays "nadchnout" for searching. It is declared per resource, not per language: Czech valency lexicons list "brát se", a Dutch dictionary has "wassen", and a French one may give `["refl", "lemma"]` for "se laver". The list is always sorted by the lemma first, so "se laver" is filed under L |

A TEITOK project can override any of these per resource without rebuilding
the store, in its settings:
`<lexicons><item key="…" path="…"><resource id="…" short_name="…" show="name authors url"/></item></lexicons>`.
In the settings, `authors` are separated by `;`, `show` and `langs` by spaces.
The TEITOK pages also read a display file next to the store
(`STORE.db.display.json`, edited in the Settings tab): the same fields per
resource and per collection, plus display names of fields and fields not shown. It is not part
of the lexjsonl format.

### 2.2 Resource-level properties

`resource.props` holds properties that are true of **every entry** of the resource, stated once instead of on each entry. The typical case is a resource that is one language:

```json
"props": {"lang": "fin", "glottocode": "finn1318", "macroarea": "Eurasia",
          "family": "Uralic", "lineage": ["Uralic", "Finnic", "Coastal Finnic", "Neva", "North Finnic", "Nuclear Finnish"]}
```

- **Values:** strings, or lists of strings, as in entry `props`.
- **Searching:** a query on such a field selects the resources, then their entries (`family = Uralic`, `lineage = Finnic`, `lang is fin`).
- **Counting:** `; count by FIELD` is allowed for a field with one value per resource (`family`). It is refused for a list (`lineage`), because an entry would be counted once per value.
- **Name clashes:** an entry prop of the same name in another resource is searched as well.
- **First use:** the CLDF reader (`--resource-props`) on the Swadesh lists. Language, Glottocode and family moved from 486,000 entries to 2,443 headers, and the store went from 842 to 433 MB.

## 3. Entry

```json
{"type": "entry", "id": "light#NOUN", "hom": 1,
 "props": {"lemma": "light", "pos": "NOUN", "lang": "en", "pron": "laɪt"},
 "texts": [],
 "units": [ … ],
 "links": [{"type": "subentry", "target": "light bulb#NOUN"}],
 "native": "<ar>…</ar>",
 "notes": ["…"]}
```

| key | required | meaning |
|---|---|---|
| `id` | yes | local id, unique in the file (§6) |
| `props` | yes, with `lemma` | properties (§5). `lemma` is the headword: a string, or a list of variants with the citation form first |
| `hom` | no | homograph number, when the source distinguishes homographs |
| `texts` | no | running text on the entry (§5.2) |
| `units` | no | senses, forms, components, examples, translations, etymologies (§4) |
| `links` | no | typed links to other entries, units or concepts (§7) |
| `native` | no, recommended | the source record verbatim: the XML element, or the TSV rows joined by `\n` |
| `notes` | no | conversion notes for this entry (duplicates dropped, oddities found). Used for reports to the maintainers, never shown as content |
| `status`, `source` | no | as on units (§4) |

**Print structure is already normalised** (README §3): nested articles are
separate entries linked by `main-entry`/`subentry`, the headword tilde is
expanded, homograph groups are split, and pure cross-references are `see`
links.

## 4. Units

Every unit has the same shape:

```json
{"kind": "sense", "id": "light#NOUN/s1", "n": "1",
 "props": {…}, "texts": [ … ], "units": [ … ], "links": [ … ],
 "span": [0, 1, 2, 3], "status": "reviewed",
 "source": {"source": "…", "sourceRef": "…", "date": "1992"}}
```

`kind` and `id` are required. `n` is the display number from the source
("2b"). Array order is the source order and carries meaning for senses
(display) and components (morph order).

| kind | what | may contain |
|---|---|---|
| `sense` | a meaning or lexical unit; a valency frame is a sense | `sense` (subsense), `form`, `example`, `translation`, `slot` |
| `form` | an inflected or variant form, with its features and pronunciation; under a sense, a form that belongs to that sense only (a multiword or complex form, a realisation) | `component` |
| `component` | an **ordered** part of the headword or of a form: a morph, or a word of an MWE. `span` holds character offsets into the parent's string (may be discontinuous) | (none) |
| `example` | a usage example or citation; its text is in `texts` with type `text` | `translation` |
| `translation` | either an equivalent word (`props.lemma`, `props.lang`) or the translation of an example (`texts` with type `text`) | (none) |
| `etymology` | etymology text plus `links` to etyma (with `props.lang`) | (none) |
| `slot` | an argument slot of a frame: `functor`, `oblig`, `forms` | (none) |

Entries may contain `sense`, `form`, `component`, `example`, `translation`
and `etymology`. Containment is checked by the schema.

**Forms in a sense** (since 2026-12-04): a form that the source ties to one
sense stays in that sense, instead of being moved up to the entry. Sources
do this in practice: CzeDLex lists the complex forms of a connective per
usage ("a také" under *a* = conjunction). `sense[ form[ … ] ]` finds them;
`form[ … ]` alone finds forms anywhere in the entry. A form's gloss or
translation is a `gloss` text on the form (a form holds only components).

**Optional on any unit:**

- `status`: `automatic` | `reviewed` | `approved`.
- `source`: citation provenance, as LexFCS `source` / `sourceRef` / `date`,
  with the date in EDTF.

## 5. Properties and texts

### 5.1 `props`

- A flat object. A value is a string, a number, a boolean, or a list of strings
  (several values, no order implied).
- **Canonical names:**
  - LexFCS field names: `lemma`, `pos`, `pron` (= LexFCS `phonetic`),
    `transcription`, `frequency`, `sentiment`, `lang`;
  - UD feature names, spelled as in UD: `Case`, `Number`, `Gender`,
    `Animacy`, `Aspect`, `Tense`, `Mood`, `Degree`, … (queries match field
    names case-insensitively, so LexCQL `case is Gen` finds `Case`);
  - lexicon-specific names: `form` (on form units), `morph`, `morpheme`,
    `position`, `function` (components), `usage` (labels), `functor`,
    `oblig`, `forms` (slots).
- **Values from standard vocabularies** where one exists: UD `pos` and
  features, IPA in `pron`, BCP 47 in `lang`, FGD functors in `functor`.
  Component `position` is one of `prefix` `root` `stem` `suffix` `interfix`
  `infix` `ending` `clitic`; `function` is `derivational` or `inflectional`.
  When a value is not known, the property is left out. It is never guessed.
- **Source values are kept** under `x_<name>`. This covers both the original
  of a mapped value (`x_feats: "ACC;PL;MASC;ANIM"`) and source-only
  properties (`x_annot_name`). Queries can use `x_` names; discovery lists
  them separately. A source value identical to its canonical value is not
  repeated (`position: stem` needs no `x_type: stem`).

### 5.2 `texts`

Running text that is searched as text (tokenised, folded), not as a value:

```json
{"type": "definition", "value": "předávat někomu znalosti", "lang": "cs",
 "refs": [{"start": 9, "end": 15, "target": "někdo#PRON"}]}
```

- `type` is one of `definition`, `gloss`, `text` (the body of an example,
  translation or etymology) or `note`.
- `lang` is required when it differs from the entry's `props.lang`.
- `refs` keeps inline cross-references (XDXF `kref`, TEI `ref`) as character
  offsets plus a link target. They stay links, not plain text.

### 5.3 Inheritance

A unit inherits the properties of its ancestors that it does not set itself.
Typical cases: `lang`, `pos`, and `usage` labels on a sense group. The file
does **not** copy inherited values down. The index resolves them, so a
property is stated once, where the source states it.

## 6. Ids

- **Source ids first.** If the source has ids (VALLEX, DeriNet, wordnets),
  they are used as they are.
- **Otherwise content keys,** so an id survives a re-import of a new release:
  - entries: `lemma#UPOS`, plus `#<hom>` when needed;
  - forms: `<entry>/f:<form>|<UD feats>`.
- **Ordinals only where there is no content key:** senses (`/s1`, `/s1.2`),
  examples (`/x1`), components (`/c1`).
- The recipe per kind is stated in the header (`ids`).
- **Uniqueness:** an id is unique within its file. Across resources, a
  reference is `{"resource": "<resource id>", "id": "<local id>"}`.

## 7. Links

```json
{"type": "derived-from", "target": "učit#VERB", "label": "učit"}
{"type": "translation-of", "target": {"resource": "pdt-vallex-4.5", "id": "v-w7316f1"}}
{"type": "derived-from", "target": null, "label": "Bangkok", "unresolved": true}
```

- **Link types** (open list, declared in the header):
  - lexical relations: `derived-from`, `synonym`, `antonym`, `hypernym`,
    `hyponym`, `meronym`, `holonym`, `related`;
  - links from normalisation: `see`, `main-entry`, `subentry`;
  - membership: `concept`;
  - cross-lingual: `translation-of`;
  - etymology: `etymon`.
- **Targets** are a local id, a cross-resource reference, or a URI.
- **Unresolvable targets** (the parent lemma is not in the resource) keep
  `label` and set `unresolved: true`. The link is never dropped.
- **Ambiguous targets** (a lemma with no POS that matches several entries)
  give one link per candidate, each with `ambiguous: true`.
- **Only the stated direction is stored.** Reverse links (`subentry` for
  `main-entry`, derivation children) come from the index, except where the
  source states both directions.

## 8. Concepts

```json
{"type": "concept", "id": "syn-00123", "props": {"x_pos": "n"},
 "texts": [{"type": "definition", "value": "…", "lang": "en"}],
 "links": [{"type": "hypernym", "target": "syn-00042"}]}
```

A concept is a wordnet synset, a SynSemClass class or a thesaurus concept.
Senses join one with a link `{"type": "concept", "target": "syn-00123"}`.
Relations between synsets sit on the concept; relations between senses sit on
the sense.

## 9. What the format deliberately does not do

- **No layout or typography.** That stays in `native` for the full view.
- **No inferred values:**
  - no POS from position;
  - no morph type from position;
  - no relation type from nesting.
- **No fixes to the source data.** Oddities go into `notes` and on to the
  maintainers.
- **No copies of inherited values** (§5.3).
