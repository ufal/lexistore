#!/usr/bin/env python3
"""Universal Derivations 1.1 (UDer) -> lexjsonl 0.1, one file per dataset (prototype reader).

Usage:
  uder2lex.py UDER_DIR OUTDIR [--only NAME ...] [--skip NAME ...]

UDER_DIR is the unpacked UDer-1.1/ folder: one folder per dataset (la-WFL) with UDer-1.1-<name>.tsv.gz, README.md
and LICENSE. Every dataset is in the DeriNet 2 format and is read by derinet2lex.convert() (MAPPINGS.md §13-14).
Default --skip cs-DeriNet: DeriNet has a store of its own in a newer version (derinet2lex.py). The CELEX
datasets (de-GCelex, en-ECelex, nl-DCelex) hold only build scripts (CELEX is not free) and are left out.

Per dataset (MAPPINGS.md §14): resource id uder-1.1/<name>, part of the collection uder-1.1; `lang` from the
folder name (sh -> hbs); the name and version as DeriSearch gives them; the licence from UDer's licence table
(each dataset has its own); description and citation from the dataset's README. la-WFL writes vowel length
on homographs as a\\" (long) and a\\' (short): lemma gets ā / ă, the WFL spelling goes into x_wfl_lemma.
"""
import os
import re
import sys
import unicodedata

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from derinet2lex import convert   # noqa: E402

URL = "http://hdl.handle.net/11234/1-3247"
LANG = {"sh": "hbs"}
# la-WFL marks vowel length on homographs: a\" long, a\' short (acci\"do 'cut' vs acci\'do 'fall')
LONG, SHORT = "\u0304", "\u0306"


def wfl_spell(lemma):
    """la-WFL notation -> Unicode: a\" -> ā, a\' -> ă (NFC); the WFL spelling stays in x_wfl_lemma"""
    return unicodedata.normalize("NFC", lemma.replace('\\"', LONG).replace("\\'", SHORT))
# the UDer 1.1 licence table (https://lindat.mff.cuni.cz/repository/static/licence-UDer-1.1.html)
LICENCE = {
    "ca-EtymWordNetCA": "CC BY-SA 3.0", "cs-DeriNet": "CC BY-NC-SA 3.0", "cs-EtymWordNetCS": "CC BY-SA 3.0",
    "de-DErivBase": "CC BY-SA 3.0", "en-CatVar": "OSL-1.1", "en-WordNet": "CC BY-NC-SA 3.0",
    "es-DeriNetES": "CC BY-NC-SA 3.0", "et-EstWordNet": "CC BY-SA 3.0", "fa-DeriNetFA": "CC BY-NC-SA 4.0",
    "fi-FinnWordNet": "CC BY-SA 4.0", "fr-Demonette": "CC BY-NC-SA 3.0", "gd-EtymWordNetGD": "CC BY-SA 3.0",
    "hr-CroDeriV": "CC BY-NC-SA 3.0", "hr-DerivBaseHR": "CC BY-SA 3.0", "it-DerIvaTario": "CC BY-SA 4.0",
    "la-WFL": "CC BY-NC-SA 4.0", "pl-EtymWordNetPL": "CC BY-SA 3.0", "pl-PolishWFN": "CC BY-NC-SA 3.0",
    "pt-EtymWordNetPT": "CC BY-SA 3.0", "pt-NomLexPT": "CC BY-SA 4.0", "ru-DerivBaseRU": "Apache-2.0",
    "ru-DeriNetRU": "CC BY-NC-SA 4.0", "ru-EtymWordNetRU": "CC BY-SA 3.0", "ru-GoldenCompoundAnalyses": "CC BY-NC 4.0",
    "sh-EtymWordNetSH": "CC BY-SA 3.0", "sl-Sloleks": "CC BY-NC-SA 4.0", "sv-EtymWordNetSV": "CC BY-SA 3.0",
    "tr-EtymWordNetTR": "CC BY-SA 3.0"}
# the names DeriSearch uses for the datasets (name, version)
NAME = {
    "CatVar": ("CatVar", "2.1"), "WordNet": ("The Morpho-Semantic Database", "1.0"), "CroDeriV": ("CroDeriv", "0.9"),
    "DerivBaseHR": ("DerivBase.HR", "1.0"), "DeriNet": ("DeriNet", ""), "DErivBase": ("DErivBase", "2.0"),
    "DeriNetES": ("DeriNet.ES", "0.6"), "EstWordNet": ("EstWordNet", "2.4"), "DeriNetFA": ("DeriNet.FA", "0.5"),
    "FinnWordNet": ("FinnWordNet", "2.0"), "Demonette": ("Démonette", "1.2"), "DerIvaTario": ("DerIvaTario", "1.0"),
    "WFL": ("Word Formation Latin", "2019"), "PolishWFN": ("Polish Word-Formation Network", "0.5"),
    "NomLexPT": ("NomLex-PT", "2014"), "DerivBaseRU": ("DErivBase.RU", "1.0"), "DeriNetRU": ("DeriNet.RU", "0.5"),
    "GoldenCompoundAnalyses": ("Golden Compound Analyses", "1.1"), "Sloleks": ("Sloleks", "2.0")}
COLLECTION = {
    "id": "uder-1.1", "short_name": "Universal Derivations 1.1", "title": "Universal Derivations v1.1",
    "authors": ["Kyjánek, Lukáš", "Žabokrtský, Zdeněk", "Vidra, Jonáš", "Ševčíková, Magda"], "published": "2021-09-30",
    "url": URL, "licence": "Universal Derivations v1.1 License Agreement (each resource has its own licence)",
    "description": "A collection of harmonised lexical networks capturing word-formation, especially derivational "
                   "relations, in a cross-linguistically consistent annotation scheme for many languages, based on a "
                   "rooted tree structure in which nodes correspond to lexemes and edges to derivational relations or "
                   "compounding.",
    "citation": f"Kyjánek, Lukáš; Žabokrtský, Zdeněk; Vidra, Jonáš; Ševčíková, Magda: Universal Derivations v1.1. "
                f"LINDAT/CLARIAH-CZ digital library at ÚFAL MFF UK, {URL}, 2021."}


def section(md, title):
    m = re.search(rf"^#+\s*{title}\s*\n(.*?)(?=^#\s|\Z)", md, re.S | re.M)
    return m.group(1).strip() if m else ""


def plain(s):
    s = re.sub(r"```.*?```", "", s, flags=re.S)
    s = re.sub(r"\[([^\]]+)\]\(([^)]+)\)", r"\1 (\2)", s)
    return re.sub(r"\s+", " ", s).strip()


def describe(name, readme):
    lang, part = name.split("-", 1)
    title, version = NAME.get(part, ("Etymological WordNet", "2013") if part.startswith("EtymWordNet") else (part, ""))
    short = f"{title} {version}".strip()
    res = {"id": f"uder-1.1/{name}", "parent": "uder-1.1", "part": part, "collection": COLLECTION,
           "short_name": short, "title": f"{short}: Universal Derivations 1.1 version",
           "langs": [LANG.get(lang, lang)], "licence": LICENCE[name], "source": URL, "url": URL}
    if version:
        res["version"] = version
    summary = plain(section(readme, "Summary"))
    intro = plain(section(readme, "Introduction").split("\n\n")[0])
    desc = " ".join(x for x in (summary, intro) if x)
    if desc:
        res["description"] = desc
    refs = section(readme, "References")
    m = re.search(r"please use this:\s*\n+\s*\*\s*(.+?)(?:\n\s*\n|\n\s*\*|\Z)", refs, re.S)
    if m:
        res["citation"] = plain(m.group(1))
    return res


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    src, outdir = argv[0].rstrip("/"), argv[1]
    only = argv[argv.index("--only") + 1:] if "--only" in argv else []
    only = [x for x in only if not x.startswith("--")]
    skip = argv[argv.index("--skip") + 1:] if "--skip" in argv else ["cs-DeriNet"]
    skip = [x for x in skip if not x.startswith("--")]
    os.makedirs(outdir, exist_ok=True)
    for name in sorted(os.listdir(src)):
        d = f"{src}/{name}"
        data = [f for f in os.listdir(d) if f.endswith(".tsv.gz")] if os.path.isdir(d) else []
        if not data or name in skip or (only and name not in only):
            if os.path.isdir(d) and not data:
                print(f"         {name}: no data (scripts only), left out")
            continue
        readme = open(f"{d}/README.md", encoding="utf-8").read() if os.path.isfile(f"{d}/README.md") else ""
        res = describe(name, readme)
        wfl = name == "la-WFL"
        rep = convert(f"{d}/{data[0]}", f"{outdir}/{name}.lex.jsonl", res, res["langs"][0], mapping="uder-1.1",
                      spell=wfl_spell if wfl else None, raw_field="x_wfl_lemma" if wfl else None)
        print(f"{rep['entries']:8} {name}\t" + "; ".join(f"{k} {v}" for k, v in sorted(rep.items()) if k != "entries" and v))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
