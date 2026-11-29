# LQL, the lexicon query language (draft 0.1)

Status: draft, 2026-11-29. Implemented by `proto/lexq.py`.
`proto/test_examples.py` checks it against `examples/`.

LQL is the query language of these pages. It is a strict extension of
LexCQL (LexFCS 1.0, §4). The aim is the one CQL has: a handful of signs,
each with one meaning, which combine into queries nobody has to have
listed in advance.

- every LexCQL query is LQL and means what LexFCS says;
- brackets name one part of the entry, and the conditions inside them hold together on that part;
- what LQL adds beyond LexCQL is listed in §6.

A new need is met by combining those signs, or by one new sign with one
meaning. It is not met by a second spelling in which a sign already in
use means something else. §10 records an earlier proposal of that kind
and leaves it unused.

Where this document and LexFCS leave a choice to the endpoint, §3 states
what we choose.

## 1. Data it runs on

A store built from lexjsonl (`LEXJSONL-SPEC.md`). Each entry is a tree of
**units**: sense, form, component, example, translation, etymology, slot.
Units carry **properties** (`props`) and **texts**. Entries and units carry
**links** to other entries.

## 2. Grammar

```text
query     := expr [ ";" command ]
expr      := clause { ( AND | OR | NOT ) clause }        same precedence, left to right
clause    := "(" expr ")"
           | NOT part                                     no such part
           | part
           | search
part      := NAME "[" expr "]"                            NAME: a unit kind or alias (§4)
           | [ "^" ] LINK "[" expr "]"                    LINK: a link type (§5)
search    := term                                         = lemma = term
           | index relation { "/" modifier [ "=" value ] } term
relation  := "=" | "==" | "<>" | "is"
term      := word | "quoted string"
command   := count by FIELD | count by resource
```

- Keywords (`AND`, `OR`, `NOT`, `is`, `count by`), index names and modifiers
  are case-insensitive. Terms and modifier values are case-sensitive.
- A bracket always follows a part or link name. A bare `[` is a syntax
  error, so nothing looks like a CQP token.
- `NOT` between two clauses means "and not" (`light NOT bulb`). Before a part
  it means "no such part".
- Not supported: CQL's `PROX`, `sortBy`, and the relations `<` `>` `<=` `>=`.
  Each gives an error naming the unsupported feature.

## 3. Search clauses

### 3.1 Fields (indexes)

| index | searches |
|---|---|
| (none) | `lemma =`, as LexCQL specifies |
| `lemma` | the headword property; list values (variants) each count |
| `any` | every canonical property and every text (not `x_` fields) |
| `lang` | the `lang` property |
| `phonetic` | the `pron` property (LexFCS name kept as an alias) |
| `translation` | the lemma property and texts of `translation` units |
| `citation` | the texts of `example` units |
| `definition`, `gloss`, `text`, `note` | texts of that type |
| any property name in the store | that property: `pos`, `Case`, `segmentation`, `morph`, `functor`, `x_feats`, … |

- **Matching of names.** Index names match property names
  case-insensitively, so `case is Gen` finds `Case`. A `lex.` prefix (the
  context set) is accepted and ignored.
- **`segmentation`** is computed when the store is built. It is the morphs of
  a unit's components joined by `|` (`učit|el`), so the flat LexFCS field
  works.
- **Unknown names fail.** An unknown index is an error with suggestions
  (`colour` → "unknown field"; `Cse` → "did you mean case?"). It never
  quietly returns no hits.

### 3.2 Relations

| relation | meaning | our defaults |
|---|---|---|
| `=` | every word of the term occurs among the words of the value, in any order (LexFCS) | **case-insensitive, accents respected**; words are `\w+` runs, so `\|` in `segmentation` separates words |
| `==` | the whole value equals the term | **exact**: case and accents respected (LexFCS requires no normalisation) |
| `<>` | the field is present and its whole value differs from the term | exact |
| `is` | the value is this vocabulary item. A UD URI is reduced to its value (`…/u/pos/NOUN`, `…/feat/Case#Acc`), and a bare value means the UD default | case-insensitive |

On texts, `=` uses the full-text index; `==` and `<>` compare the whole text.
`is` on a text field is an error.

### 3.3 Modifiers

| modifier | effect |
|---|---|
| `/ignoreCase`, `/respectCase` | override the defaults above. `/respectCase` on `=` also requires the term to occur as written |
| `/ignoreAccents`, `/respectAccents` | `ignoreAccents` compares NFKD-folded values without combining marks (*ſ*→*s*, *ﬁ*→*fi*, *ß*→*ss*), and also ignores case |
| `/regexp` | the term is a regular expression, unanchored. With `=` it is tested per word, with `==` on the whole value. Python `re` syntax for now, where LexFCS says POSIX |
| `/lang=xx` | texts: their `lang`, or the entry's language when the text has none. Properties: the entry's `lang` |

**Masking without `/regexp`:** `*` matches any run of characters and `?`
exactly one. `\*`, `\?`, `\"` and `\\` are literals. Any other character
after a backslash is an error, as LexFCS requires.

## 4. Parts

```text
sense[ … ]  form[ … ]  component[ … ]  example[ … ]  translation[ … ]  etymology[ … ]  slot[ … ]
aliases:  morph = component   frame = sense   citation = example
```

1. **`kind[ q ]` holds when the current unit has a unit of that kind
   anywhere below it that satisfies `q`.** It searches descendants, not only
   children (XPath `.//sense[…]`). Dictionaries put senses, subsenses, sense
   groups and citations at different depths.
2. **Everything inside one bracket holds on the same unit.**
   `frame[ slot[ functor == ADDR ] AND slot[ functor == LOC ] ]` needs both
   slots in one frame. `sense[ A ] AND sense[ B ]` lets the senses differ.
3. **Inheritance.** Inside a bracket, a property condition matches the
   unit's own value, or a value on an enclosing unit (sense group, entry). So
   `sense[ pos is NOUN ]` holds whether `pos` is on the sense or on the
   entry. A `translation` does not inherit: it is a different word, and in
   particular it does not take the headword's `pos`. `translation` and
   `citation` are also part-specific fields.
   Inside a bracket they look *down* into the unit's own translations and
   examples. They do not look up.
4. **The top level is the entry, and it is flat.** Outside any bracket, a
   field matches anywhere in the entry, exactly as in flat LexFCS. So
   `Case is Loc AND Number is Sing` can be satisfied by two different forms.
   Use `form[ Case is Loc AND Number is Sing ]` for one form.
   `lemma` stays the headword, as in LexFCS. A translation stores its
   equivalent in a property of the same name; that value belongs to the
   `translation` index. `entry[ … ]` restricts some other field to the entry
   unit's own values. Part-specific fields (`translation`, `citation`) still
   look down inside `entry[ … ]`.
5. **The entry is a boundary.** Brackets never reach into another entry. Only
   links do (§5).
6. **`NOT kind[ q ]`** holds when no such unit exists below the current unit.

## 5. Links

- **`T[ q ]`** follows a link of type `T` (`derived-from`, `subentry`,
  `main-entry`, `see`, …) from the current unit or anything below it, to a
  target entry that satisfies `q`:
  - `derived-from[ lemma == učit ]` finds derivatives of *učit*;
  - `subentry[ lemma = bulb ]` finds *light*.
- **`^T[ q ]`** follows the link backwards. It holds when an entry satisfying
  `q` links to this one with type `T`: `^derived-from[ lemma == učitel ]`
  finds the base *učit*.
- **Which link names are valid:** the link types that occur in the store.
  Others are errors with suggestions.
- **Unresolved links** (target `null`) never match.
- **Not yet:** transitive closure (all ancestors in a derivation tree).

## 6. Additions to LexCQL, and what plain LexCQL is

| addition | LexCQL has it? |
|---|---|
| `kind[ … ]`, `T[ … ]`, `^T[ … ]` | no |
| `NOT kind[ … ]` | no (NOT was removed from LexCQL) |
| binary `NOT` | no (CQL has it, LexCQL removed it) |
| `; count by FIELD` / `; count by resource` | no |
| property names beyond the LexFCS field list (`Case`, `morph`, `functor`, `x_…`) | no |

- **The plain LexCQL subset** is a query with none of the additions above.
  It runs with flat semantics, so the same query can go to any LexFCS
  endpoint.
- **A LexFCS endpoint built on this store** accepts the plain subset. For
  anything else it returns diagnostic 10 ("query syntax error") or 48
  ("unsupported"), naming the construct.

## 7. Commands

`; count by FIELD` returns counts per value instead of entries. It uses the
entry's own value when the field occurs on entries (`pos`, `lang`), and
otherwise values anywhere in the entry (`Case`), counting each entry once per
value. `; count by resource` counts per dataset.

**Planned, not implemented:**

- `count(kind[ … ]) > n` (occurrence counts);
- `; show FIELD, …`;
- an order operator for components ("prefix directly before root");
- `child kind[ … ]` for strict children.

## 8. Examples

```text
učit                                                    lemma contains the word učit
lemma == "light bulb"                                   exact headword
segmentation = ost AND pos is NOUN                      flat LexFCS, works anywhere
morph[ position == suffix AND morph == ost ] AND pos is NOUN
form[ Case is Loc AND Number is Plur AND segmentation = ích ]
sense[ usage = figurative AND example[ citation = shed ] ]
sense[ pos is NOUN AND translation = žárovka ]          pos inherited from the entry
translation =/ignoreAccents svetlo                      finds světlo
pos is VERB AND frame[ slot[ functor == ADDR AND forms == 4 ] ]
pos is VERB AND NOT frame[ slot[ functor == LOC ] ]
derived-from[ pos is ADJ ] AND morph[ morph == ost ]
morph[ position == root AND morph == dik ] ; count by resource
```

## 9. Open points

- **Regular-expression dialect:** POSIX ERE (LexFCS) or Python/PCRE (what
  the prototype does). An endpoint has to state which.
- **`=` and `respectCase`.** Our default is case-insensitive. LexFCS leaves
  it undefined; we should state it in `explain`.
- **The default for `ignoreAccents`.** LexFCS recommends respecting accents,
  and we do. Historical dictionaries may want folding by default per
  resource.
- **Properties carry no language of their own** beyond the entry's `lang`
  (translation lemmas have `lang` as a property). `/lang=` on properties
  uses the entry language only.
- **Fields a resource lacks.** When a query uses a field that only some of
  the selected resources have, the answer should name the resources without
  it (a note, not an error). Not implemented yet.
- **Does `position == root` also find `stem`?** See MAPPINGS.md §2.3.
- **A CQL-style second syntax:** see §10.

## 10. A second, CQP-like spelling (not LQL)

Proposed 2026-11-25, and not adopted. LQL keeps LexCQL's signs (§1–§8).
The notes below sketch a different spelling, with CQP's `&` and a `=` that
is a regular expression. `lemma = "cat"` would then mean two things, so
this spelling is not LQL. It stays here as a record of the option.

**Direction (2026-11-26, leaning, not final).** There are two options:

- **A.** Keep our language a strict extension of LexCQL (this document so
  far).
- **B.** Make the CQL-style language our own, more powerful query language,
  and **translate** LexCQL into it, the way FCS-QL is translated into the
  CQP dialect of each corpus backend.

B is the likely choice. It is what we already do for corpora: FCS queries
are not valid CQL, and the endpoint translates them. The case is less clear
than for corpora because there is no commonly accepted lexicon query
language to align with. Under B, LexFCS becomes one client of the backend.
It accepts LexCQL with LexFCS semantics, translates it into the native
language, and produces the LexFCS XML output itself. Our pages send the
native language as typed.

**Consequence for the design: the native language must express every
LexCQL search exactly.** Otherwise the translation loses meaning. In
particular, it needs:

- a way to say LexCQL's `=`: a word inside the value, case-insensitive,
  for example a word-match operator or flags;
- `==`, `is`, `/ignoreAccents`, `/regexp` and `lang=`;
- the flat top level of LexCQL (§4.4), even if the native top level means
  the entry itself (decision 6).

The translator and its tests move from `lexq.py`'s parser to a separate
LexCQL front end, as with pando's CWB, Manatee and PML-TQ layers.

**The idea:**

- **`key = "val"` is a full-string regex match.** In practice most values
  contain no regex operators, so it works as plain string matching.
- **Regex is for the cases that need it.** `key = ".*val"` matches endings,
  `key = "val.*"` beginnings.
- **`[ ]` is a node, as in PML-TQ.** It always follows a unit kind:
  `sense [ … ]`, `form [ … ]`. It never stands for an entry or a token.
- **The outermost entry node is implicit.** We never search sequences of
  entries, so a query is the inside of `entry [ … ]`.

```text
pos = "NOUN" & morph [ position = "suffix" & morph = "ost" ]
form [ form = ".*ách" & Case = "Loc" ]
lemma = "učit.*" & sense [ slot [ functor = "ADDR" & Case = "Dat" ] ]
```

The examples use CQL's `&` `|` `!`; that choice is decision 2 below.

**Decisions to make:**

1. **Selecting the syntax.** `lemma = "cat"` is valid in both syntaxes with
   different meanings: a word inside the value in LexCQL, the whole value
   here. So the syntax cannot be detected from the query. Under B, the
   LexFCS endpoint always reads LexCQL and our pages always read the native
   language. A choice is needed only where one box accepts both.
2. **Connectives.** Within a node, there are three options:
   - CQL's `&` `|` `!`;
   - PML-TQ's `,` for *and*;
   - the LexCQL keywords `AND OR NOT`.
3. **Regex characters in ordinary values.** Lexicon values contain them far
   more often than corpus tokens do. Examples:
   - VALLEX slot forms (`na+6` does not match itself as a regex);
   - abbreviations (`n.`, `sth.`);
   - phrases (`(be) going to`);
   - affix lemmas (`-plný`).

   The options are:
   - escaping only;
   - a CWB-style `%l` literal flag;
   - different quotes for literal and regex;
   - a hint when a pattern with `+` or `(` finds nothing.
4. **Case and accents.** The options are CWB's `%c` and `%d` flags, with
   case- and accent-sensitive matching as the default, or a per-resource
   default (historical dictionaries).
5. **Texts** (definitions, examples, notes). A full-string regex on a whole
   definition is rarely useful. As in CQL, where a pattern matches one
   token, a text pattern could match one word of the text. The alternative
   is a separate operator for texts.
6. **What the top level means.** With an implicit entry node, the
   PML-TQ-consistent reading is that top-level conditions hold on the entry
   itself, plus inheritance. LexCQL+ instead lets a field at the top level
   match anywhere in the entry (§4.4). Choose one, or keep the flat top level
   only for LexCQL.
7. **Child or descendant.** PML-TQ nodes are children by default; our parts
   are descendants (§4.1). We would keep descendants, but that departs from
   PML-TQ users' expectations.
8. **Absent nodes.** The options are:
   - `! sense [ … ]`;
   - PML-TQ's `0x sense [ … ]`;
   - `NOT sense [ … ]`.
9. **Links.** The options are:
   - keep `derived-from [ … ]` and `^derived-from [ … ]` as in §5;
   - a PML-TQ-like arrow form.
10. **Commands.** Keep `; count by FIELD`, or follow PML-TQ's `>> … give`.

**Speed.** With full-string regex as the normal case, the compiler has to
turn common patterns into index lookups. These rewrites are internal and
return exactly the same results as the regex:
- a pattern without operators becomes an exact lookup on `norm`;
- `lit.*` becomes a range lookup on the same index;
- `.*lit` needs a reversed-value index. Endings are frequent in morphology,
  so this is worth adding for the short fields (`lemma`, `form`, `morph`),
  at roughly 1 GB on UniSeg.
- Anything else is a scan, narrowed first by a literal part of the pattern
  where there is one. Today a regex search over all values takes about 2 s
  on UniSeg (`work/bench.tsv`).

## Appendix: languages considered (2026-11-25)

| language | shape | why not as the user language |
|---|---|---|
| SPARQL | graph patterns over RDF | every query depends on each dataset's own labels; unusable for most users |
| PML-TQ | `entry [ pos="NOUN", morph [ … ], 0x sense [ … ] ]` | close; judged "better but not ideal". Child by default, PDT-specific conventions |
| Grew | `pattern { E [pos=NOUN]; E -[derived]-> P; … }` | good for graphs; long for simple nested conditions |
| KQL / Lucene | `pos:NOUN and morph:{ type:suffix }` | nested objects are right, but no trees, order or counts |
| XPath | `entry[pos='NOUN'][.//sense[…]]` | the shape we adopted; XML-bound and verbose; child by default |
| Cypher / GQL | `MATCH (e:Entry)-[:MORPH]->(m)` | a general database language; heavy for a search box |
| a CQL-looking "LexQL" | `[pos="NOUN"] morph[…]` | brackets look like CQP tokens but mean something else |
| JSONPath, jq, SQL/JSON path | `$..[?@.kind=='sense' && …]` | can express the nesting, but are unreadable, and have no LexCQL text semantics or inheritance; usable as execution layers |
