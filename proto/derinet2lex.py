#!/usr/bin/env python3
"""DeriNet 2.x format (DeriNet, Universal Derivations) -> lexjsonl 0.1 (prototype reader).

Usage:
  derinet2lex.py FILE.tsv[.gz] OUT.lex.jsonl [--resource derinet-2.3] [--version 2.3]
                 [--url http://hdl.handle.net/11234/1-5846] [--report FILE.tsv]
(DeriNet 2.3's own description is the default; uder2lex.py calls convert() for each UDer dataset.)

The DeriNet 2 format: one lexeme per line, trees (derivational families) separated by blank lines, ten columns:
ID (tree.node), LEMID (lemma#tag), LEMMA, POS, FEATS (k=v&k=v), SEGMENTATION (JSON list of morphs),
PARENT_ID, PARENT_RELATION (k=v&k=v), OTHER_RELATIONS, MISC (JSON).

Mapping (MAPPINGS.md §13):
- lexeme -> entry, id = LEMID (stable across releases; the tree.node id is not), `#2` … for repeated LEMIDs.
  `lemma`, `lang`; POS -> `pos` where it is UD, else `x_pos` (NeoCon, Affixoid: the fictitious roots of
  neoclassical compounds). FEATS as they are (Gender, Animacy, Aspect, …).
- PARENT_ID -> link to the parent lexeme: `variant-of` for Type=Variant, `derived-from` for every other type.
  Compounding: one `derived-from` link per source (Sources=…). The relation goes on the entry: Type ->
  `formation` (Derivation, Compounding, Conversion, Univerbisation, Variant), SemanticLabel -> `semantic_label`;
  any other key (Rule, Process, Prefix, Suffix in some UDer datasets) -> `x_<key>`.
- MISC other_parents ("id&Rule=…|id…": further bases the source gives) -> `other-parent` links.
- SEGMENTATION -> component units in order: `morph`, `x_type` (R/D/I); R -> position root; I -> function
  inflectional, position ending; D -> function derivational, position prefix before the first root, suffix after
  the last, interfix between roots.
- MISC: corpus_stats.absolute_count -> `frequency`, its other keys (percentile, …) -> `x_<key>`; is_compound -> `compound`; unmotivated -> `unmotivated`;
  techlemma -> `x_techlemma` where it differs; Etymology (languages) -> an etymology unit with `lang`; anything
  else -> `x_<key>`.
- the row itself -> `native`.
"""
import gzip
import json
import os
import sys
import tempfile
from collections import Counter, defaultdict

UD = {"NOUN", "ADJ", "ADV", "VERB", "NUM", "PRON", "ADP", "PROPN", "DET", "CCONJ", "SCONJ", "PART", "INTJ", "X",
      "AUX", "PUNCT", "SYM"}
BCP47 = {"ces": "cs", "fra": "fr", "ell": "el", "lat": "la", "eng": "en", "deu": "de", "ita": "it", "spa": "es",
         "rus": "ru", "ara": "ar", "heb": "he", "pol": "pl", "nld": "nl", "jpn": "ja", "tur": "tr", "por": "pt",
         "hun": "hu", "slk": "sk", "chi": "zh", "zho": "zh", "san": "sa", "per": "fa", "fas": "fa", "swe": "sv"}
MISC_DONE = {"corpus_stats", "is_compound", "unmotivated", "techlemma", "Etymology", "other_parents"}

DERINET_2_3 = {
    "id": "derinet-2.3", "short_name": "DeriNet 2.3", "title": "DeriNet 2.3", "version": "2.3",
    "authors": ["Olbrich, Michal", "Brezinová, Viktória", "Dohnalová, Šárka", "John, Vojtěch", "Kyjánek, Lukáš",
                "Papáček, Aleš", "Svoboda, Emil", "Ševčíková, Magda", "Vidra, Jonáš", "Žabokrtský, Zdeněk"],
    "published": "2025-01-29", "langs": ["cs"], "licence": "CC BY-NC-SA 4.0",
    "publisher": "Charles University, Faculty of Mathematics and Physics, Institute of Formal and Applied Linguistics (ÚFAL)",
    "description": "A lexical network modelling derivational and compositional relations in Czech: the nodes are "
                   "Czech lexemes, the edges link derived words to their base word(s). Lexemes carry a "
                   "morphological segmentation, and derivations semantic labels where annotated."}


def kv(s):
    return dict(x.split("=", 1) for x in s.split("&") if "=" in x) if s else {}


def xval(v):
    if isinstance(v, (str, int, float, bool)):
        return v
    if isinstance(v, list) and all(isinstance(x, str) for x in v):
        return v
    return json.dumps(v, ensure_ascii=False)


def components(segs, base):
    roots = [i for i, s in enumerate(segs) if s.get("type") == "R"]
    out = []
    for i, s in enumerate(segs):
        t = s.get("type")
        p = {"morph": s.get("morph", "")}
        if t:
            p["x_type"] = t
        if t == "R":
            p["position"] = "root"
        elif t == "I":
            p["position"], p["function"] = "ending", "inflectional"
        elif t == "D":
            p["function"] = "derivational"
            if roots:
                p["position"] = "prefix" if i < roots[0] else "suffix" if i > roots[-1] else "interfix"
        out.append({"kind": "component", "id": f"{base}/c{i + 1}", "props": p})
    return out


def rows(src):
    with (gzip.open(src, "rt", encoding="utf-8") if src.endswith(".gz") else open(src, encoding="utf-8")) as f:
        for line in f:
            row = line.rstrip("\n")
            c = row.split("\t")
            if len(c) >= 10:
                yield row, c


def convert(src, out, res, lang, mapping="derinet-2", spell=None, raw_field=None):
    """one DeriNet-format file -> one lexjsonl file with header `res` (the resource description); returns the report.
    spell: optional function for a dataset's own lemma notation (la-WFL: a\\" -> ā); the lemma as written then goes
    into `raw_field` where it differs."""
    spell = spell or (lambda x: x)
    report = Counter()
    decl = defaultdict(lambda: defaultdict(set))

    # pass 1: node id -> entry id and lemma (links go by node id, entries by LEMID)
    eid_of, lemma_of, seen = {}, {}, Counter()
    for _, c in rows(src):
        seen[c[1]] += 1
        eid_of[c[0]] = c[1] if seen[c[1]] == 1 else f"{c[1]}#{seen[c[1]]}"
        lemma_of[c[0]] = spell(c[2])
    report["repeated LEMIDs (#2 …)"] = sum(1 for v in seen.values() if v > 1)

    def link(typ, nid):
        if nid in eid_of:
            return {"type": typ, "target": eid_of[nid], "label": lemma_of[nid]}
        report[f"{typ}: node not in the file (unresolved)"] += 1
        return {"type": typ, "target": None, "label": nid, "unresolved": True}

    tmp = tempfile.NamedTemporaryFile("w", encoding="utf-8", delete=False, dir=os.path.dirname(os.path.abspath(out)),
                                      suffix=".part")
    with tmp:
        for row, c in rows(src):
            nid, _, lemma, pos, feats, seg, parent, prel, other, misc = c[:10]
            eid = eid_of[nid]
            props = {"lemma": spell(lemma), "lang": lang}
            if raw_field and props["lemma"] != lemma:
                props[raw_field] = lemma
                report[f"lemma respelled ({raw_field})"] += 1
            if pos in UD:
                props["pos"] = pos
            elif pos:
                props["x_pos"] = pos
            props.update(kv(feats))
            rel = kv(prel)
            for k, v in rel.items():
                if k == "Type":
                    props["formation"] = v
                elif k == "SemanticLabel":
                    props["semantic_label"] = v
                elif k != "Sources":
                    props[f"x_{k.lower()}"] = v
            m = json.loads(misc) if misc.strip() else {}
            cs = m.get("corpus_stats") or {}
            if "absolute_count" in cs:
                props["frequency"] = cs["absolute_count"]
            for k, v in cs.items():     # percentile, relative_frequency, sparsity
                if k != "absolute_count":
                    props[f"x_{k}"] = v
            if m.get("is_compound"):
                props["compound"] = True
            if m.get("unmotivated"):
                props["unmotivated"] = True
            if m.get("techlemma") and m["techlemma"] != lemma:
                props["x_techlemma"] = m["techlemma"]
            for k, v in m.items():
                if k not in MISC_DONE:
                    props[f"x_{k}"] = xval(v)
            units = components(json.loads(seg), eid) if seg.strip() not in ("", "[]") else []
            if units:
                decl["entry"]["units"].add("component")
                for u in units:
                    decl["component"]["props"].update(u["props"])
            if m.get("Etymology"):
                langs = [BCP47.get(x, x) for x in m["Etymology"]]
                units.append({"kind": "etymology", "id": f"{eid}/e1", "props": {"lang": langs}})
                decl["entry"]["units"].add("etymology")
                decl["etymology"]["props"].add("lang")
            links = []
            if parent:
                typ = "variant-of" if rel.get("Type") == "Variant" else "derived-from"
                for s in [s for s in rel.get("Sources", "").split(",") if s] or [parent]:
                    links.append(link(typ, s))
            for op in str(m.get("other_parents") or "").split("|"):
                op = op.split("&")[0].strip()
                if op:
                    links.append(link("other-parent", op))
            if other.strip():
                report["OTHER_RELATIONS (not mapped)"] += 1
            e = {"type": "entry", "id": eid, "props": props, "native": row}
            if units:
                e["units"] = units
            if links:
                e["links"] = links
                decl["entry"]["links"].update(x["type"] for x in links)
            decl["entry"]["props"].update(props)
            tmp.write(json.dumps(e, ensure_ascii=False) + "\n")
            report["entries"] += 1

    h = {"type": "header", "format": "lexjsonl", "version": "0.1", "resource": res,
         "conversion": {"reader": "derinet2lex.py", "mapping": mapping, "mapping_version": "0.1"},
         "ids": {"entry": "LEMID (lemma#tag), #2 for a repeat", "component": "<entry>/c<n>",
                 "etymology": "<entry>/e1"},
         "vocab": {"pos": "https://universaldependencies.org/u/pos/"},
         "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in decl.items()}}
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(h, ensure_ascii=False) + "\n")
        with open(tmp.name, encoding="utf-8") as t:
            for line in t:
                f.write(line)
    os.unlink(tmp.name)
    return report


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    url = opt("--url", "http://hdl.handle.net/11234/1-5846")
    res = dict(DERINET_2_3, id=opt("--resource", "derinet-2.3"), source=url, url=url)
    v = opt("--version")
    if v:
        res.update(version=v, short_name=f"DeriNet {v}", title=f"DeriNet {v}")
    res["citation"] = (f"Michal Olbrich, Viktória Brezinová, Šárka Dohnalová, Vojtěch John, Lukáš Kyjánek, Aleš Papáček, "
                       f"Emil Svoboda, Magda Ševčíková, Jonáš Vidra, Zdeněk Žabokrtský: {res['title']}. Data/software, "
                       f"ÚFAL MFF UK, Prague, Czech Republic, {url}, 2025.")
    report = convert(argv[0], argv[1], res, "cs")
    rep = opt("--report")
    if rep:
        with open(rep, "w") as f:
            for k, n in sorted(report.items()):
                f.write(f"{k}\t{n}\n")
    for k, n in sorted(report.items()):
        print(f"{n:8}  {k}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
