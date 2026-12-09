"""Read a resource of a store back as lexjsonl-shaped records, streaming (entries and concepts in store order).

A record: {"type": "entry"|"concept", "uid", "id", "props": {field: value | [values]}, "texts": [{type, lang, value}],
"links": [Link], "units": [Unit]} with Unit = {"kind", "uid", "id", "props", "texts", "links", "units"} and
Link = {"type", "target" (uid or None), "target_id", "target_resource", "label", "unresolved"}.
Field names are shown as the header declares them (Case, not case).
"""
import json
from collections import defaultdict

BATCH = 400     # entries read per round of queries


def resource_row(db, name):
    r = db.execute("SELECT rid, name, header FROM resource WHERE name = ?", (name,)).fetchone()
    if not r:
        raise KeyError(f"no resource {name!r} in this store")
    return {"rid": r[0], "name": r[1], "header": json.loads(r[2]) if r[2] else {}}


def resources(db):
    return [{"rid": rid, "name": n, "header": json.loads(h) if h else {}}
            for rid, n, h in db.execute("SELECT rid, name, header FROM resource ORDER BY rid")]


def field_names(header):
    names = {}
    for decl in (header.get("declares") or {}).values():
        for f in decl.get("props", []):
            names.setdefault(f.lower(), f)
    return names


def count(db, rid):
    return db.execute("SELECT count(*) FROM unit WHERE rid = ? AND kind IN ('entry', 'concept')", (rid,)).fetchone()[0]


def records(db, res, limit=None):
    """every entry and concept of resource `res` (resource_row), in store order"""
    rid, names = res["rid"], field_names(res["header"])
    tops = db.execute("SELECT uid, last, kind FROM unit WHERE rid = ? AND kind IN ('entry', 'concept') ORDER BY uid",
                      (rid,))
    done = 0
    while True:
        batch = tops.fetchmany(BATCH)
        if not batch:
            return
        lo, hi = batch[0][0], batch[-1][1]
        nodes, order = {}, []
        for uid, parent, kind, lid, n in db.execute(
                "SELECT uid, parent, kind, lid, n FROM unit WHERE uid BETWEEN ? AND ? ORDER BY uid", (lo, hi)):
            node = {"uid": uid, "kind": kind, "id": lid, "props": {}, "texts": [], "links": [], "units": []}
            if n:
                node["n"] = n
            nodes[uid] = node
            if parent in nodes:
                nodes[parent]["units"].append(node)
            else:
                order.append(node)
        for uid, f, v in db.execute("SELECT uid, field, value FROM val WHERE uid BETWEEN ? AND ? ORDER BY vid", (lo, hi)):
            f, props = names.get(f, f), nodes[uid]["props"]
            if f in props:
                props[f] = props[f] if isinstance(props[f], list) else [props[f]]
                props[f].append(v)
            else:
                props[f] = v
        for uid, t, lang, v in db.execute("SELECT uid, type, lang, value FROM text WHERE uid BETWEEN ? AND ? ORDER BY tid",
                                          (lo, hi)):
            nodes[uid]["texts"].append({"type": t, "lang": lang, "value": v})
        for uid, t, target, label, unres, tid, tres in db.execute(
                "SELECT l.uid, l.type, l.target, l.label, l.unresolved, u.lid, r.name FROM link l"
                " LEFT JOIN unit u ON u.uid = l.target LEFT JOIN resource r ON r.rid = u.rid"
                " WHERE l.uid BETWEEN ? AND ?", (lo, hi)):
            nodes[uid]["links"].append({"type": t, "target": target, "target_id": tid, "target_resource": tres,
                                        "label": label, "unresolved": bool(unres) or target is None})
        for top in order:
            top["type"] = top["kind"]
            yield top
            done += 1
            if limit and done >= limit:
                return


def members(db, concept_uid):
    """(lemma, lang) of the entries whose senses link to a concept with a `concept` link"""
    out = []
    for lemma, lang in db.execute(
            "SELECT (SELECT value FROM val WHERE uid = s.eid AND field = 'lemma' LIMIT 1),"
            " (SELECT value FROM val WHERE uid = s.eid AND field = 'lang' LIMIT 1)"
            " FROM link l INDEXED BY link_target JOIN unit s ON s.uid = l.uid"
            " WHERE l.type = 'concept' AND l.target = ?", (concept_uid,)):
        if lemma:
            out.append((lemma, lang))
    return out
