"""What a lexicon's kinds, fields and links *mean*, for export: roles shared by all formats.

A format never knows VALLEX or SynSemClass. It knows roles (label, definition, broader, sense, ...). This module maps
a resource's own names onto roles: first the defaults (the standard names of the lexjsonl format), then the
definition that matches the resource (exporters/defs/*.json, or one the lexicon's author supplies), then the author's
overrides. Nothing is guessed: an item with no role is not exported, and the report says so.

Definition file:
  {"id": "...", "match": {"mapping": [header conversion.mapping values], "resource": [name globs]},
   "kinds": {"slot": "argument"}, "props": {"lemma": "label"}, "texts": {...}, "links": {"role": "related"},
   "concepts": {"field": "x_kind", "schemes": {"class": "Verb classes", ...}},
   "formats": {"ontolex": {"props": {"functor": "lx:functor"}, "links": {...}, "texts": {...}}}}
A format-specific entry names a predicate ("prefix:local") for an item the format has no standard term for; the
prefix `lx:` is the export's own vocabulary (uri_base + "ns#"). Keys are `name`, or `kind.name` to be specific.
"""
import fnmatch
import glob
import json
import os

HERE = os.path.dirname(os.path.abspath(__file__))
TYPES = ("kinds", "props", "texts", "links")

DEFAULT = {
    "kinds": {"entry": "entry", "concept": "concept", "sense": "sense", "form": "form", "example": "example",
              "translation": "translation", "component": "component", "etymology": "etymology", "slot": "argument"},
    "props": {"lemma": "label", "pos": "pos", "lang": "lang", "pron": "pronunciation", "form": "written-form",
              "functor": "argument-function"},
    "texts": {"definition": "definition", "gloss": "gloss", "note": "note", "text": "text"},
    "links": {"hypernym": "broader", "hyponym": "narrower", "related": "related", "synonym": "synonym",
              "antonym": "antonym", "see": "see-also", "main-entry": "main-entry", "subentry": "sub-entry",
              "concept": "concept-member", "translation-of": "translation-of", "derived-from": "derived-from"},
}


def definitions(extra_dirs=()):
    out = []
    for d in (os.path.join(HERE, "defs"),) + tuple(extra_dirs):
        for f in sorted(glob.glob(os.path.join(d, "*.json"))):
            with open(f, encoding="utf-8") as fh:
                x = json.load(fh)
            x["_file"] = f
            out.append(x)
    return out


def matches(defn, res):
    m = defn.get("match") or {}
    mapping = (res["header"].get("conversion") or {}).get("mapping")
    return (mapping in (m.get("mapping") or [])) or any(fnmatch.fnmatch(res["name"], g) for g in m.get("resource") or [])


class Mapping:
    def __init__(self, res, extra_dirs=(), override=None):
        self.res, self.defn = res, None
        self.roles = {t: dict(DEFAULT[t]) for t in TYPES}
        self.formats, self.concepts = {}, {}
        layers = [d for d in definitions(extra_dirs) if matches(d, res)] + ([override] if override else [])
        for d in layers:
            self.defn = d.get("id", self.defn)
            for t in TYPES:
                self.roles[t].update(d.get(t) or {})
            for f, spec in (d.get("formats") or {}).items():
                self.formats.setdefault(f, {}).update(spec)
            self.concepts.update(d.get("concepts") or {})

    def role(self, typ, name):
        return self.roles[typ].get(name) or self.roles[typ].get(name.lower())

    def predicate(self, fmt, typ, kind, name):
        """a definition's own predicate for an item in this format, or None"""
        spec = (self.formats.get(fmt) or {}).get(typ) or {}
        return spec.get(f"{kind}.{name}") or spec.get(name)

    def concept_kind(self, rec):
        f = self.concepts.get("field")
        v = rec["props"].get(f) if f else None
        return v[0] if isinstance(v, list) else v

    def scheme_name(self, rec):
        k = self.concept_kind(rec)
        return (self.concepts.get("schemes") or {}).get(k, k) if k else None
