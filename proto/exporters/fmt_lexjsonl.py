"""lexjsonl: the complete copy, in our own interchange format (LEXJSONL-SPEC.md). Lossless, and not a standard others read."""
import json
import zlib

from .base import Format, Plan
from .records import records


class LexJsonl(Format):
    id, label, ext, mime = "lexjsonl", "lexjsonl (complete copy)", "lex.jsonl", "application/x-ndjson"

    def plan(self, mp, settings=None):
        p = Plan()
        for kind, items in (mp.res["header"].get("declares") or {}).items():
            p.exported.append((kind, "kind", kind, "same"))
            for typ in ("props", "texts", "links"):
                p.exported += [(kind, typ, n, "same") for n in items.get(typ, [])]
        p.verdict, p.reason = "yes", "everything: our own format, not read by others"
        return p

    def write(self, ctx, out):
        def link(l):
            t = ({"resource": l["target_resource"], "id": l["target_id"]} if l["target_resource"] != ctx.res["name"]
                 else l["target_id"]) if l["target_id"] else None
            d = {"type": l["type"], "target": t}
            if l["label"]:
                d["label"] = l["label"]
            if l["unresolved"]:
                d["unresolved"] = True
            return d

        def unit(u):
            d = {"kind": u["kind"], "id": u["id"]}
            if u.get("n"):
                d["n"] = u["n"]
            if u["props"]:
                d["props"] = u["props"]
            if u["texts"]:
                d["texts"] = [{k: v for k, v in t.items() if v} for t in u["texts"]]
            if u["links"]:
                d["links"] = [link(l) for l in u["links"]]
            if u["units"]:
                d["units"] = [unit(c) for c in u["units"]]
            return d

        out.write(json.dumps({"type": "header", **ctx.res["header"]}, ensure_ascii=False) + "\n")
        for r in records(ctx.db, ctx.res):
            d = unit(r)
            d.pop("kind")
            d = {"type": r["type"], **d}
            nat = ctx.db.execute("SELECT native FROM native WHERE eid = ?", (r["uid"],)).fetchone()
            if nat and nat[0]:
                d["native"] = zlib.decompress(nat[0]).decode("utf-8") if isinstance(nat[0], bytes) else nat[0]
            out.write(json.dumps(d, ensure_ascii=False) + "\n")
            ctx.report["records"] += 1
