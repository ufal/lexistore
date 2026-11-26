#!/usr/bin/env python3
"""Validate lexjsonl 0.1 files (draft): schema per line, plus checks a schema cannot express.

Usage: validate.py [--sample N] FILE.lex.jsonl [...]   (needs the `jsonschema` package)

--sample N  check only the header and the first N entries of each file (full validation of
            multi-GB files with jsonschema takes hours)

Checks beyond the schema:
- line 1 is the header, and there is exactly one header
- ids are unique within the file (entries, concepts, all units)
- every prop, text type, unit kind and link type used is declared in header.declares
- local link targets exist in the file (otherwise a warning: they may be in a later file or unresolved)
"""
import json
import sys
from pathlib import Path

import jsonschema

SCHEMA = json.loads((Path(__file__).parent / "lexjsonl.schema.json").read_text())
VALIDATOR = jsonschema.Draft202012Validator(SCHEMA)
# one validator per line type, so errors point into the object instead of "not valid under oneOf"
_BASE = {k: v for k, v in SCHEMA.items() if k != "oneOf"}
BY_TYPE = {t: jsonschema.Draft202012Validator({**_BASE, "$ref": f"#/$defs/{t}"})
           for t in ("header", "entry", "concept")}


def walk(node, kind):
    yield kind, node
    for u in node.get("units", []):
        yield from walk(u, u["kind"])


def check(path, sample=None):
    errors, warnings = [], []
    ids, targets = set(), []
    header = None
    fh = open(path, encoding="utf-8")
    for no, line in enumerate(fh, 1):
        if sample is not None and no > sample + 1:
            warnings.append(f"sampled: only the first {sample} entries were checked")
            break
        if not line.strip():
            continue
        try:
            obj = json.loads(line)
        except json.JSONDecodeError as e:
            errors.append(f"line {no}: not JSON: {e}")
            continue
        validator = BY_TYPE.get(obj.get("type"), VALIDATOR)
        for err in validator.iter_errors(obj):
            loc = "/".join(str(p) for p in err.absolute_path)
            errors.append(f"line {no}: schema: {loc}: {err.message[:200]}")
        t = obj.get("type")
        if no == 1 and t != "header":
            errors.append("line 1: first line must be the header")
        if t == "header":
            if header is not None:
                errors.append(f"line {no}: second header")
            header = obj
            continue
        if header is None:
            continue
        declares = header.get("declares", {})
        for kind, node in walk(obj, "entry" if t == "entry" else "concept"):
            nid = node.get("id")
            if nid in ids:
                errors.append(f"line {no}: duplicate id {nid!r}")
            ids.add(nid)
            d = declares.get(kind)
            if d is None:
                errors.append(f"line {no}: kind {kind!r} not declared in header")
                continue
            for p in node.get("props", {}):
                if p not in d.get("props", []):
                    errors.append(f"line {no}: {nid}: prop {p!r} not declared for {kind}")
            for tx in node.get("texts", []):
                if tx["type"] not in d.get("texts", []):
                    errors.append(f"line {no}: {nid}: text type {tx['type']!r} not declared for {kind}")
            for u in node.get("units", []):
                if u["kind"] not in d.get("units", []):
                    errors.append(f"line {no}: {nid}: unit kind {u['kind']!r} not declared for {kind}")
            for ln in node.get("links", []):
                if ln["type"] not in d.get("links", []):
                    errors.append(f"line {no}: {nid}: link type {ln['type']!r} not declared for {kind}")
                if isinstance(ln["target"], str):
                    targets.append((no, nid, ln["target"]))
    for no, nid, tgt in targets:
        if tgt not in ids and sample is None:
            warnings.append(f"line {no}: {nid}: link target {tgt!r} not in this file")
    return errors, warnings


def main(argv):
    sample = None
    if "--sample" in argv:
        i = argv.index("--sample")
        sample = int(argv[i + 1])
        argv = argv[:i] + argv[i + 2:]
    bad = 0
    for path in argv:
        errors, warnings = check(path, sample)
        print(f"{path}: {'OK' if not errors else 'FAIL'} ({len(errors)} errors, {len(warnings)} warnings)")
        for m in errors:
            print("  ERROR", m)
        for m in warnings:
            print("  warn ", m)
        bad += bool(errors)
    return 1 if bad else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
