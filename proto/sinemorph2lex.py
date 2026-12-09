#!/usr/bin/env python3
"""Sinemorph (Neo4j graph of Chinese words and morphemes, exported as JSON) -> lexjsonl 0.1 (prototype reader).

Usage:
  sinemorph2lex.py DIR OUT.lex.jsonl [--resource sinemorph] [--report FILE.tsv]

DIR holds the five files exported from the Neo4j instance with Cypher (see MAPPINGS.md §15):
  words.json     one object per :word node (its properties)
  props.json     [{"props": {…}}, …] one per :morpheme node
  contains.json  contains_morph edges: source (word_id), target (morpheme_id), props {position, morpheme_type, is_bound}
  ambig.json     pos_ambiguity edges (source, target, props {pos, weight})
  rels1.json     the other six edge types: rel, source, target, source_form, target_form, props

Mapping (MAPPINGS.md §15):
- word and morpheme -> entry. Both kinds have ids of the form "<head>_<pinyin>" and 6,070 are the same string, so
  ids are `w:<word_id>` and `m:<morpheme_id>`; the 66 words without a word_id (abbreviations and their full forms)
  are `w:<headword>`. `entry_type` = word | morpheme.
- headword / morph -> `lemma` (a list with the simplified form, headword_simp / morph_simp, where it differs);
  pinyin -> `transcription` (a list for "di1 / di2 / di4"); `lang` zh; main_pos -> `pos` where it is UD;
  is_ambiguous -> `ambiguous`. The placeholder #AMBIGUOUS (pinyin, main_pos) is not a value and is left out; such an
  entry is an umbrella over its readings (the word-/pos-/morph-ambiguity links).
- the other node properties -> `x_<name>` (freq_ppm, pos_weight, pos_distrib, is_bound, bound_type, …).
- contains_morph -> component units of the word, in `position` order, each with a `morpheme` link to the morpheme
  entry. morpheme_type -> `position` (root, bound_root -> root, prefix, infix, suffix); bound_root stays in
  `x_morpheme_type`. combines_into (morpheme -> the longer morpheme it forms) is read the other way round: the target
  morpheme gets the source morphemes as components, in its `position` order.
- derived_from, compound_of, abbreviation_of, word_ambiguity, pos_ambiguity, morph_ambiguity -> links of that
  name (hyphenated) from the source entry. The relation's own properties go on the source entry as `x_<name>`
  (one derived_from / compound_of per word in this data). `compound` and `base` repeat the two headwords and are
  not kept. pos_ambiguity's pos and weight repeat the target word's main_pos and pos_weight and are not kept.
- the source record -> `native` (the node's properties as JSON).
"""
import json
import os
import sys
from collections import Counter, defaultdict

UD = {"NOUN", "ADJ", "ADV", "VERB", "NUM", "PRON", "ADP", "PROPN", "DET", "CCONJ", "SCONJ", "PART", "INTJ", "X",
      "AUX", "PUNCT", "SYM"}
PLACEHOLDER = "#AMBIGUOUS"
REL_TYPES = {"derived_from": "derived-from", "compound_of": "compound-of", "abbreviation_of": "abbreviation-of",
             "word_ambiguity": "word-ambiguity", "pos_ambiguity": "pos-ambiguity",
             "morph_ambiguity": "morph-ambiguity"}
SKIP_REL_PROPS = {"compound", "base"}                    # repeat the two headwords
REL_PROP_NAMES = {"morpheme_type": "x_attached_morpheme_type", "source": "x_abbr_source"}
POSITION = {"root": "root", "bound_root": "root", "prefix": "prefix", "infix": "infix", "suffix": "suffix"}


def load(d, name):
    with open(os.path.join(d, name), encoding="utf-8") as f:
        return json.load(f)


def pinyin_value(p):
    if p is None or p == PLACEHOLDER:
        return None
    parts = [x.strip() for x in p.split(" / ")]
    return parts if len(parts) > 1 else p


def lemma_value(form, simp):
    return [form, simp] if simp and simp != form else form


def convert(d, out, resource="sinemorph", report=None):
    report = report if report is not None else Counter()
    words, morphs = load(d, "words.json"), [r["props"] for r in load(d, "props.json")]
    contains, ambig, rels = load(d, "contains.json"), load(d, "ambig.json"), load(d, "rels1.json")

    # ids
    wid, by_head = {}, {}
    for w in words:
        k = w["word_id"] if "word_id" in w else None
        eid = f"w:{k}" if k else f"w:{w['headword']}"
        if k:
            wid[k] = eid
        else:
            by_head[w["headword"]] = eid
            report["words without word_id (id = headword)"] += 1
        w["_eid"] = eid
    mid = {m["morpheme_id"]: f"m:{m['morpheme_id']}" for m in morphs}
    morph_form = {m["morpheme_id"]: m["morph"] for m in morphs}
    word_form = {w["_eid"]: w["headword"] for w in words}

    def ref(key, form, kind):
        """edge endpoint -> entry id (by key; else by headword among the words without a word_id)"""
        table = wid if kind == "w" else mid
        if key is not None and key in table:
            return table[key]
        if kind == "w" and key is None and form in by_head:
            return by_head[form]
        return None

    comps = defaultdict(list)       # entry id -> [(position, order, component unit props, link)]
    links = defaultdict(list)       # entry id -> [link]
    relprops = defaultdict(dict)    # entry id -> relation props
    n = 0
    for r in contains:
        w, m = wid.get(r["source"]), mid.get(r["target"])
        if not w or not m:
            report["contains_morph: endpoint not found"] += 1
            continue
        p = r["props"]
        cp = {"morph": morph_form[r["target"]]}
        mt = p.get("morpheme_type")
        if mt in POSITION:
            cp["position"] = POSITION[mt]
        if mt and mt != cp.get("position"):
            cp["x_morpheme_type"] = mt
        if "is_bound" in p:
            cp["x_is_bound"] = p["is_bound"]
        comps[w].append((p.get("position", 0), n, cp, {"type": "morpheme", "target": m, "label": cp["morph"]}))
        n += 1
    for r in rels:
        if r["rel"] != "combines_into":
            continue
        t, s = mid.get(r["target"]), r["source"]
        if not t or s not in mid:
            report["combines_into: endpoint not found"] += 1
            continue
        cp = {"morph": morph_form[s]}
        comps[t].append((r["props"].get("position", 0), n, cp, {"type": "morpheme", "target": mid[s], "label": cp["morph"]}))
        n += 1
    for r in rels + ambig:
        typ = REL_TYPES.get(r["rel"])
        if not typ:
            continue
        kind = "m" if typ == "morph-ambiguity" else "w"
        s, t = ref(r["source"], r["source_form"], kind), ref(r["target"], r["target_form"], kind)
        if not s:
            report[f"{typ}: source not found"] += 1
            continue
        if t:
            links[s].append({"type": typ, "target": t, "label": r["target_form"]})
        else:
            links[s].append({"type": typ, "target": None, "label": r["target_form"], "unresolved": True})
            report[f"{typ}: target not in the data (unresolved)"] += 1
        for k, v in (r["props"] or {}).items():
            if r["rel"] == "pos_ambiguity" or k in SKIP_REL_PROPS:
                continue
            relprops[s][REL_PROP_NAMES.get(k, f"x_{k}")] = v

    decl = defaultdict(lambda: defaultdict(set))
    ids_seen = set()

    def entry(eid, etype, props, native, form):
        if eid in ids_seen:
            report["duplicate entry id"] += 1
        ids_seen.add(eid)
        props = dict(props, **relprops.get(eid, {}))
        e = {"type": "entry", "id": eid, "props": props, "native": json.dumps(native, ensure_ascii=False)}
        cs = sorted(comps.get(eid, []), key=lambda c: (c[0], c[1]))
        if cs:
            e["units"] = [{"kind": "component", "id": f"{eid}/c{i + 1}", "props": c[2], "links": [c[3]]}
                          for i, c in enumerate(cs)]
            decl["entry"]["units"].add("component")
            for c in cs:
                decl["component"]["props"].update(c[2])
            decl["component"]["links"].add("morpheme")
        if links.get(eid):
            e["links"] = links[eid]
            decl["entry"]["links"].update(x["type"] for x in links[eid])
        decl["entry"]["props"].update(props)
        report[f"entries: {etype}"] += 1
        return e

    with open(out + ".part", "w", encoding="utf-8") as f:
        for w in words:
            src = {k: v for k, v in w.items() if k != "_eid"}
            props = {"lemma": lemma_value(w["headword"], w.get("headword_simp")), "lang": "zh", "entry_type": "word"}
            py = pinyin_value(w.get("pinyin"))
            if py:
                props["transcription"] = py
            elif "pinyin" in w:
                report["pinyin placeholder left out"] += 1
            pos = w.get("main_pos")
            if pos in UD:
                props["pos"] = pos
            elif pos == PLACEHOLDER:
                report["main_pos placeholder left out"] += 1
            if "is_ambiguous" in w:
                props["ambiguous"] = w["is_ambiguous"]
            for k, v in w.items():
                if k in ("headword", "headword_simp", "pinyin", "main_pos", "is_ambiguous", "word_id", "_eid"):
                    continue
                props[f"x_{k}"] = v
            f.write(json.dumps(entry(w["_eid"], "word", props, src, w["headword"]), ensure_ascii=False) + "\n")
        for m in morphs:
            props = {"lemma": lemma_value(m["morph"], m.get("morph_simp")), "lang": "zh", "entry_type": "morpheme"}
            py = pinyin_value(m.get("pinyin"))
            if py:
                props["transcription"] = py
            if "is_ambiguous" in m:
                props["ambiguous"] = m["is_ambiguous"]
            for k, v in m.items():
                if k in ("morph", "morph_simp", "pinyin", "is_ambiguous", "morpheme_id"):
                    continue
                props[f"x_{k}"] = v
            f.write(json.dumps(entry(mid[m["morpheme_id"]], "morpheme", props, m, m["morph"]), ensure_ascii=False) + "\n")

    header = {"type": "header", "format": "lexjsonl", "version": "0.1",
              "resource": {"id": resource, "short_name": "Sinemorph", "title": "Sinemorph", "langs": ["zh"]},
              "conversion": {"reader": "sinemorph2lex.py", "mapping": "sinemorph", "mapping_version": "0.1"},
              "ids": {"entry": "w:<word_id> | w:<headword> (no word_id) | m:<morpheme_id>", "component": "<entry>/c<n>"},
              "vocab": {"pos": "https://universaldependencies.org/u/pos/"},
              "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in decl.items()}}
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(header, ensure_ascii=False) + "\n")
        with open(out + ".part", encoding="utf-8") as t:
            for line in t:
                f.write(line)
    os.unlink(out + ".part")
    return report


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, dflt=None: argv[argv.index(k) + 1] if k in argv else dflt   # noqa: E731
    report = convert(argv[0], argv[1], opt("--resource", "sinemorph"))
    if opt("--report"):
        with open(opt("--report"), "w") as f:
            for k, v in sorted(report.items()):
                f.write(f"{k}\t{v}\n")
    for k, v in sorted(report.items()):
        print(f"{v:8}  {k}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
