#!/usr/bin/env python3
"""The LexFCS side of a store (LexFCS 1.0, Text+/CLARIN): what an FCS endpoint (FQS) needs from it (prototype).

Usage: lexfcs.py STORE.db search QUERY [--offset N] [--limit N] [--resources ID,ID] [--ref TEMPLATE]
           the entries a LexCQL query finds, each flattened into LexFCS fields, as JSON
           (TEMPLATE: an entry page, with {uid} and {id}, given as the entry's `ref`)
       lexfcs.py STORE.db fields [--resources ID,ID]
           the LexFCS field types these resources can be searched on and show (AvailableLexFields)
       lexfcs.py STORE.db config [--resources ID,ID] [--ref TEMPLATE]
           a settings.fcs block for an FQS catalogue entry, filled from the resource headers
       lexfcs.py STORE.db catalog --id ID [--label LABEL] [--resources ID,ID] [--ref TEMPLATE] [--script PATH]
           a whole FQS catalogue row with that block (for `fqs corpora upsert-json`), served at /lexfcs

The query is strict LexCQL. LQL beyond that (part[ … ], ^link[ … ], "; count by") is refused as unsupported.
Errors come back as {"error": message, "kind": syntax | index | relation | unsupported}, for SRU diagnostics.
Field names follow LexFCS (§3.2); what the store has that LexFCS cannot say (word forms with their
features, valency frames, morph types) is not in this view.
"""
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import lexq  # noqa: E402
from lexq import QueryError  # noqa: E402

UD_POS = "https://universaldependencies.org/u/pos/"
UD_FEAT = "https://universaldependencies.org/u/feat/"
UPOS = {"ADJ", "ADP", "ADV", "AUX", "CCONJ", "DET", "INTJ", "NOUN", "NUM", "PART", "PRON", "PROPN", "PUNCT",
        "SCONJ", "SYM", "VERB", "X"}
# LexFCS field type → the UD feature the store keeps it under
FEATS = {"case": "Case", "number": "Number", "gender": "Gender", "degree": "Degree", "mood": "Mood", "tense": "Tense"}


def strict(query):
    """refuse what LexCQL does not have (the store's own extension)"""
    for kind, v in lexq.lex(query):
        if kind == "sym" and v in ("[", "]"):
            raise QueryError("nested parts (part[ … ]) are LQL, not LexCQL", "unsupported")
        if kind == "sym" and v == ";":
            raise QueryError("commands (; count by …) are not LexCQL", "unsupported")
        if kind == "word" and v.startswith("^"):
            raise QueryError("links (^name[ … ]) are not LexCQL", "unsupported")


def _rids(db, resources):
    if not resources:
        return None
    rids = [r[0] for r in db.execute(f"SELECT rid FROM resource WHERE name IN ({','.join('?' * len(resources))})", list(resources))]
    if len(rids) < len(resources):
        known = {r[0] for r in db.execute("SELECT name FROM resource")}
        raise QueryError(f"no resource {', '.join(r for r in resources if r not in known)!r} in this store", "system")
    return rids


def fields(db, resources=None):
    """the LexFCS field types these resources can be searched on (and that the Lex view shows)"""
    rids = _rids(db, resources)
    where = f" AND rid IN ({','.join(map(str, rids))})" if rids else ""
    has_prop = lambda f: db.execute(  # noqa: E731
        f"SELECT 1 FROM val INDEXED BY val_norm WHERE field = ? AND eid IN (SELECT uid FROM unit WHERE kind = 'entry'{where}) LIMIT 1",
        (f,)).fetchone() is not None
    has_kind = lambda k: db.execute(f"SELECT 1 FROM unit WHERE kind = ?{where} LIMIT 1", (k,)).fetchone() is not None  # noqa: E731
    has_text = lambda t: db.execute(  # noqa: E731
        f"SELECT 1 FROM text x JOIN unit u ON u.uid = x.uid WHERE x.type = ?{where.replace('rid', 'u.rid')} LIMIT 1", (t,)).fetchone() is not None
    out = ["any", "lang", "lemma"]
    if has_prop("pos"):
        out.append("pos")
    if has_prop("pron"):
        out.append("phonetic")
    if has_prop("segmentation"):
        out.append("segmentation")
    if has_text("definition") or has_text("gloss"):   # glosses are searched as definitions (lexq)
        out.append("definition")
    if has_kind("translation"):
        out.append("translation")
    if has_kind("example"):
        out.append("citation")
    if has_kind("etymology"):
        out.append("etymology")
    for t, f in FEATS.items():
        if has_prop(f.lower()):
            out.append(t)
    if has_prop("frequency"):
        out.append("frequency")
    return out


def _texts(u, types, sep=" "):
    return sep.join(t["value"] for t in u.get("texts", []) if t.get("type") in types and t.get("value"))


def _vals(v):
    return v if isinstance(v, list) else [v]


def entry(db, uid, ref=None):
    """one entry flattened into LexFCS fields: [{"type", "values": [{"text", "attrs"}]}], in a stable order.
    Senses become definition values (xml:id), sub-senses point to theirs (idRefs); examples, translations and
    etymologies point to their sense."""
    e = lexq.entry_tree(db, uid)
    p = e.get("props", {})
    langs = (e.get("resource_info") or {}).get("langs") or []
    lang = (_vals(p["lang"])[0] if p.get("lang") else (langs[0] if langs else None))
    f = {}

    def add(t, text, **attrs):
        if text is None or str(text).strip() == "":
            return
        f.setdefault(t, []).append({"text": str(text), "attrs": {k: v for k, v in attrs.items() if v not in (None, "")}})

    for v in _vals(p.get("lemma", [])):
        add("lemma", v, **{"xml:lang": lang})
    if not p.get("lemma") and e.get("kind") == "concept":   # a concept is shown by its label, not its id
        t = next((t for t in e.get("texts", []) if t["type"] in ("gloss", "definition")), None)
        if t:
            add("lemma", t["value"], **{"xml:lang": t.get("lang") or lang})
    add("entryId", e.get("id"))
    for v in _vals(p.get("pron", [])):
        add("phonetic", v)
    for v in _vals(p.get("pos", [])):
        add("pos", v, vocabRef=UD_POS if v in UPOS else None, vocabValueRef=UD_POS + v if v in UPOS else None)
    for v in _vals(p.get("segmentation", [])):
        add("segmentation", v)
    for t, feat in FEATS.items():
        for v in _vals(p.get(feat, [])):
            add(t, v, vocabRef=UD_FEAT + feat, vocabValueRef=f"{UD_FEAT}{feat}#{v}")
    for v in _vals(p.get("frequency", [])):
        add("frequency", v)
    d = _texts(e, ("definition", "gloss"), "; ")
    if d:
        add("definition", d, **{"xml:id": f"u{e['uid']}"})

    def walk(u, sense_id):
        for c in u.get("units", []):
            k = c["kind"]
            if k == "sense":
                sid = None
                d = _texts(c, ("definition", "gloss"), "; ")
                if d:
                    sid = f"u{c['uid']}"
                    add("definition", d, **{"xml:id": sid, "idRefs": sense_id})
                walk(c, sid or sense_id)
            elif k == "example":
                cp = c.get("props", {})
                add("citation", _texts(c, ("text", "example")), type="example", idRefs=sense_id,
                    source=lexq_val(cp.get("source") or cp.get("bibl")))
                walk(c, sense_id)
            elif k == "translation":
                cp = c.get("props", {})
                tl = lexq_val(cp.get("lang")) or next((t.get("lang") for t in c.get("texts", []) if t.get("lang")), None)
                for v in (_vals(cp["lemma"]) if cp.get("lemma") else [_texts(c, ("text", "definition", "gloss", "translation"))]):
                    add("translation", v, **{"xml:lang": tl, "idRefs": sense_id})
            elif k == "etymology":
                add("etymology", _texts(c, ("text", "note", "definition")) or lexq_val(c.get("props", {}).get("source_lang")),
                    idRefs=sense_id)
            else:
                walk(c, sense_id)
    walk(e, None)
    if ref:
        add("ref", ref.replace("{uid}", str(e["uid"])).replace("{id}", lexq_url(e.get("id", ""))), type="entry")
    order = ["lemma", "entryId", "phonetic", "pos", "case", "number", "gender", "degree", "mood", "tense",
             "segmentation", "frequency", "definition", "translation", "citation", "etymology", "ref"]
    return {"uid": e["uid"], "resource": e.get("resource"), "lang": lang,
            "fields": [{"type": t, "values": f[t]} for t in order if t in f]}


def lexq_val(v):
    return (v[0] if isinstance(v, list) and v else v) if v not in (None, "", []) else None


def lexq_url(s):
    from urllib.parse import quote
    return quote(str(s), safe="")


def search(db, query, offset=0, limit=50, resources=None, ref=None):
    strict(query)
    res = lexq.run(db, query, limit=limit, offset=offset, resources=resources, ql="lexcql")
    if "count_by" in res:
        raise QueryError("commands are not LexCQL", "unsupported")
    return {"total": res["total"], "rows": [entry(db, r["uid"], ref) for r in res["rows"]], "seconds": res["seconds"]}


def config(db, path, resources=None, ref=None):
    """a settings.fcs block for an FQS catalogue entry: what the headers say, for an administrator to complete"""
    st = lexq.stats(db)
    rs = [r for r in st["resources"] if not resources or r["name"] in resources]
    infos = [r.get("info", {}) for r in rs]
    coll = next((i["collection"] for i in infos if i.get("collection")), None)
    one = infos[0] if len(infos) == 1 else (coll or {})
    title = one.get("short_name") or one.get("title") or (rs[0]["name"] if rs else "")
    langs = sorted({l for i in infos for l in i.get("langs", [])})
    desc = one.get("description") or one.get("title")
    cfg = {"enabled": True, "engine": "lex", "store": os.path.realpath(path),
           "title": {"en": title}, "languages": langs, "lex_fields": fields(db, [r["name"] for r in rs])}
    if resources:
        cfg["resources"] = list(resources)
    if desc and desc != title:
        cfg["description"] = {"en": desc}
    if one.get("url"):
        cfg["landing_page"] = one["url"]
        if "hdl.handle.net" in one["url"]:
            cfg["pid"] = one["url"]
    if ref:
        cfg["entry_link"] = ref
    return cfg


def catalog(db, path, cid, label=None, resources=None, ref=None, script=None):
    """a whole FQS catalogue row for a lexicon: open for queries over HTTP, FCS on (LexFCS: /lexfcs)"""
    fcs = config(db, path, resources, ref)
    if script:
        fcs["lexfcs"] = script
    return {"id": cid, "label": label or fcs["title"]["en"], "project_root": os.path.dirname(os.path.realpath(path)),
            "preferred_backend": "lex", "visibility": "published", "listing_visibility": "public",
            "environment": "dev", "source_kind": "lexicon", "supports_xml": False,
            "http_policy_mode": "public_query", "http_allowed_operations": ["query"], "interfaces": ["query"],
            "capabilities": {}, "settings": {"fcs": fcs}, "is_current": True}


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    resources = [r for r in (opt("--resources") or "").split(",") if r] or None
    path, cmd = argv[0], argv[1]
    db = lexq.connect(path)
    try:
        if cmd == "search":
            out = search(db, argv[2], int(opt("--offset", 0)), int(opt("--limit", 50)), resources, opt("--ref"))
        elif cmd == "fields":
            out = {"fields": fields(db, resources)}
        elif cmd == "config":
            out = config(db, path, resources, opt("--ref"))
        elif cmd == "catalog":
            if not opt("--id"):
                print("catalog needs --id", file=sys.stderr)
                return 2
            out = catalog(db, path, opt("--id"), opt("--label"), resources, opt("--ref"), opt("--script"))
        else:
            print(__doc__)
            return 2
    except QueryError as e:
        out = {"error": str(e), "kind": e.kind}
    print(json.dumps(out, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
