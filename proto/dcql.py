#!/usr/bin/env python3
"""DCQL (the query language of DeriSearch 2) as a front end to LQL (prototype).

DCQL queries derivational networks (DeriNet, Universal Derivations, UniSegments): lexemes in square brackets,
written next to each other for a parent and its child. This module reads DCQL with a parser of its own and
builds the same query tree as the LQL parser (lexq.Parser), so the query runs in the LQL compiler as the user
wrote it: nothing is rewritten into LQL text. to_lql() shows the LQL that means the same, for reading and
learning. Reference: the DeriSearch 2 manual (https://quest.ms.mff.cuni.cz/derisearch2/v2/doc/manual.en.xhtml).

  organic                       a bare word: the default attribute (lemma) is exactly that
  ".*ic"                        a quoted string outside brackets: a regular expression over the lemma
  [lemma=="organic" pos=="ADJ"] a lexeme; conditions next to each other are joined by and;
                                and, or, not and parentheses make any formula; [] is any lexeme
  ==  !==                       the whole value is (is not) the string
  =   !=                        the whole value matches (does not match) the regular expression
  <  >  <=  >=                  numeric comparison
  [A] [B]                       A is the parent of B (B is derived from A, or a variant of A)
  [A] ([B], [C])                A has the children B and C: two different lexemes
  [A] <Type=="Compounding"> [B] conditions on the relation between A and B (Type, SemanticLabel)

The hit is the first lexeme of the query (the top of the tree); a query on one lexeme returns that lexeme.
Attributes: lemma, pos, feats/X -> X, misc/corpus_stats/absolute_count -> frequency, misc/corpus_stats/K -> x_K,
misc/is_compound -> compound, misc/unmotivated -> unmotivated, misc/techlemma -> x_techlemma, misc/K -> x_K;
relation attributes Type -> formation, SemanticLabel -> semantic_label, any other K -> x_<k> (MAPPINGS.md §13).
A missing attribute counts as "not equal": [pos!=="NOUN"] includes lexemes without a pos.
"""
import re
import sys

# the running lexq (it may be __main__): its QueryError is the one the caller catches
_lexq = sys.modules.get("lexq")
if _lexq is None or not hasattr(_lexq, "QueryError"):
    _lexq = sys.modules.get("__main__")
if _lexq is None or not hasattr(_lexq, "QueryError"):
    import lexq as _lexq
QueryError, NUMBER = _lexq.QueryError, _lexq.NUMBER

PARENT = ("derived-from", "variant-of")
TOKEN = re.compile(r'\s*(?:(?P<q>"(?:\\.|[^"\\])*")|(?P<op>!==|!=|==|<=|>=|[=<>])|(?P<sym>[\[\](),&|!])'
                   r'|(?P<w>[^\s\[\](),<>=!"&|]+))')
NUMREL = ("<", ">", "<=", ">=")
MISC = {"is_compound": "compound", "unmotivated": "unmotivated", "techlemma": "x_techlemma"}
REL = {"type": "formation", "semanticlabel": "semantic_label"}


def lex(s):
    out, i = [], 0
    s = s.rstrip()
    while i < len(s):
        m = TOKEN.match(s, i)
        if not m or m.end() == i:
            raise QueryError(f"DCQL: cannot read {s[i:i + 20]!r}")
        i = m.end()
        if m.group("q") is not None:
            out.append(("str", re.sub(r'\\(["\\])', r"\1", m.group("q")[1:-1])))
        elif m.group("op"):
            out.append(("op", m.group("op")))
        elif m.group("sym"):
            out.append(("sym", m.group("sym")))
        else:
            out.append(("word", m.group("w")))
    return out


def field(name, relation=False):
    """a DCQL attribute -> the LQL field"""
    low = name.lower()
    if relation:
        return REL.get(low, "x_" + low)
    if low in ("lemma", "pos"):
        return low
    if low.startswith("feats/"):
        return name[6:]
    if low.startswith("misc/corpus_stats/"):
        k = name[18:]
        return "frequency" if k == "absolute_count" else "x_" + k
    if low.startswith("misc/"):
        return MISC.get(name[5:], "x_" + name[5:])
    if low in ("morfeman", "segmentation"):
        raise QueryError(f"DCQL {name}: morphs are searched with LQL component[ … ], e.g. "
                         f"component[ morph == uč AND position == root ]", "index")
    if low in ("id", "lemid", "indegree", "outdegree"):
        raise QueryError(f"DCQL {name}: search by lemma and pos, and count children with ([], []) or LQL "
                         f"^derived-from[ … ]", "index")
    return name


def lql_escape(term):
    """a literal for LQL ==: * ? \\ are wildcards and escapes there"""
    return re.sub(r"([*?\\])", r"\\\1", term)


anchored = _lexq.anchored     # DCQL regular expressions match the whole value


class Parser:
    def __init__(self, toks, has_field=lambda f: True, has_link=lambda f: True):
        self.t, self.i, self.has_field = toks, 0, has_field
        # the parent: derived-from, and variant-of where the store has it (DeriNet's Type=Variant)
        par = tuple(x for x in PARENT if has_link(x)) or PARENT[:1]
        self.parent = par if len(par) > 1 else par[0]

    def peek(self, k=0):
        return self.t[self.i + k] if self.i + k < len(self.t) else (None, None)

    def take(self):
        tok = self.peek()
        self.i += 1
        return tok

    def expect(self, sym):
        k, v = self.take()
        if v != sym:
            raise QueryError(f"DCQL: expected {sym!r}, found {v!r}" if v else f"DCQL: expected {sym!r} at the end")

    def word(self, w):
        k, v = self.peek()
        return k == "word" and v.lower() == w

    def query(self):
        if not self.t:
            raise QueryError("DCQL: empty query")
        tree = self.tree()
        if self.i < len(self.t):
            raise QueryError(f"DCQL: unexpected {self.peek()[1]!r}")
        return tree

    # tree := node [relation] (tree | '(' tree {',' tree} ')')?
    def tree(self):
        node = self.node()
        children = []
        rel = None
        if self.peek() == ("op", "<"):
            rel = self.relation()
        k, v = self.peek()
        if (k, v) == ("sym", "("):
            self.take()
            children.append((rel, self.tree()))
            while self.peek() == ("sym", ","):
                self.take()
                children.append((rel, self.tree()))
            self.expect(")")
        elif (k, v) == ("sym", "[") or k in ("word", "str"):
            children.append((rel, self.tree()))
        elif rel is not None:
            raise QueryError("DCQL: a relation <…> stands between two lexemes")
        for rel, child in children:
            if rel is not None:
                child = rel if child == ("ALL",) else ("AND", child, rel)
            link = ("LINK", self.parent, True, child)
            node = link if node == ("ALL",) else ("AND", node, link)
        return node

    def node(self):
        k, v = self.peek()
        if (k, v) == ("sym", "["):
            self.take()
            if self.peek() == ("sym", "]"):
                self.take()
                return ("ALL",)
            e = self.expr(False)
            self.expect("]")
            return e
        if k == "word":
            self.take()
            return ("SEARCH", "lemma", "==", {}, lql_escape(v))
        if k == "str":
            self.take()
            return ("SEARCH", "lemma", "==", {"regexp": True}, anchored(v))
        raise QueryError(f"DCQL: expected a lexeme [ … ], found {v!r}" if v else "DCQL: expected a lexeme [ … ]")

    def relation(self):
        self.expect("<")
        e = self.expr(True)
        self.expect(">")
        return e

    # expr := conj {or conj};  conj := unary {[and] unary};  unary := not unary | '(' expr ')' | cond
    def expr(self, rel):
        left = self.conj(rel)
        while self.word("or") or self.peek() == ("sym", "|"):
            self.take()
            left = ("OR", left, self.conj(rel))
        return left

    def conj(self, rel):
        parts = [self.unary(rel)]
        while True:
            if self.word("and") or self.peek() == ("sym", "&"):
                self.take()
            elif not (self.peek()[0] == "word" and not self.word("or")) and self.peek() not in (("sym", "("), ("sym", "!")):
                break
            parts.append(self.unary(rel))
        pos = [p for neg, p in parts if not neg]
        neg = [p for n, p in parts if n]
        node = pos[0] if pos else ("ALL",)
        for p in pos[1:]:
            node = ("AND", node, p)
        for p in neg:
            node = ("NOT", node, p)
        return node

    def unary(self, rel):
        """(negated, node): LQL's NOT is binary (a NOT b), so a negation joins the conjunction it is in"""
        if self.word("not") or self.peek() == ("sym", "!"):
            self.take()
            neg, node = self.unary(rel)
            return (not neg, node)
        if self.peek() == ("sym", "("):
            self.take()
            e = self.expr(rel)
            self.expect(")")
            return (False, e)
        return self.cond(rel)

    def cond(self, rel):
        k, name = self.take()
        if k != "word":
            raise QueryError(f"DCQL: expected an attribute, found {name!r}" if name else "DCQL: expected an attribute")
        ok, op = self.take()
        if ok != "op":
            raise QueryError(f"DCQL: expected an operator after {name} (==, =, !==, !=, <, >, <=, >=), found {op!r}")
        vk, val = self.take()
        if vk not in ("str", "word"):
            raise QueryError(f"DCQL: expected a value after {name} {op}, found {val!r}")
        f = field(name, rel)
        if op in NUMREL:
            if not NUMBER.fullmatch(val.strip()):
                raise QueryError(f"DCQL: {name} {op} needs a number, found {val!r}")
            node = ("SEARCH", f, op, {}, val.strip())
        elif op in ("==", "!=="):
            node = ("SEARCH", f, "==", {}, lql_escape(val))
        else:
            node = ("SEARCH", f, "==", {"regexp": True}, anchored(val))
        if f == "pos" and self.has_field("x_pos"):
            # DeriNet and UDer keep non-UD tags (NeoCon, Affixoid) in x_pos
            node = ("OR", node, (node[0], "x_pos") + node[2:])
        return (op.startswith("!"), node)


def parse(query, has_field=lambda f: True, has_link=lambda f: True):
    """DCQL -> the LQL query tree (lexq.Parser's node shapes plus ("ALL",) and links with several types)"""
    return Parser(lex(query), has_field, has_link).query()


def _q(term, regexp=False):
    if re.fullmatch(r"[^\s()\[\];/=<>\"]+", term) and not regexp:
        return term
    return '"' + term.replace('"', '\\"') + '"'


def to_lql(node):
    """the LQL that means the same, for display. ALL (any lexeme) is left out of a conjunction, and shown
    as `lemma = *` where it stands alone."""
    op = node[0]
    if op == "SEARCH":
        _, f, rel, mods, term = node
        if mods.get("regexp"):      # anchored(pattern): LQL's quoted term is anchored by itself
            return f"{f} = {_q(term[1:-1], True)}"
        if rel == "==":
            literal = re.sub(r"\\([*?\\])", r"\1", term)    # the matcher's escapes undone
            return f"{f} == {_q(literal)}"
        return f"{f} {rel} {_q(term)}"
    if op == "ALL":
        return "lemma = *"
    if op == "LINK":
        _, link, back, inner = node
        names = link if isinstance(link, tuple) else (link,)
        inner_s = "" if inner == ("ALL",) else to_lql(inner)
        body = f"[ {inner_s} ]" if inner_s else "[ lemma = * ]"
        return ("^" if back else "") + "|".join(names) + body
    if op in ("AND", "NOT"):
        if node[1] == ("ALL",) and op == "NOT":
            return f"lemma = * NOT {_wrap(node[2])}"
        if node[1] == ("ALL",):
            return to_lql(node[2])
        return f"{_wrap(node[1])} {op} {_wrap(node[2])}"
    if op == "OR":
        return f"{_wrap(node[1])} OR {_wrap(node[2])}"
    return str(node)


def _wrap(node):
    s = to_lql(node)
    return f"( {s} )" if node[0] == "OR" else s
