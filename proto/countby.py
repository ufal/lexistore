#!/usr/bin/env python3
"""`; count by A, B`: entries per pair of values (used by lexq.run).

The two values of a pair belong together: where one value's part contains the other's (a slot's functor
and that slot's case, an entry's aspect and a slot's functor) only such pairs count, so that the functor
of one slot is not paired with the case of another. Two fields that never meet like that (a field of
forms and one of slots) are paired per entry. As for one field, an entry's own value, where it has one,
stands for the values below it. An entry without one of the two values is in no row.
"""
import re

from lexq import QueryError

LIMIT = 500


CALC = re.compile(r"(length|count)\(([^()]+)\)$", re.I)


def _computed(n, fn, arg, meta, ids, params):
    """SQL of (eid, uid, last, kind, value) of a computed number: length(FIELD) of each value, count(PART) of an entry"""
    within = f" AND eid IN ({ids})" if ids else ""
    if fn == "length":
        params[f"cf{n}"] = arg
        return (f"SELECT eid, uid, last, kind, CAST(length(value) AS TEXT) FROM val WHERE field = :cf{n}{within}"
                f" AND (kind = 'entry' OR eid NOT IN (SELECT eid FROM val WHERE field = :cf{n} AND kind = 'entry'))")
    if arg in meta.kinds:     # one pass over the parts, grouped by entry
        params[f"cf{n}"] = arg
        per = f"SELECT eid AS k, count(*) AS n FROM unit WHERE kind = :cf{n} GROUP BY eid"
    else:
        back = arg.startswith("^")
        link = arg[1:] if back else arg
        if link not in meta.links:
            raise QueryError(f"count({arg}): no such part or link; known: {', '.join(sorted(meta.kinds | meta.links))}")
        params[f"cf{n}"] = link
        side = "l.target" if back else "l.uid"
        per = (f"SELECT u.eid AS k, count(*) AS n FROM link l JOIN unit u ON u.uid = {side}"
               f" WHERE l.type = :cf{n} GROUP BY u.eid")
    return (f"SELECT e.uid, e.uid, e.last, 'entry', CAST(coalesce(p.n, 0) AS TEXT) FROM unit e"
            f" LEFT JOIN ({per}) p ON p.k = e.uid WHERE e.kind = 'entry'"
            + (f" AND e.uid IN ({ids})" if ids else ""))


def single(db, meta, field, ids, params):
    """`; count by length(lemma)` / `count(sense)`: entries per computed number, in numeric order"""
    params = dict(params)
    sql = _values(0, field, meta, ids, params)
    rows = db.execute(f"WITH a(eid, uid, last, kind, v) AS MATERIALIZED ({sql})"
                      f" SELECT v, count(DISTINCT eid) FROM a GROUP BY v ORDER BY CAST(v AS REAL) LIMIT {LIMIT}",
                      params).fetchall()
    return [[v, n] for v, n in rows]


def _values(n, field, meta, ids, params):
    """SQL of (eid, uid, last, kind, norm) of one field; ids: the SQL of the entries counted, or None"""
    m = CALC.match(field)
    if m:
        return _computed(n, m[1].lower(), m[2].strip(), meta, ids, params)
    within = f" AND eid IN ({ids})" if ids else ""
    if field == "resource" or (field in meta.res and field not in meta.props):
        rows = []
        for i, (rid, vals) in enumerate(sorted(meta.res[field].items())):
            for j, v in enumerate(vals):
                params[f"c{n}_{i}_{j}"] = v
                rows.append(f"({int(rid)}, :c{n}_{i}_{j})")
        return (f"SELECT e.uid, e.uid, e.last, 'entry', m.column2 FROM unit e"
                f" JOIN (VALUES {', '.join(rows)}) m ON m.column1 = e.rid"
                f" WHERE e.kind = 'entry'" + (f" AND e.uid IN ({ids})" if ids else ""))
    params[f"cf{n}"] = field
    return (f"SELECT eid, uid, last, kind, norm FROM val WHERE field = :cf{n}{within}"
            f" AND (kind = 'entry' OR eid NOT IN (SELECT eid FROM val WHERE field = :cf{n} AND kind = 'entry'))")


def pairs(db, meta, fields, ids, params):
    """fields: two field names as the store keys them; returns {"rows": [[a, b, n]], "part": kind or None}"""
    params = dict(params)
    a, b = (_values(n, f, meta, ids, params) for n, f in enumerate(fields))
    head = f"WITH a(eid, uid, last, kind, v) AS MATERIALIZED ({a}), b(eid, uid, last, kind, v) AS MATERIALIZED ({b})"
    meet = "(a.uid BETWEEN b.uid AND b.last OR b.uid BETWEEN a.uid AND a.last)"
    query = (head + " SELECT a.v, b.v, count(DISTINCT a.eid), max(CASE WHEN a.uid >= b.uid THEN a.kind ELSE b.kind END),"
             " min(CASE WHEN a.uid >= b.uid THEN a.kind ELSE b.kind END)"
             f" FROM a JOIN b ON b.eid = a.eid{{}} GROUP BY a.v, b.v ORDER BY 3 DESC, 1, 2 LIMIT {LIMIT}")
    found = db.execute(query.format(" AND " + meet), params).fetchall()
    part = None
    if found:
        # the part both conditions hold on (the inner one; it inherits the outer value): for the links
        kinds = {r[3] for r in found} | {r[4] for r in found}
        if len(kinds) == 1 and kinds != {"entry"}:
            part = kinds.pop()
    else:
        found = db.execute(query.format(""), params).fetchall()
    rows = []
    for va, vb, n, *_ in found:
        shown = []
        for field, v in zip(fields, (va, vb)):
            if field in meta.props:     # the value as written, for its case-folded group
                r = db.execute("SELECT value FROM val WHERE field = ? AND norm = ? LIMIT 1", (field, v)).fetchone()
                v = r[0] if r else v
            shown.append(v)
        rows.append(shown + [n])
    return {"rows": rows, "part": part}
