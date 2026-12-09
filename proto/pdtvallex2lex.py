#!/usr/bin/env python3
"""PDT-Vallex-format valency lexicons (PDT-Vallex, EngVallex, the two halves of CzEngVallex) -> lexjsonl 0.1
(prototype reader).

Usage:
  pdtvallex2lex.py FILE.xml OUT.lex.jsonl --resource ID --lang cs|en [--title T] [--short-name S]
                   [--version V] [--authors "A; B"] [--licence L] [--url U] [--published DATE]
                   [--parent ID --part NAME --collection-name NAME] [--report FILE.tsv]

The format is TrEd's valency_lexicon (PDT-Vallex 2.x-4.5, EngVallex 1.x-2.0): word -> valency_frames ->
frame -> frame_elements -> element -> form. Czech forms are trees of <node> (case, lemma, pos);
English forms are strings (form/@value: sub, obj1, to+inf, to[objpp]).

Mapping (MAPPINGS.md §11):
- word -> entry, source id. lemma -> `lemma`; a Czech reflexive ("živit se") -> `lemma` živit + `refl` se
  (as VALLEX; headword lemma + refl); English particle verbs ("act_out") -> "act out" (`x_lemma` keeps the
  source). POS V/N/A/D -> VERB/NOUN/ADJ/ADV (`x_pos`). note -> note; word@rare -> `rare`.
  Words marked deleted (state) are left out.
- frame -> sense, source id, n = its place in the word. status reviewed / active -> `x_status`; frames with
  status deleted or obsolete are left out (counted). used / pdt_used / pcedt_used / faust_used / pdtsc_used
  -> `frequency` and the corpus counts as they are named; rare -> `rare`.
  PDT-Vallex note (a synonym or paraphrase: "odstoupit") -> gloss; EngVallex roleset_name -> gloss,
  note -> note. example(s) -> example units (the text as it is, ";"-joined examples included).
  EngVallex externallink PB roleset -> `propbank` (abandon.01).
- element -> slot (id `<sense>/<functor>[~n]`): functor, type oblig / non-oblig -> `oblig` (obl / opt),
  `forms` in VALLEX-like notation; for searching also `Case` (UD), `prep`, `conj`. element_alternation
  -> slots with `alternation` = the group number (one of them is expressed). Czech node trees:
  case -> "4", prep + case -> "na+4", conjunction -> "že", pos u -> "poss", f -> "inf", a -> "adj[-case]",
  c -> "cont" (dependent clause), s -> "speech" (direct speech), d -> "adv", v -> "v", i -> "intj";
  a word form -> itself (nechtě); only tag positions -> "tag:AC-NS"; an unrestricted node -> "*";
  phraseme trees nest in brackets ("na[poplach-4]", "jako[na[drátek-6]]");
  other node features (agreement, number, gender, degree, tag positions) only in `native`.
  <typical/> -> `typical: true`, <state/> -> `state: true` on the slot.
  EngVallex: externallink PB role -> `x_pb_arg` (A0, AM-MNR), vnrole -> `vn_role` (`x_vn_class`).
- the word's XML -> `native`.
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

POS = {"V": "VERB", "N": "NOUN", "A": "ADJ", "D": "ADV"}
CASE = {"1": "Nom", "2": "Gen", "3": "Dat", "4": "Acc", "5": "Voc", "6": "Loc", "7": "Ins"}
NODEPOS = {"u": "poss", "f": "inf", "c": "cont", "s": "speech", "d": "adv", "v": "v", "i": "intj", "n": "n"}
OBLIG = {"oblig": "obl", "non-oblig": "opt"}
COUNTS = ("used", "pdt_used", "pcedt_used", "faust_used", "pdtsc_used")


def clean(s):
    return re.sub(r"\s+", " ", s or "").strip()


def plain(lemma):
    """PDT lemma without its technical suffixes: na-1 -> na, tak-3 -> tak"""
    return re.sub(r"[-_][\d`].*$", "", lemma or "")


def node_form(n, found):
    """one node tree -> notation; collects Case / prep / conj in found"""
    lemma, case, pos = plain(n.get("lemma")), n.get("case"), n.get("pos")
    kids = [k for k in n if k.tag == "node"]
    if case:
        found["Case"].append(CASE.get(case, case))
    if lemma and kids:            # a preposition or conjunction governing the rest
        inner = [node_form(k, found) for k in kids]
        if len(kids) == 1 and kids[0].get("case") and not kids[0].get("lemma") and not list(kids[0]):
            found["prep"].append(lemma)
            return f"{lemma}+{kids[0].get('case')}"
        if len(kids) == 1 and kids[0].get("pos") == "v" and not list(kids[0]):
            found["conj"].append(lemma)
            return lemma
        return f"{lemma}[{','.join(inner)}]"
    if pos == "a":
        base = f"adj-{case}" if case else "adj"
    elif pos in NODEPOS:
        base = NODEPOS[pos] + (f"-{case}" if case else "")
    elif lemma:
        base = lemma + (f"-{case}" if case else "")
    elif n.get("form"):                  # a word form (nechtě)
        base = n.get("form")
    elif case:
        base = case
    else:                                # by morphological tag positions, or unrestricted
        tp = {int(k[6:]): v for k, v in n.attrib.items() if k.startswith("tagpos")}
        base = "tag:" + "".join(tp.get(i, "-") for i in range(1, max(tp) + 1)) if tp else "*"
    if kids:
        base += "[" + ",".join(node_form(k, found) for k in kids) + "]"
    return base


class Reader:
    def __init__(self, lang):
        self.lang = lang
        self.report = Counter()
        self.decl = defaultdict(lambda: defaultdict(set))

    def unit(self, kind, uid, props=None, texts=None, units=None, links=None, n=None):
        u = {"kind": kind, "id": uid}
        if n is not None:
            u["n"] = n
        for key, val, what in (("props", props, lambda v: v), ("texts", texts, lambda v: [t["type"] for t in v]),
                               ("units", units, lambda v: [x["kind"] for x in v]),
                               ("links", links, lambda v: [x["type"] for x in v])):
            if val:
                u[key] = val
                self.decl[kind][key].update(what(val))
        return u

    def slot(self, el, sid, seen, alt=None):
        fn = el.get("functor") or "?"
        sp = {"functor": fn}
        if el.get("type") in OBLIG:
            sp["oblig"] = OBLIG[el.get("type")]
        if el.get("rare") == "1":
            sp["rare"] = True
        if alt is not None:
            sp["alternation"] = str(alt)
        forms, found = [], defaultdict(list)
        for f in el.findall("form"):
            if f.find("typical") is not None:
                sp["typical"] = True
            if f.find("state") is not None:
                sp["state"] = True
            if f.get("value"):                       # EngVallex: a string
                forms.append(f.get("value"))
            for n in f.findall("node"):
                forms.append(node_form(n, found))
            if f.get("rare") == "1":
                sp["x_rare_forms"] = sp.get("x_rare_forms", []) + forms[-1:]
        if forms:
            sp["forms"] = forms
        for k in ("Case", "prep", "conj"):
            if found[k]:
                sp[k] = sorted(set(found[k]), key=found[k].index)
        pb = [x for x in el.findall("externallink") if x.get("type") == "PB role"]
        if pb:
            sp["x_pb_arg"] = sorted({("AM-" + x.get("f")) if x.get("n") == "m" and x.get("f") else "A" + (x.get("n") or "?")
                                     for x in pb})
        vn = el.findall("vnrole")
        if vn:
            sp["vn_role"] = sorted({x.get("vntheta") for x in vn if x.get("vntheta")})
            sp["x_vn_class"] = sorted({x.get("vncls") for x in vn if x.get("vncls")})
        seen[fn] += 1
        return self.unit("slot", f"{sid}/{fn}" + (f"~{seen[fn]}" if seen[fn] > 1 else ""), sp)

    def sense(self, fr, order):
        sid = fr.get("id")
        st = fr.get("status")
        if st in ("deleted", "obsolete"):
            self.report[f"frames with status {st} (left out)"] += 1
            return None
        props = {}
        if st:
            props["x_status"] = st
        for k in COUNTS:
            if fr.get(k) not in (None, ""):
                props["frequency" if k == "used" else k] = int(fr.get(k)) if fr.get(k).isdigit() else fr.get(k)
        if fr.get("rare") in ("1", "2"):
            props["rare"] = True
        texts = []
        if clean(fr.get("roleset_name")):
            texts.append({"type": "gloss", "value": clean(fr.get("roleset_name")).replace("_", " "), "lang": self.lang})
        note = clean(fr.findtext("note"))
        if note:   # PDT-Vallex: a synonym or paraphrase; EngVallex: an annotators' note
            texts.append({"type": "gloss" if self.lang == "cs" else "note", "value": note, "lang": self.lang})
        rs = [x.get("rolesetref") for x in fr.findall("externallink") if x.get("type") == "PB roleset" and x.get("rolesetref")]
        if rs:
            props["propbank"] = rs if len(rs) > 1 else rs[0]
        units, seen = [], Counter()
        fe = fr.find("frame_elements")
        alt = 0
        for el in (fe if fe is not None else []):
            if el.tag == "element":
                units.append(self.slot(el, sid, seen))
            elif el.tag == "element_alternation":
                alt += 1
                for a in el.findall("element"):
                    units.append(self.slot(a, sid, seen, alt))
        exs = [clean(x.text) for x in fr.iter("example") if clean(x.text)]
        for i, x in enumerate(exs, 1):
            units.append(self.unit("example", f"{sid}/x{i}", None, [{"type": "text", "value": x, "lang": self.lang}]))
        self.report["frames"] += 1
        return self.unit("sense", sid, props, texts, units, n=str(order))

    def entry(self, w, native):
        if w.get("state") == "deleted":
            self.report["words marked deleted (left out)"] += 1
            return None
        raw = w.get("lemma") or ""
        props = {"lang": self.lang}
        m = re.fullmatch(r"(.+) (se|si)", raw) if self.lang == "cs" else None
        if m:
            props["lemma"], props["refl"] = m.group(1), m.group(2)
        else:
            props["lemma"] = raw.replace("_", " ") if self.lang == "en" else raw
        if props["lemma"] != raw and not m:
            props["x_lemma"] = raw
        if w.get("POS") in POS:
            props["pos"] = POS[w.get("POS")]
        if w.get("POS"):
            props["x_pos"] = w.get("POS")
        if w.get("rare") in ("1", "2"):
            props["rare"] = True
        units = []
        vf = w.find("valency_frames")
        for i, fr in enumerate(vf.findall("frame") if vf is not None else [], 1):
            s = self.sense(fr, i)
            if s:
                units.append(s)
        e = {"type": "entry", "id": w.get("id"), "props": props}
        notes = [clean(x.text) for x in w.findall("note") if clean(x.text)]
        if notes:
            e["texts"] = [{"type": "note", "value": x, "lang": self.lang} for x in notes]
            self.decl["entry"]["texts"].add("note")
        if units:
            e["units"] = units
            self.decl["entry"]["units"].add("sense")
        else:
            self.report["words without frames"] += 1
        if native:
            e["native"] = native
        self.decl["entry"]["props"].update(props)
        self.report["words"] += 1
        return e


def main(argv):
    if len(argv) < 2 or "--resource" not in argv or "--lang" not in argv:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0], argv[1]
    lang = opt("--lang")
    raw = open(src, encoding="utf-8").read()
    natives = {m.group(1): m.group(0) for m in re.finditer(r'<word\b[^>]*?\bid="([^"]+)".*?</word>', raw, re.S)}
    root = ET.fromstring(raw.encode("utf-8"))
    r = Reader(lang)
    entries = []
    for w in root.iter("word"):
        e = r.entry(w, natives.get(w.get("id")))
        if e:
            entries.append(e)
    title = opt("--title", opt("--resource"))
    res = {"id": opt("--resource"), "short_name": opt("--short-name", title), "title": title, "langs": [lang],
           "source": opt("--url", src), "headword": ["lemma", "refl"] if lang == "cs" else ["lemma"]}
    for k in ("version", "licence", "url", "published"):
        if opt("--" + k):
            res[k] = opt("--" + k)
    if opt("--authors"):
        res["authors"] = [a.strip() for a in opt("--authors").split(";") if a.strip()]
    if opt("--parent"):
        res["parent"], res["part"] = opt("--parent"), opt("--part", lang)
        res["collection"] = {k: v for k, v in (("id", opt("--parent")), ("short_name", opt("--collection-name")),
                             ("title", opt("--collection-name")), ("authors", res.get("authors")),
                             ("url", opt("--url"))) if v}
    h = {"type": "header", "format": "lexjsonl", "version": "0.1", "resource": res,
         "conversion": {"reader": "pdtvallex2lex.py", "mapping": "pdtvallex-default", "mapping_version": "0.1"},
         "ids": {"entry": "source word id", "sense": "source frame id", "slot": "<sense>/<functor>[~n]",
                 "example": "<sense>/x<n>"},
         "vocab": {"pos": "https://universaldependencies.org/u/pos/", "functor": "FGD functors (PDT/VALLEX)"},
         "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in r.decl.items()}}
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(h, ensure_ascii=False) + "\n")
        for e in entries:
            f.write(json.dumps(e, ensure_ascii=False) + "\n")
    rep = opt("--report")
    if rep:
        with open(rep, "w") as f:
            for k, v in sorted(r.report.items()):
                f.write(f"{k}\t{v}\n")
    for k, v in sorted(r.report.items()):
        print(f"{v:8}  {k}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
