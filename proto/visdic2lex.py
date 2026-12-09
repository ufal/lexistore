#!/usr/bin/env python3
"""VisDic / DEBVisDic wordnet XML -> lexjsonl 0.1 (prototype reader).

Usage:
  visdic2lex.py WORDNET.xml OUT.lex.jsonl --resource ID [--lang cs] [--title T] [--short-name S]
                [--licence L] [--url U] [--report FILE.tsv]

The input is a VisDic export: a sequence of <SYNSET> elements (with or without a root element), in the
encoding the XML declaration names (often ISO-8859-2). Written for the Czech WordNet family
(EuroWordNet-style tags); other VisDic wordnets use the same tags.

Mapping (MAPPINGS.md §8, the full list there):
- SYNSET -> concept, id = <ID> (00004022-v). POS -> `pos` (n NOUN, v VERB, a ADJ, b ADV), source value `x_pos`.
  POS e (the annotation's pseudo-synsets EXCEPTION-n, none) and other unknown values: `x_pos` only.
  DEF -> definition, USAGE -> text (example body), SNOTE / NOTE -> note, BASE -> `x_base` (base concept),
  STAMP -> `x_stamp` (list), the synset's literals -> `x_literals` (so a concept is findable on its own).
- ILR -> link typed by <TYPE>: hypernym, hyponym, near_antonym -> antonym, holo_member, holo_part, mero_part
  (GWA names); other types are kept as they are (counted in the report). INVOLVED_*, SUBEVENT, EQ_* -> links
  with the tag in lower case. Targets not in the file stay links, `unresolved: true`.
- LITERAL -> sense of the entry `lemma#UPOS` (pos from the synset), id `<entry>/<SENSE>`, `x_sense` = the
  sense number, `concept` link to the synset. Literals of pseudo-synsets (POS e) make no entries.
  A literal whose synset POS has no UD value gets an entry without pos (id = lemma).
- The synset's XML is kept in the concept's `native`.
No repairs: duplicates of an entry/sense id are counted and get ~2, ~3.
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

POS = {"n": "NOUN", "v": "VERB", "a": "ADJ", "b": "ADV"}
REL = {"near_antonym": "antonym"}
KNOWN_REL = {"hypernym", "hyponym", "antonym", "holo_member", "holo_part", "mero_part", "mero_member"}


def clean(s):
    return re.sub(r"\s+", " ", s or "").strip()


def read(path):
    raw = open(path, "rb").read()
    m = re.match(rb'<\?xml[^>]*encoding="([^"]+)"', raw)
    enc = m.group(1).decode() if m else "utf-8"
    txt = raw.decode(enc)
    txt = re.sub(r"^<\?xml[^>]*\?>", "", txt.lstrip("﻿")).strip()
    natives = re.findall(r"<SYNSET>.*?</SYNSET>", txt, re.S)
    if not txt.startswith("<SYNSET>"):   # has a root element of its own
        natives = re.findall(r"<SYNSET>.*?</SYNSET>", txt, re.S)
        root = ET.fromstring(txt)
        return list(root.iter("SYNSET")), natives, enc
    return [ET.fromstring(n) for n in natives], natives, enc


def own_text(el):
    """text of an element without its children's text (<LITERAL>x<SENSE>1</SENSE></LITERAL>)"""
    return clean(el.text)


def main(argv):
    if len(argv) < 2 or "--resource" not in argv:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0], argv[1]
    rid, lang = opt("--resource"), opt("--lang", "cs")
    report = Counter()
    synsets, natives, enc = read(src)
    ids = {s.findtext("ID") for s in synsets}
    concepts, entries, odd = [], {}, defaultdict(list)
    decl = defaultdict(lambda: defaultdict(set))

    for s, native in zip(synsets, natives):
        sid = clean(s.findtext("ID"))
        xpos = clean(s.findtext("POS"))
        props = {}
        if xpos in POS:
            props["pos"] = POS[xpos]
        if xpos:
            props["x_pos"] = xpos
        else:
            report["synsets without POS"] += 1
        if xpos and xpos not in POS:
            report[f"synsets with POS {xpos} (no UD pos)"] += 1
            odd[f"POS {xpos}"].append(sid)
        if sid[-2:-1] == "-" and xpos in POS and sid[-1] != xpos:
            report["synsets whose id suffix differs from POS"] += 1
            odd["id suffix ≠ POS"].append(sid)
        if s.find("BASE") is not None:
            props["x_base"] = True
        stamps = [clean(x.text) for x in s.findall("STAMP") if clean(x.text)]
        if stamps:
            props["x_stamp"] = stamps
        lits = [(own_text(l), clean(l.findtext("SENSE"))) for l in s.iter("LITERAL")]
        if lits:
            props["x_literals"] = [l for l, _ in lits if l]
        texts = [{"type": "definition", "value": clean(x.text), "lang": lang} for x in s.findall("DEF") if clean(x.text)]
        texts += [{"type": "text", "value": clean(x.text), "lang": lang} for x in s.findall("USAGE") if clean(x.text)]
        texts += [{"type": "note", "value": clean(x.text), "lang": lang}
                  for x in list(s.findall("SNOTE")) + list(s.findall("NOTE")) if clean(x.text)]
        links = []
        for child in s:
            if child.tag == "ILR":
                tgt, typ = clean(child.text), clean(child.findtext("TYPE"))
                typ = REL.get(typ, typ) or "related"
                if typ not in KNOWN_REL:
                    report[f"relation type {typ} (kept as is)"] += 1
            elif child.tag.startswith(("INVOLVED_", "EQ_")) or child.tag == "SUBEVENT":
                tgt, typ = clean(child.text), child.tag.lower()
            else:
                continue
            ln = {"type": typ, "target": tgt}
            if tgt not in ids:
                ln = {"type": typ, "target": None, "label": tgt, "unresolved": True}
                report[f"unresolved {typ} targets"] += 1
            links.append(ln)
            report[f"links: {typ}"] += 1
        c = {"type": "concept", "id": sid, "props": props}
        if texts:
            c["texts"] = texts
        if links:
            c["links"] = links
        c["native"] = native
        concepts.append(c)
        decl["concept"]["props"].update(props)
        decl["concept"]["texts"].update(t["type"] for t in texts)
        decl["concept"]["links"].update(l["type"] for l in links)
        report["synsets"] += 1
        if xpos == "e":
            report["literals of pseudo-synsets (no entries)"] += len(lits)
            continue

        for lemma, sense in lits:
            if not lemma:
                report["literals without text (left out)"] += 1
                continue
            pos = POS.get(xpos)
            eid = f"{lemma}#{pos}" if pos else lemma
            e = entries.setdefault(eid, {"type": "entry", "id": eid,
                                         "props": {"lemma": lemma, **({"pos": pos} if pos else {}), "lang": lang},
                                         "units": []})
            uid = f"{eid}/{sense or '?'}"
            have = {u["id"] for u in e["units"]}
            if uid in have:
                report["duplicate literal+sense numbers (~n)"] += 1
                odd["duplicate sense"].append(f"{uid} in {sid}")
                n = 2
                while f"{uid}~{n}" in have:
                    n += 1
                uid = f"{uid}~{n}"
            sp = {"x_sense": sense} if sense else {}
            e["units"].append({"kind": "sense", "id": uid, **({"props": sp} if sp else {}),
                               "links": [{"type": "concept", "target": sid}]})
            decl["sense"]["props"].update(sp)
            decl["sense"]["links"].add("concept")
            report["senses"] += 1
    for e in entries.values():
        decl["entry"]["props"].update(e["props"])
        decl["entry"]["units"].add("sense")
    report["entries"] = len(entries)

    title = opt("--title", rid)
    res = {"id": rid, "short_name": opt("--short-name", title), "title": title, "langs": [lang], "source": src.rsplit("/", 1)[-1]}
    for k in ("licence", "url"):
        if opt("--" + k):
            res[k] = opt("--" + k)
    h = {"type": "header", "format": "lexjsonl", "version": "0.1", "resource": res,
         "conversion": {"reader": "visdic2lex.py", "mapping": "visdic-default", "mapping_version": "0.1",
                        "source_encoding": enc},
         "ids": {"concept": "synset ID", "entry": "lemma#UPOS", "sense": "<entry>/<SENSE number>[~n]"},
         "vocab": {"pos": "https://universaldependencies.org/u/pos/",
                   "links": "Global WordNet Association relation names (EuroWordNet tags otherwise)"},
         "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in decl.items()}}
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(h, ensure_ascii=False) + "\n")
        for x in concepts + list(entries.values()):
            f.write(json.dumps(x, ensure_ascii=False) + "\n")

    rep = opt("--report")
    if rep:
        with open(rep, "w") as f:
            for k, v in sorted(report.items()):
                f.write(f"{k}\t{v}\n")
            for k, v in sorted(odd.items()):
                f.write(f"# {k}\t{' '.join(v[:50])}{' …' if len(v) > 50 else ''}\n")
    for k, v in sorted(report.items()):
        print(f"{v:8}  {k}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
