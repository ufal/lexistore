"""OntoLex-Lemon (Turtle): lexical entries with canonical and other forms, lexical senses, lexical concepts, and the
syntax-semantics module's frames and arguments for slots.

Exported: entry (a space in the lemma makes it a multiword expression), lemma as the canonical form, UD pos as a
LexInfo part of speech where there is an equivalent, forms, senses with definitions, notes and examples, the link
from a sense to its concept (ontolex:isLexicalizedSenseOf), concepts (ontolex:LexicalConcept) with definitions and
broader / narrower / related, a sense's slots as a syntactic frame with its arguments. What a definition adds
(valency functors, classes ...) goes in the export's own vocabulary (lx:), named by the definition.
"""
from .base import Format, Turtle, iri, lit, tag, first
from .records import records

LEXINFO_POS = {"NOUN": "noun", "PROPN": "properNoun", "VERB": "verb", "ADJ": "adjective", "ADV": "adverb",
               "ADP": "adposition", "AUX": "auxiliary", "CCONJ": "coordinatingConjunction",
               "SCONJ": "subordinatingConjunction", "DET": "determiner", "PRON": "pronoun", "NUM": "numeral",
               "PART": "particle", "INTJ": "interjection", "SYM": "symbol"}
TERMS = {
    "entry": {("props", "label"): "@label", ("props", "pos"): "@pos", ("props", "lang"): "@lang",
              ("props", "pronunciation"): "ontolex:phoneticRep", ("links", "see-also"): "rdfs:seeAlso",
              ("links", "concept-member"): "ontolex:evokes"},
    "sense": {("texts", "definition"): "skos:definition", ("texts", "gloss"): "skos:definition",
              ("texts", "note"): "skos:note", ("links", "concept-member"): "ontolex:isLexicalizedSenseOf",
              ("links", "see-also"): "rdfs:seeAlso"},
    "form": {("props", "written-form"): "@written", ("props", "lang"): "@lang", ("props", "pronunciation"): "ontolex:phoneticRep"},
    "example": {("texts", "text"): "@example"},
    "concept": {("texts", "definition"): "skos:definition", ("texts", "gloss"): "skos:prefLabel",
                ("texts", "note"): "skos:note", ("props", "label"): "skos:prefLabel", ("props", "lang"): "@lang",
                ("links", "broader"): "skos:broader", ("links", "narrower"): "skos:narrower",
                ("links", "related"): "skos:related"},
    "argument": {},
}
UNITS = {"entry": "ontolex:LexicalEntry", "sense": "ontolex:LexicalSense", "form": "ontolex:Form",
         "concept": "ontolex:LexicalConcept", "example": "@example", "argument": "synsem:SyntacticArgument"}


class Ontolex(Format):
    id, label, ext, mime, needs_uri = "ontolex", "OntoLex-Lemon (Turtle)", "ttl", "text/turtle", True
    prefixes = {"ontolex": "http://www.w3.org/ns/lemon/ontolex#", "synsem": "http://www.w3.org/ns/lemon/synsem#",
                "lexinfo": "http://www.lexinfo.net/ontology/3.0/lexinfo#", "skos": "http://www.w3.org/2004/02/skos/core#",
                "rdfs": "http://www.w3.org/2000/01/rdf-schema#", "dct": "http://purl.org/dc/terms/"}

    def unit_term(self, role):
        return UNITS.get(role)

    def term(self, urole, typ, role):
        return TERMS.get(urole, {}).get((typ, role))

    def essential(self, plan, res):
        if any(e[0] == "entry" and e[1] == "props" and e[3] == "@label" for e in plan.exported):
            return True, ""
        return False, "no entries with a lemma" if not any(e[0] == "concept" for e in plan.exported) else \
            "concepts only: SKOS says it better"

    def write(self, ctx, out):
        t = Turtle(out, dict(self.prefixes, lx=ctx.lx))
        rn = ctx.res["name"]
        for rec in records(ctx.db, ctx.res):
            self.unit(ctx, t, rec, rn, None, None)

    def items(self, ctx, kind, u, lang):
        """(term, value, lang, type, name) for each exported item of unit u"""
        for typ, name, vals in ([("props", k, v) for k, v in u["props"].items()]
                                + [("texts", x["type"], x) for x in u["texts"]]):
            term = ctx.term(kind, typ, name)
            if term is None:
                ctx.report[f"left out: {kind} {typ[:-1]} {name}"] += 1
                continue
            for v in (vals if isinstance(vals, list) else [vals]):
                if typ == "texts":
                    yield term, v["value"], tag(v["lang"]) or lang, typ, name
                else:
                    yield term, v, lang, typ, name

    def link_pairs(self, ctx, kind, u):
        for l in u["links"]:
            term = ctx.term(kind, "links", l["type"])
            if term is None:
                ctx.report[f"left out: {kind} link {l['type']}"] += 1
                continue
            tu = ctx.link_uri(l)
            if tu:
                yield term, iri(tu)

    def unit(self, ctx, t, u, rn, parent, lang):
        kind = u["kind"]
        urole = ctx.mp.role("kinds", kind)
        cls = UNITS.get(urole)
        if cls is None:
            ctx.report[f"left out: {kind} units"] += 1
            return
        uri = ctx.uri(rn, u["id"])
        lang = ctx.lang_of(u) or lang
        if urole == "example":     # an example is a text of its sense
            for term, v, lg, typ, name in self.items(ctx, kind, u, lang):
                if term == "@example" and parent:
                    t.node(iri(parent), [("skos:example", lit(v, lg))])
            return
        pairs = [("a", cls)]
        forms = []
        for term, v, lg, typ, name in self.items(ctx, kind, u, lang):
            if term == "@label":
                forms.append(v)
            elif term == "@pos":
                lx = LEXINFO_POS.get(v)
                if lx:
                    pairs.append(("lexinfo:partOfSpeech", "lexinfo:" + lx))
                else:
                    ctx.report[f"left out: pos value {v}"] += 1
            elif term == "@written":
                pairs.append(("ontolex:writtenRep", lit(v, lang)))
            elif term == "@lang":
                pass
            elif term == "ontolex:phoneticRep":
                pairs.append((term, lit(v)))
            else:       # running text and labels carry the language; codes and values (functor, oblig ...) do not
                pairs.append((term, lit(v, lg if typ == "texts" or term in ("skos:prefLabel",) else None)))
        pairs += list(self.link_pairs(ctx, kind, u))
        if urole == "entry":
            if forms:
                cf = uri + "/canonical"
                pairs[0] = ("a", "ontolex:MultiwordExpression" if " " in forms[0] else "ontolex:Word")
                pairs.append(("ontolex:canonicalForm", iri(cf)))
                pairs += [("ontolex:otherForm", iri(f"{uri}/variant{i}")) for i in range(1, len(forms))]
                for i, f in enumerate(forms):
                    t.node(iri(cf if i == 0 else f"{uri}/variant{i}"), [("a", "ontolex:Form"), ("ontolex:writtenRep", lit(f, lang))])
        child_pairs = []
        slots = [c for c in u["units"] if ctx.mp.role("kinds", c["kind"]) == "argument"]
        for c in u["units"]:
            r = ctx.mp.role("kinds", c["kind"])
            if r in ("sense", "form"):
                child_pairs.append(("ontolex:sense" if r == "sense" else "ontolex:otherForm", iri(ctx.uri(rn, c["id"]))))
        if slots and urole == "sense":
            frame = uri + "/frame"
            pairs.append(("synsem:synBehavior", iri(frame)))
            t.node(iri(frame), [("a", "synsem:SyntacticFrame")]
                   + [("synsem:synArg", iri(ctx.uri(rn, s["id"]))) for s in slots])
        t.node(iri(uri), pairs + child_pairs)
        ctx.report[urole] += 1
        for c in u["units"]:
            self.unit(ctx, t, c, rn, uri, lang)
