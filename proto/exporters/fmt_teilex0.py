"""TEI Lex-0 (the TEI dictionary subset used by DARIAH / ELEXIS): <entry> with <form type="lemma"><orth>, <gramGrp>,
<sense> with <def>, <cit type="example"> and <cit type="translationEquivalent">, <xr> cross-references.

Exported: entries with their lemma (more lemma values as variant forms), UD pos (<gram type="pos">), pronunciation
(<pron>), valency frames (one <gram type="subcategorisation"> per slot in the sense's <gramGrp>), senses (nested, numbered), definitions/glosses (<def>), notes, examples, translation equivalents and
see-links (<xr>, target = the entry's xml:id). Not TEI Lex-0: concepts, slots, derivation links: the plan lists them.
"""
import io
import re
from xml.sax.saxutils import escape, quoteattr

from .base import Format, first
from .records import records

TERMS = {
    "entry": {("props", "label"): "orth", ("props", "pos"): "pos", ("props", "pronunciation"): "pron",
              ("props", "lang"): "@lang", ("texts", "note"): "note", ("links", "see-also"): "xr", ("links", "related"): "xr",
              ("links", "main-entry"): "xr", ("links", "sub-entry"): "xr", ("links", "synonym"): "xr",
              ("links", "antonym"): "xr"},
    "sense": {("texts", "definition"): "def", ("texts", "gloss"): "def", ("texts", "note"): "note",
              ("props", "pos"): "pos", ("props", "lang"): "@lang"},
    "translation": {("props", "label"): "quote", ("texts", "text"): "quote", ("props", "lang"): "@lang"},
    "example": {("texts", "text"): "quote"},
    "form": {("props", "written-form"): "orth", ("props", "lang"): "@lang"},
    "argument": {("props", "argument-function"): "function"},
}
UNITS = {"entry": "entry", "sense": "sense", "translation": "cit", "example": "cit", "form": "form", "argument": "gram"}
XR = {"see-also": "related", "related": "related", "synonym": "synonymy", "antonym": "antonymy",
      "main-entry": "main", "sub-entry": "sub"}


def xid(s):
    """an xml:id from a record id"""
    s = re.sub(r"[^\w.\-]", "_", str(s))
    return s if re.match(r"[A-Za-z_]", s) else "_" + s


class TeiLex0(Format):
    id, label, ext, mime = "teilex0", "TEI Lex-0 (XML)", "tei.xml", "application/xml"

    def unit_term(self, role):
        return UNITS.get(role)

    def term(self, urole, typ, role):
        return TERMS.get(urole, {}).get((typ, role))

    def essential(self, plan, res):
        if any(e[0] == "entry" and e[3] == "orth" for e in plan.exported):
            return True, ""
        return False, "no entries with a lemma: TEI Lex-0 is for dictionary entries"

    def write(self, ctx, out):
        h = ctx.res["header"].get("resource", {})
        title = escape(h.get("title") or ctx.res["name"])
        langs = h.get("langs") or []
        out.write('<?xml version="1.0" encoding="UTF-8"?>\n<TEI xmlns="http://www.tei-c.org/ns/1.0">\n<teiHeader>\n'
                  f'<fileDesc>\n<titleStmt><title>{title}</title></titleStmt>\n'
                  '<publicationStmt>' + (f'<availability><licence>{escape(str(h["licence"]))}</licence></availability>'
                                         if h.get("licence") else "<p>Exported from a lexjsonl store.</p>")
                  + '</publicationStmt>\n<sourceDesc><p>' + escape(str(h.get("citation") or h.get("source") or ctx.res["name"]))
                  + '</p></sourceDesc>\n</fileDesc>\n')
        if langs:
            out.write("<profileDesc><langUsage>" + "".join(
                f'<language ident={quoteattr(str(l))}>{escape(str(l))}</language>' for l in langs) + "</langUsage></profileDesc>\n")
        out.write('</teiHeader>\n<text>\n<body>\n')
        for rec in records(ctx.db, ctx.res):
            if ctx.mp.role("kinds", rec["kind"]) == "entry":
                self.entry(ctx, out, rec)
        out.write("</body>\n</text>\n</TEI>\n")

    def vals(self, ctx, kind, u):
        d = {}
        for typ, name, vs in ([("props", k, v) for k, v in u["props"].items()] + [("texts", x["type"], x["value"]) for x in u["texts"]]):
            term = ctx.term(kind, typ, name)
            if term is None:
                ctx.report[f"left out: {kind} {typ[:-1]} {name}"] += 1
            elif term != "@lang":
                d.setdefault(term, []).extend(vs if isinstance(vs, list) else [vs])
        return d

    def slot(self, ctx, u):
        """one valency slot as <gram type="subcategorisation">: its function first, then every exported property as
        a nested <gram type=NAME>; "" when nothing of it has a place"""
        d = self.vals(ctx, u["kind"], u)
        if not d:
            ctx.report["slots without an exported property"] += 1
            return ""
        ctx.report["slots"] += 1
        inner = "".join(f"<gram type={quoteattr(k)}>{escape(str(v))}</gram>"
                        for k in sorted(d, key=lambda k: (k != "function", k)) for v in d[k])
        return f'<gram type="subcategorisation">{inner}</gram>'

    def entry(self, ctx, out, rec):
        d = self.vals(ctx, "entry", rec)
        if "orth" not in d:
            ctx.report["entries without a lemma"] += 1
            return
        lang = ctx.lang_of(rec)
        out.write(f'<entry xml:id={quoteattr(xid(rec["id"]))}' + (f" xml:lang={quoteattr(lang)}" if lang else "") + ">\n")
        out.write('  <form type="lemma">' + f"<orth>{escape(d['orth'][0])}</orth>"
                  + "".join(f"<pron>{escape(v)}</pron>" for v in d.get("pron", [])) + "</form>\n")
        for v in d["orth"][1:]:
            out.write(f'  <form type="variant"><orth>{escape(v)}</orth></form>\n')
        if d.get("pos"):
            out.write("  <gramGrp>" + "".join(f'<gram type="pos">{escape(v)}</gram>' for v in d["pos"]) + "</gramGrp>\n")
        for v in d.get("note", []):
            out.write(f"  <note>{escape(v)}</note>\n")
        for c in rec["units"]:
            self.sense(ctx, out, c, 1)
        for l in rec["links"]:
            if ctx.term("entry", "links", l["type"]) == "xr":
                if l["target_id"] and l["target_resource"] == ctx.res["name"]:
                    out.write(f'  <xr type="{XR.get(l["type"], "related")}"><ref type="entry" target="#{xid(l["target_id"])}">'
                              f'{escape(l["label"] or l["target_id"])}</ref></xr>\n')
                else:
                    ctx.report["links without a target in this file"] += 1
        out.write("</entry>\n")
        ctx.report["entries"] += 1

    def sense(self, ctx, out, u, depth):
        role = ctx.mp.role("kinds", u["kind"])
        pad = "  " * depth
        if role == "sense":
            d = self.vals(ctx, u["kind"], u)
            body = []
            if d.get("pos"):
                body.append(f'{pad}  <gramGrp><gram type="pos">{escape(d["pos"][0])}</gram></gramGrp>\n')
            body += [f"{pad}  <def>{escape(v)}</def>\n" for v in d.get("def", [])]
            body += [f"{pad}  <note>{escape(v)}</note>\n" for v in d.get("note", [])]
            frame = [self.slot(ctx, c) for c in u["units"] if ctx.mp.role("kinds", c["kind"]) == "argument"]
            if any(frame):
                body.append(f'{pad}  <gramGrp>' + "".join(x for x in frame if x) + "</gramGrp>\n")
                ctx.report["valency frames"] += 1
            sub = io.StringIO()
            for c in u["units"]:
                if ctx.mp.role("kinds", c["kind"]) != "argument":
                    self.sense(ctx, sub, c, depth + 1)
            if not body and not sub.getvalue():
                ctx.report["senses left out: nothing of them has a place in TEI Lex-0"] += 1
                return
            out.write(f'{pad}<sense xml:id={quoteattr(xid(u["id"]))}>\n' + "".join(body) + sub.getvalue() + f"{pad}</sense>\n")
            ctx.report["senses"] += 1
        elif role in ("example", "translation"):
            d = self.vals(ctx, u["kind"], u)
            typ = "example" if role == "example" else "translationEquivalent"
            lang = ctx.lang_of(u)
            for q in d.get("quote", []):
                inner = "".join(f'<cit type="translationEquivalent"><quote>{escape(x["value"])}</quote></cit>'
                                for c in u["units"] if ctx.mp.role("kinds", c["kind"]) == "translation" for x in c["texts"])
                out.write(f'{pad}<cit type="{typ}"' + (f" xml:lang={quoteattr(lang)}" if lang else "")
                          + f"><quote>{escape(q)}</quote>{inner}</cit>\n")
        else:
            ctx.report[f"left out: {u['kind']} units"] += 1
