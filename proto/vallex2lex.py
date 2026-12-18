#!/usr/bin/env python3
"""VALLEX 4.x XML (vallex.dtd, namespace vallex-2.0) -> lexjsonl 0.1 (prototype reader).

Usage:
  vallex2lex.py FILE.xml OUT.lex.jsonl --resource ID [--title T] [--licence L] [--source URL] [--report FILE.tsv]
                [--lvc-resource ID] [--derived-resource ID] [--url URL] [--short-name NAME]
                [--parent ID --part NAME --collection-name NAME]   (one part of a dictionary in several files)
                [--id-map vallex.changes]   (NomVallex: old PDT-Vallex frame ids -> PDT-Vallex 4.5 ids)

Also reads DeriVallex 1.0 and NomVallex 2.x (same DTD and namespace; nouns and adjectives, derived from VALLEX
verbs or not).

Mapping (MAPPINGS.md §5):
- lexeme -> entry (source id). m-lemmas -> `lemma` (all of them, variants included), and one `form`
  unit per m-lemma with UD Aspect (pf Perf, impf Imp, iter Iter; biasp and no-aspect: x_aspect only).
  commonrefl -> `refl`; pos v/n/adj/adv -> UD pos.
- lexical unit (blu, llu, nlu, Nlu) -> sense (source id, n = order). gloss -> definition texts;
  class -> `class`; control -> `control`; lu_cluster idiom -> `idiom`.
- frame slot -> slot unit: functor, oblig (obl/opt/typ), forms in VALLEX notation (4, na+6, že,
  inf, adj-1, poss, …), plus Case (the case of bare case forms only, not of prepositional ones), prep and conj lists for searching.
- example, diatexample, reflex, recipr, reflexverbexample -> example units. Coindexed parts become
  one example each, with `lemma` = the m-lemmas of that coindex. Constructions are a prop:
  diathesis subtype (passive, deagent, …), reflexive / reciprocal with the roles, reflexverb type.
- flink (alter, reflexverb) -> links to the target lexical unit; full_blu (llu) -> `full-verb` link;
  lvc lists -> `lvc` links to the other VALLEX file's units (cross-resource, --lvc-resource).
  Targets that are not plain unit ids (blu-…-3+2) stay unresolved with the label: nothing is guessed.
- DeriVallex: derivedFromSynt -> `derived-from` link to the base lexical unit (cross-resource with
  --derived-resource); valdiff -> `valdiff` (source notation); type -> `derivation` (N-DV-1-stem, A-DV-4, …);
  semcategory -> `semcategory`. Slot forms marked diff="add" are also listed in `added`, forms marked
  uncertain="1" in `uncertain`. systemic_ellipsis is written `ellipsis`.
- NomVallex: derivedFrom -> `derived-from` link (verb units cross-resource, --derived-resource; PDT-Vallex
  frames v-w… -> pdt-vallex-4.5, translated with --id-map; noun and adjective units in the same file). Negation (neg-type, neg-lemmas, neg-commonness, neg-example, neg-reflex,
  neg-recipr, neg-lvc) -> sense `negation`, forms of the sense with Polarity=Neg and `commonness`, examples
  with Polarity=Neg, `neg-lvc` links. shortform ("bohat; example; …") -> a form of the sense with
  Variant=Short and its examples.
- the lexeme's XML is kept as `native`.
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

NS = "{http://ufal.mff.cuni.cz/vallex-2.0}"
POS = {"v": "VERB", "n": "NOUN", "adj": "ADJ", "adv": "ADV"}
ASPECT = {"pf": "Perf", "impf": "Imp", "iter": "Iter", "no-aspect": "None"}   # None: NomVallex nouns without verbal aspect (not a UD value)
CASE = {"1": "Nom", "2": "Gen", "3": "Dat", "4": "Acc", "5": "Voc", "6": "Loc", "7": "Ins"}
LU_KINDS = ("blu", "llu", "nlu", "Nlu", "dlu")


def tag(el):
    return el.tag[len(NS):] if el.tag.startswith(NS) else el.tag


def kids(el, name):
    return [c for c in el if tag(c) == name]


def kid(el, name):
    k = kids(el, name)
    return k[0] if k else None


def clean(s):
    return re.sub(r"\s+", " ", s or "").strip()


def parts(el):
    """text of an element split by coindex: [(coindex or None, text)]"""
    co = kids(el, "coindexed")
    if co:
        return [(c.get("coindex"), clean(c.text)) for c in co if clean(c.text)]
    t = clean("".join(el.itertext()))
    return [(None, t)] if t else []


def slot_form(f):
    """one realisation in VALLEX notation, and its searchable pieces"""
    t, case = f.get("type"), f.get("case")
    prep = (f.get("prepos_lemma") or "").replace("_", " ")
    conj = f.get("subord_conj_lemma")
    if t == "direct_case":
        s = case or "?"
    elif t == "prepos_case":
        s = f"{prep}+{case}" if case else prep
    elif t == "subord_conj":
        s = conj
    elif t == "infinitive":
        s = "inf"
    elif t == "adjective":
        s = f"adj-{case}" if case else "adj"
    elif t == "possessive":
        s = "poss"
    elif t == "adjective-possessive":
        s = "adj-poss"
    elif t == "phraseme_part":
        s = f.get("phraseme_part") or "phr"
    elif t == "adverb":
        s = "adv"
    elif t == "systemic_ellipsis":
        s = "ellipsis"
    else:
        s = t   # cont, general
    if f.get("to_be") == "1":
        s = "být+" + s
    return s, CASE.get(case), prep or None, conj


class Reader:
    def __init__(self, resource, lvc_resource=None, derived_resource=None):
        self.resource = resource
        self.lvc_resource = lvc_resource
        self.derived_resource = derived_resource
        self.pdtvallex_resource = "pdt-vallex-4.5"
        self.idmap = {}
        self.report = Counter()
        self.decl = defaultdict(lambda: defaultdict(set))
        self.ids = set()

    def uid(self, base):
        i, n = base, 1
        while i in self.ids:
            n += 1
            i = f"{base}~{n}"
        self.ids.add(i)
        return i

    def unit(self, kind, uid, props=None, texts=None, units=None, links=None, n=None):
        u = {"kind": kind, "id": uid}
        if n is not None:
            u["n"] = n
        if props:
            u["props"] = props
            self.decl[kind]["props"].update(props)
        if texts:
            u["texts"] = texts
            self.decl[kind]["texts"].update(t["type"] for t in texts)
        if units:
            u["units"] = units
            self.decl[kind]["units"].update(x["kind"] for x in units)
        if links:
            u["links"] = links
            self.decl[kind]["links"].update(x["type"] for x in links)
        return u

    def target_resource(self, t):
        """NomVallex targets: VALLEX verb units (blu-v-…), PDT-Vallex frames (v-w…), else this file"""
        if t.startswith("blu-v-"):
            return self.derived_resource
        if t.startswith("v-w"):
            return self.pdtvallex_resource
        return None

    def pdt_link(self, typ, t):
        """a NomVallex link; old PDT-Vallex frame ids (v-w…) are translated with --id-map (vallex.changes)"""
        res = self.target_resource(t)
        if res == self.pdtvallex_resource and self.idmap:
            new = self.idmap.get(t)
            if new and new != "delete":
                lk = self.link(typ, new, res)
                lk["label"] = t
                self.report[f"{typ}: PDT-Vallex id mapped by --id-map"] += 1
                return lk
            self.report[f"{typ}: PDT-Vallex id {'deleted' if new else 'not'} in --id-map (kept unresolved)"] += 1
            return {"type": typ, "target": None, "label": t, "unresolved": True}
        return self.link(typ, t, res)

    def link(self, typ, target, resource=None):
        target = clean(target)
        if not target:
            return None
        if not re.fullmatch(r"[\w\-.]+", target):          # "blu-v-…-3+2": a combination, not one unit
            self.report[f"{typ} link not a plain id (kept unresolved)"] += 1
            return {"type": typ, "target": None, "label": target, "unresolved": True}
        return {"type": typ, "target": {"resource": resource, "id": target} if resource else target}

    def examples(self, sense_id, el, props, lemmas_by_co, counter):
        out = []
        for co, text in parts(el):
            p = dict(props)
            if co:
                p["x_coindex"] = co
                if lemmas_by_co.get(co):
                    p["lemma"] = lemmas_by_co[co]
            counter[0] += 1
            out.append(self.unit("example", f"{sense_id}/x{counter[0]}", p,
                                 [{"type": "text", "lang": "cs", "value": text}]))
        return out

    def sense(self, lu, cluster, lemmas_by_co):
        kind = tag(lu)
        sid = lu.get("id")
        if not sid:
            self.report[f"{kind} without id (skipped)"] += 1
            return None
        sid = self.uid(sid)
        props, texts, units, links = {"x_lu": kind}, [], [], []
        if cluster.get("idiom") == "1":
            props["idiom"] = True
        for name in ("class", "control", "semcategory"):
            e = kid(lu, name)
            if e is not None and clean("".join(e.itertext())):
                props[name] = clean("".join(e.itertext()))
        for g in kids(lu, "gloss"):
            for co, t in parts(g):
                texts.append({"type": "definition", "lang": "cs", "value": t})
        fr = kid(lu, "frame")
        seen = Counter()
        for sl in (kids(fr, "slot") if fr is not None else []):
            fn = sl.get("functor")
            seen[fn] += 1
            sp = {"functor": fn, "oblig": sl.get("type")}
            forms, cases, preps, conjs, added, unsure = [], [], [], [], [], []
            for f in kids(sl, "form"):
                s, c, p, cj = slot_form(f)
                forms.append(s)
                if f.get("diff") == "add":
                    added.append(s)
                elif f.get("diff"):
                    self.report[f"form diff={f.get('diff')} (not mapped)"] += 1
                if f.get("uncertain") == "1":
                    unsure.append(s)
                # Case is the case of a bare case form only: "z+2" is a preposition with a case, and is found
                # as forms = z+2 and prep = z, so that Case = Gen does not also match prepositional phrases
                cases += [c] if c and not p else []
                preps += [p] if p else []
                conjs += [cj] if cj else []
            if forms:
                sp["forms"] = forms
            for k, v in (("Case", cases), ("prep", preps), ("conj", conjs), ("added", added), ("uncertain", unsure)):
                if v:
                    sp[k] = sorted(set(v), key=v.index)
            units.append(self.unit("slot", f"{sid}/{fn}" + (f"~{seen[fn]}" if seen[fn] > 1 else ""), sp))
        n = [0]
        for ex in kids(lu, "example"):
            p = {}
            if ex.get("lvc_coindex"):
                p["x_lvc_coindex"] = ex.get("lvc_coindex")
            units += self.examples(sid, ex, p, lemmas_by_co, n)
        diat_yes, diat_no = [], []
        for d in kids(lu, "diat"):
            (diat_yes if d.get("value") == "yes" else diat_no).append(d.get("type"))
            for de in kids(d, "diatexample"):
                p = {"construction": de.get("subtype"), "auxiliary": de.get("auxiliary"), "status": de.get("status")}
                if de.get("coindex"):
                    co = de.get("coindex")
                    p["x_coindex"] = co
                    if lemmas_by_co.get(co):
                        p["lemma"] = lemmas_by_co[co]
                t = clean(de.text)
                if t:
                    n[0] += 1
                    units.append(self.unit("example", f"{sid}/x{n[0]}", p, [{"type": "text", "lang": "cs", "value": t}]))
        if diat_yes:
            props["diathesis"] = diat_yes
        if diat_no:
            props["x_diathesis_no"] = diat_no
        for name, prop, construction in (("reflex", "reflexivity", "reflexive"), ("recipr", "reciprocity", "reciprocal")):
            types = []
            for r in kids(lu, name):
                types.append(r.get("type"))
                units += self.examples(sid, r, {"construction": construction, "roles": r.get("type")}, lemmas_by_co, n)
            if types:
                props[prop] = sorted(set(types), key=types.index)
        rv = [r.get("type") for r in kids(lu, "reciprverb")]
        if rv:
            props["reciprverb"] = rv
        rtypes = []
        for r in kids(lu, "reflexverb"):
            rtypes.append(r.get("type"))
            for fl in kids(r, "flink"):
                lk = self.link("derived-from", fl.get("frame_id"))
                if lk:
                    links.append(lk)
            for re_ in kids(r, "reflexverbexample"):
                units += self.examples(sid, re_, {"construction": r.get("type")}, lemmas_by_co, n)
        if rtypes:
            props["reflexverb"] = rtypes
        alts = []
        for a in kids(lu, "alter"):
            alts.append(f"{a.get('type')}:{a.get('subtype')}")
            for fl in kids(a, "flink"):
                lk = self.link("alternation", fl.get("frame_id"))
                if lk:
                    links.append(lk)
        if alts:
            props["alternation"] = alts
        fb = kid(lu, "full_blu")
        if fb is not None:
            lk = self.link("full-verb", fb.text)
            if lk:
                links.append(lk)
        for lv in kids(lu, "lvc"):
            for t in re.split(r"[,|\s]+", clean(lv.text)):
                lk = self.link("lvc", t, self.lvc_resource)
                if lk:
                    links.append(lk)
        for d in kids(lu, "derivedFromSynt"):
            lk = self.link("derived-from", d.text, self.derived_resource)
            if lk:
                links.append(lk)
        # NomVallex: derivedFrom names a verb unit (VALLEX, --derived-resource), a PDT-Vallex frame (v-w…)
        # or a noun / adjective unit of NomVallex itself
        for d in kids(lu, "derivedFrom"):
            for t in re.split(r"[,|\s]+", clean(d.text)):
                lk = self.pdt_link("derived-from", t)
                if lk:
                    links.append(lk)
        units += self.negation(lu, sid, props, links, n)
        units += self.shortforms(lu, sid, n)
        for name, prop in (("valdiff", "valdiff"), ("type", "derivation")):
            v = [clean(e.text) for e in kids(lu, name) if clean(e.text)]
            if v:
                props[prop] = v if len(v) > 1 else v[0]
        fm = [clean(f.text) for f in kids(lu, "functor_mapping") if clean(f.text)]
        if fm:
            props["functor_mapping"] = fm
        if kid(lu, "lexical_forms") is not None:
            props["x_lu_lemmas"] = [clean(m.text) for m in kid(lu, "lexical_forms").iter(NS + "mlemma")]
        return self.unit("sense", sid, props, texts, units, links, n=lu.get("order"))

    def negation(self, lu, sid, props, links, n):
        """NomVallex: the negated counterpart of a unit (neanalýza). neg-type -> sense `negation`; each
        neg-lemma -> a form of the sense with Polarity=Neg (id <neg_id>/f:<lemma>) and `commonness`;
        neg-example, neg-reflex, neg-recipr -> examples with Polarity=Neg; neg-lvc -> `neg-lvc` links."""
        units = []
        nt = kid(lu, "neg-type")
        if nt is None:
            return units
        if clean(nt.text):
            props["negation"] = clean(nt.text)
        base = lu.get("neg_id") or f"{sid}:neg"
        com = kid(lu, "neg-commonness")
        com = [c.strip() for c in clean(com.text).split(",") if c.strip()] if com is not None else []
        neg_by_co = defaultdict(list)
        for nl in kids(lu, "neg-lemmas"):
            for co, w in parts(nl):
                fp = {"form": w, "Polarity": "Neg"}
                if com:
                    fp["commonness"] = com if len(com) > 1 else com[0]
                if co:
                    fp["x_coindex"] = co
                    neg_by_co[co].append(w)
                units.append(self.unit("form", self.uid(f"{base}/f:{w}|Polarity=Neg"), fp))
                self.report["negated forms"] += 1
        for ne in kids(lu, "neg-example"):
            units += self.examples(sid, ne, {"Polarity": "Neg"}, neg_by_co, n)
        for name, construction in (("neg-reflex", "reflexive"), ("neg-recipr", "reciprocal")):
            for r in kids(lu, name):
                units += self.examples(sid, r, {"Polarity": "Neg", "construction": construction, "roles": r.get("type")},
                                       neg_by_co, n)
        for nl in kids(lu, "neg-lvc"):
            for t in re.split(r"[,|\s]+", clean(nl.text)):
                lk = self.pdt_link("neg-lvc", t)
                if lk:
                    links.append(lk)
        return units

    def shortforms(self, lu, sid, n):
        """NomVallex: the short form of an adjective (bohat) and its examples, "bohat; example; example":
        the form -> a form of the sense with Variant=Short, the rest -> examples with Variant=Short"""
        units = []
        for sf in kids(lu, "shortform"):
            for co, t in parts(sf):
                w, _, rest = t.partition(";")
                w = w.strip()
                if not w:
                    continue
                fp = {"form": w, "Variant": "Short"}
                if co:
                    fp["x_coindex"] = co
                units.append(self.unit("form", self.uid(f"{sid}/f:{w}|Variant=Short"), fp))
                self.report["short forms"] += 1
                for x in (x.strip() for x in rest.split(";")):
                    if x:
                        n[0] += 1
                        units.append(self.unit("example", f"{sid}/x{n[0]}", {"Variant": "Short"},
                                               [{"type": "text", "lang": "cs", "value": x}]))
        return units

    def entry(self, lx, native):
        eid = self.uid(lx.get("id"))
        lf = kid(lx, "lexical_forms")
        lemmas, forms, lemmas_by_co = [], [], defaultdict(list)
        for m in lf.iter(NS + "mlemma"):
            w = clean(m.text)
            lemmas.append(w)
            parent = m
            co = m.get("coindex")
            if co is None:   # inside mlemma_variants
                for mv in kids(lf, "mlemma_variants"):
                    if m in list(mv):
                        co = mv.get("coindex")
            if co:
                lemmas_by_co[co].append(w)
            fp = {"form": w}
            asp = m.get("aspect")
            if asp in ASPECT:
                fp["Aspect"] = ASPECT[asp]
            fp["x_aspect"] = asp
            if m.get("homograph"):
                fp["hom"] = m.get("homograph")
            if m.get("optrefl"):
                fp["x_optrefl"] = m.get("optrefl")
            feats = f"|Aspect={fp['Aspect']}" if "Aspect" in fp else ""
            forms.append(self.unit("form", self.uid(f"{eid}/f:{w}{feats}"), fp))
        pos = POS.get(lx.get("pos"), lx.get("pos"))
        # NomVallex 2.5 marks every lexeme pos="n", adjectives included; the id carries the real part of
        # speech (lxm-a-… / blu-a-… adjective, lxm-n-… noun). x_pos keeps the source value.
        if pos == "NOUN" and re.match(r"lxm-a-", lx.get("id") or ""):
            pos = "ADJ"
            self.report["pos n -> ADJ (from the lxm-a- id)"] += 1
        props = {"lemma": lemmas if len(lemmas) > 1 else lemmas[0], "pos": pos,
                 "lang": "cs", "x_pos": lx.get("pos")}
        cr = kid(lf, "commonrefl")
        if cr is not None and clean(cr.text):
            props["refl"] = clean(cr.text)
        units = list(forms)
        for luc in kid(lx, "lexical_units"):
            for lu in luc:
                if tag(lu) in LU_KINDS:
                    s = self.sense(lu, luc, lemmas_by_co)
                    if s:
                        units.append(s)
                        self.report[f"sense {tag(lu)}"] += 1
        e = {"type": "entry", "id": eid, "props": props, "units": units, "native": native}
        self.decl["entry"]["props"].update(props)
        self.decl["entry"]["units"].update(u["kind"] for u in units)
        self.report["entries"] += 1
        return e


def main(argv):
    if len(argv) < 2 or "--resource" not in argv:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0], argv[1]
    raw = open(src, encoding="utf-8").read()
    natives = re.findall(r"<lexeme\b.*?</lexeme>", raw, flags=re.S)   # source text of each lexeme, in order
    root = ET.fromstring(raw.encode("utf-8"))
    r = Reader(opt("--resource"), opt("--lvc-resource"), opt("--derived-resource"))
    if opt("--id-map"):   # PDT-Vallex's vallex.changes: old frame id <TAB> new id | delete
        for line in open(opt("--id-map"), encoding="utf-8"):
            if not line.startswith("#") and "\t" in line:
                a, b = line.rstrip("\n").split("\t", 1)
                r.idmap[a] = b.strip()
    head = root.find(NS + "head")
    entries = []
    for i, lx in enumerate(root.iter(NS + "lexeme")):
        entries.append(r.entry(lx, natives[i] if i < len(natives) else None))
    if len(natives) != len(entries):
        r.report["native records not matched to lexemes"] = abs(len(natives) - len(entries))
    header = {"type": "header", "format": "lexjsonl", "version": "0.1",
              "resource": {"id": opt("--resource"),
                           "title": opt("--title", clean(head.findtext(NS + "title"))),
                           "version": clean(head.findtext(NS + "version")),
                           "langs": ["cs"], "source": opt("--source", src),
                           # the reflexive is part of a VALLEX headword: "nadchnout se", not "nadchnout"
                           "headword": ["lemma", "refl"],
                           "authors": [clean(a.text) for a in head.iter(NS + "author")]},
              "conversion": {"reader": "vallex2lex.py", "mapping": "vallex-default", "mapping_version": "0.1"},
              "ids": {"entry": "source lexeme id", "sense": "source lexical unit id", "slot": "<sense>/<functor>",
                      "form": "<entry>/f:<m-lemma>|Aspect=…", "example": "<sense>/x<ordinal>"},
              "vocab": {"pos": "https://universaldependencies.org/u/pos/",
                        "feats": "https://universaldependencies.org/u/feat/",
                        "functor": "FGD functors (PDT/VALLEX)"},
              "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in r.decl.items()}}
    # one file of a dictionary in several parts: its collection, its name within it, and the collection's description
    if opt("--parent"):
        res = header["resource"]
        res["parent"], res["part"] = opt("--parent"), opt("--part", opt("--resource").split("/")[-1])
        res["collection"] = {k: v for k, v in (("id", opt("--parent")), ("short_name", opt("--collection-name")),
                             ("title", res.get("title")), ("version", res.get("version")), ("authors", res.get("authors")),
                             ("url", opt("--url"))) if v}
    if opt("--licence"):
        header["resource"]["licence"] = opt("--licence")
    if opt("--url"):
        header["resource"]["url"] = opt("--url")
    if opt("--short-name"):
        header["resource"]["short_name"] = opt("--short-name")
    links = sorted({t for v in r.decl.values() for t in v.get("links", ())})
    if links:
        header["declares"].setdefault("entry", {})["links"] = links
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(header, ensure_ascii=False) + "\n")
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
