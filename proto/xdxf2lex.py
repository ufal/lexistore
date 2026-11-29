#!/usr/bin/env python3
"""XDXF -> lexjsonl 0.1 (prototype reader).

Usage:
  xdxf2lex.py FILE.xdxf OUT.lex.jsonl --resource ID [--lang ISO] [--lang-to ISO] [--title T] [--short-name S] [--licence L] [--citation C] [--url U]
              [--source URL] [--report FILE.tsv]

Mapping (MAPPINGS.md §4):
- ar -> entry; @id when present, else lemma#UPOS. Every k -> `lemma` (<opt> gives every variant, `~` is
  the parent headword); k/@reg -> `reg` (the dictionary's regularised form). A nested ar is its own entry;
  the parent gets a `subentry` link. info and co -> `note` texts. tr -> `pron`.
- def -> sense (n = @n, else the path 1, 1.2, …). A def holding only gr (and further defs) is not a sense:
  its gr applies to the defs inside. gr -> `pos` (UD, through the label table below or the file's own
  <abbreviations>), and `x_gr` keeps the label. pos is lifted to the entry when every sense has the same.
- deftext -> `definition` text; inline note -> `note` text; dtrn -> translation unit (lemma,
  lang = dtrn/@xml:lang, else lang-to); ex (ex_orig / ex_tran) -> example unit, with a translation
  unit for ex_tran.
- kref -> `see` link to the entry with that headword (or reg); several candidates -> one link each,
  `ambiguous`; none -> unresolved with the label. The position stays in the text's `refs`.
- etm -> etymology unit with the text; etym/@val -> etymology unit with `source_lang` (ISO 639 where known)
  and `x_etym`.
- Attribute labels as used by some projects: geo/@val -> `region` (list), categ/@val -> `domain`,
  usage abbr (fig., coll., …) -> `usage`.
- the article's XML is kept as `native`.
Nothing is guessed from running text: grammar abbreviations at the start of a definition stay in it.
"""
import json
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

# grammar labels -> UD pos (English abbreviations and the Spanish labels of TLEAM-style files)
GR = {"n.": "NOUN", "noun": "NOUN", "s.": "NOUN", "v.": "VERB", "verb": "VERB", "vt.": "VERB", "vi.": "VERB",
      "adj.": "ADJ", "a.": "ADJ", "adjective": "ADJ", "adv.": "ADV", "adverb": "ADV", "pron.": "PRON",
      "prep.": "ADP", "conj.": "CCONJ", "interj.": "INTJ", "num.": "NUM", "art.": "DET",
      "sustantivo": "NOUN", "verbo": "VERB", "adjetivo": "ADJ", "adverbio": "ADV", "interjección": "INTJ",
      "pronombre": "PRON", "preposición": "ADP", "conjunción": "CCONJ",
      "locución sustantiva": "NOUN", "locución verbal": "VERB", "locución adjetiva": "ADJ",
      "locución adverbial": "ADV", "locución interjectiva": "INTJ",
      "name": "PROPN", "proper noun": "PROPN", "det": "DET", "determiner": "DET", "symbol": "SYM"}
PHRASE = re.compile(r"^(locución|phrase|phr\.)", re.I)
USAGE = {"fig.": "figurative", "coll.": "colloquial", "colloq.": "colloquial", "inf.": "informal",
         "sl.": "slang", "arch.": "archaic", "obs.": "obsolete", "vulg.": "vulgar", "pej.": "pejorative"}
LANGS = {"mapudungún": "arn", "mapudungun": "arn", "quechua": "qu", "aimara": "ay", "aymara": "ay",
         "latín": "la", "latin": "la", "guaraní": "gn", "griego": "grc", "árabe": "ar", "francés": "fr",
         "inglés": "en", "italiano": "it", "portugués": "pt", "náhuatl": "nah"}
ISO3 = {"ENG": "en", "CES": "cs", "SPA": "es", "DEU": "de", "FRA": "fr", "RUS": "ru", "ITA": "it", "POR": "pt"}


def clean(s):
    return re.sub(r"\s+", " ", s or "").strip()


def text_of(el, skip=()):
    """the text of an element, leaving out child elements named in skip (their tails stay)"""
    out = [el.text or ""]
    for c in el:
        if c.tag not in skip:
            out.append(text_of(c, skip))
        out.append(c.tail or "")
    return "".join(out)


def variants(k):
    """every reading of a key with <opt> parts: with and without each"""
    forms = [""]
    def add(s):
        for i in range(len(forms)):
            forms[i] += s
    add(k.text or "")
    for c in k:
        if c.tag == "opt":
            forms = [f + x for f in forms for x in ("", text_of(c))]
        else:
            add(text_of(c))
        add(c.tail or "")
    return [clean(f) for f in dict.fromkeys(forms) if clean(f)]


class Reader:
    def __init__(self, resource, lang, lang_to, abbrs):
        self.resource, self.lang, self.lang_to, self.abbrs = resource, lang, lang_to, abbrs
        self.report = Counter()
        self.decl = defaultdict(lambda: defaultdict(set))
        self.ids = set()
        self.by_word = defaultdict(list)     # headword or reg -> entry ids, for kref
        self.pending = []                    # (link dict, label) to resolve after all entries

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
        for key, val, what in (("props", props, lambda v: v), ("texts", texts, lambda v: [t["type"] for t in v]),
                               ("units", units, lambda v: [x["kind"] for x in v]),
                               ("links", links, lambda v: [x["type"] for x in v])):
            if val:
                u[key] = val
                self.decl[kind][key].update(what(val))
        return u

    def pos_of(self, gr):
        """(UD pos or list, the label) of a gr element"""
        label = gr.get("val") or clean(text_of(gr))
        if not label:
            return None, None
        pos = []
        for part in re.split(r"\s*/\s*", label):
            p = GR.get(part.lower()) or GR.get(self.abbrs.get(part, "").lower())
            if p:
                pos.append(p)
            else:
                self.report[f"grammar label not mapped: {part}"] += 1
        return (pos if len(pos) > 1 else pos[0]) if pos else None, label

    def kref(self, label):
        link = {"type": "see", "target": None, "label": label}
        self.pending.append(link)
        return link

    def texts_and_refs(self, deftext, headword):
        """definition text without notes, notes, krefs (as links + refs), dtrns, inline examples"""
        defn = clean(text_of(deftext, skip=("note", "ex", "dtrn", "co")).replace("~", headword))
        notes = [clean(text_of(n)) for n in deftext.iter("note")] + [clean(text_of(c)) for c in deftext.iter("co")]
        links, refs = [], []
        for kr in deftext.iter("kref"):
            lab = clean(text_of(kr))
            if lab:
                lk = self.kref(lab)
                links.append(lk)
                at = defn.find(lab)
                if at >= 0:
                    refs.append({"start": at, "end": at + len(lab), "label": lab})
        return defn, [n for n in notes if n], links, refs, list(deftext.iter("dtrn")), [e for e in deftext if e.tag == "ex"]

    def example(self, ex, xid, headword):
        orig = ex.find("ex_orig")
        src = clean(text_of(orig if orig is not None else ex, skip=("ex_tran",)).replace("~", headword))
        units = []
        for j, tr in enumerate(ex.iter("ex_tran"), 1):
            units.append(self.unit("translation", f"{xid}/t{j}",
                                   texts=[{"type": "text", "value": clean(text_of(tr)), "lang": self.lang_to}]))
        return self.unit("example", xid, texts=[{"type": "text", "value": src, "lang": self.lang}], units=units)

    def sense(self, d, sid, n, headword, inherited_gr):
        props, texts, units, links = {}, [], [], []
        gr = d.find("gr")
        pos, label = self.pos_of(gr) if gr is not None else (None, None)
        if label is None and inherited_gr:
            pos, label = inherited_gr
        if label:
            props["x_gr"] = label
            if pos:
                props["pos"] = pos
            if PHRASE.match(label):
                props["phrase"] = True
        for g in d.findall("geo"):
            if g.get("val"):
                props["region"] = [clean(x) for x in g.get("val").split(",") if clean(x)]
        cats = [clean(c.get("val")) for c in d.findall("categ") if c.get("val")]
        if cats:
            props["domain"] = cats if len(cats) > 1 else cats[0]
        for e in d.findall("etym"):
            if e.get("val"):
                v = clean(e.get("val"))
                ep = {"x_etym": v}
                if LANGS.get(v.lower()):
                    ep["source_lang"] = LANGS[v.lower()]
                else:
                    self.report[f"etymon language not mapped: {v}"] += 1
                units.append(self.unit("etymology", f"{sid}/e{len(units) + 1}", ep))
        nx = 0
        for dt in d.findall("deftext"):
            for ab in dt.iter("abbr"):
                a = clean(text_of(ab))
                if a in USAGE or self.abbrs.get(a, "").lower() in USAGE.values():
                    props["usage"] = USAGE.get(a) or self.abbrs[a].lower()
                    props["x_abbr"] = a
            defn, notes, lks, refs, dtrns, exs = self.texts_and_refs(dt, headword)
            for j, tr in enumerate(dtrns, 1):
                lang = tr.get("{http://www.w3.org/XML/1998/namespace}lang") or self.lang_to
                tp = {"lemma": clean(text_of(tr))}
                if lang:
                    tp["lang"] = lang
                units.append(self.unit("translation", f"{sid}/t{j}", tp))
            # a deftext that is only a translation (and a usage abbr) stays a translation.
            # a gloss beside <dtrn> is a definition too; the abbr is already `usage`.
            gloss = clean(text_of(dt, skip=("note", "ex", "dtrn", "co", "abbr")).replace("~", headword)) if dtrns else defn
            if gloss:
                t = {"type": "definition", "value": gloss}
                if refs:
                    t["refs"] = refs
                texts.append(t)
            texts += [{"type": "note", "value": x} for x in notes]
            links += lks
            for ex in exs:
                nx += 1
                units.append(self.example(ex, f"{sid}/x{nx}", headword))
        for ex in d.findall("ex"):
            nx += 1
            units.append(self.example(ex, f"{sid}/x{nx}", headword))
        for j, sub in enumerate(d.findall("def"), 1):
            units.append(self.sense(sub, f"{sid}.{j}", sub.get("n") or f"{n}.{j}", headword, None))
        return self.unit("sense", sid, props, texts, units, links, n=n)

    def senses(self, ar, eid, headword):
        """the senses of an article; a def with only gr (and defs) passes its gr down"""
        out, i = [], 0
        for d in ar.findall("def"):
            inner = d.findall("def")
            if inner and d.find("deftext") is None and d.find("ex") is None:
                gr = d.find("gr")
                g = self.pos_of(gr) if gr is not None else None
                for sub in inner:
                    i += 1
                    out.append(self.sense(sub, f"{eid}/s{i}", sub.get("n") or str(i), headword, g))
            else:
                i += 1
                out.append(self.sense(d, f"{eid}/s{i}", d.get("n") or str(i), headword, None))
        return out

    def entry(self, ar, parent_word=None):
        """the entry of an article and of its nested articles, in document order"""
        lemmas, regs = [], []
        for k in ar.findall("k"):
            for v in variants(k):
                lemmas.append(v.replace("~", parent_word) if parent_word else v)
            if k.get("reg") and clean(k.get("reg")) not in regs:
                regs.append(clean(k.get("reg")))
        if not lemmas:
            self.report["article without k (skipped)"] += 1
            return []
        lemmas = list(dict.fromkeys(lemmas))
        headword = lemmas[0]
        lang = ar.get("{http://www.w3.org/XML/1998/namespace}lang") or self.lang
        props = {"lemma": lemmas if len(lemmas) > 1 else headword, "lang": lang}
        if regs and regs != [headword]:
            props["reg"] = regs if len(regs) > 1 else regs[0]
        tr = ar.find("tr")
        if tr is not None and clean(text_of(tr)):
            props["pron"] = clean(text_of(tr))
        base = ar.get("id")
        eid = self.uid(base or headword)      # lemma#UPOS once pos is known: see below
        texts = [{"type": "note", "value": clean(text_of(x))} for x in ar.findall("info") + ar.findall("co") if clean(text_of(x))]
        units = self.senses(ar, eid, headword)
        for j, et in enumerate(ar.findall("etm"), 1):
            units.append(self.unit("etymology", f"{eid}/e{j}", texts=[{"type": "text", "value": clean(text_of(et))}]))
        # pos (with its label) is a property of the word when all senses agree
        ps = [json.dumps([u.get("props", {}).get(k) for k in ("pos", "x_gr", "phrase")]) for u in units if u["kind"] == "sense"]
        if ps and len(set(ps)) == 1 and json.loads(ps[0])[0] is not None:
            for k, v in zip(("pos", "x_gr", "phrase"), json.loads(ps[0])):
                if v is not None:
                    props[k] = v
            for u in units:
                if u["kind"] == "sense":
                    for k in ("pos", "x_gr", "phrase"):
                        u["props"].pop(k, None)
                    if not u["props"]:
                        del u["props"]
        if not base and "pos" in props and isinstance(props["pos"], str):
            self.ids.discard(eid)
            new = self.uid(f"{headword}#{props['pos']}")
            units = json.loads(json.dumps(units).replace(json.dumps(eid + "/")[:-1], json.dumps(new + "/")[:-1]))
            eid = new
        out, links = [], []
        for sub in ar.findall("ar"):
            subs = self.entry(sub, headword)
            if subs:
                links.append({"type": "subentry", "target": subs[0]["id"]})
                out += subs
        e = {"type": "entry", "id": eid, "props": props}
        if texts:
            e["texts"] = texts
            self.decl["entry"]["texts"].update(t["type"] for t in texts)
        if units:
            e["units"] = units
            self.decl["entry"]["units"].update(u["kind"] for u in units)
        if links:
            e["links"] = links
        e["native"] = ET.tostring(ar, encoding="unicode").strip()
        self.decl["entry"]["props"].update(props)
        for w in lemmas + regs:
            self.by_word[w.lower()].append(eid)
        self.report["entries"] += 1
        return [e] + out

    def resolve(self):
        """kref targets by headword (or reg); several candidates -> one link each"""
        for lk in self.pending:
            cands = list(dict.fromkeys(self.by_word.get(lk["label"].lower(), [])))
            if not cands:
                lk["unresolved"] = True
                self.report["kref without a matching entry (unresolved)"] += 1
            else:
                lk["target"] = cands[0]
                if len(cands) > 1:
                    lk["ambiguous"] = True
                    lk["_more"] = cands[1:]
                    self.report["kref with several candidate entries"] += 1


def expand_ambiguous(units_or_entry):
    """replace a link marked _more by one link per candidate"""
    if isinstance(units_or_entry, dict):
        if "links" in units_or_entry:
            new = []
            for lk in units_or_entry["links"]:
                more = lk.pop("_more", [])
                new.append(lk)
                new += [dict(lk, target=t) for t in more]
            units_or_entry["links"] = new
        for u in units_or_entry.get("units", []):
            expand_ambiguous(u)


def _inline(el):
    """the text of an element, with the markup it carries as text (XDXF escapes <i> in titles) kept"""
    return re.sub(r"\s+", " ", "".join(el.itertext())).strip() if el is not None else ""


def describe(meta):
    """what an XDXF file says about the dictionary (meta_info), as resource header fields (LEXJSONL-SPEC §2.1).
    Only what the file states; empty elements are left out, nothing is added."""
    if meta is None:
        return {}
    t = lambda tag: _inline(meta.find(tag))   # noqa: E731
    d = {"short_name": t("title"), "title": t("full_title") or t("title"),
         "authors": [_inline(a) for a in meta.iter("author") if _inline(a)],
         "year": t("original_date"), "place": t("publishing_place"), "publisher": t("publisher"),
         "published": t("publishing_date"), "edition": t("dict_edition"),
         "region": t("geo"), "remarks": t("remarks"), "description": t("description"), "project": t("project_name")}
    if d["published"] == d["year"]:
        d.pop("published")
    if d["short_name"] == d["title"]:
        d.pop("short_name")
    geo = meta.find("geo")
    if geo is not None and geo.get("iso"):
        d["region_code"] = geo.get("iso")
    a = meta.find("dict_src_url/a")
    if a is not None and a.get("href"):
        d["url"], d["url_label"] = a.get("href"), _inline(a)
    contrib = []
    for role in ("transcription", "revision"):
        name, date = t(f"{role}_author"), t(f"{role}_date")
        if name:
            contrib.append({k: v for k, v in (("role", role), ("name", name), ("date", date)) if v})
    if contrib:
        d["contributors"] = contrib
    return {k: v for k, v in d.items() if v not in ("", [], None)}


def main(argv):
    if len(argv) < 2 or "--resource" not in argv:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0], argv[1]
    root = ET.parse(src).getroot()
    meta = root.find("meta_info")
    abbrs = {}
    for ad in root.iter("abbr_def"):
        for k in ad.findall("abbr_k"):
            abbrs[clean(text_of(k))] = clean(ad.findtext("abbr_v"))
    lang = opt("--lang") or ISO3.get((root.get("lang_from") or "").upper()) or "und"
    lang_to = opt("--lang-to") or ISO3.get((root.get("lang_to") or "").upper())
    r = Reader(opt("--resource"), lang, lang_to, abbrs)
    entries = []
    for ar in root.find("lexicon").findall("ar"):
        entries += r.entry(ar)
    r.resolve()
    for e in entries:
        expand_ambiguous(e)
    desc = describe(meta)
    links = sorted({lk["type"] for e in entries for lk in e.get("links", [])} |
                   {t for v in r.decl.values() for t in v.get("links", ())})
    header = {"type": "header", "format": "lexjsonl", "version": "0.1",
              "resource": {"id": opt("--resource"), **desc,
                           "langs": [x for x in (lang, lang_to) if x], "source": opt("--source", src)},
              "conversion": {"reader": "xdxf2lex.py", "mapping": "xdxf-default", "mapping_version": "0.1"},
              "ids": {"entry": "ar/@id, else lemma#UPOS", "sense": "<entry>/s<path>", "example": "<sense>/x<ordinal>",
                      "translation": "<parent>/t<ordinal>", "etymology": "<parent>/e<ordinal>"},
              "vocab": {"pos": "https://universaldependencies.org/u/pos/"},
              "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in r.decl.items()}}
    for k in ("title", "short_name", "licence", "citation", "url"):    # what the command line says wins
        if opt("--" + k.replace("_", "-")):
            header["resource"][k] = opt("--" + k.replace("_", "-"))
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
