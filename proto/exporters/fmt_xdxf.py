"""XDXF (logical format, revision 033): the dictionary-article format most dictionary programs read.

Exported: entries (<ar>) with the lemma (<k>, further variants as more <k>), UD pos (<gr>), pronunciation (<tr>), senses
as nested <def> with their definition or gloss (<deftext>), equivalents (<dtrn>), examples (<ex>) and see-links
(<kref>). Not XDXF: concepts, slots, forms with features, derivation links: the plan lists what is left out.
"""
from xml.sax.saxutils import escape

from .base import Format, first
from .records import records

TERMS = {
    "entry": {("props", "label"): "k", ("props", "pos"): "gr", ("props", "pronunciation"): "tr", ("props", "lang"): "@lang",
              ("links", "see-also"): "kref", ("links", "main-entry"): "kref", ("links", "sub-entry"): "kref"},
    "sense": {("texts", "definition"): "deftext", ("texts", "gloss"): "deftext", ("texts", "note"): "co",
              ("props", "pos"): "gr", ("props", "lang"): "@lang"},
    "translation": {("props", "label"): "dtrn", ("props", "lang"): "@lang"},
    "example": {("texts", "text"): "ex_orig"},
    "form": {("props", "written-form"): "k", ("props", "lang"): "@lang"},
}
UNITS = {"entry": "ar", "sense": "def", "translation": "dtrn", "example": "ex", "form": "k"}


class Xdxf(Format):
    id, label, ext, mime = "xdxf", "XDXF (dictionary articles)", "xdxf", "application/xml"

    def unit_term(self, role):
        return UNITS.get(role)

    def term(self, urole, typ, role):
        return TERMS.get(urole, {}).get((typ, role))

    def essential(self, plan, res):
        if any(e[0] == "entry" and e[3] == "k" for e in plan.exported):
            return True, ""
        return False, "no entries with a lemma: XDXF is for word articles"

    def write(self, ctx, out):
        h = ctx.res["header"].get("resource", {})
        langs = h.get("langs") or [""]
        out.write(f'<?xml version="1.0" encoding="UTF-8"?>\n<xdxf lang_from="{escape(str(langs[0])).upper()}"'
                  f' lang_to="{escape(str(langs[-1])).upper()}" format="logical" revision="033">\n<meta_info>\n'
                  f'  <title>{escape(h.get("title") or ctx.res["name"])}</title>\n'
                  f'  <full_title>{escape(h.get("title") or ctx.res["name"])}</full_title>\n')
        for k, tag_ in (("description", "description"), ("licence", "description"), ("citation", "description")):
            if h.get(k):
                out.write(f"  <{tag_}>{escape(str(h[k]) if k == 'description' else k + ': ' + str(h[k]))}</{tag_}>\n")
        out.write("</meta_info>\n<lexicon>\n")
        for rec in records(ctx.db, ctx.res):
            if ctx.mp.role("kinds", rec["kind"]) == "entry":
                self.entry(ctx, out, rec)
        out.write("</lexicon>\n</xdxf>\n")

    def vals(self, ctx, kind, u):
        """{xml element: [values]} of the exported items of unit u"""
        d = {}
        for typ, name, vs in ([("props", k, v) for k, v in u["props"].items()] + [("texts", x["type"], x["value"]) for x in u["texts"]]):
            term = ctx.term(kind, typ, name)
            if term is None:
                ctx.report[f"left out: {kind} {typ[:-1]} {name}"] += 1
            elif term != "@lang":
                d.setdefault(term, []).extend(vs if isinstance(vs, list) else [vs])
        return d

    def entry(self, ctx, out, rec):
        d = self.vals(ctx, "entry", rec)
        if "k" not in d:
            ctx.report["entries without a lemma"] += 1
            return
        out.write("<ar>\n" + "".join(f"  <k>{escape(k)}</k>\n" for k in d["k"]))
        for tag_ in ("gr", "tr"):
            for v in d.get(tag_, []):
                out.write(f"  <{tag_}>{escape(v)}</{tag_}>\n")
        for l in rec["links"]:
            if ctx.term("entry", "links", l["type"]) == "kref" and l["target_id"]:
                out.write(f"  <kref>{escape(l['label'] or l['target_id'])}</kref>\n")
        for c in rec["units"]:
            self.sense(ctx, out, c, 1)
        out.write("</ar>\n")
        ctx.report["entries"] += 1

    def sense(self, ctx, out, u, depth):
        role = ctx.mp.role("kinds", u["kind"])
        pad = "  " * depth
        if role == "sense":
            d = self.vals(ctx, u["kind"], u)
            out.write(f"{pad}<def>\n")
            for v in d.get("gr", []):
                out.write(f"{pad}  <gr>{escape(v)}</gr>\n")
            trs = [x for c in u["units"] if ctx.mp.role("kinds", c["kind"]) == "translation"
                   for x in self.vals(ctx, c["kind"], c).get("dtrn", [])]
            text = d.get("deftext", [])
            if text or trs:
                out.write(f"{pad}  <deftext>" + " ".join(escape(x) for x in text)
                          + ("; " if text and trs else "") + "; ".join(f"<dtrn>{escape(x)}</dtrn>" for x in trs) + "</deftext>\n")
            for v in d.get("co", []):
                out.write(f"{pad}  <co>{escape(v)}</co>\n")
            for c in u["units"]:
                self.sense(ctx, out, c, depth + 1)
            out.write(f"{pad}</def>\n")
            ctx.report["senses"] += 1
        elif role == "example":
            tr = [x["value"] for c in u["units"] for x in c["texts"] if ctx.mp.role("kinds", c["kind"]) == "translation"]
            for orig in self.vals(ctx, u["kind"], u).get("ex_orig", []):
                out.write(f'{pad}<ex type="exm"><ex_orig>{escape(orig)}</ex_orig>'
                          + "".join(f"<ex_tran>{escape(x)}</ex_tran>" for x in tr) + "</ex>\n")
        elif role not in ("translation",):
            ctx.report[f"left out: {u['kind']} units"] += 1
