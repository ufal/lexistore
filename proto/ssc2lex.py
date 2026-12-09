#!/usr/bin/env python3
"""SynSemClass 5.x (main + per-language class-member XML) -> lexjsonl 0.1 (prototype reader).

Usage:
  ssc2lex.py SSCDIR OUTDIR [--id synsemclass-5.5] [--version 5.5] [--url http://hdl.handle.net/11234/1-5915]
             [--report FILE.tsv]

SSCDIR holds synsemclass_main.xml, synsemclass_hierarchy.xml and synsemclass_<lang>_cms.xml (ces, eng, deu, spa).
Writes OUTDIR/classes.lex.jsonl and OUTDIR/<lang>.lex.jsonl: one collection (`--id`), one part per file.

Mapping (MAPPINGS.md §7):
- classes resource (`<id>/classes`), concepts only:
  - veclass -> concept (source id vec00002). class_definition of the main file -> definition (en); the
    class_definition of each language file -> definition in that language (when not empty). commonroles ->
    `roles` (role short labels) and `role` links; hi_concept -> `hypernym` link to the hierarchy node.
    The class's language-file `lemma` attribute ("čekat (v41mtC)", the class's name in that language) -> gloss.
  - role (vecroleCognizer) -> concept with `x_kind: role`; shortlabel -> gloss, label -> definition.
  - hi_concept (hierarchy node) -> concept with `x_kind: hierarchy`; name -> gloss, definition -> definition;
    parent node -> `hypernym` link.
- language resources (`<id>/ces`, `/eng`, `/deu`, `/spa`):
  - one entry per lemma + POS (`lemma#UPOS`); POS V -> VERB, N -> NOUN.
  - classmember -> sense (source id vec00002-ces-cm00001). Only status yes and rather_yes: the others are
    members the annotators rejected or did not decide (counted in the report). rather_yes -> status
    `x_status: rather_yes`. `concept` link to the class. cmnote -> note, restrict -> `x_restrict`.
  - maparg argpair -> slot (id `<sense>/<arg>`): `x_arg` = the argument as the member's lexicon names it
    (ACT, A0, SA1, …), `functor` = the FGD functor where the lexicon uses them (vecargpdt…, vecargeng…),
    `role` = the role's short label, `role` link to the role concept; form/spec -> `x_form` / `x_spec`.
  - extlex links -> links typed by the lexicon (`pdtvallex`, `vallex`, `engvallex`, `fn`, `wn`, …), target a
    cross-resource reference: resource = the lexicon (PDT-Vallex -> pdt-vallex-4.5, VALLEX -> vallex-4.5/verbs,
    so a store holding those resolves them), id = the link's idref (else luid / synset id), label = what the
    link names (lemma, framename, luname). Lexicons marked no_mapping="1" are counted, not linked.
  - examples (corpus node references) -> `x_examples` on the sense ("pcedt:PCEDT-cz/pml/…#…").
  - the classmember's XML is kept in the entry's `native` (members of one entry joined by a newline).
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

POS = {"V": "VERB", "N": "NOUN"}
LANG = {"ces": "cs", "eng": "en", "deu": "de", "spa": "es"}
KEEP = ("yes", "rather_yes")
# lexicons whose argument names are FGD functors: the prefix of the argument id
FUNCTOR_ARGS = ("vecargpdt", "vecargeng")
# cross-resource ids for lexicons that have (or may have) a store of their own
RESOURCE = {"pdtvallex": "pdt-vallex-4.5", "vallex": "vallex-4.5/verbs", "engvallex": "engvallex",
            "czengvallex": "czengvallex", "nomvallex": "nomvallex"}


def clean(s):
    return re.sub(r"\s+", " ", s or "").strip()


class Out:
    """one lexjsonl resource: its lines and what it declares"""

    def __init__(self):
        self.lines = []
        self.decl = defaultdict(lambda: defaultdict(set))

    def unit(self, kind, uid, props=None, texts=None, units=None, links=None):
        u = {"kind": kind, "id": uid}
        for key, val, what in (("props", props, lambda v: v), ("texts", texts, lambda v: [t["type"] for t in v]),
                               ("units", units, lambda v: [x["kind"] for x in v]),
                               ("links", links, lambda v: [x["type"] for x in v])):
            if val:
                u[key] = val
                self.decl[kind][key].update(what(val))
        return u


def text(t, value, lang):
    return {"type": t, "value": value, "lang": lang}


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, outdir = argv[0].rstrip("/"), argv[1].rstrip("/")
    cid = opt("--id", "synsemclass-5.5")
    version = opt("--version", "5.5")
    url = opt("--url", "http://hdl.handle.net/11234/1-5915")
    classes_res = f"{cid}/classes"
    report = Counter()

    main_ = ET.parse(f"{src}/synsemclass_main.xml").getroot()
    hier = ET.parse(f"{src}/synsemclass_hierarchy.xml").getroot()
    langs = [l for l in ("ces", "eng", "deu", "spa")]
    cms = {l: ET.parse(f"{src}/synsemclass_{l}_cms.xml").getroot() for l in langs}
    raw = {l: open(f"{src}/synsemclass_{l}_cms.xml", encoding="utf-8").read() for l in langs}

    # --- classes resource: roles, hierarchy, classes
    co = Out()
    roles = {}
    for r in main_.iter("role"):
        rid = r.get("id")
        if not rid:
            continue
        short, label = clean(r.findtext("shortlabel")), clean(r.findtext("label"))
        roles[rid] = short
        tx = ([text("gloss", short, "en")] if short else []) + ([text("definition", label, "en")] if label else [])
        co.lines.append(dict(type="concept", id=rid, props={"x_kind": "role"}, **({"texts": tx} if tx else {})))
        report["roles"] += 1

    def walk(node, parent):
        nid = node.get("id")
        tx = []
        if clean(node.get("name")):
            tx.append(text("gloss", clean(node.get("name")), "en"))
        d = clean(node.findtext("definition"))
        if d:
            tx.append(text("definition", d, "en"))
        line = {"type": "concept", "id": nid, "props": {"x_kind": "hierarchy"}}
        if node.get("status"):
            line["props"]["x_status"] = node.get("status")
        if tx:
            line["texts"] = tx
        if parent:
            line["links"] = [{"type": "hypernym", "target": parent}]
        co.lines.append(line)
        report["hierarchy nodes"] += 1
        ch = node.find("children")
        for c in (ch if ch is not None else []):
            if c.tag == "hi_concept":
                walk(c, nid)
    for top in hier.find("body"):
        if top.tag == "hi_concept":
            walk(top, None)

    # per class, per language: its definition and name in that language
    langclass = {l: {c.get("id"): c for c in cms[l].iter("veclass")} for l in langs}
    for c in main_.iter("veclass"):
        vid = c.get("id")
        props = {"x_kind": "class"}
        if c.get("status"):
            props["x_status"] = c.get("status")
        if c.get("merged_with"):
            props["x_merged_with"] = c.get("merged_with")
        rl = [r.get("idref") for r in c.iter("role") if r.get("idref")]
        if rl:
            props["roles"] = [roles.get(r, r) for r in rl]
        tx = []
        d = clean(c.findtext("class_definition"))
        if d:
            tx.append(text("definition", d, "en"))
        for l in langs:
            lc = langclass[l].get(vid)
            if lc is None:
                continue
            name = clean(lc.get("lemma"))
            if name:
                tx.append(text("gloss", name, LANG[l]))
            ld = clean(lc.findtext("class_definition"))
            if ld and ld != d:
                tx.append(text("definition", ld, LANG[l]))
        links = [{"type": "role", "target": r} for r in rl]
        if c.get("hi_concept") not in (None, "", "0"):
            links.append({"type": "hypernym", "target": c.get("hi_concept")})
        line = {"type": "concept", "id": vid, "props": props}
        if tx:
            line["texts"] = tx
        if links:
            line["links"] = links
        co.lines.append(line)
        report["classes"] += 1

    # --- language resources
    outs = {}
    for l in langs:
        o = Out()
        natives = {m.group(1): m.group(0) for m in re.finditer(r'<classmember id="([^"]+)".*?</classmember>', raw[l], re.S)}
        entries = {}
        for c in cms[l].iter("veclass"):
            vid = c.get("id")
            for m in c.iter("classmember"):
                st = m.get("status")
                if st not in KEEP:
                    report[f"{l}: members with status {st} (left out)"] += 1
                    continue
                lemma, pos = clean(m.get("lemma")), POS.get(m.get("POS"), m.get("POS") or "")
                if not lemma:
                    report[f"{l}: members without a lemma (left out)"] += 1
                    continue
                eid = f"{lemma}#{pos}" if pos else lemma
                e = entries.setdefault(eid, {"type": "entry", "id": eid,
                                             "props": {"lemma": lemma, **({"pos": pos} if pos else {}), "lang": LANG[l]},
                                             "units": [], "native": []})
                mid = m.get("id")
                props = {"x_lexidref": m.get("lexidref")} if m.get("lexidref") else {}
                if m.get("idref"):
                    props["x_idref"] = m.get("idref")
                if st != "yes":
                    props["x_status"] = st
                r = clean(m.findtext("restrict"))
                if r:
                    props["x_restrict"] = r
                ex = [f'{x.get("corpref")}:{x.get("nodeid")}' for x in m.iter("example") if x.get("nodeid")]
                if ex:
                    props["x_examples"] = ex
                texts = [text("note", clean(m.findtext("cmnote")), LANG[l])] if clean(m.findtext("cmnote")) else []
                slots, seen = [], Counter()
                for p in m.iter("argpair"):
                    a, b = p.find("argfrom"), p.find("argto")
                    if a is None or b is None:
                        continue
                    aid, rid = a.get("idref") or "", b.get("idref") or ""
                    arg = re.sub(r"^vecarg(pdt|eng)?", "", aid)
                    sp = {"x_arg": arg}
                    if aid.startswith(FUNCTOR_ARGS):
                        sp["functor"] = arg
                    if rid in roles:
                        sp["role"] = roles[rid]
                    for k in ("form", "spec"):
                        v = clean(a.findtext(k))
                        if v:
                            sp["x_" + k] = v
                    seen[arg] += 1   # one argument may map to several roles: the repeats get ~2, ~3
                    sid = f"{mid}/{arg}" + (f"~{seen[arg]}" if seen[arg] > 1 else "")
                    slots.append(o.unit("slot", sid, sp,
                                        links=[{"type": "role", "target": {"resource": classes_res, "id": rid}}] if rid else None))
                links = [{"type": "concept", "target": {"resource": classes_res, "id": vid}}]
                for x in m.iter("extlex"):
                    lex = x.get("idref")
                    if x.get("no_mapping") == "1":
                        report[f"{l}: no mapping to {lex}"] += 1
                        continue
                    for lk in x.iter("link"):
                        tid = lk.get("idref") or lk.get("luid") or lk.get("id") or ""
                        label = lk.get("lemma") or lk.get("luname") or lk.get("framename") or lk.get("cslemma") or ""
                        if lk.get("framename") and lk.get("luname"):
                            label = f'{lk.get("framename")}: {lk.get("luname")}'
                        if tid:
                            ln = {"type": lex, "target": {"resource": RESOURCE.get(lex, lex), "id": tid}}
                            if label:
                                ln["label"] = label
                        else:
                            ln = {"type": lex, "target": None, "label": label or json.dumps(lk.attrib, ensure_ascii=False),
                                  "unresolved": True}
                        links.append(ln)
                e["units"].append(o.unit("sense", mid, props, texts, slots, links))
                if mid in natives:
                    e["native"].append(natives[mid])
                report[f"{l}: members"] += 1
        for e in entries.values():
            e["native"] = "\n".join(e["native"])
            o.decl["entry"]["props"].update(e["props"])
            o.decl["entry"]["units"].add("sense")
        o.lines = list(entries.values())
        outs[l] = o
        report[f"{l}: entries"] += len(entries)

    collection = {"id": cid, "short_name": f"SynSemClass {version}", "title": f"SynSemClass {version}",
                  "version": version, "authors": ["Urešová, Zdeňka", "et al."], "url": url}

    def header(rid, part, langs_, o, extra=None):
        h = {"type": "header", "format": "lexjsonl", "version": "0.1",
             "resource": {"id": rid, "parent": cid, "part": part, "collection": collection,
                          "short_name": f"SynSemClass {version} ({part})", "title": f"SynSemClass {version}: {part}",
                          "version": version, "langs": langs_, "licence": "CC BY-NC-ND 4.0", "source": url, "url": url,
                          "authors": collection["authors"],
                          "citation": f"Urešová, Zdeňka; et al., SynSemClass {version}, LINDAT/CLARIAH-CZ digital library "
                                      f"at the Institute of Formal and Applied Linguistics (ÚFAL), {url}."},
             "conversion": {"reader": "ssc2lex.py", "mapping": "synsemclass-default", "mapping_version": "0.1"},
             "ids": extra or {"entry": "lemma#UPOS", "sense": "source class member id", "slot": "<sense>/<argument>[~n]"},
             "vocab": {"pos": "https://universaldependencies.org/u/pos/", "functor": "FGD functors (PDT/VALLEX)"},
             "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in o.decl.items()}}
        lk = sorted({t for v in o.decl.values() for t in v.get("links", ())})
        if lk:
            h["declares"].setdefault("entry", {})["links"] = lk
        return h

    def write(path, h, lines):
        with open(path, "w", encoding="utf-8") as f:
            f.write(json.dumps(h, ensure_ascii=False) + "\n")
            for x in lines:
                f.write(json.dumps(x, ensure_ascii=False) + "\n")

    hc = header(classes_res, "classes", ["en", "cs", "de", "es"], co,
                {"concept": "source id (vecNNNNN classes, vecrole… roles, hic_… hierarchy nodes)"})
    hc["declares"] = {"concept": {"props": sorted({k for x in co.lines for k in x.get("props", {})}),
                                  "texts": sorted({t["type"] for x in co.lines for t in x.get("texts", [])}),
                                  "links": sorted({k["type"] for x in co.lines for k in x.get("links", [])})}}
    write(f"{outdir}/classes.lex.jsonl", hc, co.lines)
    for l, o in outs.items():
        write(f"{outdir}/{l}.lex.jsonl", header(f"{cid}/{l}", l, [LANG[l]], o), o.lines)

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
