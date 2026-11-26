#!/usr/bin/env python3
"""Time a fixed set of queries against a store (each run twice: cold-ish, warm).

Usage: bench.py STORE.db [--out FILE.tsv]
"""
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import lexq  # noqa: E402

QUERIES = [
    "učitel",
    "lemma == učitel",
    "lemma ==/ignoreAccents ucitel",
    "lemma == učit* AND pos is NOUN",
    "segmentation = ost AND pos is NOUN",
    "pos is NOUN AND lang = cs",
    "morph[ position == suffix AND morph == ost ] AND pos is NOUN",
    "morph[ position == root AND morph == dik ] ; count by resource",
    "derived-from[ lemma == učit ]",
    "^derived-from[ lemma == učitelka ]",
    "form[ Case is Loc AND Number is Plur AND segmentation = ích ]",
    "form[ Case is Ine AND Number is Plur ] AND lang = fi",
    "lang = fi ; count by Case",
    "translation = teacher",
    'lemma =/regexp "^nej.*ší$"',
    "pos is ADJ AND lang = cs AND NOT morph[ position == suffix ]",
    "pos is NOUN ; count by lang",
]


def main(argv):
    db = lexq.connect(argv[0])
    out = open(argv[argv.index("--out") + 1], "w") if "--out" in argv else None
    if out:
        out.write("query\tresult\tfirst_s\tsecond_s\n")
    for q in QUERIES:
        times, res = [], None
        for _ in range(2):
            t0 = time.time()
            try:
                res = lexq.run(db, q, limit=3)
            except lexq.QueryError as e:
                res = {"error": str(e)}
            times.append(time.time() - t0)
        if "error" in res:
            summary = "ERROR " + res["error"]
        elif "count_by" in res:
            summary = "; ".join(f"{v}={n}" for v, n in res["rows"][:4])
        else:
            summary = f"{res['total']} entries: " + ", ".join(r["id"] for r in res["rows"])
        print(f"{times[0]:8.3f}s {times[1]:8.3f}s  {q}\n{'':20}{summary[:150]}", flush=True)
        if out:
            out.write(f"{q}\t{summary}\t{times[0]:.3f}\t{times[1]:.3f}\n")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
