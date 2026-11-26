#!/usr/bin/env python3
"""The headword list of a store: every headword in the order of its resource's language (prototype).

Usage: headwords.py STORE.db        (re)build the list of an existing store; lexstore.py calls build() itself

Table
  hw(rid, eid, value, rank, grank, initial, ginitial)
        one row per headword of an entry: its lemmas, or, for an entry without a lemma (a language
        without lemmatisation), its first form. rank = place within the resource, in the order of
        the resource's language (its first language in the header); grank = place over the whole
        store (ICU root order, for "all resources"); initial / ginitial = the letter it is filed
        under in either order, "#" for numbers and symbols, "*" for another script
  hw_meta(rid, method)   how each resource was ordered: "icu:cs 78.3", or "folded" without ICU
Sidecar
  STORE.db.letters.json   {"": [[letter, count], …], "<resource>": […]}: the letter row, in order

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


def headword_rows(db):
    """(rid, eid, value) for every lemma of every entry; an entry without a lemma gives its first form"""
    rows = db.execute("SELECT e.rid, e.uid, v.value FROM unit e JOIN val v ON v.eid = e.uid AND v.uid = e.uid"
                      " AND v.field = 'lemma' WHERE e.kind = 'entry' ORDER BY v.vid").fetchall()
    have = {r[1] for r in rows}
    for rid, eid in db.execute("SELECT rid, uid FROM unit WHERE kind = 'entry'"):
        if eid not in have:
            f = db.execute("SELECT value FROM val WHERE eid = ? AND field = 'form' ORDER BY vid LIMIT 1",
                           (eid,)).fetchone()
            if f:
                rows.append((rid, eid, f[0]))
    return rows


def _ranks(rows, lang, idx):
    """place of each row: by the order of its value in the language, then by entry"""
    words = sorted({r[2] for r in rows})
    c = collate(lang, words)
    vr = {w: (c["rank"][i], c["initial"][i]) for i, w in enumerate(words)}
    order = sorted(idx, key=lambda i: (vr[rows[i][2]][0], rows[i][1]))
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
    for rid, idx in by_rid.items():
        order, vr, method = _ranks(rows, langs[rid], idx)
        for k, i in enumerate(order):
            rank[i] = k
            initial[i] = vr[rows[i][2]][1]
        meta[rid] = method
        if not quiet:
            print(f"  {names[rid]}\t{len(idx)} headwords\t{method}", flush=True)
    gorder, gvr, gmethod = _ranks(rows, "", range(len(rows)))
    grank, ginitial = [0] * len(rows), [""] * len(rows)
    for k, i in enumerate(gorder):
        grank[i] = k
        ginitial[i] = gvr[rows[i][2]][1]
    db.executescript("""
      DROP TABLE IF EXISTS hw; DROP TABLE IF EXISTS hw_meta;
      DROP INDEX IF EXISTS val_sort;
      CREATE TABLE hw(rid INT, eid INT, value TEXT, rank INT, grank INT, initial TEXT, ginitial TEXT);
      CREATE TABLE hw_meta(rid INT, method TEXT);
    """)
    db.executemany("INSERT INTO hw VALUES (?,?,?,?,?,?,?)",
                   ((r[0], r[1], r[2], rank[i], grank[i], initial[i], ginitial[i]) for i, r in enumerate(rows)))
    db.executemany("INSERT INTO hw_meta VALUES (?,?)", [(rid, m) for rid, m in meta.items()] + [(None, gmethod)])
    db.executescript("""
      CREATE INDEX hw_r ON hw(rid, rank);
      CREATE INDEX hw_g ON hw(grank);
      CREATE INDEX hw_ri ON hw(rid, initial, rank);
      CREATE INDEX hw_gi ON hw(ginitial, grank);
      CREATE INDEX hw_e ON hw(eid, rid);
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
