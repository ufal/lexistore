"""The export registry's base: a format, its plan (what is exported, what is left out) and Turtle output helpers."""
import re
from collections import Counter
from urllib.parse import quote

from . import mapping as _mapping

UD_ONLY = re.compile(r"^x_")


class Plan:
    """what a format does with a resource: items exported (kind, type, name, term), items left out and why"""

    def __init__(self):
        self.exported, self.omitted, self.needs, self.verdict, self.reason = [], [], [], "no", ""

    def to_json(self):
        ext = [o for o in self.omitted if UD_ONLY.match(o[2])]
        std = [o for o in self.omitted if not UD_ONLY.match(o[2])]
        return {"verdict": self.verdict, "reason": self.reason, "needs": self.needs,
                "exported": [list(e) for e in self.exported], "omitted": [list(o) for o in std],
                "omitted_extension": [list(o) for o in ext]}


class Format:
    id = label = ext = mime = ""
    needs_uri = False
    prefixes = {}

    # unit roles the format can express, and (unit role, item type, role) -> term
    def unit_term(self, role):
        return None

    def term(self, unit_role, typ, role):
        return None

    def essential(self, plan, res):
        return True, ""

    def plan(self, mp, settings=None):
        """judge the resource under mapping `mp`: a Plan"""
        p, decl = Plan(), mp.res["header"].get("declares") or {}
        settings = settings or {}
        for kind, items in decl.items():
            urole = mp.role("kinds", kind)
            if urole is None or self.unit_term(urole) is None:
                p.omitted.append((kind, "kind", kind, "no mapping" if urole is None else f"{self.label} has no {urole}"))
                continue
            p.exported.append((kind, "kind", kind, self.unit_term(urole)))
            for typ, names in (("props", items.get("props", [])), ("texts", items.get("texts", [])),
                               ("links", items.get("links", []))):
                for name in names:
                    own = mp.predicate(self.id, typ, kind, name)
                    role = mp.role(typ, name)
                    t = own or (self.term(urole, typ, role) if role else None)
                    if t:
                        p.exported.append((kind, typ, name, t))
                    else:
                        p.omitted.append((kind, typ, name, "no mapping" if role is None else f"{self.label} has no {role}"))
        if self.needs_uri and not settings.get("uri_base"):
            p.needs.append("uri_base")
        ok, why = self.essential(p, mp.res)
        std = [o for o in p.omitted if not UD_ONLY.match(o[2])]
        if not ok:
            p.verdict, p.reason = "no", why
        elif p.needs:
            p.verdict, p.reason = "needs", "needs: " + ", ".join(p.needs)
        elif std:
            p.verdict, p.reason = "partly", f"{len(std)} of {len(std) + len(p.exported)} items have no place in {self.label}"
        else:
            p.verdict, p.reason = "yes", "everything with a standard name is exported"
        return p

    def write(self, ctx, out):
        raise NotImplementedError


class Context:
    """what a writer needs: the store, the resource, its mapping and plan, settings, and a report"""

    def __init__(self, db, res, mp, plan, fmt, settings=None):
        self.db, self.res, self.mp, self.plan_, self.fmt, self.settings = db, res, mp, plan, fmt, settings or {}
        self.report = Counter()
        self.base = (self.settings.get("uri_base") or "").strip()
        self.lx = self.base + "ns#"
        self._slug = {}

    def slug(self, name):
        return re.sub(r"[^A-Za-z0-9._-]+", "-", name).strip("-")

    def uri(self, resource, ident):
        return self.base + self.slug(resource) + "/" + quote(ident, safe="/:@")

    def uri_of(self, rec_or_unit, resource=None):
        return self.uri(resource or self.res["name"], rec_or_unit["id"])

    def link_uri(self, link):
        """the URI a resolved link points to, or None (unresolved links have no URI; they are counted)"""
        if link["unresolved"] or not link.get("target_id"):
            self.report["links without a resolved target"] += 1
            return None
        return self.uri(link["target_resource"], link["target_id"])

    def term(self, kind, typ, name):
        """the term the format has for item `name` of unit kind `kind`: a definition's own predicate, else the format's
        table through the item's role; None when the item is not exported"""
        own = self.mp.predicate(self.fmt.id, typ, kind, name)
        if own:
            return own
        role = self.mp.role(typ, name)
        urole = self.mp.role("kinds", kind)
        return self.fmt.term(urole, typ, role) if role and urole else None

    def lang_of(self, rec):
        v = rec["props"].get("lang")
        return tag(first(v)) if v else None


# ── Turtle ──
def esc(s):
    return (s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n").replace("\r", "\\r").replace("\t", "\\t"))


def lit(value, lang=None):
    s = '"' + esc(str(value)) + '"'
    return s + ("@" + lang if lang else "")


def iri(u):
    return "<" + u.replace(">", "%3E").replace(" ", "%20") + ">"


class Turtle:
    def __init__(self, out, prefixes):
        self.out, self.prefixes = out, prefixes
        for p, u in prefixes.items():
            out.write(f"@prefix {p}: <{u}> .\n")
        out.write("\n")

    def node(self, subject, pairs):
        """subject: rendered IRI or curie; pairs: [(predicate, rendered object)]; same predicates are joined"""
        by = {}
        for p, o in pairs:
            if o is not None:
                by.setdefault(p, []).append(o)
        if not by:
            return
        body = " ;\n    ".join(f"{p} " + " , ".join(os_) for p, os_ in by.items())
        self.out.write(f"{subject}\n    {body} .\n\n")


def tag(lang):
    """a language tag for a literal: lang codes of the store (cs, hbs, en) as they are, or None"""
    return lang if lang and re.fullmatch(r"[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*", lang) else None


def first(v):
    return v[0] if isinstance(v, list) else v
