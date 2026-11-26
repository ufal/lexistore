#!/usr/bin/env python3
"""UniSegments (.useg) -> lexjsonl 0.1 (prototype reader).

Usage:
  useg2lex.py UniSegments-1.5-public.tar.gz OUTDIR [--only NAME ...]

One output file per dataset: OUTDIR/<dataset>.lex.jsonl, plus OUTDIR/report.tsv with
per-dataset counts and data notes (for the UniSeg maintainers; nothing is fixed).

Mapping (see ../README.md §3.1 and ../LEXJSONL-SPEC.md):
- entry = (lemma, UPOS) within a dataset; rows without a lemma ('_', '', UNK, NULL) become
  word-form entries (lemma = form, x_lemma_missing).
- a row with form == lemma and no feature information gives the entry's own segmentation;
  every other row becomes a `form` unit.
- rows with UPOS X are attached to the entry with the same lemma when exactly one other
  UPOS exists for that lemma (Morphynet puts number in the POS column there).
- morphs become `component` units; morph type -> position / function where the value is
  unambiguous, the source type is kept as x_type.
- features: UD_feats as is; UniMorph (morphynet_feats) mapped to UD; anything else x_<key>.
- parent_lemma -> derived-from link, resolved by lemma within the dataset.
"""
import json
import re
import sys
import tarfile
from collections import Counter, defaultdict
from pathlib import Path

HANDLE = "http://hdl.handle.net/11234/1-6130"
NO_LEMMA = {"_", "", "UNK", "NULL"}

# ISO 639-3 -> shortest BCP 47 tag
BCP47 = {"bel": "be", "ben": "bn", "cat": "ca", "ces": "cs", "deu": "de", "ell": "el", "eng": "en",
         "epo": "eo", "fas": "fa", "fin": "fi", "fra": "fr", "hbs": "hbs", "hin": "hi", "hrv": "hr",
         "hun": "hu", "hye": "hy", "ita": "it", "kan": "kn", "kpv": "kpv", "lat": "la", "mal": "ml",
         "mar": "mr", "mdf": "mdf", "mhr": "mhr", "mon": "mn", "myv": "myv", "nbl": "nr", "nso": "nso",
         "pol": "pl", "por": "pt", "rus": "ru", "sot": "st", "spa": "es", "ssw": "ss", "swe": "sv",
         "tel": "te", "tgk": "tg", "tsn": "tn", "tso": "ts", "udm": "udm", "uig": "ug", "ukr": "uk",
         "ven": "ve", "xho": "xh", "zho": "zh", "zul": "zu"}

# morph type -> (position, function); values not listed map to nothing (kept only as x_type)
POSITION = {"root": "root", "stem": "stem", "prefix": "prefix", "suffix": "suffix",
            "ending": "ending", "interfix": "interfix", "infix": "infix"}
FUNCTION = {"infl": "inflectional", "deri": "derivational"}

# UniMorph -> UD (the subset that occurs in Morphynet)
UNIMORPH = {
    "NOM": ("Case", "Nom"), "GEN": ("Case", "Gen"), "DAT": ("Case", "Dat"), "ACC": ("Case", "Acc"),
    "VOC": ("Case", "Voc"), "INS": ("Case", "Ins"), "INST": ("Case", "Ins"),
    "ABL": ("Case", "Abl"), "ALL": ("Case", "All"), "ADE": ("Case", "Ade"), "ELA": ("Case", "Ela"),
    "ILL": ("Case", "Ill"), "INE": ("Case", "Ine"), "PRT": ("Case", "Par"), "TRANS": ("Case", "Tra"),
    "FRML": ("Case", "Ess"), "ABE": ("Case", "Abe"), "COM": ("Case", "Com"), "INSTR": ("Case", "Ins"),
    "SG": ("Number", "Sing"), "PL": ("Number", "Plur"), "DU": ("Number", "Dual"),
    "MASC": ("Gender", "Masc"), "FEM": ("Gender", "Fem"), "NEUT": ("Gender", "Neut"),
    "ANIM": ("Animacy", "Anim"), "INAN": ("Animacy", "Inan"),
    "1": ("Person", "1"), "2": ("Person", "2"), "3": ("Person", "3"),
    "PRS": ("Tense", "Pres"), "PST": ("Tense", "Past"), "FUT": ("Tense", "Fut"),
    "IND": ("Mood", "Ind"), "SBJV": ("Mood", "Sub"), "IMP": ("Mood", "Imp"), "COND": ("Mood", "Cnd"),
    "PFV": ("Aspect", "Perf"), "IPFV": ("Aspect", "Imp"),
    "DEF": ("Definite", "Def"), "INDF": ("Definite", "Ind"),
    "CMPR": ("Degree", "Cmp"), "SPRL": ("Degree", "Sup"), "RL": ("Degree", "Sup"),
    "ACT": ("Voice", "Act"), "PASS": ("Voice", "Pass"),
    "NFIN": ("VerbForm", "Inf"), "V.PTCP": ("VerbForm", "Part"), "V.CVB": ("VerbForm", "Conv"),
    "V.MSDR": ("VerbForm", "Vnoun"),
    # composite local cases (Finnic, Hungarian): must be looked up before splitting on "+"
    "IN+ESS": ("Case", "Ine"), "IN+ABL": ("Case", "Ela"), "IN+ALL": ("Case", "Ill"),
    "AT+ESS": ("Case", "Ade"), "AT+ABL": ("Case", "Abl"), "AT+ALL": ("Case", "All"),
    "PRIV": ("Case", "Abe"),
    "REFL": ("Reflex", "Yes"), "POT": ("Mood", "Pot"), "POS": ("Degree", "Pos"),
    "FORM": ("Polite", "Form"), "INFM": ("Polite", "Infm"),
}
# possessor (UniMorph PSS…) -> UD layered features
PSOR = {"PSS1S": (("Person[psor]", "1"), ("Number[psor]", "Sing")),
        "PSS2S": (("Person[psor]", "2"), ("Number[psor]", "Sing")),
        "PSS1P": (("Person[psor]", "1"), ("Number[psor]", "Plur")),
        "PSS2P": (("Person[psor]", "2"), ("Number[psor]", "Plur")),
        "PSS3": (("Person[psor]", "3"),)}
# UniMorph part-of-speech tags inside feature strings: POS comes from the UPOS column, so they are skipped
UM_POS = {"N", "V", "ADJ", "ADV", "PRO", "PROPN", "NUM", "ART", "DET", "ADP", "CONJ", "INTJ", "PART"}
# plain ESS is the locative in the Slavic Morphynet data, the essive elsewhere
SLAVIC = {"ces", "slk", "pol", "rus", "ukr", "bel", "hbs", "hrv", "srp", "slv", "bul", "mkd"}
UD_FEATURES = {"Case", "Number", "Gender", "Animacy", "Person", "Tense", "Mood", "Aspect", "Definite",
               "Degree", "Voice", "VerbForm", "Polarity", "PronType", "NumType", "Poss", "Reflex",
               "Person[psor]", "Number[psor]", "Polite"}
UD_VALUE = re.compile(r"^[A-Z0-9][A-Za-z0-9]*(,[A-Z0-9][A-Za-z0-9]*)*$")


def read_licences(tar):
    """dataset name -> licence, from the collection README table"""
    lic = {}
    for m in tar:
        if m.name.endswith("doc/README.md"):
            for line in tar.extractfile(m).read().decode().splitlines():
                c = [x.strip() for x in line.split("|")]
                if len(c) > 9 and re.fullmatch(r"[a-z]{3}", c[1]):
                    lic[f"{c[1]}-{c[3]}"] = c[9]
    return lic


def xval(v):
    return v if isinstance(v, (str, int, float, bool)) else json.dumps(v, ensure_ascii=False)


def unimorph_tags(value, iso):
    """UniMorph feature string -> [(UD feature, value) or (None, unmapped tag)]"""
    out = []
    for chunk in re.split(r"[;|]", value):
        if not chunk:
            continue
        if chunk in UNIMORPH:
            out.append(UNIMORPH[chunk])
            continue
        for t in re.split(r"[+\s]", chunk):
            if t in UNIMORPH:
                out.append(UNIMORPH[t])
            elif t in PSOR:
                out.extend(PSOR[t])
            elif t in UM_POS:
                continue
            elif t == "ESS":
                out.append(("Case", "Loc" if iso in SLAVIC else "Ess"))
            elif t:
                out.append((None, t))
    return out


def map_feats(j, props, notes, iso):
    """features of one row into props (UD names) and x_ keys"""
    if j.get("UD_feats"):
        for kv in j["UD_feats"].split("|"):
            if "=" in kv:
                k, v = kv.split("=", 1)
                props[k] = v
        if any("=" not in kv for kv in j["UD_feats"].split("|")):
            props["x_UD_feats"] = j["UD_feats"]     # kept only when it is more than the features above
    for key in ("morphynet_feats", "morphynet_pos"):
        if j.get(key):
            props[f"x_{key}"] = j[key]
            for k, v in unimorph_tags(j[key], iso):
                if k:
                    props.setdefault(k, v)
                elif key == "morphynet_feats":
                    notes[f"unmapped UniMorph tag {v}"] += 1
    for k, v in j.items():
        if k in ("segmentation", "UD_feats", "morphynet_feats", "morphynet_pos", "parent_lemma",
                 "annot_name", "PPM", "trans_en", "trans_ru"):
            continue
        if k in UD_FEATURES and isinstance(v, str) and UD_VALUE.match(v):
            props.setdefault(k, v)
        props[f"x_{k}"] = xval(v)


def has_feats(j):
    return any(k in j for k in ("UD_feats", "morphynet_feats", "morpho_tags", "case", "Case",
                                "number", "Number", "AnnCorra_tag"))


def components(form, segs, base_id):
    out = []
    for i, s in enumerate(segs, 1):
        span = s.get("span") or []
        props = {}
        surface = s.get("morph") or "".join(form[p] for p in span if p < len(form))
        if surface:
            props["morph"] = surface
        if s.get("morpheme"):
            props["morpheme"] = s["morpheme"]
        t = s.get("type")
        if t:
            if POSITION.get(t) != t:                 # a source value equal to the canonical one is not repeated
                props["x_type"] = t
            if t in POSITION:
                props["position"] = POSITION[t]
            if t in FUNCTION:
                props["function"] = FUNCTION[t]
        for k, v in s.items():
            if k not in ("span", "morph", "morpheme", "type"):
                props[f"x_{k}"] = xval(v)
        u = {"kind": "component", "id": f"{base_id}/c{i}", "props": props}
        if span:
            u["span"] = span
        out.append(u)
    return out


def feats_key(props):
    return "|".join(f"{k}={props[k]}" for k in sorted(props) if k in UD_FEATURES)


def convert(name, lines, licence, outdir):
    notes = Counter()
    iso = name.split("-")[0]
    lang = BCP47.get(iso, iso)
    rows, seen = [], set()
    annot = Counter()
    for raw in lines:
        raw = raw.rstrip("\n")
        if not raw:
            continue
        c = raw.split("\t")
        if len(c) < 5:
            notes["row with fewer than 5 columns (skipped)"] += 1
            continue
        if raw in seen:
            notes["duplicate row (kept once)"] += 1
            continue
        seen.add(raw)
        try:
            j = json.loads(c[4])
        except json.JSONDecodeError:
            notes["row with invalid JSON (skipped)"] += 1
            continue
        annot[j.get("annot_name")] += 1
        rows.append((c[0], c[1], c[2], j, raw))
    # annot_name: drop when it is the dataset constant
    const_annot = annot.most_common(1)[0][0] if annot and annot.most_common(1)[0][1] == len(rows) else None

    # group rows into entries
    groups = defaultdict(list)          # (headword, upos, wordform?) -> rows
    for form, lemma, upos, j, raw in rows:
        if lemma in NO_LEMMA:
            groups[(form, upos, True)].append((form, lemma, upos, j, raw))
        else:
            groups[(lemma, upos, False)].append((form, lemma, upos, j, raw))
    # UPOS X rows: attach to the only other UPOS of that lemma
    by_lemma = defaultdict(list)
    for (hw, upos, wf) in groups:
        if not wf:
            by_lemma[hw].append(upos)
    for (hw, upos, wf) in list(groups):
        if upos == "X" and not wf:
            others = [u for u in by_lemma[hw] if u != "X"]
            if len(others) == 1:
                groups[(hw, others[0], False)].extend(groups.pop((hw, upos, wf)))
                notes["UPOS X rows attached to the lemma's only other UPOS"] += 1

    entries, ids, lemma_index = [], set(), defaultdict(list)
    for (hw, upos, wf), grp in groups.items():
        eid = f"{hw}#{upos}"
        n = 2
        while eid in ids:
            eid = f"{hw}#{upos}~{n}"
            n += 1
        ids.add(eid)
        props = {"lemma": hw, "pos": upos, "lang": lang}
        if wf:
            props["x_lemma_missing"] = True
        units, links, fids = [], [], set()
        own_done = False
        parents = []
        for form, lemma, rupos, j, raw in grp:
            segs = j.get("segmentation") or []
            if j.get("parent_lemma") and j["parent_lemma"] not in parents:
                parents.append(j["parent_lemma"])
            rprops = {}
            map_feats(j, rprops, notes, iso)
            if rupos != upos:
                rprops["x_upos"] = rupos
            if j.get("PPM") not in (None, ""):
                try:
                    rprops["frequency"] = float(j["PPM"])
                except ValueError:
                    rprops["x_PPM"] = str(j["PPM"])
            if j.get("annot_name") and j["annot_name"] != const_annot:
                rprops["x_annot_name"] = j["annot_name"]
            trans = [(k[-2:], j[k]) for k in ("trans_en", "trans_ru") if j.get(k)]
            if form == (lemma if not wf else form) and not has_feats(j) and not own_done:
                own_done = True
                units[:0] = components(form, segs, eid)
                props.update({k: v for k, v in rprops.items() if k not in props})
                target = units
                tparent = eid
            else:
                fid = f"{eid}/f:{form}|{feats_key(rprops)}"
                n = 2
                while fid in fids:
                    fid = f"{eid}/f:{form}|{feats_key(rprops)}~{n}"
                    n += 1
                fids.add(fid)
                fu = {"kind": "form", "id": fid, "props": {"form": form, **rprops}}
                comps = components(form, segs, fid)
                if comps:
                    fu["units"] = comps
                units.append(fu)
                target = units
                tparent = eid
            for i, (tl, tv) in enumerate(trans, 1):
                tid = f"{tparent}/t{tl}"
                if not any(u["id"] == tid for u in target):
                    target.append({"kind": "translation", "id": tid,
                                   "texts": [{"type": "text", "value": tv, "lang": tl}]})
        entry = {"type": "entry", "id": eid, "props": props}
        if units:
            entry["units"] = units
        entry["native"] = "\n".join(r[4] for r in grp)
        entries.append((entry, parents))
        if not wf:
            lemma_index[hw].append(eid)

    # resolve derived-from by lemma within the dataset
    for entry, parents in entries:
        links = []
        for p in parents:
            cands = lemma_index.get(p, [])
            if len(cands) == 1:
                links.append({"type": "derived-from", "target": cands[0], "label": p})
            elif cands:
                notes["derived-from ambiguous (several entries with that lemma)"] += 1
                links += [{"type": "derived-from", "target": c, "label": p, "ambiguous": True} for c in cands]
            else:
                notes["derived-from unresolved (parent lemma not in dataset)"] += 1
                links.append({"type": "derived-from", "target": None, "label": p, "unresolved": True})
        if links:
            entry["links"] = links

    # declares
    decl = defaultdict(lambda: {"props": set(), "texts": set(), "units": set(), "links": set()})

    def scan(node, kind):
        d = decl[kind]
        d["props"].update(node.get("props", {}))
        d["texts"].update(t["type"] for t in node.get("texts", []))
        d["links"].update(link["type"] for link in node.get("links", []))
        for u in node.get("units", []):
            d["units"].add(u["kind"])
            scan(u, u["kind"])
    for entry, _ in entries:
        scan(entry, "entry")
    declares = {k: {kk: sorted(vv) for kk, vv in v.items() if vv} for k, v in decl.items()}

    header = {"type": "header", "format": "lexjsonl", "version": "0.1",
              "resource": {"id": f"unisegments-1.5/{name}", "parent": "unisegments-1.5",
                           "title": f"UniSegments 1.5: {name.split('-', 1)[-1]}", "part": name.split("-", 1)[-1],
                           "collection": {"id": "unisegments-1.5", "short_name": "UniSegments 1.5",
                                          "title": "UniSegments 1.5", "url": HANDLE},
                           "langs": [lang], "source": HANDLE, **({"licence": licence} if licence else {})},
              "conversion": {"reader": "useg2lex.py", "mapping": "uniseg-generic", "mapping_version": "0.1",
                             "constant_annot_name": const_annot},
              "ids": {"entry": "lemma#UPOS (word-form entries: form#UPOS)",
                      "form": "<entry>/f:<form>|<UD feats>", "component": "<parent>/c<ordinal>",
                      "translation": "<parent>/t<lang>"},
              "vocab": {"pos": "https://universaldependencies.org/u/pos/",
                        "feats": "https://universaldependencies.org/u/feat/"},
              "declares": declares}
    out = Path(outdir) / f"{name}.lex.jsonl"
    with open(out, "w", encoding="utf-8") as f:
        f.write(json.dumps(header, ensure_ascii=False) + "\n")
        for entry, _ in entries:
            f.write(json.dumps(entry, ensure_ascii=False) + "\n")
    return len(rows), len(entries), notes


def main(argv):
    src, outdir = argv[0], Path(argv[1])
    only = set(argv[argv.index("--only") + 1:]) if "--only" in argv else None
    outdir.mkdir(parents=True, exist_ok=True)
    tar = tarfile.open(src)
    licences = read_licences(tar)
    tar = tarfile.open(src)
    report = open(outdir / "report.tsv", "w", encoding="utf-8")
    report.write("dataset\trows\tentries\tnote\tcount\n")
    for m in tar:
        if not m.name.endswith(".useg"):
            continue
        name = Path(m.name).stem
        if only and name not in only:
            continue
        lines = (b.decode("utf-8") for b in tar.extractfile(m))
        nrows, nent, notes = convert(name, lines, licences.get(name), outdir)
        print(f"{name}\t{nrows}\t{nent}", flush=True)
        report.write(f"{name}\t{nrows}\t{nent}\t\t\n")
        for k, v in notes.most_common():
            report.write(f"{name}\t\t\t{k}\t{v}\n")
    report.close()


if __name__ == "__main__":
    main(sys.argv[1:])
