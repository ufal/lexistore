"""Generic RDF (Turtle) in the export's own vocabulary (lx: = uri_base + "ns#"): every unit, property, text and link."""
import re

from .base import Format, Plan, Turtle, iri, lit, tag, first
from .records import records


def pname(s):
    return re.sub(r"[^A-Za-z0-9_]+", "_", s).strip("_") or "x"


class Rdf(Format):
    id, label, ext, mime, needs_uri = "rdf", "RDF, own vocabulary (Turtle)", "ttl", "text/turtle", True

    def plan(self, mp, settings=None):
        p = Plan()
        for kind, items in (mp.res["header"].get("declares") or {}).items():
            p.exported.append((kind, "kind", kind, "lx:" + pname(kind).title()))
            for typ in ("props", "texts", "links"):
                p.exported += [(kind, typ, n, "lx:" + pname(n)) for n in items.get(typ, [])]
        if not (settings or {}).get("uri_base"):
            p.needs.append("uri_base")
        p.verdict = "needs" if p.needs else "yes"
        p.reason = "needs: uri_base" if p.needs else "everything, in the export's own vocabulary (not a shared standard)"
        return p

    def write(self, ctx, out):
        t = Turtle(out, {"lx": ctx.lx, "rdf": "http://www.w3.org/1999/02/22-rdf-syntax-ns#"})
        rn = ctx.res["name"]

        def emit(u, parent, lang):
            lg = tag(first(u["props"].get("lang"))) or lang
            pairs = [("a", "lx:" + pname(u.get("type") or u["kind"]).title())]
            if parent:
                pairs.append(("lx:inside", iri(ctx.uri(rn, parent))))
            for f, v in u["props"].items():
                pairs += [(f"lx:{pname(f)}", lit(x, lg)) for x in (v if isinstance(v, list) else [v])]
            for x in u["texts"]:
                pairs.append((f"lx:text_{pname(x['type'])}", lit(x["value"], tag(x["lang"]) or lg)))
            for l in u["links"]:
                tu = ctx.link_uri(l)
                if tu:
                    pairs.append((f"lx:link_{pname(l['type'])}", iri(tu)))
            t.node(iri(ctx.uri(rn, u["id"])), pairs)
            ctx.report[u.get("type") or u["kind"]] += 1
            for c in u["units"]:
                emit(c, u["id"], lg)

        for r in records(ctx.db, ctx.res):
            emit(r, None, None)
