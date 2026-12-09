#!/usr/bin/env python3
"""The headword list of a store: every headword in the order of its resource's language (prototype).

Usage: headwords.py STORE.db        (re)build the list of an existing store; lexstore.py calls build() itself

Table
  hw(rid, eid, value, rank, grank, initial, ginitial, skey, lang, lrank, rlrank, linitial)
        one row per headword of an entry: its lemmas, or, for an entry without a lemma (a language
        without lemmatisation), its first form. rank = place within the resource, in the order of
        the resource's language (its first language in the header); grank = place over the whole
        store (for "all resources": the resources' language when they all share one, else ICU root); initial / ginitial = the letter it is filed
        under in either order, "#" for numbers and symbols, "*" for another script;
        skey = the sort key when it differs from the headword (lemma first: "laver se" for "se laver");
        lang = the entry's language (its own `lang`, else its resource's first language);
        lrank = place among all headwords of that language in the store, in that language's order (all Czech
        valency lexicons as one list); rlrank = place within the resource and that language (a bilingual resource
        such as GeCzLex, one language at a time); linitial = the letter in that language's order.
        Every selection (store, resource, language, resource + language) has places 0, 1, 2 … without gaps.
  hw_meta(rid, lang, method)   how each list was ordered: "icu:cs 78.3", or "folded" without ICU
                               (rid set: a resource; lang set: a language; neither: the whole store)
Sidecar
  STORE.db.letters.json   {"": [[letter, count], …], "<resource>": […], "@<lang>": […]}: the letter row, in order

The order comes from ICU through PHP's intl (collate.php), the same Collator the pages use for
"Go to"; this file stays standard-library Python. Without php/intl: case and accents folded.
"""
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import time
import unicodedata
from collections import defaultdict

HERE = os.path.dirname(os.path.abspath(__file__))


def _fold(s):
    d = unicodedata.normalize("NFKD", s.casefold())
    return "".join(ch for ch in d if not unicodedata.combining(ch))


def _folded(lang, words):
    """the fallback: case and accents folded, then the word; letters folded onto their base"""
    order = sorted(range(len(words)), key=lambda i: (_fold(words[i]), words[i]))
    rank = [0] * len(words)
    for r, i in enumerate(order):
        rank[i] = r
    initial = []
    for w in words:
        c = _fold(w[:1])[:1]
        initial.append(c.upper() if c.isalpha() else "#")
    return {"rank": rank, "initial": initial, "method": "folded"}


def collate(lang, words, php=None):
    """rank and initial letter of each word, in the order of the language"""
    php = php or shutil.which("php")
    if php:
        p = subprocess.run([php, os.path.join(HERE, "collate.php")], capture_output=True,
                           input=json.dumps({"lang": lang, "words": words}, ensure_ascii=False).encode("utf-8"))
        if p.returncode == 0:
            r = json.loads(p.stdout)
            r["method"] = f"icu:{r['locale']} {r['icu']}"
            return r
        print(f"  collate.php: {p.stderr.decode('utf-8', 'replace').strip()}; folded order instead", file=sys.stderr)
    return _folded(lang, words)


def collate_many(jobs, php=None, chunk=500):
    """collate() for many (lang, words) at once: one PHP start per chunk instead of one per resource"""
    php = php or shutil.which("php")
    out = []
    for i in range(0, len(jobs), chunk):
        part = jobs[i:i + chunk]
        res = None
        if php:
            p = subprocess.run([php, os.path.join(HERE, "collate.php")], capture_output=True,
                               input=json.dumps({"jobs": [{"lang": l, "words": w} for l, w in part]},
                                                ensure_ascii=False).encode("utf-8"))
            if p.returncode == 0:
                res = json.loads(p.stdout)
                for r in res:
                    r["method"] = f"icu:{r['locale']} {r['icu']}"
            else:
                print(f"  collate.php: {p.stderr.decode('utf-8', 'replace').strip()}; folded order instead", file=sys.stderr)
        out += res or [_folded(l, w) for l, w in part]
    return out


def _hw_fields(db):
    """per resource: the props that make up its headword, in order (header resource.headword, default the lemma)"""
    out = {}
    for rid, h in db.execute("SELECT rid, header FROM resource"):
        f = ((json.loads(h) if h else {}).get("resource") or {}).get("headword") or ["lemma"]
        out[rid] = [x for x in f if isinstance(x, str)] or ["lemma"]
    return out


def _index_spec(h):
    """the resource's declared index (header resource.index): (field, order field) or None. The headwords are
    filed under the value of the entry's `field` instead of their first letter, the groups in the numeric order of
    `order` (default: of the value itself, else in the language's order)"""
    ix = (json.loads(h) if h else {}).get("resource", {}).get("index")
    if isinstance(ix, str):
        ix = {"field": ix}
    if isinstance(ix, dict) and isinstance(ix.get("field"), str):
        return ix["field"], ix.get("order") if isinstance(ix.get("order"), str) else None
    return None


def _entry_values(db, rid, field):
    """the first value of an entry's own prop `field`, for every entry of the resource"""
    out = {}
    for eid, v in db.execute("SELECT v.eid, v.value FROM val v JOIN unit e ON e.uid = v.eid AND e.rid = ?"
                             " WHERE v.field = ? AND v.kind = 'entry' ORDER BY v.vid", (rid, field)):
        out.setdefault(eid, v)
    return out


def _number(s):
    try:
        return float(s)
    except (TypeError, ValueError):
        return None


def declared_index(db, rid, rows, idx, lang):
    """headwords filed under a declared index: returns {row index: (group place, label)}, or None.
    Groups are in the numeric order of their order field (the label itself if that is a number), else in the
    language's order of the labels; entries without a value go last under "#"."""
    h = db.execute("SELECT header FROM resource WHERE rid = ?", (rid,)).fetchone()
    spec = _index_spec(h[0] if h else None)
    if not spec:
        return None
    field, order = spec
    label = _entry_values(db, rid, field)
    key = _entry_values(db, rid, order) if order else label
    groups = {}
    for i in idx:
        lab = label.get(rows[i][1])
        if lab is not None:
            groups.setdefault(lab, key.get(rows[i][1], lab))
    nums = {lab: _number(k) for lab, k in groups.items()}
    if all(n is not None for n in nums.values()):
        ordered = sorted(groups, key=lambda lab: (nums[lab], lab))
    else:
        labs = sorted(groups)
        ordered = [labs[j] for j in sorted(range(len(labs)), key=lambda j: collate(lang, labs)["rank"][j])] if labs else []
    place = {lab: n for n, lab in enumerate(ordered)}
    return {i: (place.get(label.get(rows[i][1]), len(place)), label.get(rows[i][1], "#")) for i in idx}


def headword_rows(db):
    """(rid, eid, headword, sort key) for every lemma of every entry. The headword has the resource's other
    headword props at their place (VALLEX "nadchnout se", a French "se laver"); the sort key is the lemma first,
    then those props, so "se laver" is filed under L. An entry without a lemma gives its first form"""
    rows = db.execute("SELECT e.rid, e.uid, v.value FROM unit e JOIN val v ON v.eid = e.uid AND v.uid = e.uid"
                      " AND v.field = 'lemma' WHERE e.kind = 'entry' ORDER BY v.vid").fetchall()
    fields = _hw_fields(db)
    add = defaultdict(dict)
    for rid, fs in fields.items():
        for f in fs:
            if f == "lemma":
                continue
            for eid, v in db.execute("SELECT e.uid, v.value FROM unit e JOIN val v ON v.eid = e.uid AND v.uid = e.uid"
                                     " AND v.field = ? WHERE e.kind = 'entry' AND e.rid = ? ORDER BY v.vid", (f, rid)):
                if v not in ("", "true", "false"):
                    add[eid].setdefault(f, []).append(v)

    def make(rid, eid, lemma):
        if eid not in add:
            return (rid, eid, lemma, lemma)
        parts, extra = [], []
        for f in fields[rid]:
            vs = [lemma] if f == "lemma" else add[eid].get(f, [])
            parts += vs
            if f != "lemma":
                extra += vs
        if "lemma" not in fields[rid]:
            parts.insert(0, lemma)
        return (rid, eid, " ".join(parts), " ".join([lemma] + extra))
    rows = [make(*r) for r in rows]
    have = {r[1] for r in rows}
    for rid, eid in db.execute("SELECT rid, uid FROM unit WHERE kind = 'entry'"):
        if eid not in have:
            f = db.execute("SELECT value FROM val WHERE eid = ? AND field = 'form' ORDER BY vid LIMIT 1",
                           (eid,)).fetchone()
            if f:
                rows.append((rid, eid, f[0], f[0]))
    return rows


def entry_langs(db, res_lang):
    """the language of every entry: its own `lang` (the first), else its resource's first language"""
    out = {}
    for eid, rid in db.execute("SELECT uid, rid FROM unit WHERE kind = 'entry'"):
        out[eid] = res_lang.get(rid, "")
    for eid, v in db.execute("SELECT v.eid, v.value FROM val v JOIN unit e ON e.uid = v.eid AND e.uid = v.uid"
                             " WHERE v.field = 'lang' AND e.kind = 'entry' ORDER BY v.vid DESC"):
        out[eid] = v     # descending: the first value wins
    return out


def _ranks(rows, lang, idx):
    """place of each row: by the order of its sort key in the language, then by entry"""
    words = sorted({r[3] for r in rows})
    c = collate(lang, words)
    vr = {w: (c["rank"][i], c["initial"][i]) for i, w in enumerate(words)}
    order = sorted(idx, key=lambda i: (vr[rows[i][3]][0], rows[i][1]))
    return order, vr, c["method"]


def build(path, quiet=False):
    t0 = time.time()
    side_schema = os.path.realpath(path) + ".schema.json"
    schema_fresh = os.path.isfile(side_schema) and os.path.getmtime(side_schema) >= os.path.getmtime(path)
    db = sqlite3.connect(path)
    langs, names = {}, {}
    for rid, name, h in db.execute("SELECT rid, name, header FROM resource"):
        names[rid] = name
        ls = (json.loads(h).get("resource") or {}).get("langs") or []
        langs[rid] = ls[0] if ls else ""
    rows = headword_rows(db)
    by_rid = defaultdict(list)
    for i, r in enumerate(rows):
        by_rid[r[0]].append(i)
    rank, initial, meta = [0] * len(rows), [""] * len(rows), {}
    rids = list(by_rid)
    words_of = {rid: sorted({rows[i][3] for i in by_rid[rid]}) for rid in rids}
    collated = dict(zip(rids, collate_many([(langs[rid], words_of[rid]) for rid in rids])))
    for rid, idx in by_rid.items():
        c = collated[rid]
        vr = {w: (c["rank"][j], c["initial"][j]) for j, w in enumerate(words_of[rid])}
        grp = declared_index(db, rid, rows, idx, langs[rid])    # a declared index: filed by it, then by the language's order
        if grp:
            order = sorted(idx, key=lambda i: (grp[i][0], vr[rows[i][3]][0], rows[i][1]))
            method = c["method"] + "; index " + (_index_spec(db.execute("SELECT header FROM resource WHERE rid = ?", (rid,)).fetchone()[0])[0])
        else:
            order, method = sorted(idx, key=lambda i: (vr[rows[i][3]][0], rows[i][1])), c["method"]
        for k, i in enumerate(order):
            rank[i] = k
            initial[i] = grp[i][1] if grp else vr[rows[i][3]][1]
        meta[rid] = method
        if not quiet:
            print(f"  {names[rid]}\t{len(idx)} headwords\t{method}", flush=True)
    # per language, over all resources: an entry's own language, else its resource's
    elang = entry_langs(db, langs)
    rlang = [elang.get(r[1], langs.get(r[0], "")) for r in rows]
    by_lang = defaultdict(list)
    for i in range(len(rows)):
        by_lang[rlang[i]].append(i)
    lrank, rlrank, linitial, lmeta = [0] * len(rows), [0] * len(rows), [""] * len(rows), {}
    todo = []
    for lg, idx in by_lang.items():
        rids_here = {rows[i][0] for i in idx}
        rid0 = next(iter(rids_here))
        if len(rids_here) == 1 and langs.get(rid0) == lg and len(idx) == len(by_rid[rid0]):
            # one resource in its own language: its order already is this language's order
            for i in idx:
                lrank[i], linitial[i] = rank[i], initial[i]
            lmeta[lg] = meta[rid0]
        else:
            todo.append(lg)
    lwords = {lg: sorted({rows[i][3] for i in by_lang[lg]}) for lg in todo}
    for lg, c in zip(todo, collate_many([(lg, lwords[lg]) for lg in todo])):
        vr = {w: (c["rank"][j], c["initial"][j]) for j, w in enumerate(lwords[lg])}
        for k, i in enumerate(sorted(by_lang[lg], key=lambda i: (vr[rows[i][3]][0], rows[i][1]))):
            lrank[i], linitial[i] = k, vr[rows[i][3]][1]
        lmeta[lg] = c["method"]
    nth = defaultdict(int)
    for i in sorted(range(len(rows)), key=lambda i: (rlang[i], lrank[i])):
        key = (rows[i][0], rlang[i])
        rlrank[i] = nth[key]
        nth[key] += 1
    if not quiet and len(by_lang) > 1:
        for lg in sorted(by_lang):
            print(f"  language {lg or '?'}\t{len(by_lang[lg])} headwords\t{lmeta[lg]}", flush=True)
    # all resources together: in their language when they share one (VALLEX: Czech), else ICU root
    shared = set(langs.values())
    gorder, gvr, gmethod = _ranks(rows, shared.pop() if len(shared) == 1 else "", range(len(rows)))
    grank, ginitial = [0] * len(rows), [""] * len(rows)
    for k, i in enumerate(gorder):
        grank[i] = k
        ginitial[i] = gvr[rows[i][3]][1]
    db.executescript("""
      DROP TABLE IF EXISTS hw; DROP TABLE IF EXISTS hw_meta;
      DROP INDEX IF EXISTS val_sort;
      CREATE TABLE hw(rid INT, eid INT, value TEXT, rank INT, grank INT, initial TEXT, ginitial TEXT, skey TEXT,
                      lang TEXT, lrank INT, rlrank INT, linitial TEXT);
      CREATE TABLE hw_meta(rid INT, lang TEXT, method TEXT);
    """)
    db.executemany("INSERT INTO hw VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                   ((r[0], r[1], r[2], rank[i], grank[i], initial[i], ginitial[i], r[3] if r[3] != r[2] else None,
                     rlang[i], lrank[i], rlrank[i], linitial[i]) for i, r in enumerate(rows)))
    db.executemany("INSERT INTO hw_meta VALUES (?,?,?)", [(rid, None, m) for rid, m in meta.items()]
                   + [(None, lg, m) for lg, m in lmeta.items()] + [(None, None, gmethod)])
    # stores built before the index existed: entries per resource (lexq --stats, every page) need it to be fast
    db.execute("CREATE INDEX IF NOT EXISTS unit_kr ON unit(kind, rid)")
    db.executescript("""
      CREATE INDEX hw_r ON hw(rid, rank);
      CREATE INDEX hw_g ON hw(grank);
      CREATE INDEX hw_ri ON hw(rid, initial, rank);
      CREATE INDEX hw_gi ON hw(ginitial, grank);
      CREATE INDEX hw_e ON hw(eid, rid);
      CREATE INDEX hw_l ON hw(lang, lrank);
      CREATE INDEX hw_li ON hw(lang, linitial, lrank);
      CREATE INDEX hw_rl ON hw(rid, lang, rlrank);
      CREATE INDEX hw_rli ON hw(rid, lang, linitial, rlrank);
    """)
    db.commit()
    write_letters(db, path, names)
    db.close()
    if schema_fresh:     # the query builder's schema did not change: keep it valid
        os.utime(side_schema)
    if not quiet:
        print(f"headwords: {len(rows)} in {time.time() - t0:.0f}s", flush=True)


def write_letters(db, path, names):
    """the letter row per resource and for the whole store, letters in the order of their first headword"""
    out = {}
    for rid, ini, n, first in db.execute("SELECT rid, initial, count(*), min(rank) FROM hw GROUP BY rid, initial"):
        out.setdefault(names[rid], []).append((first, ini, n))
    out[""] = [(first, ini, n) for ini, n, first in
               db.execute("SELECT ginitial, count(*), min(grank) FROM hw GROUP BY ginitial")]
    for lg, ini, n, first in db.execute("SELECT lang, linitial, count(*), min(lrank) FROM hw GROUP BY lang, linitial"):
        out.setdefault("@" + (lg or ""), []).append((first, ini, n))
    res = {k: [[ini, n] for _, ini, n in sorted(v)] for k, v in out.items()}
    side = os.path.realpath(path) + ".letters.json"
    with open(side + ".tmp", "w", encoding="utf-8") as f:
        json.dump(res, f, ensure_ascii=False)
    os.replace(side + ".tmp", side)


if __name__ == "__main__":
    if len(sys.argv) != 2:
        print(__doc__)
        sys.exit(2)
    build(sys.argv[1])
