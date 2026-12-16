#!/usr/bin/env python3
"""Build a SQLite store from lexjsonl files (prototype).

Usage: lexstore.py OUT.db FILE.lex.jsonl [...]

Tables
  resource(rid, name, header)                  one row per file
  unit(uid, rid, eid, parent, last, kind, lid, n)
        entries are units of kind 'entry' (eid = uid). uids are assigned in document order,
        and `last` is the largest uid in the unit's subtree, so
          d is a descendant of a      <=>  a.uid < d.uid <= a.last
          a is an ancestor-or-self of u <=> a.uid <= u.uid <= a.last
        (both within one entry, which the uid ranges guarantee).
  val(vid, uid, eid, kind, last, field, value, norm, fold)
                                               props; field lower-cased; norm = casefold,
                                               fold = casefold + accents/compatibility folded,
                                               NULL where it equals norm (most values);
                                               eid/kind/last copied from the unit, so the
                                               covering indexes answer most lookups alone
  tok(vid, ntok, ftok)                         word tokens of values that are more than one word
                                               (not for x_ fields); a one-word value is its own
                                               token and is found through val.norm. ftok NULL
                                               where it equals ntok
  text(tid, uid, type, lang, value) + text_fts / text_ffts (FTS5, accents kept / folded)
  link(uid, type, target, label, unresolved, ambiguous)  target = uid of the target unit
  native(eid, native)                          zlib-compressed source record
  hw, hw_meta                                  the headword list per language order (headwords.py)

Computed while building: a `segmentation` value ("učit|el") on every unit that has
component children, so the flat LexFCS field works; and, where the components give a
position, a `structure` value with those positions in the same order ("root|suffix|ending",
"_" for a component without one), so a regular expression can ask for a sequence.
"""
import json
import re
import zlib
import sqlite3
import sys
import time
import unicodedata

WORD = re.compile(r"\w+")
ONE_WORD = re.compile(r"\w+$")


def norm(s):
    return unicodedata.normalize("NFC", s).casefold()


def fold(s):
    d = unicodedata.normalize("NFKD", s.casefold())
    return "".join(ch for ch in d if not unicodedata.combining(ch)).casefold()


SCHEMA = """
PRAGMA journal_mode=OFF; PRAGMA synchronous=OFF; PRAGMA temp_store=MEMORY; PRAGMA cache_size=-2000000;
CREATE TABLE resource(rid INTEGER PRIMARY KEY, name TEXT UNIQUE, header TEXT);
CREATE TABLE unit(uid INTEGER PRIMARY KEY, rid INT, eid INT, parent INT, last INT, kind TEXT, lid TEXT, n TEXT);
CREATE TABLE val(vid INTEGER PRIMARY KEY, uid INT, eid INT, kind TEXT, last INT,
                 field TEXT, value TEXT, norm TEXT, fold TEXT);
CREATE TABLE tok(vid INT, ntok TEXT, ftok TEXT);
CREATE TABLE text(tid INTEGER PRIMARY KEY, uid INT, type TEXT, lang TEXT, value TEXT);
CREATE TABLE link(uid INT, type TEXT, target INT, target_lid TEXT, target_res TEXT, label TEXT,
                  unresolved INT, ambiguous INT);
CREATE TABLE native(eid INTEGER PRIMARY KEY, native BLOB);
"""

INDEXES = """
CREATE INDEX unit_lid ON unit(rid, lid);       -- for resolving links; dropped afterwards
CREATE INDEX unit_kind ON unit(kind, uid);
CREATE INDEX unit_kr ON unit(kind, rid);    -- entries per resource (--stats: 7 s → 0.1 s on UniSeg), and resource-level fields (header props)
CREATE INDEX val_norm ON val(field, norm, eid, uid, kind, last);
CREATE INDEX val_fold ON val(field, fold, eid, uid, kind, last) WHERE fold IS NOT NULL;
CREATE INDEX val_eid ON val(eid, field);
CREATE INDEX tok_n ON tok(ntok, vid);
CREATE INDEX tok_f ON tok(ftok, vid) WHERE ftok IS NOT NULL;
CREATE INDEX text_uid ON text(uid);
CREATE INDEX link_uid ON link(uid);
CREATE INDEX link_target ON link(type, target);
CREATE INDEX link_t ON link(target);
"""


class Builder:
    def __init__(self, db):
        self.db = db
        self.uid = 0
        self.vid = 0
        self.tid = 0
        self.units, self.vals, self.toks, self.texts, self.links, self.natives = [], [], [], [], [], []

    def flush(self, force=False):
        if not force and len(self.vals) < 500_000:
            return
        c = self.db
        c.executemany("INSERT INTO unit VALUES (?,?,?,?,?,?,?,?)", self.units)
        c.executemany("INSERT INTO val VALUES (?,?,?,?,?,?,?,?,?)", self.vals)
        c.executemany("INSERT INTO tok VALUES (?,?,?)", self.toks)
        c.executemany("INSERT INTO text VALUES (?,?,?,?,?)", self.texts)
        c.executemany("INSERT INTO link VALUES (?,?,?,?,?,?,?,?)", self.links)
        c.executemany("INSERT INTO native VALUES (?,?)", self.natives)
        for lst in (self.units, self.vals, self.toks, self.texts, self.links, self.natives):
            lst.clear()

    def add_val(self, row, field, value):
        uid, eid, last, kind = row[0], row[2], row[4], row[5]
        if isinstance(value, bool):
            value = "true" if value else "false"
        value = str(value)
        self.vid += 1
        f = field.lower()
        n, fo = norm(value), fold(value)
        self.vals.append((self.vid, uid, eid, kind, last, f, value, n, fo if fo != n else None))
        if not f.startswith("x_") and not ONE_WORD.match(n):
            nt, ft = WORD.findall(n), WORD.findall(fo)
            for a, b in zip(nt, ft):
                self.toks.append((self.vid, a, b if b != a else None))

    def add_unit(self, rid, eid, parent, node, kind):
        self.uid += 1
        uid = self.uid
        if eid is None:
            eid = uid
        row = [uid, rid, eid, parent, None, kind, node.get("id"), node.get("n")]
        self.units.append(row)
        for t in node.get("texts", []):
            self.tid += 1
            self.texts.append((self.tid, uid, t["type"], t.get("lang"), t["value"]))
        for ln in node.get("links", []):
            tgt = ln["target"]
            lid, res = (tgt["id"], tgt["resource"]) if isinstance(tgt, dict) else (tgt, None)
            self.links.append((uid, ln["type"], None, lid, res, ln.get("label"),
                               int(bool(ln.get("unresolved"))), int(bool(ln.get("ambiguous")))))
        comps, poss = [], []
        for u in node.get("units", []):
            self.add_unit(rid, eid, uid, u, u["kind"])
            if u["kind"] == "component" and "morph" in u.get("props", {}):
                comps.append(u["props"]["morph"])
                p = u["props"].get("position")
                poss.append(str((p[0] if isinstance(p, list) and p else p) or "_"))
        row[4] = self.uid           # last uid of the subtree; values are added once it is known
        for k, v in node.get("props", {}).items():
            for x in (v if isinstance(v, list) else [v]):
                self.add_val(row, k, x)
        if comps:
            self.add_val(row, "segmentation", "|".join(comps))
            if any(x != "_" for x in poss):      # the positions in order (root|suffix|ending), _ where one is not given
                self.add_val(row, "structure", "|".join(poss))
        return uid

    def load(self, path):
        c = self.db
        with open(path, encoding="utf-8") as f:
            header = json.loads(f.readline())
            name = header["resource"]["id"]
            cur = c.execute("INSERT INTO resource(name, header) VALUES (?,?)",
                            (name, json.dumps(header, ensure_ascii=False)))
            rid = cur.lastrowid
            n = 0
            for line in f:
                e = json.loads(line)
                if e["type"] not in ("entry", "concept"):
                    continue
                uid = self.add_unit(rid, None, None, e, e["type"])
                if e.get("native"):
                    self.natives.append((uid, zlib.compress(e["native"].encode("utf-8"), 6)))
                n += 1
                self.flush()
        self.flush(force=True)
        return name, n


def main(argv):
    out, files = argv[0], argv[1:]
    db = sqlite3.connect(out)
    db.executescript(SCHEMA)
    b = Builder(db)
    t0 = time.time()
    for p in files:
        name, n = b.load(p)
        print(f"{name}\t{n} entries\t{time.time() - t0:.0f}s", flush=True)
    db.commit()
    print("resolving links ...", flush=True)
    db.executescript(INDEXES)
    db.execute("""UPDATE link SET target = (
                    SELECT u.uid FROM unit u
                    JOIN resource r ON r.rid = u.rid
                    WHERE u.lid = link.target_lid
                      AND r.name = coalesce(link.target_res,
                                            (SELECT r2.name FROM unit s JOIN resource r2 ON r2.rid = s.rid
                                             WHERE s.uid = link.uid)))
                  WHERE target_lid IS NOT NULL""")
    # a target the store cannot find is an unresolved link, labelled with the id the source gave
    db.execute("""UPDATE link SET unresolved = 1, label = coalesce(label, target_lid)
                  WHERE target IS NULL AND target_lid IS NOT NULL""")
    db.execute("DROP INDEX unit_lid")
    print("full-text indexes ...", flush=True)
    db.executescript("""
      CREATE VIRTUAL TABLE text_fts USING fts5(value, content='text', content_rowid='tid',
                                               tokenize='unicode61 remove_diacritics 0');
      CREATE VIRTUAL TABLE text_ffts USING fts5(value, content='text', content_rowid='tid',
                                                tokenize='unicode61 remove_diacritics 2');
      INSERT INTO text_fts(text_fts) VALUES('rebuild');
      INSERT INTO text_ffts(text_ffts) VALUES('rebuild');
      ANALYZE;
    """)
    db.commit()
    counts = {t: db.execute(f"SELECT count(*) FROM {t}").fetchone()[0]
              for t in ("resource", "unit", "val", "tok", "text", "link")}
    db.close()
    # what a query builder needs (kinds, fields, values), next to the store: computing it reads every field index
    print("schema for the query builder ...", flush=True)
    import os
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import lexq
    side = os.path.realpath(out) + ".schema.json"
    with open(side + ".tmp", "w", encoding="utf-8") as f:
        json.dump(lexq.schema(lexq.connect(out)), f, ensure_ascii=False)
    os.replace(side + ".tmp", side)
    # the headword list in the order of each resource's language, and its letter row (headwords.py)
    print("headword list ...", flush=True)
    import headwords
    headwords.build(out)
    print("done", f"{time.time() - t0:.0f}s", counts, flush=True)


if __name__ == "__main__":
    main(sys.argv[1:])
