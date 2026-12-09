#!/usr/bin/env python3
"""CzeDLex (PML lexicon of Czech discourse connectives) -> lexjsonl 0.1 (prototype reader).

Usage:
  czedlex2lex.py CZEDLEX.pml OUT.lex.jsonl [--resource czedlex-1.0] [--version 1.0]
                 [--url http://hdl.handle.net/11234/1-4595] [--report FILE.tsv]

Written for CzeDLex 0.7 and 1.0 (czedlex_schema.xml, PML 1.1). 1.0 adds a `source` attribute on parts
(-> `x_source`) and is_negated on examples and realizations (-> `negated`).

Mapping (MAPPINGS.md §9, the full list there):
- lemma -> entry, source id (l-a). text -> lemma (the variants follow it in the lemma list),
  english -> gloss (en), note -> note. type -> `connective_type` (primary / secondary),
  struct -> `struct` (single / complex) and its @type -> `struct_type`, pdt_count -> `frequency`,
  source -> `x_source` (PCEDT). is_checked 1 -> status `reviewed`, otherwise `automatic`
  (the lexicon's unchecked lemmas are automatic extractions).
- variant -> form unit (id `<entry>/f:<form>`): `form`, `frequency`, `pdt_intra`, `register`, `integration`;
  @english -> gloss (en), @note -> note.
- usage -> sense, source id (c-a-conj, n-a-J). `connective`: true under conn-usages, false under
  non-conn-usages. sense -> `relation` (the discourse relation), gloss -> gloss (cs), english -> gloss (en),
  pos -> `pos` (UD: conjunction + coordinating CCONJ, + subordinating SCONJ; plain conjunction and unknown
  get no `pos`), source values in `x_pos` / `x_subpos`. arg_semantics, ordering, integration, register,
  syntax, schema -> props of the same name; is_rare -> `rare`; register formal / informal also -> `usage`.
  pdt/discourse_type -> `discourse_type`, pdt/pos_list -> `x_pdt_pos`. pdt_count -> `frequency`,
  pdt_intra -> `pdt_intra`, note -> note, source -> `x_source`.
- example -> example unit: text -> text (cs, with the source's >>…<< marks around the connective, as they
  are), english -> translation unit, @type -> `example_type` (intra / inter), mark -> `x_mark`.
- complex_form, realization, modification -> form units of the sense (id `<sense>/f:<text>`): text -> `form`,
  `form_kind` = complex form / realization / modification, english -> gloss (en), complex_form @type ->
  `struct_type` (the lemma's struct/@type values), modification @type -> `modification_type`,
  pdt_count -> `frequency`, pdt_intra, @exclusive -> `exclusive`; note -> note.
- Annotators' working fields (comment, move-to, src) are not mapped; they stay in `native`, the lemma's XML.
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

NS = "{http://ufal.mff.cuni.cz/pdt/pml/}"
POS = {"noun": "NOUN", "adjective": "ADJ", "pronoun": "PRON", "numeral": "NUM", "verb": "VERB",
       "adverb": "ADV", "preposition": "ADP", "particle": "PART", "interjection": "INTJ",
       "punctuation": "PUNCT"}
CONJ = {"coordinating": "CCONJ", "subordinating": "SCONJ"}
# usage children that become props of the same name
USAGE_PROPS = ("arg_semantics", "ordering", "integration", "register", "syntax", "schema")
# what each release's index page says about itself (authors in its citation order, description, date)
_DESC = ("The lexicon contains connectives partially automatically extracted from two large corpora annotated "
         "manually with discourse relations: the Prague Discourse Treebank 2.0 (primary) and the Czech part of the "
         "Prague Czech-English Dependency Treebank with discourse annotation projected from the Penn Discourse "
         "Treebank 3.0 (supplementary)")
VERSIONS = {
    "0.7": {"authors": ["Poláková, Lucie", "Mírovský, Jiří", "Synková, Pavlína", "Kloudová, Veronika", "Rysová, Magdaléna"],
            "cite": "Poláková, L., Mírovský, J., Synková, P., Kloudová, V. and M. Rysová", "date": "Dec 2020",
            "description": _DESC + "."},
    "1.0": {"authors": ["Mírovský, Jiří", "Synková, Pavlína", "Poláková, Lucie", "Kloudová, Veronika", "Rysová, Magdaléna"],
            "cite": "Mírovský, J., Synková, P., Poláková, L., Kloudová, V. and M. Rysová", "date": "Dec 2021",
            "description": _DESC + ", and a smaller additional material also annotated manually with discourse "
                           "relations. All lexicon entries have been manually checked and supplemented with additional "
                           "information and English translations."},
}
# usage-level lists that become form units of the sense
PARTS = (("complex_forms", "complex_form"), ("realizations", "realization"), ("modifications", "modification"))


def clean(s):
    return re.sub(r"\s+", " ", s or "").strip()


def ch(el, name):
    return el.find(NS + name)


def txt(el, name):
    c = el.find(NS + name)
    return clean(c.text) if c is not None else ""


def num(v):
    return int(v) if v not in (None, "") and v.isdigit() else None


class Out:
    def __init__(self):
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


def text(t, value, lang=None):
    d = {"type": t, "value": value}
    if lang:
        d["lang"] = lang
    return d


def counts(props, el):
    for a, k in (("pdt_count", "frequency"), ("pdt_intra", "pdt_intra")):
        n = num(el.get(a))
        if n is not None:
            props[k] = n
    if el.get("source"):   # 1.0: the source corpus of a part (PCEDT, other) as an attribute
        props["x_source"] = el.get("source")


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0], argv[1]
    version = opt("--version", "1.0")
    rid = opt("--resource", f"czedlex-{version}")
    url = opt("--url", {"0.7": "http://hdl.handle.net/11234/1-3421"}.get(version, "http://hdl.handle.net/11234/1-4595"))
    report = Counter()
    o = Out()

    raw = open(src, encoding="utf-8").read()
    natives = {m.group(1): m.group(0) for m in re.finditer(r'<lemma id="([^"]+)".*?</lemma>', raw, re.S)}
    root = ET.fromstring(raw)

    def example_units(sid, parent, ex_seen):
        units = []
        exs = ch(parent, "examples")
        for x in (exs if exs is not None else []):
            ex_seen[0] += 1
            xid = f"{sid}/x{ex_seen[0]}"
            props = {}
            if x.get("type"):
                props["example_type"] = x.get("type")
            if txt(x, "mark"):
                props["x_mark"] = txt(x, "mark")
            if x.get("source"):
                props["x_source"] = x.get("source")
            if txt(x, "is_negated") == "1":
                props["negated"] = True
            sub = []
            if txt(x, "english"):
                sub.append(o.unit("translation", f"{xid}/t1", {"lang": "en"}, [text("text", txt(x, "english"), "en")]))
            t = txt(x, "text")
            if not t:
                report["examples without text (left out)"] += 1
                continue
            units.append(o.unit("example", xid, props, [text("text", t)], sub))
            report["examples"] += 1
        return units

    def part_units(sid, parent):
        units, seen = [], Counter()
        for lst, el in PARTS:
            l = ch(parent, lst)
            for x in (l if l is not None else []):
                t = txt(x, "text")
                if not t:
                    report[f"{el} without text (left out)"] += 1
                    continue
                seen[t] += 1
                fid = f"{sid}/f:{t}" + (f"~{seen[t]}" if seen[t] > 1 else "")
                if seen[t] > 1:
                    report["sense forms with the same text in one usage (kept, id ~n)"] += 1
                props = {"form": t, "form_kind": el.replace("_", " ")}
                if x.get("type"):
                    props["modification_type" if el == "modification" else "struct_type"] = x.get("type")
                counts(props, x)
                if x.get("exclusive") == "1":
                    props["exclusive"] = True
                if txt(x, "is_negated") == "1":
                    props["negated"] = True
                tx = []
                if txt(x, "english"):
                    tx.append(text("gloss", txt(x, "english"), "en"))
                if txt(x, "note"):
                    tx.append(text("note", txt(x, "note"), "en"))
                units.append(o.unit("form", fid, props, tx))
                report[el] += 1
        return units

    entries = []
    for lem in root.iter(NS + "lemma"):
        eid = lem.get("id")
        head = txt(lem, "text")
        if not head:
            report["lemmas without text (left out)"] += 1
            continue
        props = {"lemma": head, "lang": "cs"}
        if txt(lem, "type"):
            props["connective_type"] = txt(lem, "type")
        st = ch(lem, "struct")
        if st is not None and clean(st.text):
            props["struct"] = clean(st.text)
            if st.get("type"):
                props["struct_type"] = st.get("type")
        counts(props, lem)
        if txt(lem, "source"):
            props["x_source"] = txt(lem, "source")
        texts = []
        if txt(lem, "english"):
            texts.append(text("gloss", txt(lem, "english"), "en"))
        if txt(lem, "note"):
            texts.append(text("note", txt(lem, "note"), "en"))
        units = []
        forms = [head]
        vs = ch(lem, "variants")
        for v in (vs if vs is not None else []):
            f = clean(v.text)
            if not f:
                report["variants without text (left out)"] += 1
                continue
            fp = {"form": f}
            counts(fp, v)
            for a in ("register", "integration"):
                if v.get(a):
                    fp[a] = v.get(a)
            ftx = ([text("gloss", clean(v.get("english")), "en")] if clean(v.get("english")) else []) + \
                  ([text("note", clean(v.get("note")), "en")] if clean(v.get("note")) else [])
            fid = f"{eid}/f:{f}"
            if f in forms:
                report["variants equal to the lemma or a variant (kept, id ~2)"] += 1
                fid += "~2"
            units.append(o.unit("form", fid, fp, ftx))
            if f not in forms:
                forms.append(f)
            report["variants"] += 1
        if len(forms) > 1:
            props["lemma"] = forms
        us = ch(lem, "usages")
        for grp, conn in (("conn-usages", True), ("non-conn-usages", False)):
            g = ch(us, grp) if us is not None else None
            for u in (g if g is not None else []):
                sid = u.get("id")
                sp = {"connective": conn}
                if txt(u, "sense"):
                    sp["relation"] = txt(u, "sense")
                pe = ch(u, "pos")
                if pe is not None and clean(pe.text):
                    p, sub = clean(pe.text), pe.get("subpos")
                    upos = CONJ.get(sub) if p == "conjunction" else POS.get(p)
                    if upos:
                        sp["pos"] = upos
                    if upos != p.upper() or p == "conjunction":
                        sp["x_pos"] = p
                    if sub:
                        sp["x_subpos"] = sub
                    if not upos:
                        report[f"usage pos without a UD value: {p}{' ' + sub if sub else ''}"] += 1
                for k in USAGE_PROPS:
                    if txt(u, k):
                        sp[k] = txt(u, k)
                if sp.get("register") in ("formal", "informal"):
                    sp["usage"] = sp["register"]
                if txt(u, "is_rare") == "1":
                    sp["rare"] = True
                if txt(u, "is_negated") == "1":
                    sp["negated"] = True
                counts(sp, u)
                pdt = ch(u, "pdt")
                if pdt is not None:
                    if txt(pdt, "discourse_type"):
                        sp["discourse_type"] = txt(pdt, "discourse_type")
                    pl = ch(pdt, "pos_list")
                    pp = [clean(x.text) + (f" ({x.get('subpos')})" if x.get("subpos") else "")
                          for x in (pl if pl is not None else []) if clean(x.text)]
                    if pp:
                        sp["x_pdt_pos"] = sorted(set(pp))
                if txt(u, "source"):
                    sp["x_source"] = txt(u, "source")
                if txt(u, "complex_forms_exclusive") == "1":
                    sp["complex_forms_exclusive"] = True
                stx = []
                if txt(u, "gloss"):
                    stx.append(text("gloss", txt(u, "gloss")))
                if txt(u, "english"):
                    stx.append(text("gloss", txt(u, "english"), "en"))
                if txt(u, "note"):
                    stx.append(text("note", txt(u, "note"), "en"))
                sub = part_units(sid, u) + example_units(sid, u, [0])
                units.append(o.unit("sense", sid, sp, stx, sub))
                report["connective usages" if conn else "non-connective usages"] += 1
        e = {"type": "entry", "id": eid, "props": props}
        if texts:
            e["texts"] = texts
            o.decl["entry"]["texts"].update(t["type"] for t in texts)
        if units:
            e["units"] = units
            o.decl["entry"]["units"].update(x["kind"] for x in units)
        e["status"] = "reviewed" if txt(lem, "is_checked") == "1" else "automatic"
        report[f"lemmas {e['status']}"] += 1
        if eid in natives:
            e["native"] = natives[eid]
        o.decl["entry"]["props"].update(props)
        entries.append(e)
        report["lemmas"] += 1

    v = VERSIONS.get(version, VERSIONS["1.0"])
    res = {"id": rid, "short_name": f"CzeDLex {version}",
           "title": f"Lexicon of Czech Discourse Connectives {version} (CzeDLex {version})",
           "version": version, "authors": v["authors"], "published": v["date"], "langs": ["cs"],
           "licence": "CC BY-NC-SA 4.0", "source": url, "url": url, "headword": ["lemma"],
           "description": v["description"],
           "citation": f"{v['cite']}: CzeDLex {version}. Data/software, ÚFAL, Charles University, Prague, "
                       f"Czech Republic, {url}, {v['date']}."}
    h = {"type": "header", "format": "lexjsonl", "version": "0.1", "resource": res,
         "conversion": {"reader": "czedlex2lex.py", "mapping": "czedlex-default", "mapping_version": "0.1"},
         "ids": {"entry": "source lemma id (l-…)", "sense": "source usage id (c-…, n-…)",
                 "form": "<entry>/f:<variant>", "example": "<sense>/x<n>",
                 "sense form": "<sense>/f:<text>[~n] (complex forms, realizations, modifications)", "translation": "<unit>/t1"},
         "vocab": {"pos": "https://universaldependencies.org/u/pos/"},
         "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in o.decl.items()}}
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
