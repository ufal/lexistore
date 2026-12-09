#!/usr/bin/env python3
"""GeCzLex 1.0 (Czech-German Lexicon of Anaphoric Connectives, HTML distribution) -> lexjsonl 0.1 (prototype reader).

Usage:
  geczlex2lex.py GECZLEX_HTML_DIR OUT.lex.jsonl [--resource geczlex-1.0] [--czedlex czedlex-1.0]
                 [--url http://hdl.handle.net/11234/1-3075] [--report FILE.tsv]

GECZLEX_HTML_DIR is the distribution's HTML/ folder: list_cz.html, list_ge.html and connectives/c-*.html.
The lexicon is published only as HTML pages; they are generated and regular, so the reader takes them apart
with patterns on the class names.

Mapping (MAPPINGS.md §10):
- one page -> one entry, id = the page name (c-presto); `lang` cs or de from list_cz / list_ge.
  span.lemma -> `lemma`.
- span.lexlink CL (CzeDLex) -> `czedlex` link to `{resource: --czedlex, id: l-<name>}` (the CzeDLex page
  index-<name>.html; resolves when both are in one store). The DiMLex links (DL, span.exlink) are word searches
  on connective-lex.info: not mapped (lexjsonl stores no URI targets yet), kept in `native`.
- div.conn_usage_div -> sense (id `<entry>/s<n>`): span.conn_usage -> `relation` (a PDTB 3 sense,
  e.g. concession-arg2-as-denier), span.usage_note -> note (with the cataphoric form it names).
- span.complex_form (the translation equivalents of one sense) -> translation unit: `lemma`, `lang` (the
  other language), span.poss -> `x_pos` (as printed: DiMLex tags for German, CzeDLex words for Czech) and
  `pos` (UD) where every tag maps; a link to its own page -> `translation` link to that entry.
"""
import html
import json
import os
import re
import sys
from collections import Counter, defaultdict

UPOS = {"adverb": "ADV", "coord. conjunction": "CCONJ", "subord. conjunction": "SCONJ", "pronoun": "PRON",
        "particle": "PART", "konj": "CCONJ", "subj": "SCONJ", "konnadv": "ADV", "padv": "ADV",
        "praep": "ADP", "postp": "ADP"}


def strip(s):
    return re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", "", s or ""))).strip()


def spans(block, cls):
    """the inner HTML of every <span class=cls> in block, nested spans included"""
    out = []
    for m in re.finditer(rf'<span class="{cls}">', block):
        i, depth = m.end(), 1
        for t in re.finditer(r"<(/?)span\b[^>]*>", block[i:]):
            depth += -1 if t.group(1) else 1
            if depth == 0:
                out.append(block[i:i + t.start()])
                break
    return out


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0].rstrip("/"), argv[1]
    rid = opt("--resource", "geczlex-1.0")
    czedlex = opt("--czedlex", "czedlex-1.0")
    url = opt("--url", "http://hdl.handle.net/11234/1-3075")
    report = Counter()
    decl = defaultdict(lambda: defaultdict(set))

    lang_of = {}
    for lst, lang in (("list_cz.html", "cs"), ("list_ge.html", "de")):
        for m in re.finditer(r'href="connectives/(c-[^"]+)\.html"', open(f"{src}/{lst}", encoding="utf-8").read()):
            lang_of[m.group(1)] = lang

    entries = []
    for fn in sorted(os.listdir(f"{src}/connectives")):
        if not fn.endswith(".html"):
            continue
        eid = fn[:-5]
        page = open(f"{src}/connectives/{fn}", encoding="utf-8").read()
        lang = lang_of.get(eid)
        if not lang:
            report["pages in neither list (left out)"] += 1
            continue
        other = "de" if lang == "cs" else "cs"
        lemma = strip((spans(page, "lemma") or [""])[0])
        if not lemma:
            report["pages without a lemma (left out)"] += 1
            continue
        links = []
        for ll in spans(page, "lexlink"):
            m = re.search(r'href="([^"]+)"[^>]*>([^<]+)', ll)
            if not m:
                continue
            href, lab = html.unescape(m.group(1)), m.group(2).strip()
            cm = re.search(r"czedlex/index-([^/]+)\.html$", href)
            if lab == "CL" and cm:
                links.append({"type": "czedlex", "target": {"resource": czedlex, "id": f"l-{cm.group(1)}"}, "label": lemma})
            else:   # DL: a word search on connective-lex.info, kept in native only
                report[f"lexlink {lab} (not mapped)"] += 1
        units = []
        for n, div in enumerate(re.split(r'<div class="conn_usage_div">', page)[1:], 1):
            sid = f"{eid}/s{n}"
            props = {}
            rel = strip((spans(div, "conn_usage") or [""])[0])
            if rel:
                props["relation"] = rel
            texts = [{"type": "note", "value": strip(t), "lang": "en"} for t in spans(div, "usage_note") if strip(t)]
            trs = []
            for k, cf in enumerate(spans(div, "complex_form"), 1):
                pos_raw = strip((spans(cf, "poss") or [""])[0]).strip("()").strip()
                word = strip(re.sub(r'<span class="(poss|exlink)">.*', "", cf, flags=re.S))
                if not word:
                    report["translations without a word (left out)"] += 1
                    continue
                tp = {"lemma": word, "lang": other}
                if pos_raw:
                    tags = [t.strip() for t in pos_raw.split(",")]
                    tp["x_pos"] = pos_raw
                    ud = [UPOS.get(t) for t in tags]
                    if all(ud):
                        tp["pos"] = ud[0] if len(set(ud)) == 1 else sorted(set(ud))
                    else:
                        report["translation pos tags without a UD value: " + ", ".join(t for t, u in zip(tags, ud) if not u)] += 1
                tl = []
                pm = re.search(r'<a href="(c-[^"]+)\.html"', cf)
                if pm:
                    tl.append({"type": "translation", "target": pm.group(1), "label": word})
                u = {"kind": "translation", "id": f"{sid}/t{k}", "props": tp}
                if tl:
                    u["links"] = tl
                    decl["translation"]["links"].update(x["type"] for x in tl)
                decl["translation"]["props"].update(tp)
                trs.append(u)
                report["translations"] += 1
            s = {"kind": "sense", "id": sid, "props": props}
            if texts:
                s["texts"] = texts
                decl["sense"]["texts"].add("note")
            if trs:
                s["units"] = trs
                decl["sense"]["units"].add("translation")
            decl["sense"]["props"].update(props)
            units.append(s)
            report["senses"] += 1
        e = {"type": "entry", "id": eid, "props": {"lemma": lemma, "lang": lang}, "native": page}
        if units:
            e["units"] = units
            decl["entry"]["units"].add("sense")
        if links:
            e["links"] = links
            decl["entry"]["links"].update(x["type"] for x in links)
        decl["entry"]["props"].update(e["props"])
        entries.append(e)
        report[f"entries ({lang})"] += 1

    res = {"id": rid, "short_name": "GeCzLex 1.0",
           "title": "Czech–German Lexicon of Anaphoric Connectives 1.0 (GeCzLex 1.0)", "version": "1.0",
           "authors": ["Rysová, Kateřina", "Poláková, Lucie", "Rysová, Magdaléna", "Mírovský, Jiří"],
           "published": "Dec 2019", "langs": ["cs", "de"], "licence": "CC BY-NC-SA 4.0", "source": url, "url": url,
           "description": "An electronic resource for translation equivalents of Czech and German discourse "
                          "connectives: anaphoric connectives for both languages with their possible translations "
                          "documented in bilingual parallel corpora (not necessarily anaphoric), built on CzeDLex 0.6 "
                          "and DiMLex and interlinked by the PDTB 3 sense taxonomy and InterCorp translation statistics.",
           "citation": f"Kateřina Rysová, Lucie Poláková, Magdaléna Rysová, Jiří Mírovský: Lexicon of Czech and German "
                       f"Anaphoric Connectives. Data/software, Charles University, Prague, Czech Republic, {url}, Dec 2019."}
    h = {"type": "header", "format": "lexjsonl", "version": "0.1", "resource": res,
         "conversion": {"reader": "geczlex2lex.py", "mapping": "geczlex-default", "mapping_version": "0.1"},
         "ids": {"entry": "page name (c-presto)", "sense": "<entry>/s<n>", "translation": "<sense>/t<n>"},
         "vocab": {"pos": "https://universaldependencies.org/u/pos/", "relation": "PDTB 3 senses"},
         "declares": {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in decl.items()}}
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
