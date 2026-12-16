#!/usr/bin/env python3
"""Query a lexicon store with LQL, the lexicon query language (prototype).

LQL is LexCQL plus brackets. A query with no brackets is LexCQL.

Usage: lexq.py STORE.db 'QUERY' [--limit N] [--offset N] [--json] [--sql] [--ql lexcql|dcql]
       (--ql dcql: the query is DCQL, DeriSearch's language, read by dcql.py; QUERY-SPEC.md §11)
       lexq.py STORE.db --entry UID        the entry containing unit UID, rebuilt as JSON
       lexq.py STORE.db --concepts [--resource R]   every concept: id, label, props, how many units link to it
       lexq.py STORE.db --concept ID [--resource R] the words linked to concept ID: resource, headword, the
                                           linking unit's props (one query for a map of the concept)
       lexq.py STORE.db --record UID       the same entry as a lexjsonl record (as the reader wrote it, nearly)
       lexq.py STORE.db --browse [--at N | --letter L | --start WORD | --after N | --before N] [--limit N] [--resource R] [--lang L]
                                           a page of the headword list (N: a place in the list, from a page);
                                           --lang: only headwords of language L, over all resources (or of
                                           --resource), in L's order
       lexq.py STORE.db --probe LO HI [--k K] [--resource R] [--lang L]   K headwords spread over places LO..HI (HI -1: the end)
       lexq.py STORE.db --neighbours UID [--resource R] [--lang L]  the headwords before and after an entry
       lexq.py STORE.db --letters [--resource R] [--lang L]   the letter row, in order, with counts
       lexq.py STORE.db --languages        the languages of the headword list, with counts per resource
       lexq.py STORE.db --parse QUERY [--ql dcql]   the query's structure as JSON (for a query builder)
       lexq.py STORE.db --suggest FIELD PREFIX [--kind KIND] [--limit N]   values starting with PREFIX
       lexq.py STORE.db --profile 'QUERY' [--budget SECONDS]   for a slow query: the store, the cost of each condition, SQLite's plan
       lexq.py STORE.db --stats            resources and declared fields, as JSON
       lexq.py STORE.db --schema           what a query builder needs: per unit kind its fields (with the
                                           values of closed fields), texts, parts and links, as JSON

Language (QUERY-SPEC.md):
  field = word        the whole value, * and ? as wildcards, ignoring case
  field = "pattern"   a regular expression over the whole value (%c ignore case, %d ignore accents)
  field == string     exactly this string;  <> not this string;  is  vocabulary value;  < <= > >= numbers
  In running text (definitions, examples, …) and in segmentation, = looks for a word.
  != is NOT … =.  resource is a field: the name of the resource an entry is in.
  A term on its own is lemma = term.  AND / OR / NOT left to right, ( ); NOT also before a clause.
  --ql lexcql reads LexCQL as LexFCS specifies it instead (what the FCS endpoint does).
  Extensions:
    part[ … ]        a part of this kind anywhere below (sense, form, component, example,
                     translation, etymology, slot; aliases morph = component, frame = sense,
                     citation = example). Inside the brackets, conditions hold on that part,
                     or on a value it inherits from an enclosing part.
    entry[ … ]       the entry's own values, not values on the parts below it. Part-specific
                     fields (translation, citation) still look down.
    link[ … ]        follow a link from this part's subtree to a target entry (derived-from,
                     subentry, main-entry, see, …);  ^link[ … ] follows it backwards.
    NOT part[ … ]    no such part;   a NOT b  =  a and not b
    ; count by FIELD[, FIELD]         instead of a list of entries (FIELD or resource)
    ; list KIND                       the parts of that kind that matched (example, sense, …), each with its entry
  At the top level (outside brackets) a field matches anywhere in the entry, as in flat LexFCS.
  lemma is the headword only: a translation unit's lemma is the translation index, not a second headword.
"""
import difflib
import fnmatch
import importlib
import functools
from collections import Counter
import json
import os
import re
from collections import defaultdict
import sqlite3
import sys
import time
import unicodedata
import zlib

KINDS = {"sense", "form", "component", "example", "translation", "etymology", "slot"}
KIND_ALIAS = {"morph": "component", "frame": "sense", "citation": "example"}
# entry[ … ] is the entry unit's own values. "entry" (the top level) stays flat: a field matches
# anywhere in the entry, which is where a translation's lemma is also called lemma.
ENTRY_OWN = "entry:own"


def _at_entry(level):
    """the top level, flat or restricted to the entry unit's own values"""
    return level == "entry" or level == ENTRY_OWN
TEXT_TYPES = {"definition", "gloss", "text", "note"}
NUMREL = ("<", ">", "<=", ">=")
NUMBER = re.compile(r"[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?")
UD_PREFIXES = ("https://universaldependencies.org/u/pos/", "https://universaldependencies.org/u/feat/")


class QueryError(Exception):
    """kind: what an SRU client is told (syntax, index = unknown field, relation, unsupported)"""
    def __init__(self, msg, kind="syntax"):
        super().__init__(msg)
        self.kind = kind


def norm(s):
    return unicodedata.normalize("NFC", s).casefold()


def fold(s):
    d = unicodedata.normalize("NFKD", s.casefold())
    return "".join(ch for ch in d if not unicodedata.combining(ch)).casefold()


# ── lexer ──────────────────────────────────────────────────────────────
CALC = re.compile(r"(length|count|letters)\(\s*([^()\s]+)\s*\)$", re.I)     # computed values: length(lemma), count(sense)
REF = re.compile(r"([*?]*)@([A-Za-z_][\w-]*)([*?]*)$")    # @name, with wildcards round it: a reference to a field
CQL_OPS = {"&": "AND", "|": "OR", "!": "NOT"}     # CQL's own spelling, standalone, in LQL (not in LexCQL)
TOKEN = re.compile(r'\s*(?:(?P<q>"(?:\\.|[^"\\])*")|(?P<sym>==|!=|<>|<=|>=|[()\[\];/=<>])|(?P<w>(?:[^\s()\[\];/=<>"!]|!(?!=))+))')


def lex(s):
    out, pos = [], 0
    s = s.rstrip()
    while pos < len(s):
        m = TOKEN.match(s, pos)
        if not m or m.end() == pos:
            raise QueryError(f"cannot read the query at position {pos}: {s[pos:pos + 20]!r}")
        pos = m.end()
        if m.group("q"):
            out.append(("term", m.group("q")[1:-1]))
        elif m.group("sym"):
            out.append(("sym", m.group("sym")))
        else:
            out.append(("word", m.group("w")))
    return out


# ── how LQL reads a search clause (the LexCQL dialect reads it as LexFCS says) ──
# fields whose value is a row of parts: = looks for one of them, as in running text
TOKENISED = {"segmentation", "structure"}


def anchored(rx):
    """a pattern that has to match the whole value (the matcher finds a pattern anywhere)"""
    depth, top_alt, k = 0, False, 0
    while k < len(rx):      # an alternation outside parentheses needs a group around the whole
        ch = rx[k]
        if ch == "\\":
            k += 1
        elif ch == "[":
            k = rx.find("]", k + 2) if rx.find("]", k + 2) >= 0 else len(rx)
        elif ch == "(":
            depth += 1
        elif ch == ")":
            depth -= 1
        elif ch == "|" and depth == 0:
            top_alt = True
        k += 1
    return f"^({rx})$" if top_alt else f"^{rx}$"


def literal(term):
    """every character of term as itself, in the matcher's escaping"""
    return re.sub(r"([*?\\])", r"\\\1", re.sub(r'\\([*?"\\])', r"\1", term))


def native_clause(index, rel, mods, term, quoted, running):
    """an LQL clause as the matcher's (relation, modifiers, term):
         = word        the whole value, * and ? as wildcards, ignoring case
         = "pattern"   a regular expression over the whole value, case as written
         == / <>       exactly this string
       In running text (definitions, examples, …) = looks for a word."""
    if rel in ("==", "<>"):
        return rel, mods, term if mods.get("regexp") else literal(term)
    if rel != "=" or mods.get("regexp"):
        return rel, mods, term
    if not quoted:
        if running:
            return "=", mods, term
        return "==", dict({} if mods.get("respectcase") else {"ignorecase": True}, **mods), term
    try:
        re.compile(term)
    except re.error as e:
        raise QueryError(f'"{term}" in quotes is a regular expression, and not a valid one ({e}). '
                         f"For wildcards leave the quotes out; for the exact string use ==")
    mods = dict(mods, regexp=True)
    if not running:
        return "==", mods, anchored(term)
    if not mods.get("ignorecase"):
        mods["respectcase"] = True
    if re.search(r"\s", term):     # several words: a pattern over the text, from word to word
        return "==", mods, rf"(?<!\w)(?:{term})(?!\w)"
    return "=", mods, anchored(term)


# ── parser ─────────────────────────────────────────────────────────────
class Parser:
    RELS = {"=", "==", "!=", "<>", "<", ">", "<=", ">="}

    def __init__(self, toks, part_names, running=None):
        """running: for LQL, a function saying whether a field is running text; None reads LexCQL"""
        self.t, self.i, self.part_names, self.running = toks, 0, part_names, running
        self.raw = False        # keep clauses as written, with whether the term was quoted (--parse)

    def leaf(self, index, rel, mods, term, quoted):
        if self.raw:
            return ("SEARCH", index, rel, mods, term, quoted)
        m = REF.match(term) if self.running and not quoted and rel in ("=", "==", "<>") else None
        if m:      # @name: compare with the value of another field of the enclosing unit (see Compiler.ref_cond)
            return ("SEARCH", index, rel, dict(mods, ref=(m[2], m[1], m[3]), running=bool(self.running(index))), SEP)
        if self.running:
            rel, mods, term = native_clause(index, rel, mods, term, quoted, self.running(index))
        return ("SEARCH", index, rel, mods, term)

    def flags(self, mods):
        """CQP's %c (ignore case) and %d (ignore accents) after a quoted term"""
        while self.running and self.peek()[0] == "word" and re.fullmatch(r"%[cd]+", self.peek()[1]):
            f = self.take()[1]
            if "c" in f:
                mods["ignorecase"] = True
            if "d" in f:
                mods["ignoreaccents"] = True

    def peek(self, k=0):
        return self.t[self.i + k] if self.i + k < len(self.t) else (None, None)

    def take(self):
        tok = self.peek()
        self.i += 1
        return tok

    def expect(self, sym):
        k, v = self.take()
        if v != sym:
            raise QueryError(f"expected {sym!r}, found {v!r}" + self.quote_hint(2))

    def bool_op(self, k=0):
        """AND / OR / NOT at this place, or None; LQL also reads CQL's standalone & | !"""
        typ, v = self.peek(k)
        if typ != "word":
            return None
        u = v.upper()
        if self.running and u in CQL_OPS:
            return CQL_OPS[u]
        return u if u in ("AND", "OR", "NOT") else None

    def is_bool(self, k=0):
        return self.bool_op(k) is not None

    def query(self):
        e = self.expr()
        cmd = None
        if self.peek() == ("sym", ";"):
            self.take()
            words = [v for _, v in self.t[self.i:]]
            self.i = len(self.t)
            cmd = words
        if self.i < len(self.t):
            raise QueryError(f"unexpected {self.peek()[1]!r}" + self.quote_hint())
        return e, cmd

    def quote_hint(self, back=1):
        """what to say when a term was cut short: several words or special characters belong in quotes"""
        at = self.i - back
        before = self.t[at] if at >= 0 else (None, None)
        if self.running and before[0] == "word" and (self.t[at + 1][0] if at + 1 < len(self.t) else None) in ("word", "sym", "term", "q"):
            return f' (after {before[1]!r}). A term with spaces or special characters goes in quotes: lemma = "ice cream", or lemma == "a/b" for the exact text'
        return ""

    def expr(self):
        left = self.clause()
        while self.is_bool():
            op = self.bool_op()
            self.take()
            right = self.clause()
            left = (op, left, right)
        return left

    def is_part(self, k=0):
        typ, v = self.peek(k)
        return typ == "word" and self.peek(k + 1) == ("sym", "[")

    def clause(self):
        typ, v = self.peek()
        if (typ, v) == ("sym", "("):
            self.take()
            e = self.expr()
            self.expect(")")
            return e
        if self.bool_op() == "NOT" and self.negates():
            self.take()
            return ("NOTPART", self.clause())      # not that: a part, a clause, or ( … )
        if self.is_part():
            return self.part_seq()
        if self.running and typ == "word" and v.lower() == "has" and self.has_what():
            self.take()
            return self.has()
        return self.search()

    def computed(self, fn):
        """length(FIELD) REL N, count(PART) REL N: a number computed from the entry, compared with a number"""
        self.take()
        arg = self.take()[1]
        self.expect(")")
        shown = f"{fn}({arg})"
        kind, rel = self.take()
        if fn == "letters":     # contains / within / = (an anagram); the operators of a number mean nothing here
            word = rel.lower() if kind == "word" and rel else rel
            if word not in ("contains", "within", "=", "==", "!=", "<>"):
                raise QueryError(f"{shown} compares letters: {shown} contains eert (has at least these), "
                                 f"{shown} within aeprst? (can be made from these), {shown} = listen (an anagram)")
            rel = {"contains": ">=", "within": "<="}.get(word, word)
        elif kind != "sym" or rel not in self.RELS:
            raise QueryError(f"{shown} is a number: compare it, {shown} >= 3")
        tt, term = self.take()
        if fn == "letters":
            if tt not in ("word", "term") or not term:
                raise QueryError(f"{shown} {rel} needs letters, found {term!r}", "relation")
        elif tt not in ("word", "term") or not NUMBER.fullmatch(term or ""):
            raise QueryError(f"{shown} {rel} needs a number, found {term!r}", "relation")
        if self.raw:
            return ("SEARCH", shown, rel, {}, term, False)
        negated = rel in ("!=", "<>") and fn == "letters" or rel == "!="
        rel = "==" if rel in ("=", "!=") or (rel == "<>" and fn == "letters") else rel
        node = ("SEARCH", arg, rel, {"calc": fn}, term)
        return ("NOTPART", node) if negated else node

    def has_what(self):
        """`has NAME` (a part, a link or a field): the next word is a name, not AND, OR, NOT, is, a relation or a bracket"""
        typ, v = self.peek(1)
        if typ != "word" or v.upper() in ("AND", "OR", "NOT", "IS"):
            return False
        return self.peek(2)[0:2] not in (("sym", "="), ("sym", "=="), ("sym", "!="), ("sym", "<>"), ("sym", "["))

    def has(self):
        """has sense / has derived-from / has ^see / has definition: the part or link exists, or the field has a value"""
        name = self.take()[1]
        low = name.lower()
        back = low.startswith("^")
        link = low[1:] if back else low
        if low in KINDS or low in KIND_ALIAS:
            return ("PART", KIND_ALIAS.get(low, low), ("ALL",))
        if link in self.part_names:
            return ("LINK", link, back, ("ALL",))
        return self.leaf(name, "<>", {}, "", True)      # a value that is not empty: the field is there

    def negates(self):
        """is the NOT here followed by something to negate (else it is the English word not)"""
        typ, v = self.peek(1)
        return not (typ is None or (typ == "sym" and v in (")", "]", ";"))
                    or (typ == "word" and self.bool_op(1) in ("AND", "OR")))

    def part_seq(self):
        """a part, or parts in order: `morph[ A ] BEFORE morph[ B ]` (B somewhere after A), `… NEXT …` (B directly
        after A, the same kind); a chain `A BEFORE B NEXT C` is read pairwise"""
        first = self.part()
        ops, parts = [], [first]
        while self.peek()[0] == "word" and self.peek()[1].upper() in ("BEFORE", "NEXT") and self.is_part(1):
            ops.append(self.take()[1].upper())
            parts.append(self.part())
        if not ops:
            return first
        for p in parts:
            if p[0] != "PART" or p[1] == "entry":
                raise QueryError(f"{ops[0]} puts parts in order (morph[ … ], sense[ … ]), not links or the entry")
        for op, a, b in zip(ops, parts, parts[1:]):
            if op == "NEXT" and a[1] != b[1]:
                raise QueryError(f"NEXT is for two parts of one kind ({a[1]}[ … ] NEXT {a[1]}[ … ]); use BEFORE to order {a[1]} and {b[1]}")
        return ("SEQ", ops, parts)

    def part(self):
        name = self.take()[1]
        self.expect("[")
        inner = self.expr()
        self.expect("]")
        low = name.lower()
        if low == "entry" or low in KINDS or low in KIND_ALIAS:
            return ("PART", KIND_ALIAS.get(low, low), inner)
        back = low.startswith("^")
        link = low[1:] if back else low
        if link in self.part_names:
            return ("LINK", link, back, inner)
        alts = tuple(link.split("|"))     # derived-from|variant-of[ … ]: either link
        if len(alts) > 1 and all(a in self.part_names for a in alts):
            return ("LINK", alts, back, inner)
        known = sorted(KINDS | set(KIND_ALIAS) | self.part_names | {"entry"})
        hint = difflib.get_close_matches(link, known, 3)
        raise QueryError(f"unknown part or link {name!r}" + (f"; did you mean {', '.join(hint)}?" if hint else
                                                              f"; known: {', '.join(known)}"))

    def bare_bracket(self):
        """a bracket without a part name: a CQP token ([lemma="dát"]). Say what to write instead."""
        toks, depth = [], 1
        while self.i < len(self.t):
            k, v = self.take()
            if (k, v) == ("sym", "["):
                depth += 1
            elif (k, v) == ("sym", "]"):
                depth -= 1
                if depth == 0:
                    break
            if k == "word":     # CQP's & and | stick to the words around them
                toks += [("op", x) if x in "&|" else ("word", x) for x in re.split(r"([&|])", v) if x]
            else:
                toks.append((k, v))
        out, j = [], 0
        while j + 2 < len(toks) and toks[j][0] == "word":
            field = toks[j][1]
            neg = toks[j + 1] == ("sym", "!=")
            if toks[j + 1] not in (("sym", "="), ("sym", "=="), ("sym", "!=")) or toks[j + 2][0] not in ("word", "term"):
                out = []
                break
            val = toks[j + 2][1]
            quoted = toks[j + 2][0] == "term"
            if re.search(r"[.*+?()\[\]{}|^$\\]", val) and toks[j + 1] != ("sym", "=="):
                out.append(f'{field} {"!=" if neg else "="} "{val}"')
            else:
                q = val if re.fullmatch(r"[^\s()\[\];/=<>\"]+", val) else '"' + val.replace('"', '\\"') + '"'
                out.append(f"{field} {'!=' if neg else '=' if quoted else '=='} {q}")
            j += 3
            if j < len(toks) and toks[j][0] == "op":
                out.append("AND" if toks[j][1] == "&" else "OR")
                j += 1
            elif j < len(toks):
                out = []
                break
        hint = " ".join(out) if out and out[-1] not in ("AND", "OR") and j >= len(toks) else "lemma = WORD"
        raise QueryError(f"[ … ] needs a part or link name before it: sense[ … ], form[ … ], derived-from[ … ]. "
                         f"(There are no token brackets: the conditions stand on their own, joined by AND.) "
                         f"Did you mean: {hint}")

    def search(self):
        typ, v = self.take()
        if (typ, v) == ("sym", "["):
            self.bare_bracket()
        if typ not in ("word", "term"):
            raise QueryError(f"expected a search term, found {v!r}")
        nt, nv = self.peek()
        rel = None
        if self.running and typ == "word" and v.lower() in ("length", "count", "letters", "nth") and (nt, nv) == ("sym", "("):
            return self.computed(v.lower())
        if typ == "word" and ((nt == "sym" and nv in self.RELS) or (nt == "word" and nv.lower() == "is")):
            index = v
            rel = self.take()[1].lower()
            negated = rel == "!="
            if negated:
                rel = "="
            if rel == "=" and not negated and self.peek() == ("sym", "="):   # tolerate "= =" spacing
                self.take()
                rel = "=="
            mods = {}
            while self.peek() == ("sym", "/"):
                self.take()
                mt, mv = self.take()
                if mt != "word":
                    raise QueryError(f"expected a modifier after '/', found {mv!r}")
                if self.peek() == ("sym", "="):
                    self.take()
                    mods[mv.lower()] = self.take()[1]
                else:
                    mods[mv.lower()] = True
            tt, term = self.take()
            if tt not in ("word", "term"):
                raise QueryError(f"expected a search term after {index} {rel}, found {term!r}")
            if tt == "term":
                self.flags(mods)
            if rel in NUMREL:
                if not NUMBER.fullmatch(term):
                    raise QueryError(f"{index} {rel} needs a number, found {term!r}", "relation")
                if mods:
                    raise QueryError(f"modifiers do not apply to {rel} (a numeric comparison)", "relation")
            node = self.leaf(index, rel, mods, term, tt == "term")
            return ("NOTPART", node) if negated else node     # != is NOT … =
        mods = {}
        if typ == "term":
            self.flags(mods)
        return self.leaf("lemma", "=", mods, v, typ == "term")


# ── compiler ───────────────────────────────────────────────────────────
def unescape(term):
    """term → (pattern tokens, has_wildcard, literal); handles \\* \\? \\" \\\\"""
    out, wild, lit, i = [], False, [], 0
    while i < len(term):
        ch = term[i]
        if ch == "\\":
            if i + 1 >= len(term) or term[i + 1] not in '*?"\\':
                raise QueryError("a backslash must be followed by *, ?, \" or \\")
            out.append("[" + term[i + 1] + "]" if term[i + 1] in "*?" else term[i + 1])
            lit.append(term[i + 1])
            i += 2
            continue
        if ch in "*?":
            wild = True
            out.append(ch)
        elif ch in "[]":
            out.append("[" + ch + "]")
        else:
            out.append(ch)
        lit.append(ch)
        i += 1
    return "".join(out), wild, "".join(lit)


# what separates the parts of one text argument to an SQL function (flags, pattern; prefix, suffix, flags). Not NUL: Python 3.9
# with SQLite 3.43 cuts the text at an embedded NUL, so every regular expression failed on such a machine (LINDAT's Python)
SEP = "\x1f"

INF = 10 ** 12          # estimate for conditions that cannot drive a query (NOT, regexp without index)
CAP = 50_000            # estimates stop counting here
BIGCAP = 1_000_000      # … and here, when the choice of driver depends on it
BROAD = 200_000         # when even the smallest condition is this broad, sets are intersected


class Meta:
    """what the store contains, from the resource headers (`declares`), read once"""

    def __init__(self, db):
        self.props, self.texts, self.links, self.entry_props = {"segmentation"}, set(), set(), set()
        self.kinds = set()      # unit kinds the resources declare (sense, example, translation, etymology, …)
        # resource-level props (header resource.props): what holds for every entry of a resource, stated once
        # (a resource that is one language: lang, glottocode, family, lineage). field -> rid -> [values]
        self.res = {}
        # `resource` is a field too: the name of the resource an entry is in (unless a lexicon has its own)
        names = {rid: [name] for rid, name in db.execute("SELECT rid, name FROM resource")}
        for rid, h in db.execute("SELECT rid, header FROM resource"):
            import json
            hj = json.loads(h)
            for k, v in ((hj.get("resource") or {}).get("props") or {}).items():
                self.res.setdefault(k.lower(), {})[rid] = [str(x) for x in (v if isinstance(v, list) else [v])]
            dec = hj.get("declares", {})
            for kind, d in dec.items():
                self.kinds.add(kind)
                self.kinds.update(d.get("units", []))
                self.props.update(p.lower() for p in d.get("props", []))
                self.texts.update(d.get("texts", []))
                self.links.update(d.get("links", []))
                if kind == "entry":
                    self.entry_props.update(p.lower() for p in d.get("props", []))
        if db.execute("SELECT 1 FROM val WHERE field = 'structure' LIMIT 1").fetchone():
            self.props.add("structure")     # computed when the store is built (lexstore.py): the components' positions
        if "resource" not in self.props:
            self.res.setdefault("resource", names)


class Compiler:
    """Two modes per node:
       gen(node, level)     SQL selecting `id`: the uids of units of kind `level` (entry uids at the
                            top) that satisfy node — used for the one condition that drives a query
       pred(node, level, c) SQL boolean: does the unit row aliased `c` satisfy node — used for the rest
       est(node, level)     rough size of gen(node), from capped index counts, to pick the driver
    """

    def __init__(self, db, meta=None):
        self.db = db
        self.meta = meta or Meta(db)
        self.params = {}
        self.n = 0
        self.estimating = False   # estimates use only indexed columns: an upper bound, no table reads
        self.outer = []           # entries matched by enclosing link clauses (pred mode): a linked entry differs from them

    def p(self, v):
        key = f"p{len(self.params)}"
        self.params[key] = v
        return ":" + key

    def alias(self, base):
        self.n += 1
        return f"{base}{self.n}"

    # ── fields ──
    def resolve(self, name):
        n = name.lower()
        if n.startswith("lex."):
            n = n[4:]
        if n in ("cql.serverchoice", "lemma"):
            return [("prop", "lemma", None)]
        if n == "any":
            return [("prop", None, None), ("text", None, None)]
        if n in self.meta.res:
            out = [("res", n, None)]
            if n in self.meta.props:
                out.append(("prop", n, None))
            return out
        if n == "phonetic":
            return [("prop", "pron", None)]
        if n == "translation":
            return [("prop", "lemma", "translation"), ("text", None, "translation")]
        if n in ("citation", "example"):
            return [("text", "text", "example")]
        if n == "etymology" and "etymology" in self.meta.kinds:
            return [("text", None, "etymology")]
        if n == "definition":   # a gloss is a short definition: LexFCS `definition` covers both (wordlists, glossaries)
            types = [t for t in ("definition", "gloss") if t in self.meta.texts]
            if not types:
                raise QueryError("no resource in this store has 'definition' or 'gloss' texts", "index")
            return [("text", t, None) for t in types]
        if n in TEXT_TYPES:
            if n not in self.meta.texts:
                raise QueryError(f"no resource in this store has {n!r} texts", "index")
            return [("text", n, None)]
        if n in self.meta.props:
            return [("prop", n, None)]
        known = sorted(self.meta.props | self.meta.texts | set(self.meta.res) | {"any", "lemma", "phonetic", "translation", "citation", "example"})
        hint = difflib.get_close_matches(n, known, 3)
        raise QueryError(f"unknown field {name!r}" + (f"; did you mean {', '.join(hint)}?" if hint else ""), "index")

    # ── value and text matching (v = val alias, x = text alias) ──
    def val_match(self, v, rel, mods, term, correlated):
        if mods.get("calc") == "length":
            return self.calc_cond(f"{v}.value", rel, term)
        if mods.get("calc") == "letters":
            return self.letters_cond(f"{v}.norm", rel, term)     # the folded value, from the covering index
        if mods.get("ref"):
            return self.ref_cond(f"{v}.value", rel, mods, False)
        if rel in NUMREL:
            # values are stored as text: compare those that are a number, as numbers
            return (f"{v}.value GLOB '*[0-9]*' AND {v}.value NOT GLOB '*[^0-9.eE+-]*'"
                    f" AND CAST({v}.value AS REAL) {rel} {self.p(float(term))}")
        icase = mods.get("ignorecase", rel == "=") and not mods.get("respectcase")
        iacc = bool(mods.get("ignoreaccents")) and not mods.get("respectaccents")
        if mods.get("regexp"):
            col = f"coalesce({v}.fold, {v}.norm)" if iacc else (f"{v}.norm" if icase else f"{v}.value")
            fn = "tokre" if rel == "=" else "re"
            return self.regex_prefilter(col, term, icase, iacc, rel == "==" and not iacc and f"{v}.norm") \
                + f"{fn}({self.p(('i' if icase else '') + SEP + term)}, {col})"
        if rel == "is":
            local = term
            for pre in UD_PREFIXES:
                if local.startswith(pre):
                    local = local[len(pre):].split("#")[-1].removesuffix(".html")
            return f"{v}.norm = {self.p(norm(local))}"
        pat, wild, lit = unescape(term)
        if rel == "<>":
            return f"{v}.value <> {self.p(lit)}"
        if rel == "==":
            op, val = ("GLOB", fold(pat) if iacc else norm(pat)) if wild else ("=", fold(lit) if iacc else norm(lit))
            if iacc:
                # fold is stored only where it differs from norm; a folded term equal to norm means
                # norm has nothing to fold, so both columns together cover every value
                pv = self.p(val)
                cond = f"({v}.fold {op} {pv} OR {v}.norm {op} {pv})"
            else:
                cond = f"{v}.norm {op} {self.p(val)}"
            if not icase and not iacc and not self.estimating:
                cond += f" AND {v}.value {op} {self.p(pat if wild else lit)}"
            return cond
        f = fold if iacc else norm
        toks = re.findall(r"[\w*?\[\]]+", f(pat))
        if not toks:
            raise QueryError(f"no word in search term {term!r}")
        conds = []
        for t in toks:
            # a value of one word is its own token (val.norm, val.fold); longer values are in tok
            op = "GLOB" if re.search(r"[*?\[]", t) else "="
            pt = self.p(t)
            one = f"{v}.norm {op} {pt}" + (f" OR {v}.fold {op} {pt}" if iacc else "")
            if op == "GLOB":
                one = f"(({one}) AND isword({v}.norm))"
            tc = f"ntok {op} {pt}" + (f" OR ftok {op} {pt}" if iacc else "")
            if correlated:
                ta = self.alias("t")
                tc = tc.replace("ntok", f"{ta}.ntok").replace("ftok", f"{ta}.ftok")
                conds.append(f"({one} OR EXISTS (SELECT 1 FROM tok {ta} WHERE {ta}.vid = {v}.vid AND ({tc})))")
            else:
                conds.append(f"({one} OR {v}.vid IN (SELECT vid FROM tok WHERE {tc}))")
        if not icase and not iacc and not self.estimating:
            conds.append(f"instr({v}.value, {self.p(lit)}) > 0")
        return " AND ".join(conds)

    def regex_prefilter(self, col, term, icase, iacc, indexed):
        """conditions SQLite checks before the Python regex: a literal the pattern must contain (instr), and for
        `^abc…` on an indexed column a prefix range. A regex the parser cannot read gets no prefilter."""
        lit, prefix = regex_literals(term)
        f = fold if iacc else (norm if icase else (lambda x: x))
        out = ""
        if lit and len(lit) >= 2:
            out += f"instr({col}, {self.p(f(lit))}) > 0 AND "
        if prefix and indexed and not self.estimating:
            pv = norm(prefix)
            out += f"{indexed} >= {self.p(pv)} AND {indexed} < {self.p(pv + chr(0x10FFFF))} AND "
        return out

    def calc_cond(self, tv, rel, term):
        """length(FIELD) REL N over the value TV"""
        op = {"==": "=", "=": "="}.get(rel, rel)
        return f"length({tv}) {op} {self.p(float(term))}"

    def letters_cond(self, tv, rel, term):
        """letters(F) REL LETTERS: the letters of the value as a multiset (accents and case folded): >= has at least
        these (contains), <= can be made from these (within; a ? is a blank), == is an anagram (=)"""
        need = len(_letters(term)[1])
        # a value is at least as long as its letters (cheap, from the index), so shorter ones are not looked at
        short = f"length({tv}) >= {need} AND " if rel in ("==", ">=") and need and "?" not in term else ""
        return f"{short}lxletters({self.p(rel)}, {tv}, {self.p(term)})"

    def count_cond(self, c, mods, rel, term, kind):
        """count(PART) REL N: the parts (or links) of that kind inside the unit C"""
        op = {"==": "=", "=": "="}.get(rel, rel)
        d = self.alias("d")
        if kind in self.meta.kinds:
            n = (f"(SELECT count(*) FROM unit {d} WHERE {d}.eid = {c}.eid AND {d}.uid > {c}.uid AND {d}.uid <= {c}.last"
                 f" AND {d}.kind = {self.p(kind)})")
        else:
            back = kind.startswith("^")
            link = kind[1:] if back else kind
            if link not in self.meta.links:
                known = sorted(self.meta.kinds | self.meta.links)
                raise QueryError(f"count({kind}): no such part or link; known: {', '.join(known)}", "index")
            la, sa = self.alias("l"), self.alias("s")
            n = (f"(SELECT count(*) FROM link {la} JOIN unit {sa} ON {sa}.uid = {la}.uid"
                 f" WHERE {self.link_type(la, link)} AND " + (f"{la}.target BETWEEN {c}.uid AND {c}.last" if back else
                 f"{la}.uid BETWEEN {c}.uid AND {c}.last AND {sa}.eid = {c}.eid") + ")")
        return f"{n} {op} {self.p(float(term))}"

    def ref_cond(self, tv, rel, mods, text):
        """TV compared with the value of the field `@name` as seen from the unit being checked: looking outward, from
        the enclosing part up to the entry (the unit's own values only at the entry itself)"""
        c, level = self._ctx
        name, pre, suf = mods["ref"]
        if name not in self.meta.props:
            raise QueryError(f"no field {name!r} to compare with; to search for the text @{name} put it in quotes", "index")
        icase = mods.get("ignorecase", rel == "=") and not mods.get("respectcase")
        flags = ("i" if icase else "") + ("a" if mods.get("ignoreaccents") else "") \
            + ("t" if text and mods.get("running") and rel == "=" else "") + ("n" if rel == "<>" else "")
        r = self.alias("r")
        upto = "<=" if level in ("entry", ENTRY_OWN) else "<"
        return (f"EXISTS (SELECT 1 FROM val {r} WHERE {r}.eid = {c}.eid AND {r}.field = {self.p(name)}"
                f" AND {r}.uid {upto} {c}.uid AND {r}.last >= {c}.uid"
                f" AND lxref({self.p(pre + SEP + suf + SEP + flags)}, {tv}, {r}.value))")

    def text_match(self, x, rel, mods, term):
        if mods.get("calc") == "length":
            return self.calc_cond(f"{x}.value", rel, term)
        if mods.get("calc") == "letters":
            return self.letters_cond(f"{x}.value", rel, term)
        if mods.get("ref"):
            return self.ref_cond(f"{x}.value", rel, mods, True)
        icase = mods.get("ignorecase", rel == "=") and not mods.get("respectcase")
        iacc = bool(mods.get("ignoreaccents")) and not mods.get("respectaccents")
        if rel == "is":
            raise QueryError("relation 'is' does not apply to text fields", "relation")
        if rel in NUMREL:
            return "0"   # texts are not numbers
        if mods.get("regexp"):
            fn = "tokre" if rel == "=" else "re"
            pre = self.regex_prefilter(f"lower({x}.value)" if icase else f"{x}.value", term, icase, False, None)
            return pre + f"{fn}({self.p(('i' if icase else '') + SEP + term)}, {x}.value)"
        pat, wild, lit = unescape(term)
        if rel == "<>":
            return f"{x}.value <> {self.p(lit)}"
        if rel == "==":
            if wild:
                return (f"lower({x}.value) GLOB {self.p(norm(pat))}" if icase else f"{x}.value GLOB {self.p(pat)}")
            return f"lower({x}.value) = {self.p(norm(lit))}" if icase else f"{x}.value = {self.p(lit)}"
        if re.fullmatch(r"\*+", term.strip()):
            return "1"      # nothing but wildcards: any text of this type (definition = * is "has a definition")
        toks = re.findall(r"[\w*?]+", norm(pat if wild else lit))
        fts, extra = [], []
        for t in toks:
            if "?" in t or "*" in t[:-1]:
                rx = "^" + re.escape(t).replace("\\*", ".*").replace("\\?", ".") + "$"
                extra.append(f"tokre({self.p('i' + SEP + rx)}, {x}.value)")
            elif t.endswith("*"):
                fts.append('"' + t[:-1] + '"*')
            else:
                fts.append('"' + t + '"')
        table = "text_ffts" if iacc else "text_fts"
        conds = []
        if fts:
            conds.append(f"{x}.tid IN (SELECT rowid FROM {table} WHERE {table} MATCH {self.p(' AND '.join(fts))})")
        conds += extra
        if not icase and not iacc:
            conds.append(f"instr({x}.value, {self.p(lit)}) > 0")
        return " AND ".join(conds) or "1"

    def lang_cond(self, mods, eid_expr):
        lang = mods.get("lang")
        if not lang or lang is True:
            return ""
        la, ue = self.alias("lv"), self.alias("ue")
        rl = self.res_in(sorted(r for r, vs in self.meta.res.get("lang", {}).items() if norm(lang) in map(norm, vs)))
        return (f" AND (EXISTS (SELECT 1 FROM val {la} WHERE {la}.eid = {eid_expr} AND {la}.kind = 'entry'"
                f" AND {la}.field = 'lang' AND {la}.norm = {self.p(norm(lang))})"
                f" OR EXISTS (SELECT 1 FROM unit {ue} WHERE {ue}.uid = {eid_expr} AND {ue}.rid IN ({rl})))")

    def res_rids(self, name, rel, mods, term):
        """resources whose header prop `name` matches: the same relations as for values (val_match)"""
        icase = mods.get("ignorecase", rel == "=") and not mods.get("respectcase")
        iacc = bool(mods.get("ignoreaccents")) and not mods.get("respectaccents")
        if rel in NUMREL:
            ok = lambda v: bool(NUMBER.fullmatch(str(v))) and eval(f"{float(v)!r} {rel} {float(term)!r}")  # noqa: E731
        elif mods.get("regexp"):
            rx = re.compile(term, re.I if icase else 0)
            ok = (lambda v: any(rx.search(t) for t in re.findall(r"\w+", v))) if rel == "=" else (lambda v: bool(rx.search(v)))
        elif rel == "is":
            ok = lambda v: norm(v) == norm(term)  # noqa: E731
        else:
            pat, wild, lit = unescape(term)
            f = fold if iacc else (norm if icase or rel == "==" else (lambda x: x))
            if rel == "<>":
                ok = lambda v: v != lit  # noqa: E731
            elif rel == "==":
                g = re.compile(fnmatch.translate(f(pat))) if wild else None
                ok = (lambda v: bool(g.match(f(v)))) if wild else (lambda v: f(v) == f(lit) and (icase or iacc or v == lit))
            else:
                toks = re.findall(r"[\w*?\[\]]+", f(pat))
                if not toks:
                    raise QueryError(f"no word in search term {term!r}")
                rxs = [re.compile(fnmatch.translate(t)) for t in toks]
                ok = lambda v: all(any(r.match(w) for w in re.findall(r"\w+", f(v))) for r in rxs)  # noqa: E731
        return sorted(rid for rid, vals in self.meta.res.get(name, {}).items() if any(ok(v) for v in vals))

    def res_in(self, rids):
        return ",".join(str(r) for r in rids) or "NULL"

    def prop_where(self, v, name, kind, rel, mods, term, correlated):
        w = self.val_match(v, rel, mods, term, correlated)
        if name:
            w += f" AND {v}.field = {self.p(name)}"
        else:
            w += f" AND {v}.field NOT LIKE 'x\\_%' ESCAPE '\\'"
        if kind:
            w += f" AND {v}.kind = {self.p(kind)}"
        return w + self.lang_cond(mods, f"{v}.eid")

    def _headword(self, v, name, kind, level):
        """LexFCS `lemma` is the entry's headword. A flat query must not also match the lemma property of a translation."""
        if level == "entry" and name == "lemma" and not kind:
            return f" AND {v}.kind = 'entry'"
        return ""

    def text_where(self, x, a, name, kind, rel, mods, term):
        w = self.text_match(x, rel, mods, term)
        if name:
            w += f" AND {x}.type = {self.p(name)}"
        if kind:
            w += f" AND {a}.kind = {self.p(kind)}"
        if mods.get("lang") and mods["lang"] is not True:
            w += f" AND ({x}.lang = {self.p(mods['lang'])} OR {x}.lang IS NULL)"
        return w

    # ── estimates ──
    def est(self, node, level, cap=CAP):
        op = node[0]
        if op == "AND":
            return min(self.est(node[1], level, cap), self.est(node[2], level, cap))
        if op == "OR":
            return self.est(node[1], level, cap) + self.est(node[2], level, cap)
        if op == "NOT":
            return self.est(node[1], level, cap)
        if op == "NOTPART":
            return INF
        if op == "PART":
            return self.est(node[2], node[1], cap)
        if op == "LINK":
            return self.est(node[3], "entry", cap)
        if op == "GROUP":
            return min(self.est(n, level, cap) for n in node[1])
        if op == "SEQ":
            return min(self.est(n, level, cap) for n in node[2])
        if op == "ALL":
            return INF
        _, index, rel, mods, term = node
        if mods.get("calc") == "length" and rel != "<>":
            return CAP - 1      # a scan of one field, cheap per row: drives before the costlier conditions
        if mods.get("ref") or mods.get("calc") or mods.get("regexp") or rel == "<>" or rel in NUMREL or term.startswith(("*", "?")):
            return INF
        total = 0
        sub = Compiler(self.db, self.meta)
        sub.estimating = True
        for kind_src, name, kind in self.resolve(index):
            if kind_src == "res":
                sql = (f"SELECT count(*) FROM (SELECT 1 FROM unit WHERE kind = {sub.p(level)}"
                       f" AND rid IN ({sub.res_in(sub.res_rids(name, rel, mods, term))}) LIMIT {cap})")
            elif kind_src == "prop":
                w = sub.prop_where("v", name, kind, rel, mods, term, correlated=False)
                w += sub._headword("v", name, kind, level)
                sql = f"SELECT count(*) FROM (SELECT 1 FROM val v WHERE {w} LIMIT {cap})"
            else:
                w = sub.text_where("x", "a", name, kind, rel, mods, term)
                sql = f"SELECT count(*) FROM (SELECT 1 FROM text x JOIN unit a ON a.uid = x.uid WHERE {w} LIMIT {cap})"
            total += self.db.execute(sql, sub.params).fetchone()[0]
        return total

    # ── set mode ──
    def gen(self, node, level, plain=False):
        """plain: a LINK's own set, without the check that nested links differ (candidates for that check)"""
        op = node[0]
        if op == "OR":
            return f"SELECT id FROM ({self.gen(node[1], level)}) UNION SELECT id FROM ({self.gen(node[2], level)})"
        if op in ("AND", "NOT"):
            conj = self.grouped(self.conjuncts(node))
            if len(conj) == 1 and not conj[0][0]:
                return self.gen(conj[0][1], level)
            drivable = [(self.est(n, level), i) for i, (neg, n) in enumerate(conj) if not neg]
            if not drivable:
                raise QueryError("a query needs at least one positive condition", "unsupported")
            if len(drivable) >= 2 and sorted(drivable)[1][0] >= CAP:
                # the two smallest were capped: count them further before choosing
                drivable = [(self.est(conj[i][1], level, BIGCAP) if e >= CAP and e < INF else e, i) for e, i in drivable]
            _, best = min(drivable)
            pos = [i for i, (neg, n) in enumerate(conj) if not neg]
            if len(pos) > 1 and all(not neg for neg, _ in conj) and max(e for e, _ in drivable) < CAP:
                # every set is moderate: computing each once and intersecting beats checking each candidate (a
                # per-candidate check re-runs a full-text match: 1.4 s against 0.015 s on the Swadesh store)
                return " INTERSECT ".join(f"SELECT id FROM ({self.gen(conj[i][1], level)})" for i in pos)
            if min(drivable)[0] >= BROAD and all(not neg for neg, _ in conj):
                # every condition is broad: intersecting the sets beats checking each of many candidates
                return " INTERSECT ".join(f"SELECT id FROM ({self.gen(conj[i][1], level)})" for i in pos)
            c = self.alias("c")
            driver = self.gen(conj[best][1], level)
            rest = [("NOT " if neg else "") + f"({self.pred(n, level, c)})"
                    for i, (neg, n) in enumerate(conj) if i != best]
            return f"SELECT {c}.uid AS id FROM unit {c} WHERE {c}.uid IN ({driver})" + "".join(" AND " + r for r in rest)
        if op == "NOTPART":
            c = self.alias("c")
            if level == "entry" and node[1][0] == "SEARCH":     # all entries but the matches, found once from the index
                return (f"SELECT {c}.uid AS id FROM unit {c} WHERE {c}.kind = 'entry'"
                        f" AND {c}.uid NOT IN ({self.gen(node[1], level)})")
            return f"SELECT {c}.uid AS id FROM unit {c} WHERE {c}.kind = {self.p(level if level != ENTRY_OWN else 'entry')} AND NOT ({self.pred(node[1], level, c)})"
        if op == "ALL":     # every unit of the level (a front end's "any lexeme"; LQL itself has no such clause)
            c = self.alias("c")
            return f"SELECT {c}.uid AS id FROM unit {c} WHERE {c}.kind = {self.p(level if level != ENTRY_OWN else 'entry')}"
        if op in ("GROUP", "SEQ") or (op == "LINK" and not plain and _at_entry(level) and self.has_link(node[3])):
            # clauses that must match different entries (or units), or parts in order: candidates from the narrowest,
            # then the joint check
            first = (min(node[1], key=lambda n: self.est(n, level)) if op == "GROUP"
                     else self.narrowest(node[2], level) if op == "SEQ" else node)
            c = self.alias("c")
            return (f"SELECT {c}.uid AS id FROM unit {c} WHERE {c}.uid IN ({self.gen(first, level, plain=True)})"
                    f" AND ({self.pred(node, level, c)})")
        if op == "PART":
            _, kind, inner = node
            if kind == "entry":
                # the entry's own values, not a descendant entry
                s = self.gen(inner, ENTRY_OWN)
                if _at_entry(level):
                    return s
                p = self.alias("p")
                return (f"SELECT {p}.uid AS id FROM unit {p} WHERE {p}.kind = {self.p(level)}"
                        f" AND {p}.eid IN ({s})")
            d = self.alias("d")
            s = self.gen(inner, kind)
            if _at_entry(level):
                return f"SELECT {d}.eid AS id FROM unit {d} WHERE {d}.uid IN ({s})"
            p = self.alias("p")
            return (f"SELECT {p}.uid AS id FROM unit {d} JOIN unit {p} ON {p}.uid BETWEEN {d}.eid AND {d}.uid - 1"
                    f" AND {p}.last >= {d}.uid WHERE {d}.uid IN ({s}) AND {p}.kind = {self.p(level)}")
        if op == "LINK":
            _, link, back, inner = node
            s = self.gen(inner, "entry")
            la, sa, ta = self.alias("l"), self.alias("s"), self.alias("t")
            # a link to the entry itself matches nothing: what a link clause names is another entry
            if back:
                frm = f"link {la} JOIN unit {sa} ON {sa}.uid = {la}.uid JOIN unit {ta} ON {ta}.uid = {la}.target"
                where = f"{self.link_type(la, link)} AND {sa}.eid IN ({s}) AND {sa}.eid <> {ta}.eid"
                anchor = ta
            else:
                # the target may be a unit inside an entry (a sense): test its entry
                frm = f"link {la} JOIN unit {sa} ON {sa}.uid = {la}.uid JOIN unit {ta} ON {ta}.uid = {la}.target"
                where = f"{self.link_type(la, link)} AND {ta}.eid IN ({s}) AND {sa}.eid <> {ta}.eid"
                anchor = sa
            if _at_entry(level):
                return f"SELECT {anchor}.eid AS id FROM {frm} WHERE {where}"
            p = self.alias("p")
            return (f"SELECT {p}.uid AS id FROM {frm} JOIN unit {p} ON {p}.uid BETWEEN {anchor}.eid AND {anchor}.uid"
                    f" AND {p}.last >= {anchor}.uid WHERE {where} AND {p}.kind = {self.p(level)}")
        return self.gen_leaf(node, level)

    def narrowest(self, nodes, level):
        """the clause with the fewest candidates: when the two smallest are both over the cap, count them further"""
        es = [self.est(n, level) for n in nodes]
        if len(nodes) >= 2 and sorted(es)[1] >= CAP:
            es = [self.est(n, level, BIGCAP) if CAP <= e < INF else e for n, e in zip(nodes, es)]
        return nodes[es.index(min(es))]

    def link_type(self, la, link):
        """a link clause names one link type; a front end (DCQL: a parent is derived-from or variant-of) may name several"""
        if isinstance(link, (list, tuple)):
            return f"{la}.type IN ({', '.join(self.p(x) for x in link)})"
        return f"{la}.type = {self.p(link)}"

    @staticmethod
    def slot(node):
        """what a clause names besides the unit it is on: a linked entry (link type, direction) or a part (kind)"""
        if node[0] == "LINK":
            return ("LINK", node[1], node[2])
        if node[0] == "PART" and node[1] != "entry":
            return ("PART", node[1])
        return None

    def grouped(self, conj):
        """positive conjuncts that name the same kind of thing (two derived-from[ … ], two sense[ … ]) must match
        different entries or units: they become one GROUP node, checked together"""
        out, groups = [], {}
        for neg, n in conj:
            k = None if neg else self.slot(n)
            if k is None:
                out.append((neg, n))
            elif k in groups:
                groups[k][1].append(n)
            else:
                groups[k] = ("GROUP", [n])
                out.append((False, groups[k]))
        return [(neg, n[1][0] if n[0] == "GROUP" and len(n[1]) == 1 else n) for neg, n in out]

    def has_link(self, node):
        op = node[0]
        if op == "LINK":
            return True
        if op in ("AND", "OR", "NOT"):
            return self.has_link(node[1]) or self.has_link(node[2])
        if op in ("PART", "NOTPART"):
            return self.has_link(node[-1])
        if op == "GROUP":
            return any(self.has_link(n) for n in node[1])
        if op == "SEQ":
            return any(self.has_link(n) for n in node[2])
        return False

    def conjuncts(self, node, neg=False):
        """flatten an AND/NOT chain into [(negated, node)]"""
        op = node[0]
        if op == "AND":
            return self.conjuncts(node[1]) + self.conjuncts(node[2])
        if op == "NOT":
            return self.conjuncts(node[1]) + [(True, node[2])]
        return [(neg, node)]

    def gen_leaf(self, node, level):
        _, index, rel, mods, term = node
        if mods.get("ref") or mods.get("calc") in ("count", "nth"):      # compares two values of one entry: the units of this level, each checked
            c = self.alias("c")
            return (f"SELECT {c}.uid AS id FROM unit {c} WHERE {c}.kind = {self.p(level if level != ENTRY_OWN else 'entry')}"
                    f" AND ({self.pred(node, level, c)})")
        sels = []
        for kind_src, name, kind in self.resolve(index):
            if kind_src == "res":
                u = self.alias("u")
                sels.append(f"SELECT {u}.uid AS id FROM unit {u} WHERE {u}.kind = {self.p(level)}"
                            f" AND {u}.rid IN ({self.res_in(self.res_rids(name, rel, mods, term))})")
                continue
            if kind_src == "prop":
                v = self.alias("v")
                w = self.prop_where(v, name, kind, rel, mods, term, correlated=False)
                if level == "entry" or (level == ENTRY_OWN and kind):
                    # flat, or a part-specific field (translation, citation), which looks down.
                    # LexFCS lemma is the headword: not a translation unit's lemma property.
                    sels.append(f"SELECT {v}.eid AS id FROM val {v} WHERE {w}{self._headword(v, name, kind, level)}")
                elif level == ENTRY_OWN:
                    sels.append(f"SELECT {v}.uid AS id FROM val {v} WHERE {w} AND {v}.kind = 'entry'")
                elif kind:   # part-specific field: the value sits below the part
                    p = self.alias("p")
                    sels.append(f"SELECT {p}.uid AS id FROM val {v} JOIN unit {p} ON {p}.uid BETWEEN {v}.eid AND {v}.uid"
                                f" AND {p}.last >= {v}.uid WHERE {w} AND {p}.kind = {self.p(level)}")
                else:        # own value, or inherited from an enclosing unit
                    u = self.alias("u")
                    sels.append(f"SELECT {v}.uid AS id FROM val {v} WHERE {w} AND {v}.kind = {self.p(level)}")
                    # a translation is another word: it does not inherit the headword's pos, lemma or lang
                    if level != "translation":
                        w2 = self.prop_where(v, name, kind, rel, mods, term, correlated=False)
                        sels.append(f"SELECT {u}.uid AS id FROM val {v} JOIN unit {u} ON {u}.uid > {v}.uid AND {u}.uid <= {v}.last"
                                    f" WHERE {w2} AND {v}.last > {v}.uid AND +{u}.kind = {self.p(level)}")    # +: the range on uid, never an index on kind alone (SQLite 3.43 scanned every unit of the kind per row: minutes, where 3.54 took 0.2 s)
            else:
                x, a = self.alias("x"), self.alias("a")
                w = self.text_where(x, a, name, kind, rel, mods, term)
                frm = f"text {x} JOIN unit {a} ON {a}.uid = {x}.uid"
                w += self.lang_cond(mods, f"{a}.eid")
                if level == "entry" or (level == ENTRY_OWN and kind):
                    sels.append(f"SELECT {a}.eid AS id FROM {frm} WHERE {w}")
                elif level == ENTRY_OWN:
                    sels.append(f"SELECT {a}.uid AS id FROM {frm} WHERE {w} AND {a}.kind = 'entry'")
                elif kind:
                    p = self.alias("p")
                    sels.append(f"SELECT {p}.uid AS id FROM {frm} JOIN unit {p} ON {p}.uid BETWEEN {a}.eid AND {a}.uid"
                                f" AND {p}.last >= {a}.uid WHERE {w} AND {p}.kind = {self.p(level)}")
                else:
                    u = self.alias("u")
                    sels.append(f"SELECT {u}.uid AS id FROM {frm} JOIN unit {u} ON {u}.uid BETWEEN {a}.uid AND {a}.last"
                                f" WHERE {w} AND {u}.kind = {self.p(level)}")
        return " UNION ".join(f"SELECT id FROM ({s})" for s in sels)

    def pred_seq(self, node, level, c):
        """parts in order inside the unit C: each is a different part of its kind; BEFORE: later in the entry's order
        (the order the source gives them, which is how the store numbers its units); NEXT: the next part of that kind
        under the same parent, with none of that kind between"""
        _, ops, parts = node
        frm, conds, al = [], [], []
        for _, kind, inner in parts:
            d = self.alias("d")
            al.append((d, kind))
            frm.append(f"unit {d}")
            conds.append(f"{d}.uid > {c}.uid AND {d}.uid <= {c}.last AND {d}.kind = {self.p(kind)} AND ({self.pred(inner, kind, d)})")
        for i, op in enumerate(ops):
            (a, ka), (b, _) = al[i], al[i + 1]
            conds.append(f"{a}.uid < {b}.uid")
            if op == "NEXT":
                m = self.alias("m")
                conds.append(f"{a}.parent = {b}.parent AND NOT EXISTS (SELECT 1 FROM unit {m} WHERE {m}.parent = {a}.parent"
                             f" AND {m}.kind = {self.p(ka)} AND {m}.uid > {a}.uid AND {m}.uid < {b}.uid)")
        return f"EXISTS (SELECT 1 FROM {', '.join(frm)} WHERE {' AND '.join(conds)})"

    def nth_cond(self, c, level, rel, term, arg):
        """nth(PART) = N inside PART[ … ]: this part is the Nth of its kind under its parent; a negative N counts from the
        end (-1: the last). < <= > >= take a positive N (nth(morph) > 1: not the first)."""
        kind = KIND_ALIAS.get(arg.lower(), arg.lower())
        if level not in KINDS or level == "entry" or kind != level:
            raise QueryError(f"nth({arg}) is used inside {arg}[ … ]: {arg}[ nth({arg}) = 1 ] is the first {arg}", "index")
        n = float(term)
        if n != int(n) or n == 0:
            raise QueryError(f"nth({arg}) compares with a whole number, 1 or more (from the start) or -1 or less (from the end)", "relation")
        op = {"==": "=", "=": "="}.get(rel, rel)
        s = self.alias("s")
        # the siblings lie between the parent and the end of its subtree: a range of the primary key, not a scan
        if n < 0:
            if op != "=":
                raise QueryError(f"nth({arg}) counts from the end only with =: nth({arg}) = -1 is the last", "relation")
            n = -n
            span = (f"{s}.uid >= {c}.uid AND {s}.uid <= (SELECT pp.last FROM unit pp WHERE pp.uid = {c}.parent)")
        else:
            span = f"{s}.uid > {c}.parent AND {s}.uid <= {c}.uid"
        return (f"(SELECT count(*) FROM unit {s} WHERE {span} AND {s}.parent = {c}.parent AND {s}.kind = {c}.kind)"
                f" {op} {self.p(n)}")

    # ── predicate mode ──
    def pred_slots(self, nodes, level, c):
        """link and part clauses checked together: each names a different entry (links) or unit (parts), and a
        linked entry is neither the entry the clause is on nor one an enclosing link clause matched"""
        frm, conds, mine = [], [], []
        here = f"{c}.eid"
        for node in nodes:
            if node[0] == "PART":
                d = self.alias("d")
                frm.append(f"unit {d}")
                conds.append(f"{d}.uid > {c}.uid AND {d}.uid <= {c}.last AND {d}.kind = {self.p(node[1])}"
                             f" AND ({self.pred(node[2], node[1], d)})")
                mine.append(f"{d}.uid")
                continue
            _, link, back, inner = node
            la, ea, xa = self.alias("l"), self.alias("e"), self.alias("s" if back else "t")
            if back:
                frm.append(f"link {la} JOIN unit {xa} ON {xa}.uid = {la}.uid JOIN unit {ea} ON {ea}.uid = {xa}.eid")
                cond = f"{la}.target BETWEEN {c}.uid AND {c}.last"
            else:
                frm.append(f"link {la} JOIN unit {xa} ON {xa}.uid = {la}.target JOIN unit {ea} ON {ea}.uid = {xa}.eid")
                cond = f"{la}.uid BETWEEN {c}.uid AND {c}.last"
            cond += f" AND {self.link_type(la, link)} AND {ea}.uid NOT IN ({', '.join(self.outer + [here])})"
            self.outer += [here, f"{ea}.uid"]
            try:
                cond += f" AND ({self.pred(inner, 'entry', ea)})"
            finally:
                del self.outer[-2:]
            conds.append(cond)
            mine.append(f"{ea}.uid")
        conds += [f"{a} <> {b}" for i, a in enumerate(mine) for b in mine[i + 1:]]
        return f"EXISTS (SELECT 1 FROM {', '.join(frm)} WHERE {' AND '.join(conds)})"

    def pred(self, node, level, c):
        op = node[0]
        if op in ("AND", "NOT"):
            conj = self.grouped(self.conjuncts(node))
            return " AND ".join(("NOT " if neg else "") + f"({self.pred(n, level, c)})" for neg, n in conj)
        if op == "OR":
            return f"({self.pred(node[1], level, c)}) {op} ({self.pred(node[2], level, c)})"
        if op == "ALL":
            return "1"
        if op in ("LINK", "GROUP"):
            return self.pred_slots(node[1] if op == "GROUP" else [node], level, c)
        if op == "SEQ":
            return self.pred_seq(node, level, c)
        if op == "NOTPART":
            return f"NOT ({self.pred(node[1], level, c)})"
        if op == "PART":
            _, kind, inner = node
            if kind == "entry":
                e = self.alias("e")
                return (f"EXISTS (SELECT 1 FROM unit {e} WHERE {e}.uid = {c}.eid"
                        f" AND ({self.pred(inner, ENTRY_OWN, e)}))")
            d = self.alias("d")
            return (f"EXISTS (SELECT 1 FROM unit {d} WHERE {d}.uid > {c}.uid AND {d}.uid <= {c}.last"
                    f" AND {d}.kind = {self.p(kind)} AND ({self.pred(inner, kind, d)}))")
        _, index, rel, mods, term = node
        self._ctx = (c, level)
        if mods.get("calc") == "count":
            return self.count_cond(c, mods, rel, term, index)
        if mods.get("calc") == "nth":
            return self.nth_cond(c, level, rel, term, index)
        ors = []
        for kind_src, name, kind in self.resolve(index):
            if kind_src == "res":
                ors.append(f"{c}.rid IN ({self.res_in(self.res_rids(name, rel, mods, term))})")
                continue
            if kind_src == "prop":
                v = self.alias("v")
                w = self.prop_where(v, name, kind, rel, mods, term, correlated=True)
                if level == "entry" or (level == ENTRY_OWN and kind):
                    scope = f"{v}.eid = {c}.uid{self._headword(v, name, kind, level)}"          # flat, or a part-specific field looking down
                elif level == ENTRY_OWN:
                    scope = f"{v}.uid = {c}.uid"          # the entry unit's own value
                elif kind:                      # part-specific field: below the part
                    scope = f"{v}.eid = {c}.eid AND {v}.uid BETWEEN {c}.uid AND {c}.last"
                elif level == "translation":  # the equivalent's own values, not the headword's
                    scope = f"{v}.uid = {c}.uid"
                else:                           # own or inherited
                    scope = f"{v}.eid = {c}.eid AND {v}.uid <= {c}.uid AND {v}.last >= {c}.uid"
                ors.append(f"EXISTS (SELECT 1 FROM val {v} WHERE {scope} AND {w})")
            else:
                x, a = self.alias("x"), self.alias("a")
                w = self.text_where(x, a, name, kind, rel, mods, term)
                if level == ENTRY_OWN and not kind:
                    scope = f"{a}.uid = {c}.uid"
                elif level == "entry" or level == ENTRY_OWN or kind:
                    scope = f"{x}.uid BETWEEN {c}.uid AND {c}.last"
                elif level == "translation":
                    scope = f"{a}.uid = {c}.uid"
                else:
                    scope = f"{x}.uid BETWEEN {c}.eid AND {c}.uid AND {a}.last >= {c}.uid"
                ors.append(f"EXISTS (SELECT 1 FROM text {x} JOIN unit {a} ON {a}.uid = {x}.uid WHERE {scope} AND {w}"
                           + self.lang_cond(mods, f"{a}.eid") + ")")
        return " OR ".join(ors)


def regex_literals(pattern):
    """(longest literal every match contains, literal the match starts with after ^) of a regular expression;
    None where there is none or the pattern has inline flags, alternation at the top, or does not parse"""
    try:
        import re._parser as sp   # Python 3.11+
        from re._constants import LITERAL, AT, AT_BEGINNING, MAX_REPEAT, MIN_REPEAT
    except ImportError:           # older Python (LINDAT): the same names live in sre_*
        import sre_parse as sp
        from sre_constants import LITERAL, AT, AT_BEGINNING, MAX_REPEAT, MIN_REPEAT
    if "(?" in pattern:
        return None, None
    try:
        seq = list(sp.parse(pattern))
    except Exception:
        return None, None
    runs, cur, prefix, at_start = [], "", None, False
    for i, (op, av) in enumerate(seq):
        if op == LITERAL:
            cur += chr(av)
            continue
        if op in (MAX_REPEAT, MIN_REPEAT) and av[0] >= 1 and len(av[2]) == 1 and av[2][0][0] == LITERAL:
            cur += chr(av[2][0][1])   # x+ : at least one x, then the run ends
        if i == 0 and op == AT and av == AT_BEGINNING:
            at_start = True
            continue
        if at_start and prefix is None:
            prefix = cur
        runs.append(cur)
        cur = ""
    if at_start and prefix is None:
        prefix = cur
    runs.append(cur)
    lit = max(runs, key=len)
    return lit or None, prefix or None


def _re(arg, value):
    if value is None:
        return 0
    flags, pat = arg.split(SEP, 1)
    return 1 if re.search(pat, value, re.I if "i" in flags else 0) else 0


def _tokre(arg, value):
    if value is None:
        return 0
    flags, pat = arg.split(SEP, 1)
    rx = re.compile(pat, re.I if "i" in flags else 0)
    return 1 if any(rx.search(t) for t in re.findall(r"\w+", value)) else 0


@functools.lru_cache(maxsize=1 << 18)
def _letters(s):
    """(letters as a multiset, the sorted letters) of a value; remembered, as a store repeats its values"""
    letters = [ch for ch in fold(s) if ch.isalnum()]
    return Counter(letters), "".join(sorted(letters))


def _lxletters(rel, value, term):
    """the letters of VALUE against the letters of TERM, as multisets (see Compiler.letters_cond)"""
    if value is None:
        return 0
    have, hs = _letters(value)
    want, ws = _letters(term)
    if rel == "==":
        return 1 if hs == ws and "?" not in term else 0
    if rel == ">=":
        return 1 if len(hs) >= len(ws) and all(have[c] >= n for c, n in want.items()) else 0
    if rel == "<=":
        return 1 if sum(max(0, n - want[c]) for c, n in have.items()) <= term.count("?") else 0
    return 0


def _lxref(spec, target, ref):
    """TARGET against the value REF, with the wildcards round it: for `form == @lemma`, `definition = *@lemma*`.
    spec: "prefix SEP suffix SEP flags" (i ignore case, a ignore accents, t a word of running text, n different)"""
    if target is None or ref is None:
        return 0
    pre, suf, flags = spec.split(SEP)
    if "n" in flags:
        return 1 if target != ref else 0
    f = fold if "a" in flags else (norm if "i" in flags else (lambda x: x))
    target, ref = f(target), f(ref)
    word = "t" in flags
    star, one = (r"\w*", r"\w") if word else (".*", ".")

    def wild(w):
        return "".join(star if ch == "*" else one if ch == "?" else re.escape(ch) for ch in w)
    body = wild(pre) + re.escape(ref) + wild(suf)
    if word:
        return 1 if re.search(rf"(?<!\w){body}(?!\w)", target, re.S) else 0
    return 1 if re.fullmatch(body, target, re.S) else 0


def connect(path):
    db = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    db.create_function("re", 2, _re, deterministic=True)
    db.create_function("tokre", 2, _tokre, deterministic=True)
    db.create_function("lxref", 3, _lxref, deterministic=True)
    db.create_function("lxletters", 3, _lxletters, deterministic=True)
    db.create_function("isword", 1, lambda s: s is not None and re.fullmatch(r"\w+", s) is not None, deterministic=True)
    return db


_META = {}


def meta_of(db):
    """what the store contains, read once per connection (the entry keeps the connection, so its id is not reused)"""
    held = _META.get(id(db))
    if held is None or held[0] is not db:
        held = _META[id(db)] = (db, Meta(db))
    return held[1]


def _front_end(name):
    """a query-language front end next to this file (dcql.py)"""
    here = os.path.dirname(os.path.abspath(__file__))
    if here not in sys.path:
        sys.path.insert(0, here)
    return importlib.import_module(name)


def read_query(meta, query, ql="lql", raw=False):
    """the query tree and command of a query in LQL or in a front-end language (dcql: DeriSearch's DCQL, dcql.py)"""
    if ql == "dcql":
        dcql = _front_end("dcql")
        if ";" in re.sub(r'"(?:\\.|[^"\\])*"', "", query):
            raise QueryError("commands (; count by …, ; list …) are LQL, not DCQL: use the LQL query shown under the "
                             "results, or switch the query language to LQL", "unsupported")
        return dcql.parse(query, lambda f: f in meta.props, lambda x: x in meta.links), None
    if ql == "lexcql":
        tree, cmd = Parser(lex(query), meta.links).query()
        if cmd or _extended(tree):
            raise QueryError("parts, links and commands (; count by …) are LQL, not LexCQL", "unsupported")
        return tree, None
    if ql != "lql":
        raise QueryError(f"unknown query language {ql!r} (known: lql, lexcql, dcql)")

    def running(index):
        low = index.lower().removeprefix("lex.")
        if low in TOKENISED:
            return True
        try:
            return any(src[0] == "text" for src in compiler.resolve(index))
        except QueryError:      # an unknown field: the compiler says so
            return False
    compiler = Compiler(None, meta)
    parser = Parser(lex(query), meta.links, running)
    parser.raw = raw
    return parser.query()


def _extended(node):
    """does the tree use what LexCQL does not have"""
    if node[0] in ("PART", "NOTPART", "LINK", "SEQ"):
        return True
    return node[0] != "SEARCH" and any(_extended(n) for n in node[1:])


def profile(db, query, path, ql="lql", budget=30):
    """What a slow query is made of, for reading on the machine where it is slow: the program and store (versions, size,
    indexes, planner statistics), then every top-level condition with its estimated and its real number of entries and
    the seconds it takes alone, then the whole query. Each step stops after `budget` seconds."""
    import os, platform
    db.row_factory = None

    def timed(sql, params):
        t0 = time.time()
        db.set_progress_handler(lambda: 1 if time.time() - t0 > budget else 0, 200000)
        try:
            n = db.execute(f"SELECT count(*) FROM ({sql})", params).fetchone()[0]
            return n, time.time() - t0, False
        except sqlite3.OperationalError:
            return None, time.time() - t0, True
        finally:
            db.set_progress_handler(None, 0)

    print(f"lexq.py   {os.path.realpath(__file__)}  (changed {time.strftime('%Y-%m-%d', time.localtime(os.path.getmtime(__file__)))})")
    print(f"python    {platform.python_version()}   sqlite {sqlite3.sqlite_version}")
    print(f"store     {os.path.realpath(path)}  {os.path.getsize(path) / 1e6:,.0f} MB  (changed {time.strftime('%Y-%m-%d', time.localtime(os.path.getmtime(path)))})")
    kinds = dict(db.execute("SELECT kind, count(*) FROM unit GROUP BY kind").fetchall())
    print("units     " + ", ".join(f"{k} {n:,}" for k, n in sorted(kinds.items(), key=lambda x: -x[1])))
    idx = sorted(r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'"))
    stat = db.execute("SELECT count(*) FROM sqlite_master WHERE name = 'sqlite_stat1'").fetchone()[0] and db.execute("SELECT count(*) FROM sqlite_stat1").fetchone()[0]
    print(f"indexes   {len(idx)}: {' '.join(idx)}")
    print(f"planner statistics (ANALYZE): {'none' if not stat else str(stat) + ' rows'}")
    meta = meta_of(db)
    c = Compiler(db, meta)
    tree, cmd = read_query(meta, query, ql)
    print(f"\nquery     {query}")
    print(f"{'estimate':>12} {'entries':>12} {'seconds':>8}   condition")
    for neg, node in c.conjuncts(tree):
        c2 = Compiler(db, meta)
        est = c2.est(node, "entry", BIGCAP)
        if neg:
            print(f"{'-':>12} {'-':>12} {'-':>8}   NOT {str(node)[:90]}")
            continue
        n, sec, cut = timed(c2.gen(node, "entry"), c2.params)
        print(f"{'any' if est >= INF else f'{est:,}':>12} {'> ' + str(budget) + ' s' if cut else f'{n:,}':>12} {sec:8.1f}   {str(node)[:90]}")
    c3 = Compiler(db, meta)
    sql = c3.gen(tree, "entry")
    n, sec, cut = timed(sql, c3.params)
    print(f"\nthe whole query: {'stopped after ' + str(budget) + ' s' if cut else f'{n:,} entries in {sec:.1f} s'}")
    print("\nwhat SQLite does with it:")
    for r in db.execute("EXPLAIN QUERY PLAN " + sql, c3.params):
        print("  " + ("  " * 0) + str(r[-1])[:150])
    return 0


def run(db, query, limit=20, show_sql=False, offset=0, resources=None, ql="lql"):
    meta = meta_of(db)
    c = Compiler(db, meta)
    tree, cmd = read_query(meta, query, ql)
    t0 = time.time()
    # a bare * is every entry (as [] in CQL): nothing is looked up, and counts are read straight from the indexes
    everything = ql == "lql" and query.split(";", 1)[0].strip() == "*"
    if everything:
        tree = ["ALL"]
    s = c.gen(tree, "entry")
    params = c.params
    if show_sql:
        print(s, params, file=sys.stderr)
    sort = None
    if cmd and ";" in cmd or cmd and cmd[0].lower() == "sort":     # several commands: ; list sense ; sort by …
        rest, sort = [], None
        group = []
        for w in list(cmd) + [";"]:
            if w == ";":
                if group and group[0].lower() == "sort":
                    sort = sort_keys(group)
                elif group:
                    rest = group
                group = []
            else:
                group.append(w)
        cmd = rest or None
        if sort and cmd and cmd[0].lower() == "count":
            raise QueryError("; sort by orders a list of entries (or of parts with ; list): counts are in order already")
    listing = None
    if cmd and cmd[0].lower() == "list":      # ; list KIND: the parts that matched, not their entries
        if len(cmd) != 2:
            raise QueryError("list takes one kind of part: ; list example")
        listing, cmd = KIND_ALIAS.get(cmd[1].lower(), cmd[1].lower()), None
        if listing == "entry":
            listing = None
        elif listing not in meta.kinds:
            raise QueryError(f"list {cmd_word(listing)}: no such part; known: {', '.join(sorted(meta.kinds - {'entry'}))}")
    if cmd:
        words = [w.lower() for w in cmd]
        by = re.findall(r"\w+\s*\([^()]*\)|[^\s,]+", " ".join(words[2:])) if words[:2] == ["count", "by"] else []
        by = [re.sub(r"\s+", "", f) for f in by]
        if len(by) == 2:
            keys = []
            for f in by:
                if f == "resource" or (f in meta.res and f not in meta.props) or CALC.match(f):
                    keys.append(f)
                    continue
                src = c.resolve(f)
                if src[0][0] != "prop" or src[0][2] or src[0][1] is None:
                    raise QueryError(f"count by needs a property field, not {f!r}")
                keys.append(src[0][1])
            res = _front_end("countby").pairs(db, meta, keys, None if everything else s, {} if everything else params)
            total = db.execute("SELECT count(*) FROM unit WHERE kind = 'entry'" if everything else
                               f"SELECT count(DISTINCT id) FROM ({s})", {} if everything else params).fetchone()[0]
            return dict(res, count_by=", ".join(by), fields=by, total=total, seconds=time.time() - t0)
        if len(by) > 2:
            raise QueryError("count by takes one or two fields", "unsupported")
        if len(by) == 1:
            words = ["count", "by", by[0]]
        if len(words) == 3 and words[:2] == ["count", "by"]:
            field = words[2]
            if CALC.match(field):
                rows = _front_end("countby").single(db, meta, field, None if everything else s, {} if everything else params)
            elif field == "resource":
                where, p = ("e.kind = 'entry'", {}) if everything else (f"e.uid IN ({s})", params)
                rows = db.execute(f"SELECT r.name, count(*) FROM unit e JOIN resource r ON r.rid = e.rid"
                                  f" WHERE {where} GROUP BY r.name ORDER BY 2 DESC", p).fetchall()
            elif field in meta.res and field not in meta.props:
                vals = meta.res[field]
                if any(len(v) > 1 for v in vals.values()):
                    raise QueryError(f"count by {field}: {field} is a list (each entry belongs to several of its values,"
                                     f" so the counts would overlap); count by a field with one value per resource", "unsupported")
                where, p = ("e.kind = 'entry'", {}) if everything else (f"e.uid IN ({s})", params)
                per = db.execute(f"SELECT e.rid, count(*) FROM unit e WHERE {where} GROUP BY e.rid", p).fetchall()
                agg = Counter()
                for rid, k in per:
                    agg[vals.get(rid, ["(none)"])[0]] += k
                rows = agg.most_common(50)
            else:
                src = c.resolve(field)
                if src[0][0] != "prop" or src[0][2] or src[0][1] is None:
                    raise QueryError(f"count by needs a property field, not {field!r}")
                # per entry: its own value where it has one, else the values below it.
                # Everything is read from the covering index val_norm (field, norm, eid, uid, kind, last):
                # grouped by norm, and one display value per group fetched afterwards
                f = src[0][1]
                if everything:
                    groups = db.execute("WITH own(eid) AS MATERIALIZED (SELECT eid FROM val INDEXED BY val_norm"
                                        " WHERE field = :countfield AND kind = 'entry')"
                                        " SELECT v.norm, count(DISTINCT v.eid) FROM val v INDEXED BY val_norm"
                                        " WHERE v.field = :countfield AND (v.kind = 'entry' OR v.eid NOT IN own)"
                                        " GROUP BY v.norm ORDER BY 2 DESC LIMIT 50", {"countfield": f}).fetchall()
                else:
                    groups = db.execute(f"WITH s(id) AS MATERIALIZED ({s}),"
                                        f" own(eid) AS MATERIALIZED (SELECT eid FROM val INDEXED BY val_norm"
                                        f" WHERE field = :countfield AND kind = 'entry' AND eid IN s)"
                                        f" SELECT v.norm, count(DISTINCT v.eid) FROM val v INDEXED BY val_norm"
                                        f" WHERE v.field = :countfield AND v.eid IN s"
                                        f" AND (v.kind = 'entry' OR v.eid NOT IN own)"
                                        f" GROUP BY v.norm ORDER BY 2 DESC LIMIT 50",
                                        {**params, "countfield": f}).fetchall()
                rows = [(db.execute("SELECT value FROM val INDEXED BY val_norm WHERE field = ? AND norm = ?"
                                    " LIMIT 1", (f, n)).fetchone()[0], k) for n, k in groups]
            # the entries counted, each once: not the sum of the rows (an entry may have several values, or none)
            total = db.execute("SELECT count(*) FROM unit WHERE kind = 'entry'" if everything else
                               f"SELECT count(DISTINCT id) FROM ({s})", {} if everything else params).fetchone()[0]
            return {"count_by": field, "rows": [list(r) for r in rows], "total": total, "seconds": time.time() - t0}
        raise QueryError(f"unknown command {' '.join(cmd)!r} (known: count by FIELD[, FIELD])")
    if resources:    # only entries of these resources (names)
        rids = [r[0] for r in db.execute(f"SELECT rid FROM resource WHERE name IN ({','.join('?' * len(resources))})", list(resources))]
        s = f"SELECT id FROM ({s}) WHERE id IN (SELECT uid FROM unit WHERE kind = 'entry' AND rid IN ({','.join(str(r) for r in rids) or 'NULL'}))"
    order = sort_sql(db, meta, c, sort, "e.uid") if sort else None
    if listing:
        return list_parts(db, c, tree, listing, s, everything, limit, offset, t0, sort)
    if everything and not resources and not sort:    # one page of entries and their number, not the list of all of them
        total = db.execute("SELECT count(*) FROM unit WHERE kind = 'entry'").fetchone()[0]
        page = [r[0] for r in db.execute("SELECT uid FROM unit WHERE kind = 'entry' ORDER BY uid LIMIT ? OFFSET ?",
                                         (int(limit), int(offset)))]
    else:
        if sort:       # the matches are found once, then ordered (a temporary table: the store is read-only)
            found = [r[0] for r in db.execute(f"SELECT DISTINCT id FROM ({s})", params)]
            if len(found) > SORT_MAX:
                raise QueryError(f"{len(found):,} entries match: ; sort by needs at most {SORT_MAX:,}; narrow the query first", "unsupported")
            db.execute("CREATE TEMP TABLE IF NOT EXISTS sortids(id INTEGER PRIMARY KEY)")
            db.execute("DELETE FROM sortids")
            db.executemany("INSERT INTO sortids VALUES (?)", [(i,) for i in found])
            ids = [r[0] for r in db.execute(f"{order[2]}SELECT e.uid FROM unit e WHERE e.uid IN (SELECT id FROM sortids)"
                                            f" ORDER BY {order[0]}, e.uid", order[1])]
        else:
            ids = [r[0] for r in db.execute(f"SELECT DISTINCT id FROM ({s}) ORDER BY id", params)]
        total, page = len(ids), ids[int(offset):int(offset) + int(limit)]
    rows = [entry_row(db, uid) for uid in page]
    out = {"total": total, "rows": rows, "seconds": time.time() - t0}
    if ql == "dcql":
        dcql = _front_end("dcql")
        out["lql"] = dcql.to_lql(tree)
    return out


def cmd_word(w):
    return w


SORT_MAX = 200_000


def _tight(text):
    """length ( lemma ) , lemma → length(lemma),lemma"""
    return re.sub(r"\s*,\s*", ",", re.sub(r"\s*\)", ")", re.sub(r"\(\s*", "(", re.sub(r"(\w)\s+\(", r"\1(", text))))


def sort_keys(words):
    """`sort by KEY [desc], …` as [(key, descending)]; a key is a field, resource, length(F) or count(PART)"""
    text = _tight(" ".join(words[2:] if words[:2] == ["sort", "by"] or [w.lower() for w in words[:2]] == ["sort", "by"] else words[1:]))
    keys = []
    for part in text.split(","):
        bits = part.split()
        if not bits:
            continue
        desc = len(bits) > 1 and bits[-1].lower() in ("asc", "desc")
        d = bits[-1].lower() == "desc" if desc else False
        keys.append((" ".join(bits[:-1] if desc else bits), d))
    if not keys:
        raise QueryError("sort by what? ; sort by lemma, ; sort by length(lemma) desc")
    return keys


def sort_sql(db, meta, c, keys, eid):
    """ORDER BY terms for entries (their uid is EID): (sql, params). lemma follows the headword list's order for
    the language; another field its folded value; length(F), count(PART), resource as numbers or names"""
    terms, params, withs = [], {}, []
    for i, (key, desc) in enumerate(keys):
        k = key.lower()
        m = CALC.match(k)
        p = f"sk{i}"
        if m and m[1].lower() == "length":
            params[p] = m[2].strip()
            expr = f"(SELECT min(length(value)) FROM val WHERE eid = {eid} AND field = :{p})"
        elif m and m[1].lower() == "count":
            arg = m[2].strip()
            if arg not in meta.kinds:
                raise QueryError(f"sort by {key}: no such part; known: {', '.join(sorted(meta.kinds))}")
            params[p] = arg
            withs.append(f"cnt{i}(k, n) AS MATERIALIZED (SELECT eid, count(*) FROM unit WHERE kind = :{p} GROUP BY eid)")
            expr = f"coalesce((SELECT n FROM cnt{i} WHERE k = {eid}), 0)"
        elif m:
            raise QueryError(f"sort by {key}: sort by length(F) or count(PART)")
        elif k == "resource":
            expr = f"(SELECT r.name FROM unit u JOIN resource r ON r.rid = u.rid WHERE u.uid = {eid})"
        elif k == "lemma" and db.execute("SELECT 1 FROM sqlite_master WHERE name = 'hw'").fetchone():
            expr = f"(SELECT min(grank) FROM hw WHERE hw.eid = {eid})"
        else:
            src = c.resolve(key)
            if src[0][0] != "prop" or src[0][1] is None:
                raise QueryError(f"sort by needs a field, resource, length(F) or count(PART), not {key!r}")
            params[p] = src[0][1]
            expr = f"(SELECT min(norm) FROM val WHERE eid = {eid} AND field = :{p})"
        terms.append(f"{expr} IS NULL, {expr} {'DESC' if desc else 'ASC'}")
    return ", ".join(terms), params, ("WITH " + ", ".join(withs) + " ") if withs else ""


def _list_sources(node, kind, via=()):
    """the clauses that name this kind of part and hold for it: [(PART node, enclosing PART nodes)]; clauses under
    NOT, or on a linked entry, say nothing about the parts that are listed"""
    op = node[0]
    if op in ("AND", "OR"):
        return _list_sources(node[1], kind, via) + _list_sources(node[2], kind, via)
    if op == "NOT":
        return _list_sources(node[1], kind, via)
    if op == "SEQ":
        return [src for p in node[2] for src in _list_sources(p, kind, via)]
    if op == "PART" and node[1] != "entry":
        if node[1] == kind:
            return [(node, via)]
        return _list_sources(node[2], kind, via + (node,))
    return []


def list_parts(db, c, tree, kind, s, everything, limit, offset, t0, sort=None):
    """`; list KIND`: the parts of that kind that the query's brackets matched (every one in the matching entries
    where it has no bracket of that kind), each with the entry it belongs to"""
    sources = [] if tree == ["ALL"] else _list_sources(tree, kind)
    sets = []
    for node, via in sources:
        sel = f"SELECT id FROM ({c.gen(node[2], kind)})"
        for outer in reversed(via):          # inside a part of the enclosing kind that matches too
            o = c.alias("o")
            q = c.alias("q")
            sel = (f"SELECT u.uid AS id FROM unit u WHERE u.kind = {c.p(kind)} AND EXISTS (SELECT 1 FROM unit {q}"
                   f" WHERE {q}.uid IN ({c.gen(outer[2], outer[1])}) AND u.uid > {q}.uid AND u.uid <= {q}.last"
                   f" AND u.eid = {q}.eid) AND u.uid IN ({sel})")
        sets.append(sel)
    base = "1" if everything else f"u.eid IN ({s})"
    where = f"u.kind = {c.p(kind)} AND {base}"
    if sets:
        where += " AND u.uid IN (" + " UNION ".join(f"SELECT id FROM ({x})" for x in sets) + ")"
    total = db.execute(f"SELECT count(*) FROM unit u WHERE {where}", c.params).fetchone()[0]
    order, oparams, ow = (sort_sql(db, meta_of(db), c, sort, "u.eid") if sort else ("", {}, ""))
    if sort and total > SORT_MAX:
        raise QueryError(f"{total:,} parts match: ; sort by needs at most {SORT_MAX:,}; narrow the query first", "unsupported")
    page = db.execute(f"{ow}SELECT u.uid, u.eid, u.lid, u.n FROM unit u WHERE {where} ORDER BY {order + ', ' if order else ''}u.uid"
                      f" LIMIT :lim OFFSET :off", {**c.params, **oparams, "lim": int(limit), "off": int(offset)}).fetchall()
    rows = []
    for uid, eid, lid, n in page:
        row = {"uid": uid, "kind": kind, "id": lid, "n": n, "entry": entry_row(db, eid), "props": {}, "texts": []}
        for f, v in db.execute("SELECT field, value FROM val WHERE uid = ? AND eid = ? ORDER BY vid", (uid, eid)):
            row["props"].setdefault(f, []).append(v)
        for t, v in db.execute("SELECT type, value FROM text WHERE uid = ? ORDER BY tid", (uid,)):
            row["texts"].append([t, v])
        rows.append(row)
    return {"list": kind, "total": total, "rows": rows, "seconds": time.time() - t0}


_HW_FIELDS = {}


def headword_fields(db, rid):
    """the props that make up a resource's headword, in order (header resource.headword; default the lemma):
    VALLEX's ["lemma", "refl"] makes the headword "nadchnout se" while lemma stays "nadchnout" for searching;
    per resource, not per language: a Dutch dictionary has "wassen", a French one may declare ["refl", "lemma"]"""
    key = (id(db), rid)
    if key not in _HW_FIELDS:
        import json
        h = db.execute("SELECT header FROM resource WHERE rid = ?", (rid,)).fetchone()
        f = ((json.loads(h[0]) if h and h[0] else {}).get("resource") or {}).get("headword") or ["lemma"]
        _HW_FIELDS[key] = [x for x in f if isinstance(x, str)] or ["lemma"]
    return _HW_FIELDS[key]


def headword_of(lemma, props, fields):
    """the headword shown: the headword props in the resource's order, the lemma at its place ("nadchnout se",
    "se laver"); a prop without a value is left out. Sorting is by the lemma first (headwords.py)"""
    parts = []
    for f in fields:
        if f == "lemma":
            parts.append(lemma)
            continue
        v = props.get(f)
        for x in (v if isinstance(v, list) else [v] if v not in (None, "") else []):
            if str(x) not in ("", "true", "false"):
                parts.append(str(x))
    if "lemma" not in fields:
        parts.insert(0, lemma)
    return " ".join(p for p in parts if p) if lemma else lemma


def entry_row(db, uid):
    """one result line: resource, id, headword, pos, segmentation"""
    name, lid, rid = db.execute("SELECT r.name, e.lid, e.rid FROM unit e JOIN resource r ON r.rid = e.rid WHERE e.uid = ?",
                                (uid,)).fetchone()
    hwf = headword_fields(db, rid)
    vals = {}
    for f, v in db.execute("SELECT field, value FROM val WHERE eid = ? AND uid = ? AND field IN"
                           f" ('lemma', 'pos', 'segmentation', 'lang'{''.join(', ?' for f in hwf if f != 'lemma')})",
                           (uid, uid, *[f for f in hwf if f != 'lemma'])):
        vals.setdefault(f, []).append(v)
    if "lemma" not in vals:     # a language without lemmatisation: the entry is known by its (first) form
        f = db.execute("SELECT value FROM val WHERE eid = ? AND field = 'form' ORDER BY vid LIMIT 1", (uid,)).fetchone()
        if f:
            vals["lemma"] = [f[0]]
    lemmas = [headword_of(x, vals, hwf) for x in vals.get("lemma", [])]
    return {"uid": uid, "resource": name, "id": lid,
            "lemma": " / ".join(lemmas), "pos": " ".join(vals.get("pos", [])),
            "lang": " ".join(vals.get("lang", [])), "segmentation": " ".join(vals.get("segmentation", []))}


def entry_tree(db, uid):
    """an entry rebuilt from the store: units with props, texts and links, plus the native record"""
    e = db.execute("SELECT eid FROM unit WHERE uid = ?", (uid,)).fetchone()
    if not e:
        raise QueryError(f"no unit {uid}")
    eid = e[0]
    last = db.execute("SELECT last FROM unit WHERE uid = ?", (eid,)).fetchone()[0]
    nodes, root = {}, None
    for u, parent, kind, lid, n, rid in db.execute(
            "SELECT uid, parent, kind, lid, n, rid FROM unit WHERE uid BETWEEN ? AND ? ORDER BY uid", (eid, last)):
        node = {"uid": u, "kind": kind, "id": lid, "props": {}, "texts": [], "links": [], "units": []}
        if n:
            node["n"] = n
        nodes[u] = node
        if parent in nodes:
            nodes[parent]["units"].append(node)
        else:
            root = node
            rname, header = db.execute("SELECT name, header FROM resource WHERE rid = ?", (rid,)).fetchone()
            root["resource"] = rname
            header = json.loads(header) if header else {}
            res = header.get("resource", {})
            root["resource_info"] = resource_meta(res)
            root["headword_fields"] = headword_fields(db, rid)
    # the store keeps field names lower-cased; show them as the resource declares them (Case, not case)
    names = {}
    for decl in (header.get("declares") or {}).values():
        for f in decl.get("props", []):
            names.setdefault(f.lower(), f)
    for u, f, v in db.execute("SELECT uid, field, value FROM val WHERE eid = ? ORDER BY vid", (eid,)):
        f = names.get(f, f)
        props = nodes[u]["props"]
        if f in props:
            props[f] = props[f] if isinstance(props[f], list) else [props[f]]
            props[f].append(v)
        else:
            props[f] = v
    for u, t, lang, v in db.execute("SELECT uid, type, lang, value FROM text WHERE uid BETWEEN ? AND ? ORDER BY tid",
                                    (eid, last)):
        nodes[u]["texts"].append({"type": t, "lang": lang, "value": v})
    for u, t, target, label, unres, amb in db.execute(
            "SELECT l.uid, l.type, l.target, l.label, l.unresolved, l.ambiguous FROM link l"
            " WHERE l.uid BETWEEN ? AND ?", (eid, last)):
        tl = None
        if target:
            tl = db.execute("SELECT u.lid, r.name FROM unit u JOIN resource r ON r.rid = u.rid WHERE u.uid = ?",
                            (target,)).fetchone()
        nodes[u]["links"].append({"type": t, "target": target, "target_id": tl[0] if tl else None,
                                  "target_resource": tl[1] if tl else None,
                                  "target_lemma": _lemma(db, target) if target else None,
                                  "label": label, "unresolved": bool(unres), "ambiguous": bool(amb)})
    root["incoming"] = [{"type": t, "source": s_eid, "source_id": lid, "source_lemma": _lemma(db, s_eid)}
                        for t, s_eid, lid in db.execute(
                            "SELECT l.type, s.eid, e.lid FROM link l JOIN unit s ON s.uid = l.uid"
                            " JOIN unit e ON e.uid = s.eid WHERE l.target BETWEEN ? AND ? LIMIT 200", (eid, last))]
    nat = db.execute("SELECT native FROM native WHERE eid = ?", (eid,)).fetchone()
    if nat and isinstance(nat[0], bytes):
        nat = (zlib.decompress(nat[0]).decode("utf-8"),)
    root["native"] = nat[0] if nat else None
    return root


def record(db, uid):
    """the entry as a lexjsonl record, rebuilt from the store: what the reader wrote, apart from two things
    the store does not keep. A one-item list comes back as a single value, and a resolved link target is the
    target's id (with its resource when that differs) whatever form the file gave."""
    e = entry_tree(db, uid)

    def conv(u, top):
        out = {"type": "entry"} if top else {"kind": u["kind"]}
        out["id"] = u["id"]
        if u.get("n"):
            out["n"] = u["n"]
        if u["props"]:
            out["props"] = u["props"]
        if u["texts"]:
            out["texts"] = [{k: v for k, v in t.items() if v is not None} for t in u["texts"]]
        if u["units"]:
            out["units"] = [conv(c, False) for c in u["units"]]
        links = []
        for lk in u["links"]:
            d = {"type": lk["type"]}
            if lk["target"]:
                d["target"] = lk["target_id"] if lk["target_resource"] == e["resource"] else \
                    {"resource": lk["target_resource"], "id": lk["target_id"]}
            else:
                d["target"] = None
            if lk.get("label"):
                d["label"] = lk["label"]
            for flag in ("unresolved", "ambiguous"):
                if lk.get(flag):
                    d[flag] = True
            links.append(d)
        if links:
            out["links"] = links
        if top and e.get("native"):
            out["native"] = e["native"]
        return out

    return {"resource": e["resource"], "record": conv(e, True)}


def _lemma(db, uid):
    """the first lemma (or form) of a unit, for showing a link by its word instead of its id"""
    row = db.execute("SELECT eid, n FROM unit WHERE uid = ?", (uid,)).fetchone()
    if not row:
        return None
    eid, n = row
    for u in (uid, eid):   # a sense or other part without a word of its own: the entry's lemma and the part's number
        r = db.execute("SELECT value FROM val WHERE eid = ? AND field IN ('lemma', 'form') AND uid = ?"
                       " ORDER BY field = 'form', vid LIMIT 1", (eid, u)).fetchone()
        if r:
            return r[0] if u == uid or not n else f"{r[0]} {n}"
    # no word: a concept (or another unit) is shown by its label, the first gloss or definition
    r = db.execute("SELECT value FROM text WHERE uid = ? AND type IN ('gloss', 'definition')"
                   " ORDER BY type = 'definition', tid LIMIT 1", (uid,)).fetchone()
    return r[0] if r else None

# ── browsing: the headword list ──
# Table hw (headwords.py, built with the store): every headword of an entry with its place in its resource
# (rank, in the order of the resource's language, ICU) and in the whole store (grank, ICU root), and the letter it
# is filed under. A page is read by place from an index; paging goes by place, so a page costs the same anywhere.

def _has_hw(db):
    if not db.execute("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hw'").fetchone():
        raise QueryError("this store has no headword list yet: run proto/headwords.py on it")


def _rid(db, resource):
    if not resource:
        return None
    r = db.execute("SELECT rid FROM resource WHERE name = ?", (resource,)).fetchone()
    if not r:
        raise QueryError(f"no resource {resource!r} in this store")
    return r[0]


def _scope(sc):
    """the column of the place, the letter column and the condition for a selection (rid, lang): the whole
    store, one resource, one language over all resources, or one language of one resource"""
    rid, lang = sc
    if lang is None:
        return ("rank", "initial", "rid = :rid") if rid is not None else ("grank", "ginitial", "1")
    if rid is None:
        return "lrank", "linitial", "lang = :lang"
    return "rlrank", "linitial", "rid = :rid AND lang = :lang"


def _sel(db, resource, lang):
    """the selection (rid, lang) for --resource / --lang"""
    if lang and not any(c[1] == "lang" for c in db.execute("PRAGMA table_info(hw)")):
        raise QueryError("this store's headword list has no languages yet: run proto/headwords.py on it again")
    return _rid(db, resource), (lang or None)


def _p(sc, **kw):
    return {"rid": sc[0], "lang": sc[1], **kw}


def languages(db):
    """the languages of the headword list, with counts, overall and per resource"""
    _has_hw(db)
    if not any(c[1] == "lang" for c in db.execute("PRAGMA table_info(hw)")):
        return {"languages": []}
    per = defaultdict(dict)
    for lang, name, n in db.execute("SELECT h.lang, r.name, count(*) FROM hw h JOIN resource r ON r.rid = h.rid"
                                    " GROUP BY 1, 2"):
        per[lang or ""][name] = n
    return {"languages": [{"lang": lg, "headwords": sum(rs.values()), "resources": rs}
                          for lg, rs in sorted(per.items(), key=lambda x: -sum(x[1].values()))]}


def _hw_rows(db, sc, cond, params, desc, limit):
    col, ini, where = _scope(sc)
    order = "DESC" if desc else "ASC"
    return db.execute(f"SELECT {col}, eid, value FROM hw WHERE {where} AND {cond.replace('PLACE', col)}"
                      f" ORDER BY {col} {order} LIMIT :lim", _p(sc, lim=limit, **params)).fetchall()


def place_of(db, sc, word):
    """the place of the first headword not before WORD, comparing case and accents folded: an approximation
    of the language's order (the pages find the exact place with ICU through --probe)"""
    col, _, where = _scope(sc)
    lo, hi = 0, (db.execute(f"SELECT max({col}) FROM hw WHERE {where}", _p(sc)).fetchone()[0] or 0) + 1
    w = fold(word)
    while lo < hi:
        mid = (lo + hi) // 2
        v = db.execute(f"SELECT value FROM hw WHERE {where} AND {col} = :m", _p(sc, m=mid)).fetchone()
        if v is not None and fold(v[0]) < w:
            lo = mid + 1
        else:
            hi = mid
    return lo


def probe(db, lo, hi, k=50, resource=None, lang=None):
    """K headwords spread evenly over the places LO..HI: for a binary search with a real collator (the pages)"""
    _has_hw(db)
    sc = _sel(db, resource, lang)
    col, _, where = _scope(sc)
    if hi < 0:
        hi = db.execute(f"SELECT max({col}) FROM hw WHERE {where}", _p(sc)).fetchone()[0] or 0
    # compared with the word the way the list was ordered: by the sort key where it differs from the headword
    key = "coalesce(skey, value)" if any(c[1] == "skey" for c in db.execute("PRAGMA table_info(hw)")) else "value"
    step = max(1, (hi - lo + 1) // k)
    places = list(range(lo, hi + 1, step))
    if places and places[-1] != hi:
        places.append(hi)
    out = []
    for p in places:
        v = db.execute(f"SELECT {key} FROM hw WHERE {where} AND {col} = :p", _p(sc, p=p)).fetchone()
        if v:
            out.append([p, v[0]])
    return {"lo": lo, "hi": hi, "probes": out}


def browse(db, start=None, after=None, before=None, limit=50, resource=None, at=None, letter=None, lang=None):
    """a page of the headword list, from: a place (at), a letter, a word (start, approximate), or after or
    before a place; places are numbers within the selection: the whole store, a resource, a language
    (over all resources, in that language's order) or a language of a resource"""
    _has_hw(db)
    t0 = time.time()
    sc = _sel(db, resource, lang)
    rid = sc[0]
    col, ini, where = _scope(sc)
    if before is not None:
        rows = _hw_rows(db, sc, "PLACE < :p", {"p": int(before)}, True, limit + 1)
        more_before, rows, more_after = len(rows) > limit, rows[:limit][::-1], True
    else:
        if after is not None:
            p = int(after) + 1
        elif at is not None:
            p = int(at)
        elif letter:
            r = db.execute(f"SELECT min({col}) FROM hw WHERE {where} AND {ini} = :l", _p(sc, l=letter)).fetchone()
            p = r[0] if r and r[0] is not None else 0
        else:
            p = place_of(db, sc, start or "")
        rows = _hw_rows(db, sc, "PLACE >= :p", {"p": p}, False, limit + 1)
        more_after, rows = len(rows) > limit, rows[:limit]
        more_before = bool(rows) and rows[0][0] > 0
        if not rows and p > 0:       # past the end: the last page
            return browse(db, before=p, limit=limit, resource=resource, lang=lang)
    out = []
    for place, eid, value in rows:
        r = entry_row(db, eid)
        r["headword"], r["place"] = value, place
        out.append(r)
    if any(c[1] == "lang" for c in db.execute("PRAGMA table_info(hw_meta)")):
        # a language of one resource is ordered the way that language is over the whole store
        method = db.execute("SELECT method FROM hw_meta WHERE rid IS ? AND lang IS ?",
                            (None if lang else rid, lang or None)).fetchone()
    else:
        method = db.execute("SELECT method FROM hw_meta WHERE rid IS ?", (rid,)).fetchone()
    return {"rows": out, "prev": out[0]["place"] if out and more_before else None,
            "next": out[-1]["place"] if out and more_after else None,
            "order": method[0] if method else None, "seconds": time.time() - t0}


def neighbours(db, uid, resource=None, lang=None):
    """the headwords before and after an entry (at the place of its first headword) in the selection"""
    _has_hw(db)
    sc = _sel(db, resource, lang)
    col, _, where = _scope(sc)
    r = db.execute(f"SELECT min({col}) FROM hw WHERE eid = :e AND {where}", _p(sc, e=uid)).fetchone()
    if not r or r[0] is None:
        return {"prev": None, "next": None}
    p = browse(db, before=r[0], limit=1, resource=resource, lang=lang)["rows"]
    n = browse(db, after=r[0], limit=1, resource=resource, lang=lang)["rows"]
    return {"place": r[0], "prev": p[0] if p else None, "next": n[0] if n else None}


def letters(db, resource=None, path=None, lang=None):
    """the letter row: letters in order with their counts (the sidecar headwords.py writes, else counted now)"""
    import json
    import os
    _has_hw(db)
    sc = _sel(db, resource, lang)
    declared = False       # the resource declares its own index (radicals …): the row may be long
    if sc[0] is not None:
        h = db.execute("SELECT header FROM resource WHERE rid = ?", (sc[0],)).fetchone()
        declared = bool(h and (json.loads(h[0]).get("resource") or {}).get("index"))
    key = ("@" + lang) if lang and not resource else (None if lang else resource or "")
    if path and key is not None:
        side = os.path.realpath(path) + ".letters.json"
        if os.path.isfile(side) and os.path.getsize(side) > 2 and os.path.getmtime(side) >= os.path.getmtime(path):
            d = json.load(open(side, encoding="utf-8"))
            if key in d:
                return {"letters": d[key], "declared": declared}
    col, ini, where = _scope(sc)
    rows = db.execute(f"SELECT {ini}, count(*), min({col}) FROM hw WHERE {where} GROUP BY 1 ORDER BY 3",
                      _p(sc)).fetchall()
    return {"letters": [[c, n] for c, n, _ in rows], "declared": declared}


def parse(db, query, ql="lql"):
    """the structure of a query, for a query builder that reads typed queries back: the parser's tree as JSON
    (["AND"|"OR", a, b], ["NOT", a, b] = a AND NOT b, ["NOTPART", x], ["PART", kind, x], ["LINK", name, back, x],
    ["SEARCH", field, relation, {modifiers}, term, quoted], as written) and the command after ";" (or null)"""
    meta = meta_of(db)
    tree, cmd = read_query(meta, query, ql, raw=True)
    out = {"tree": tree, "cmd": cmd}
    if ql == "dcql":
        dcql = _front_end("dcql")
        out["lql"] = dcql.to_lql(tree)
    return out


def suggest(db, field, prefix, kind=None, limit=12):
    """values of FIELD starting with PREFIX (case folded), most frequent first: for typing in a query builder"""
    p = norm(prefix)
    if p == "":
        return {"values": []}
    q = ("SELECT min(value), count(*) FROM val INDEXED BY val_norm WHERE field = ? AND norm >= ? AND norm < ?"
         + (" AND kind = ?" if kind else "") + " GROUP BY norm ORDER BY 2 DESC LIMIT ?")
    args = [field.lower(), p, p + "\U0010ffff"] + ([kind] if kind else []) + [int(limit)]
    rows = db.execute(q, args).fetchall()
    return {"values": [[v, n] for v, n in rows]}


def stats(db):
    """what the store holds: resources with entry counts, and the declared fields"""
    meta = meta_of(db)
    import json
    res = []
    counts = dict(db.execute("SELECT rid, count(*) FROM unit WHERE kind = 'entry' GROUP BY rid"))
    for rid, name, h in db.execute("SELECT rid, name, header FROM resource ORDER BY name"):
        hd = json.loads(h)
        n = counts.get(rid, 0)
        r = hd.get("resource", {})
        res.append({"name": name, "entries": n, "licence": r.get("licence"), "langs": r.get("langs", []),
                    "info": resource_meta(r), "props": r.get("props") or {}})   # props: resource-level fields (§2.2)
    return {"resources": res, "fields": sorted(meta.props), "texts": sorted(meta.texts),
            "links": sorted(meta.links)}


# what a resource says about itself for people (LEXJSONL-SPEC §2.1); the pages show what `show` names
META_FIELDS = ("id", "parent", "part", "collection", "short_name", "title", "authors", "editors", "year", "published", "place", "publisher",
               "edition", "version", "region", "region_code", "langs", "project", "contributors", "remarks",
               "description", "licence", "citation", "url", "url_label", "entry_url", "query_url", "show")

def resource_meta(r):
    """the fields of a resource header meant for people; a handle or web address given as the source is its url"""
    m = {k: v for k, v in r.items() if k in META_FIELDS and v not in (None, "", [])}
    if "url" not in m and re.match(r"https?://", str(r.get("source", ""))):
        m["url"] = r["source"]
    return m


CLOSED = 100    # a field with at most this many distinct values is offered as a list


def schema(db):
    """per unit kind: fields (closed ones with their values and counts), texts, the part kinds below it
    and the links from it; field names as the resources declare them. For a query builder: the values
    come from the data, the structure from the resource headers."""
    import json
    decl = defaultdict(lambda: defaultdict(set))
    names = {}
    for (h,) in db.execute("SELECT header FROM resource"):
        for kind, d in (json.loads(h).get("declares") or {}).items():
            for k in ("props", "texts", "units", "links"):
                decl[kind][k].update(d.get(k, []))
            for pname in d.get("props", []):
                names.setdefault(pname.lower(), pname)
    units = dict(db.execute("SELECT kind, count(*) FROM unit INDEXED BY unit_kind GROUP BY kind"))
    kinds = {}
    for kind, d in decl.items():
        fields = []
        for low in sorted({p.lower() for p in d["props"]}):
            rows = db.execute("SELECT norm, min(value), count(*) FROM val INDEXED BY val_norm"
                              " WHERE field = ? AND kind = ? GROUP BY norm LIMIT ?", (low, kind, CLOSED + 1)).fetchall()
            if not rows:
                continue
            f = {"name": names.get(low, low), "closed": len(rows) <= CLOSED, "source": low.startswith("x_")}
            if f["closed"]:
                f["values"] = sorted(([v, n] for _, v, n in rows), key=lambda x: -x[1])
            fields.append(f)
        kinds[kind] = {"units": units.get(kind, 0), "fields": fields, "texts": sorted(d["texts"]),
                       "parts": sorted(k for k in d["units"] if k in decl or k in units),
                       "links": sorted(d["links"])}
    # resource-level fields (header props): searchable on every entry of the resource, values from the headers
    res = defaultdict(Counter)
    for rid, h in db.execute("SELECT rid, header FROM resource"):
        for k, v in ((json.loads(h).get("resource") or {}).get("props") or {}).items():
            for x in (v if isinstance(v, list) else [v]):
                res[k][str(x)] += 1
    if res:
        ent = kinds.setdefault("entry", {"units": units.get("entry", 0), "fields": [], "texts": [], "parts": [], "links": []})
        for k, vals in sorted(res.items()):
            f = {"name": k, "closed": len(vals) <= CLOSED, "source": False, "level": "resource"}
            if f["closed"]:
                f["values"] = [[v, n] for v, n in vals.most_common()]
            ent["fields"].append(f)
    links = sorted({t for d in decl.values() for t in d["links"]})
    return {"kinds": kinds, "links": links, "closed_limit": CLOSED}


def concepts(db, resource=None):
    """every concept with its label (first gloss/definition), props, and how many units link to it"""
    import json
    where, args = "u.kind = 'concept'", []   # (the kind index: concepts are few)
    if resource:
        where += " AND u.rid = (SELECT rid FROM resource WHERE name = ?)"
        args.append(resource)
    out = []
    for uid, eid, lid, rname in db.execute(f"SELECT u.uid, u.eid, u.lid, r.name FROM unit u JOIN resource r ON r.rid = u.rid"
                                           f" WHERE {where} ORDER BY u.uid", args):
        props = {f: (v if len(v) > 1 else v[0]) for f, v in _props(db, uid, eid).items()}
        n = db.execute("SELECT count(*) FROM link WHERE target = ? AND type = 'concept'", (uid,)).fetchone()[0]
        out.append({"id": lid, "resource": rname, "label": _lemma(db, uid) or lid, "props": props, "linked": n})
    return out


def _props(db, uid, eid):
    p = defaultdict(list)
    for f, v in db.execute("SELECT field, value FROM val INDEXED BY val_eid WHERE eid = ? AND uid = ? ORDER BY vid", (eid, uid)):
        p[f].append(v)
    return p


def concept_words(db, cid, resource=None):
    """the words linked to concept CID (its id in the store): per word its resource, headword and the props of the
    linking unit (a sense: transliteration, variants, pronunciation …). One query for a whole map of a concept."""
    args = [cid]
    rwhere = ""
    if resource:
        rwhere = " AND c.rid = (SELECT rid FROM resource WHERE name = ?)"
        args.append(resource)
    c = db.execute(f"SELECT c.uid, c.eid FROM unit c INDEXED BY unit_kind WHERE c.kind = 'concept' AND c.lid = ?{rwhere}",
                   args).fetchone()   # few concepts: through the kind index (unit.lid has none after the build)
    if not c:
        raise QueryError(f"no concept {cid!r}", "index")
    # one join: each linking unit with its entry's lemma and its own props
    words, at = [], {}
    for su, eid, rname, uid, f, v in db.execute(
            "SELECT s.uid, s.eid, r.name, v.uid, v.field, v.value FROM link l INDEXED BY link_target"
            " JOIN unit s ON s.uid = l.uid JOIN resource r ON r.rid = s.rid"
            " LEFT JOIN val v INDEXED BY val_eid ON v.eid = s.eid AND (v.uid = s.uid OR (v.uid = s.eid AND v.field = 'lemma'))"
            " WHERE l.type = 'concept' AND l.target = ? ORDER BY r.name, s.eid, s.uid, v.vid", (c[0],)):
        w = at.get(su)
        if w is None:
            w = at[su] = {"resource": rname, "uid": eid, "lemma": None, "props": defaultdict(list)}
            words.append(w)
        if f is None:
            continue
        if uid == eid and f == "lemma" and uid != su:
            w["lemma"] = w["lemma"] or v
        else:
            w["props"][f].append(v)
    for w in words:
        w["lemma"] = w["lemma"] or (w["props"].pop("lemma", [None])[0])
        w["props"] = {f: (vs if len(vs) > 1 else vs[0]) for f, vs in w["props"].items()}
    return {"concept": {"id": cid, "label": _lemma(db, c[0]) or cid,
                        "props": {f: (v if len(v) > 1 else v[0]) for f, v in _props(db, c[0], c[1]).items()}}, "words": words}


def main(argv):
    import json
    if len(argv) < 2:
        print(__doc__)
        return 2
    as_json = "--json" in argv
    opt = lambda k, d: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    db = connect(argv[0])
    try:
        if argv[1] == "--entry":
            print(json.dumps(entry_tree(db, int(argv[2])), ensure_ascii=False))
            return 0
        if argv[1] == "--concepts":
            print(json.dumps(concepts(db, opt("--resource", None)), ensure_ascii=False))
            return 0
        if argv[1] == "--concept":
            print(json.dumps(concept_words(db, argv[2], opt("--resource", None)), ensure_ascii=False))
            return 0
        if argv[1] == "--record":
            print(json.dumps(record(db, int(argv[2])), ensure_ascii=False))
            return 0
        if argv[1] == "--browse":
            num = lambda k: int(opt(k, None)) if opt(k, None) is not None else None   # noqa: E731
            res = browse(db, opt("--start", None), num("--after"), num("--before"), int(opt("--limit", 50)),
                         opt("--resource", None), num("--at"), opt("--letter", None), opt("--lang", None))
            print(json.dumps(res, ensure_ascii=False))
            return 0
        if argv[1] == "--probe":
            print(json.dumps(probe(db, int(argv[2]), int(argv[3]), int(opt("--k", 50)), opt("--resource", None),
                             opt("--lang", None)),
                             ensure_ascii=False))
            return 0
        if argv[1] == "--neighbours":
            print(json.dumps(neighbours(db, int(argv[2]), opt("--resource", None), opt("--lang", None)),
                             ensure_ascii=False))
            return 0
        if argv[1] == "--languages":
            print(json.dumps(languages(db), ensure_ascii=False))
            return 0
        if argv[1] == "--letters":
            print(json.dumps(letters(db, opt("--resource", None), argv[0], opt("--lang", None)), ensure_ascii=False))
            return 0
        if argv[1] == "--parse":
            print(json.dumps(parse(db, argv[2], opt("--ql", "lql")), ensure_ascii=False))
            return 0
        if argv[1] == "--suggest":
            print(json.dumps(suggest(db, argv[2], argv[3], opt("--kind", None), int(opt("--limit", 12))), ensure_ascii=False))
            return 0
        if argv[1] == "--stats":
            print(json.dumps(stats(db), ensure_ascii=False))
            return 0
        if argv[1] == "--profile":
            # a query that is slow on one machine and fast on another: what the store is, what each condition costs
            return profile(db, argv[2], argv[0], opt("--ql", "lql"), int(opt("--budget", 30)))
        if argv[1] == "--schema":
            # lexstore.py writes it next to the store at build time; computing it reads every field index
            import os
            side = os.path.realpath(argv[0]) + ".schema.json"
            if os.path.isfile(side) and os.path.getsize(side) > 2 and os.path.getmtime(side) >= os.path.getmtime(argv[0]):
                print(open(side, encoding="utf-8").read())
            else:
                print(json.dumps(schema(db), ensure_ascii=False))
            return 0
        res = run(db, argv[1], int(opt("--limit", 20)), "--sql" in argv, int(opt("--offset", 0)), ql=opt("--ql", "lql"))
    except QueryError as e:
        if as_json:
            print(json.dumps({"error": str(e)}, ensure_ascii=False))
            return 0
        print(f"query error: {e}", file=sys.stderr)
        return 2
    if as_json:
        print(json.dumps(res, ensure_ascii=False))
        return 0
    if "list" in res:
        print(f"{res['total']} {res['list']}s")
        for r in res["rows"]:
            print(f"  {r['entry']['lemma']:24} " + " | ".join(v for _, v in r["texts"]))
    elif "count_by" in res:
        for v, n in res["rows"]:
            print(f"{n:8}  {v}")
    else:
        print(f"{res['total']} entries")
        for r in res["rows"]:
            print(f"  {r['resource']:40} {r['id']}" + (f"   [{r['segmentation']}]" if r["segmentation"] else ""))
    print(f"({res['seconds']:.3f}s)", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
