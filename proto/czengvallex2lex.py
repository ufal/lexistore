#!/usr/bin/env python3
"""CzEngVallex (Czech-English valency frame pairs) -> lexjsonl 0.1 (prototype reader).

Usage:
  czengvallex2lex.py CZENGVALLEX_DIR OUT.lex.jsonl [--resource czengvallex] [--cs-lexicon PDTVALLEX.xml]
                     [--en-lexicon ENGVALLEX.xml] [--id-map vallex.changes] [--cs-resource pdt-vallex-4.5]
                     [--en-resource engvallex-2.0] [--url http://hdl.handle.net/11234/1-1512] [--report FILE.tsv]

CZENGVALLEX_DIR holds frames_pairs.xml, vallex_cz.xml and vallex_en.xml (the PDT-Vallex and EngVallex copies
the pairs were made on). The pairs are linked to the current lexicons instead (--cs-resource, --en-resource):
English frame ids are kept by EngVallex 2.0; Czech frame ids are translated with PDT-Vallex 4.5's
vallex.changes (old id -> new id, or delete). Lemmas come from the current lexicons where the id is found
there (--cs-lexicon, --en-lexicon), else from the copies in the package.

Mapping (MAPPINGS.md §12):
- valency_word -> entry, id = its source id (vw1); `lemma` = the English verb, `lang` en, `pos` from the word.
- en_frame -> sense (id vw1f1): `engvallex` link to the EngVallex frame; its PropBank roleset name -> gloss.
- frame_pair -> subsense (id vw1f1p1): status -> `x_status` (joined, reviewed, added; deleted pairs are left out);
  translation unit with the Czech verb (`lemma`, `lang` cs); `pdtvallex` link to the PDT-Vallex frame
  (`x_cs_id` keeps the id in the pairs file; an id that vallex.changes deletes or does not know stays an
  unresolved link with that id as label).
- slot pair -> slot (id `<pair>/<en functor>[~n]`): `functor` = the English functor, `cs_functor` = the Czech
  one; "---" (no counterpart) is kept as it is.
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

POS = {"V": "VERB", "N": "NOUN", "A": "ADJ", "D": "ADV"}


def frames(path):
    """frame id -> (word lemma, word POS, frame element); word id -> (lemma, POS)"""
    fr, words = {}, {}
    if not path:
        return fr, words
    for w in ET.parse(path).getroot().iter("word"):
        words[w.get("id")] = (w.get("lemma"), w.get("POS"))
        for f in w.iter("frame"):
            fr[f.get("id")] = (w.get("lemma"), w.get("POS"), f)
    return fr, words


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0].rstrip("/"), argv[1]
    rid = opt("--resource", "czengvallex")
    cs_res, en_res = opt("--cs-resource", "pdt-vallex-4.5"), opt("--en-resource", "engvallex-2.0")
    url = opt("--url", "http://hdl.handle.net/11234/1-1512")
    report = Counter()
    decl = defaultdict(lambda: defaultdict(set))

    idmap = {}
    if opt("--id-map"):
        for line in open(opt("--id-map"), encoding="utf-8"):
            if line.startswith("#") or "\t" not in line:
                continue
            a, b = line.rstrip("\n").split("\t", 1)
            idmap[a] = b.strip()
    cs_new, _ = frames(opt("--cs-lexicon"))
    en_new, en_words = frames(opt("--en-lexicon"))
    cs_old, _ = frames(f"{src}/vallex_cz.xml")
    en_old, en_old_words = frames(f"{src}/vallex_en.xml")

    def unit(kind, uid, props=None, texts=None, units=None, links=None):
        u = {"kind": kind, "id": uid}
        for key, val, what in (("props", props, lambda v: v), ("texts", texts, lambda v: [t["type"] for t in v]),
                               ("units", units, lambda v: [x["kind"] for x in v]),
                               ("links", links, lambda v: [x["type"] for x in v])):
            if val:
                u[key] = val
                decl[kind][key].update(what(val))
        return u

    raw = open(f"{src}/frames_pairs.xml", encoding="utf-8").read()
    natives = {m.group(1): m.group(0) for m in re.finditer(r'<valency_word id="([^"]+)".*?</valency_word>', raw, re.S)}
    entries = []
    for vw in ET.fromstring(raw.encode("utf-8")).iter("valency_word"):
        wid = vw.get("vw_id")
        lemma, pos = en_words.get(wid) or en_old_words.get(wid) or (None, None)
        if not lemma:
            report["words not in either English lexicon (left out)"] += 1
            continue
        props = {"lemma": lemma.replace("_", " "), "lang": "en"}
        if "_" in lemma:
            props["x_lemma"] = lemma
        if pos in POS:
            props["pos"] = POS[pos]
        senses = []
        for ef in vw.findall("en_frame"):
            eid = ef.get("en_id")
            texts = []
            fr = (en_new.get(eid) or en_old.get(eid) or (None, None, None))[2]
            if fr is not None and (fr.get("roleset_name") or "").strip():
                texts.append({"type": "gloss", "value": fr.get("roleset_name").replace("_", " "), "lang": "en"})
            if eid not in en_new:
                report["English frames not in --en-lexicon"] += 1
            pairs = []
            for fp in ef.findall("frame_pair"):
                st = fp.get("status")
                if st == "deleted":
                    report["pairs with status deleted (left out)"] += 1
                    continue
                old = fp.get("cs_id")
                new = idmap.get(old, old if old in cs_new else None)
                pp = {"x_cs_id": old}
                if st:
                    pp["x_status"] = st
                if new and new != "delete":
                    link = {"type": "pdtvallex", "target": {"resource": cs_res, "id": new}}
                    cs_lemma = (cs_new.get(new) or cs_old.get(old) or (None,))[0]
                    report["pairs: Czech frame found"] += 1
                else:
                    link = {"type": "pdtvallex", "target": None, "label": old, "unresolved": True}
                    cs_lemma = (cs_old.get(old) or (None,))[0]
                    report[f"pairs: Czech frame {'deleted in PDT-Vallex 4.5' if new == 'delete' else 'not in PDT-Vallex 4.5'}"] += 1
                if cs_lemma:
                    link["label"] = cs_lemma
                sub = []
                if cs_lemma:
                    sub.append(unit("translation", f"{fp.get('id')}/t1", {"lemma": cs_lemma, "lang": "cs"}))
                seen = Counter()
                sl = fp.find("slots")
                for s in (sl if sl is not None else []):
                    fn = s.get("en_functor") or "?"
                    seen[fn] += 1
                    sub.append(unit("slot", f"{fp.get('id')}/{fn}" + (f"~{seen[fn]}" if seen[fn] > 1 else ""),
                                    {"functor": fn, "cs_functor": s.get("cs_functor") or "?"}))
                pairs.append(unit("sense", fp.get("id"), pp, None, sub, [link]))
                report["pairs"] += 1
            senses.append(unit("sense", ef.get("id"), None, texts, pairs,
                               [{"type": "engvallex", "target": {"resource": en_res, "id": eid}, "label": lemma}]))
        e = {"type": "entry", "id": vw.get("id"), "props": props, "units": senses}
        if vw.get("id") in natives:
            e["native"] = natives[vw.get("id")]
        decl["entry"]["props"].update(props)
        decl["entry"]["units"].add("sense")
        entries.append(e)
        report["words"] += 1

    res = {"id": rid, "short_name": "CzEngVallex", "title": "CzEngVallex", "langs": ["en", "cs"],
           "authors": ["Urešová, Zdeňka", "Fučíková, Eva", "Hajič, Jan", "Šindlerová, Jana"], "published": "2015-10-01",
           "licence": "CC BY-NC-SA 4.0", "source": url, "url": url,
           "description": "Czech-English valency frame pairs: English verb frames (EngVallex) paired with their Czech "
                          "translation equivalents (PDT-Vallex), with the correspondence of their arguments."}
    h = {"type": "header", "format": "lexjsonl", "version": "0.1", "resource": res,
         "conversion": {"reader": "czengvallex2lex.py", "mapping": "czengvallex-default", "mapping_version": "0.1",
                        "linked_to": {"cs": cs_res, "en": en_res}},
         "ids": {"entry": "source valency_word id", "sense": "source en_frame id; pairs: source frame_pair id",
                 "slot": "<pair>/<en functor>[~n]", "translation": "<pair>/t1"},
         "vocab": {"pos": "https://universaldependencies.org/u/pos/", "functor": "FGD functors (PDT/VALLEX)"},
         "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in decl.items()}}
    lk = sorted({t for v in decl.values() for t in v.get("links", ())})
    h["declares"].setdefault("entry", {})["links"] = lk
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(h, ensure_ascii=False) + "\n")
        for e in entries:
            f.write(json.dumps(e, ensure_ascii=False) + "\n")
    rep = opt("--report")
    if rep:
        with open(rep, "w") as f:
            for k, v in sorted(report.items()):
                f.write(f"{k}\t{v}\n")
    for k, v in sorted(report.items()):
        print(f"{v:8}  {k}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
