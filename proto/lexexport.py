#!/usr/bin/env python3
"""Export a lexicon store's resources in standard formats (prototype).

Usage:
  lexexport.py STORE.db --list [--resource R] [--uri-base URI | --settings JSON] [--defs DIR]   formats, verdicts, what is left out (JSON)
  lexexport.py STORE.db --resource R --format ID [--uri-base URI | --settings JSON] [--out FILE] [--report]   the export
  lexexport.py STORE.db --formats                                                   the formats (JSON), for the author's settings
  --settings: {"uri_base": "...", "resources": {"<resource>": {"uri_base": "..."}}} (the author's settings)
  Formats: lexjsonl, skos, ontolex, xdxf, rdf.  --defs: a folder of export definitions (*.json) besides the shipped ones.

Exporters know the roles of things (label, definition, broader, sense, ...) and nothing of any one lexicon. A
definition (exporters/defs/*.json, or the lexicon's own) maps a resource's kinds, fields and links onto those roles. Only
what is mapped is exported; everything else is listed. The verdict per format is computed from what the resource declares:
yes (everything with a standard name has a place), partly, needs (an author setting is missing: uri_base), no.
"""
import json
import os
import sqlite3
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from exporters import FORMATS                       # noqa: E402
from exporters.base import Context                  # noqa: E402
from exporters.mapping import Mapping               # noqa: E402
from exporters import records as rec                # noqa: E402


class ExportError(Exception):
    pass


def connect(path):
    if not os.path.isfile(path):
        raise ExportError(f"no store {path!r}")
    return sqlite3.connect(f"file:{os.path.abspath(path)}?mode=ro", uri=True)


def _res(db, name):
    try:
        return rec.resource_row(db, name)
    except KeyError as e:
        raise ExportError(str(e).strip("'\"")) from None


def settings_for(settings, name):
    """the author's settings for one resource: the store-wide ones, with the resource's own over them"""
    s = dict(settings or {})
    s.update((s.get("resources") or {}).get(name) or {})
    return s


def listing(db, resource=None, settings=None, defs=()):
    out = []
    for res in ([_res(db, resource)] if resource else rec.resources(db)):
        h = res["header"].get("resource", {})
        mp = Mapping(res, defs)
        fmts = []
        for f in FORMATS.values():
            p = f.plan(mp, settings_for(settings, res["name"])).to_json()
            fmts.append({"id": f.id, "label": f.label, "ext": f.ext, "verdict": p["verdict"], "reason": p["reason"],
                         "needs": p["needs"], "exported": len(p["exported"]), "omitted": p["omitted"],
                         "omitted_extension": len(p["omitted_extension"])})
        out.append({"name": res["name"], "title": h.get("short_name") or h.get("title") or res["name"],
                    "licence": h.get("licence"), "records": rec.count(db, res["rid"]), "definition": mp.defn,
                    "formats": fmts})
    return {"resources": out}


def export(db, resource, fmt, out, settings=None, defs=()):
    """write resource `resource` as format `fmt` to the file object `out`; returns the report"""
    if fmt not in FORMATS:
        raise ExportError(f"unknown format {fmt!r} (known: {', '.join(FORMATS)})")
    f, res = FORMATS[fmt], _res(db, resource)
    mp = Mapping(res, defs)
    settings = settings_for(settings, resource)
    plan = f.plan(mp, settings)
    if plan.verdict in ("no", "needs"):
        raise ExportError(f"{f.label} is not available for {resource}: {plan.reason}")
    ctx = Context(db, res, mp, plan, f, settings)
    f.write(ctx, out)
    report = dict(ctx.report)
    report["__plan__"] = plan.to_json()
    return report


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    try:
        settings = json.loads(opt("--settings", "{}"))
    except ValueError:
        print("export error: --settings is not JSON", file=sys.stderr)
        return 2
    if opt("--uri-base"):
        settings["uri_base"] = opt("--uri-base")
    defs = [opt("--defs")] if opt("--defs") else []
    try:
        db = connect(argv[0])
        if "--formats" in argv:
            print(json.dumps([{"id": f.id, "label": f.label, "ext": f.ext, "needs_uri": f.needs_uri}
                              for f in FORMATS.values()], ensure_ascii=False))
            return 0
        if "--list" in argv:
            print(json.dumps(listing(db, opt("--resource"), settings, defs), ensure_ascii=False))
            return 0
        if not opt("--resource") or not opt("--format"):
            raise ExportError("give --resource and --format (or --list)")
        out = open(opt("--out"), "w", encoding="utf-8") if opt("--out") else sys.stdout
        try:
            report = export(db, opt("--resource"), opt("--format"), out, settings, defs)
        finally:
            if out is not sys.stdout:
                out.close()
    except ExportError as e:
        print(json.dumps({"error": str(e)}, ensure_ascii=False) if "--list" in argv else f"export error: {e}", file=sys.stderr)
        return 2
    if "--report" in argv or opt("--out"):
        plan = report.pop("__plan__")
        for k, v in sorted(report.items()):
            print(f"{v:8}  {k}", file=sys.stderr)
        print(f"verdict: {plan['verdict']} ({plan['reason']}); not exported: {len(plan['omitted'])} standard,"
              f" {len(plan['omitted_extension'])} extension items", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
