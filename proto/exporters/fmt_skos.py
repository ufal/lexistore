"""SKOS (Turtle): the concepts of a resource: wordnet synsets, SynSemClass classes, thesaurus concepts.

Exported: concepts (skos:Concept) with labels, definitions, notes and broader / narrower / related links to resolved
concepts; the words that link to a concept become its alternative labels; concepts without a broader concept are top
concepts of their scheme (one scheme per resource, or per concept kind where the definition names the kind field).
Not SKOS: antonyms, meronyms, the words themselves (only as labels), anything else: the plan lists what is left out.
"""
from .base import Format, Turtle, iri, lit, tag, first
from .records import records, members

CONCEPT = {("texts", "definition"): "skos:definition", ("texts", "gloss"): "@label", ("texts", "note"): "skos:note",
           ("props", "label"): "@label", ("props", "lang"): "@lang", ("links", "broader"): "skos:broader",
           ("links", "narrower"): "skos:narrower", ("links", "related"): "skos:related",
           ("links", "exact-match"): "skos:exactMatch", ("links", "close-match"): "skos:closeMatch",
           ("links", "related-match"): "skos:relatedMatch"}
# the words that give concepts their labels: nothing of theirs is exported but the lemma and its language
WORDS = {("props", "label"): "@member", ("props", "lang"): "@member"}


class Skos(Format):
    id, label, ext, mime, needs_uri = "skos", "SKOS (Turtle)", "ttl", "text/turtle", True
    prefixes = {"skos": "http://www.w3.org/2004/02/skos/core#", "dct": "http://purl.org/dc/terms/"}

    def unit_term(self, role):
        return {"concept": "skos:Concept", "entry": "@member", "sense": "@member"}.get(role)

    def term(self, urole, typ, role):
        return (CONCEPT if urole == "concept" else WORDS if urole == "entry" else {}).get((typ, role))

    def essential(self, plan, res):
        if any(e[0] == "concept" and e[1] == "kind" for e in plan.exported):
            return True, ""
        return False, "no concepts: this resource has words, not concepts"

    def write(self, ctx, out):
        t = Turtle(out, dict(self.prefixes, rdfs="http://www.w3.org/2000/01/rdf-schema#"))
        rn = ctx.res["name"]
        h = ctx.res["header"].get("resource", {})
        schemes, tops, nb = {}, {}, {}
        for rec in records(ctx.db, ctx.res):
            if rec["type"] != "concept":
                continue
            uri = ctx.uri(rn, rec["id"])
            sname = ctx.mp.scheme_name(rec)
            suri = ctx.uri(rn, "scheme") + (("-" + ctx.slug(sname)) if sname else "")
            schemes.setdefault(suri, sname)
            lang = ctx.lang_of(rec)
            pairs = [("a", "skos:Concept"), ("skos:inScheme", iri(suri))]
            labels, broader = [], 0
            for typ, name, vals in ([("props", k, v) for k, v in rec["props"].items()]
                                    + [("texts", x["type"], [x]) for x in rec["texts"]]):
                term = ctx.term("concept", typ, name)
                if term is None:
                    ctx.report[f"left out: {typ[:-1]} {name}"] += 1
                    continue
                for v in (vals if isinstance(vals, list) else [vals]):
                    if typ == "texts":
                        lg, v = tag(v["lang"]) or lang, v["value"]
                    else:
                        lg = lang
                    if term == "@label":
                        labels.append((v, lg))
                    elif term != "@lang":
                        pairs.append((term, lit(v, lg)))
            for l in rec["links"]:
                term = ctx.term("concept", "links", l["type"])
                if term is None:
                    ctx.report[f"left out: link {l['type']}"] += 1
                    continue
                tu = ctx.link_uri(l)
                if tu:
                    pairs.append((term, iri(tu)))
                    broader += term == "skos:broader"
            if not labels:      # a concept needs a label: its id is the one thing it always has
                labels.append((rec["id"], None))
            pairs.append(("skos:prefLabel", lit(*labels[0])))
            pairs += [("skos:altLabel", lit(*x)) for x in labels[1:]]
            seen = {x[0] for x in labels}
            for lemma, lg in members(ctx.db, rec["uid"]):
                if lemma not in seen:
                    seen.add(lemma)
                    pairs.append(("skos:altLabel", lit(lemma, tag(lg))))
            if not broader:
                pairs.append(("skos:topConceptOf", iri(suri)))
                tops.setdefault(suri, []).append(uri)
            t.node(iri(uri), pairs)
            ctx.report["concepts"] += 1
        for suri, sname in schemes.items():
            title = h.get("title") or h.get("short_name") or rn
            pairs = [("a", "skos:ConceptScheme"), ("dct:title", lit(f"{title}: {sname}" if sname else title))]
            if h.get("licence"):
                pairs.append(("dct:license", lit(h["licence"])))
            if h.get("url"):
                pairs.append(("dct:source", iri(h["url"])))
            pairs += [("skos:hasTopConcept", iri(c)) for c in tops.get(suri, [])]
            t.node(iri(suri), pairs)
