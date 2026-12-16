#!/usr/bin/env python3
"""Regression test: build a store from ../examples/*.lex.jsonl and check query answers.

Usage: test_examples.py   (exit 1 on any failure)
"""
import subprocess
import sys
import tempfile
from pathlib import Path

HERE = Path(__file__).parent
sys.path.insert(0, str(HERE))
import lexq  # noqa: E402

# query → expected entry ids (set); a string instead of a set = expected error fragment
CASES = {
    "light": {"light#NOUN"},                                          # a plain term is the whole value
    "bulb": set(),
    "*bulb": {"light bulb#NOUN"},
    "Light": {"light#NOUN"},                                          # unquoted ignores case
    '"Light"': set(),                                                 # quoted respects it
    '"Light" %c': {"light#NOUN"},
    '"lig.*"': {"light#NOUN", "light bulb#NOUN"},
    'lemma = "lig*"': set(),                                          # in quotes * is a repetition
    'lemma = "*ight"': "not a valid one",
    'lemma = "light|učitel"': {"light#NOUN", "učitel#NOUN"},
    "lemma = lig*": {"light#NOUN", "light bulb#NOUN"},
    "lemma == lig*": set(),                                           # == is literal
    'definition = "vyučov.*"': {"vx-ucit"},
    'definition = "Vyučovat"': set(),
    ("lexcql", "bulb"): {"light bulb#NOUN"},                          # LexCQL: a word in the value
    ("lexcql", 'lemma = "light"'): {"light#NOUN", "light bulb#NOUN"},
    ("lexcql", "lemma == lig*"): {"light#NOUN", "light bulb#NOUN"},
    ("lexcql", "sense[ pos is NOUN ]"): "not LexCQL",
    "lemma == bulb": set(),
    "lemma = osvětlení": set(),                                       # LexFCS lemma is the headword
    "translation = osvětlení": {"light#NOUN"},
    "entry[ lemma == light ]": {"light#NOUN"},                        # the headword only
    "entry[ lemma = osvětlení ]": set(),
    "entry[ lemma == light AND pos is NOUN ]": {"light#NOUN"},
    'lemma == "light bulb"': {"light bulb#NOUN"},
    "lemma == Light": set(),
    "lemma ==/ignoreCase Light": {"light#NOUN"},
    'lemma =/regexp "^l.*t$"': {"light#NOUN", "light bulb#NOUN"},
    "sense[ translation = osvětlení ]": {"light#NOUN"},
    "translation = svetlo": set(),
    "translation =/ignoreAccents svetlo": {"light#NOUN"},
    "sense[ usage = figurative AND example[ citation = shed ] ]": {"light#NOUN"},
    "sense[ usage = figurative ] AND sense[ translation = osvětlení ]": {"light#NOUN"},
    "sense[ usage = figurative AND translation = osvětlení ]": set(),          # different senses
    "sense[ sense[ translation = osvětlení ] ]": {"light#NOUN"},              # subsense
    "sense[ pos is NOUN AND translation = žárovka ]": {"light bulb#NOUN"},    # pos inherited by the sense
    "translation[ pos is NOUN ]": set(),                              # a translation does not inherit pos
    "translation[ lemma = světlo ]": {"light#NOUN"},
    "pos is VERB AND frame[ slot[ functor == ADDR AND forms == 4 ] ]": {"vx-ucit"},
    'sense[ form[ form == "a také" ] ]': {"l-a"},                       # a form inside a sense (CzeDLex)
    "sense[ relation == conjunction AND form[ struct_type == correlative ] ]": {"l-a"},
    'sense[ connective == false AND form[ form == "a také" ] ]': set(),   # the form is in the other sense
    'form[ form == "a také" AND gloss = also ]': {"l-a"},
    "frame[ slot[ functor == ADDR ] AND slot[ functor == LOC ] ]": set(),     # different frames
    "frame[ slot[ functor == ACT ] AND slot[ functor == LOC ] ]": {"vx-ucit"},
    "pos is VERB AND NOT frame[ slot[ functor == LOC ] ]": set(),
    "NOT sense[ usage = figurative ]": {"učitel#NOUN", "vx-ucit", "light bulb#NOUN", "l-a"},
    "definition = vyučovat": {"vx-ucit"},
    "lemma == naučit": {"vx-ucit"},
    "form[ Aspect is Perf ]": {"vx-ucit"},
    "form[ Case is Loc AND Number is Plur AND segmentation = ích ]": {"učitel#NOUN"},
    "form[ Case is Loc AND Number is Sing AND segmentation = ích ]": set(),
    "Case is Loc AND Number is Sing": {"učitel#NOUN"},                        # flat: anywhere in entry
    "segmentation = el": {"učitel#NOUN"},
    "morph[ position == suffix AND morph == el ]": {"učitel#NOUN"},
    "subentry[ lemma = *bulb ]": {"light#NOUN"},
    "^subentry[ lemma = light ]": {"light bulb#NOUN"},
    "main-entry[ lemma == light ]": {"light bulb#NOUN"},
    "any = žárovka": {"light bulb#NOUN"},
    "light OR učitel": {"light#NOUN", "učitel#NOUN"},
    "lig* NOT *bulb": {"light#NOUN"},
    "colour = red": "unknown field",
    "sense[ example[ text = *@lemma* ] ]": {"l-a", "light#NOUN", "vx-ucit"},   # @field: compared with the enclosing unit's value
    "NOT sense[ example[ text = *@lemma* ] ]": {"light bulb#NOUN", "učitel#NOUN"},
    "sense[ definition = *@lemma* ]": {"l-a", "vx-ucit"},
    "sense[ definition = @nofield ]": "no field 'nofield'",
    ("lexcql", "sense[ definition = @lemma ]"): "LQL",
    ("dcql", '[lemma="light"] ; count by pos'): "are LQL, not DCQL",
    "has definition & has example": {"l-a", "vx-ucit"},               # CQL's & | ! are read in LQL
    "has example | has frame": {"l-a", "light bulb#NOUN", "light#NOUN", "vx-ucit"},
    "! has example": {"light bulb#NOUN", "učitel#NOUN"},
    "has sense & ! has example": {"light bulb#NOUN"},
    ("lexcql", "has definition & has example"): "unexpected",
    "length(lemma) = 5": {"light#NOUN"},                               # computed numbers
    "length(lemma) != 5": {"l-a", "light bulb#NOUN", "učitel#NOUN", "vx-ucit"},
    "count(sense) >= 2": {"l-a", "light#NOUN", "vx-ucit"},
    "count(example) = 0": {"light bulb#NOUN", "učitel#NOUN"},
    "sense[ length(definition) > 20 ]": {"vx-ucit"},
    "letters(lemma) = thgil": {"light#NOUN"},                       # anagram
    "letters(lemma) = ucitel": {"učitel#NOUN"},                      # accents folded
    "letters(lemma) contains lg": {"light#NOUN", "light bulb#NOUN"},        # has at least these letters
    "letters(lemma) within lightbulb": {"light#NOUN", "light bulb#NOUN"}, # can be made from these
    "letters(lemma) >= lg": "compares letters",
    "NOT letters(lemma) contains lg": {"l-a", "vx-ucit", "učitel#NOUN"},
    "letters(lemma) != thgil & length(lemma) = 5": set(),
    "length(lemma) = x": "needs a number",
    "count(nothing) = 1": "no such part",
    ("lexcql", "length(lemma) = 5"): "unexpected",
    "has definition": {"l-a", "vx-ucit"},
    "NOT has definition": {"light bulb#NOUN", "light#NOUN", "učitel#NOUN"},
    "has sense AND NOT has example": {"light bulb#NOUN"},            # the entries with a sense, checked against the unit table
    "has frame": {"l-a", "light bulb#NOUN", "light#NOUN", "vx-ucit"},   # frame is sense
    "has subentry": {"light#NOUN"},
    "has": set(),                                                     # the word: the headword "has"
    ("lexcql", "has definition"): "unexpected",
    "definition = *": {"l-a", "vx-ucit"},                              # only wildcards: has a text of that type
    "NOT definition = *": {"light bulb#NOUN", "light#NOUN", "učitel#NOUN"},
    "sense[ definition = * ] AND sense[ definition = * ]": {"l-a", "vx-ucit"},   # two different senses: at least two
    "NOT lemma = lig*": {"učitel#NOUN", "vx-ucit", "l-a"},
    "lemma != lig* AND pos is NOUN": {"učitel#NOUN"},
    "NOT (lemma = lig* OR pos = NOUN)": {"vx-ucit", "l-a"},
    "pos = NOUN AND NOT lemma = lig*": {"učitel#NOUN"},
    "lemma = light* AND NOT NOT lemma = *bulb": {"light bulb#NOUN"},
    "entry[ NOT lemma = lig* AND pos is NOUN ]": {"učitel#NOUN"},
    "not": set(),                                                     # the word
    ("lexcql", "NOT lemma = light"): "not LexCQL",
    "sens[ pos is NOUN ]": "did you mean sense",
    "lemma = a\\b": "backslash",
    "sense[ usage = figurative ] AND sense[ usage = figurative ]": set(),     # two different senses
    "subentry|main-entry[ lemma == light ]": {"light bulb#NOUN"},            # either link
    "subentry|mainentry[ lemma == light ]": "unknown part or link",
}

# on a store of derinet-*.lex.jsonl (one family from DeriNet 2.3): query (or (language, query)) → expected lemmas
DERI_CASES = {
    # structure: the components' positions in order, computed when the store is built
    'structure ==/regexp "root\\|interfix\\|root"': {"kočkující"},
    "structure = interfix": {"kočkující"},
    'lemma == kočka AND structure == root|suffix|ending': {"kočka"},
    'lemma == kočka AND structure == root|suffix': set(),
    'structure ==/regexp "^prefix\\|root" AND lemma = bio*': {"biokočka"},
    # components in order (QUERY-SPEC §4.1): BEFORE, NEXT, nth()
    "morph[ position == root ] NEXT morph[ position == interfix ]": {"kočkující"},
    "morph[ position == interfix ] BEFORE morph[ position == root ]": {"kočkující"},
    "morph[ position == root ] NEXT morph[ position == suffix ] AND lemma == kočkující": {"kočkující"},   # uj + íc
    "morph[ position == root ] NEXT morph[ position == ending ] AND lemma == kočka": set(),               # koč is followed by k, not by the ending
    "morph[ position == suffix ] BEFORE morph[ position == root ]": set(),                           # no suffix comes before a root in the sample
    "morph[ position == root ] BEFORE morph[ position == suffix ] BEFORE morph[ position == ending ] AND lemma == kočka": {"kočka"},
    "morph[ position == ending ] BEFORE morph[ position == root ] AND lemma == kočka": set(),
    "lemma == kocourek AND morph[ position == root ] NEXT morph[ position == root ]": {"kocourek"},
    "lemma == kocourek AND morph[ position == root ] BEFORE morph[ position == suffix ]": {"kocourek"},
    "lemma == kocourek AND NOT morph[ position == suffix ] BEFORE morph[ position == root ]": {"kocourek"},
    "lemma == kocourek AND NOT morph[ position == root ] BEFORE morph[ position == suffix ]": set(),
    "morph[ position == prefix AND nth(morph) = 1 ] AND lemma == biokočka": {"biokočka"},
    "morph[ position == prefix AND nth(morph) = 1 ] AND lemma == kočka": set(),
    "morph[ position == ending AND nth(morph) = -1 ] AND lemma == kočka": {"kočka"},
    "morph[ position == suffix AND nth(morph) = -1 ] AND lemma == kočka": set(),                     # the suffix is second to last
    "morph[ position == suffix AND nth(morph) = 2 ] AND lemma == kočka": {"kočka"},
    "morph[ position == root AND nth(morph) > 1 ] AND lemma == kocourek": {"kocourek"},
    "morph[ position == root ] NEXT sense[ pos is NOUN ]": "NEXT is for two parts of one kind",
    "morph[ position == root ] BEFORE derived-from[ pos is NOUN ]": "not links",
    "nth(morph) = 1": "is used inside morph[",
    "morph[ nth(sense) = 1 ]": "is used inside sense[",
    "morph[ nth(morph) < -1 ]": "from the end only with =",
    "morph[ nth(morph) = 0 ]": "whole number",
    # numbers (DeriNet's corpus frequency, derinet-kocka: one family from DeriNet 2.3)
    "frequency > 100000": {"kočka"},
    "frequency > 20000 AND frequency <= 30000": {"kočičí", "kočička"},
    "frequency > x": "needs a number",
    "frequency >/ignoreCase 5": "modifiers do not apply",
    # two clauses on the same link or part match two different entries or parts
    "lemma == kočka AND ^derived-from[ lemma == kočička ] AND ^derived-from[ lemma == kotě ]": {"kočka"},
    "lemma == kočka AND ^derived-from[ lemma == kočička ] AND ^derived-from[ lemma == kočička ]": set(),
    "lemma == kočka AND ^derived-from[ semantic_label == Diminutive ] AND ^derived-from[ semantic_label == Diminutive ]": set(),
    "derived-from[ ^derived-from[ lemma == kočička ] ] AND lemma = koč*": {"kočičí", "kočkař",
        "kočkovat", "kočkovitý", "kočkový", "koččin"},
    # DCQL (dcql.py)
    ("dcql", "kočka"): {"kočka"},
    ("dcql", '"kočičk.*"'): {"kočička", "kočičkovost", "kočičkový",
        "kočičkově", "kočičky", "kočičkář",
        "kočičkářka", "kočičkářčin", "kočičkářův"},
    ("dcql", '[lemma=="kočka"] [lemma=="kočička"]'): {"kočka"},
    ("dcql", '[] <SemanticLabel=="Diminutive"> [lemma=".*ička"]'): {"kočka"},
    ("dcql", '[] <Type=="Compounding"> [lemma=".*ička"]'): set(),
    ("dcql", '[lemma=="kočka"] ([lemma=="kočička"], [lemma=="kotě"])'): {"kočka"},
    ("dcql", '[lemma=="kočka"] ([lemma=="kočička"], [lemma=="kočička"])'): set(),
    ("dcql", '[] [] [lemma=="kočičkářka"]'): {"kočička"},
    ("dcql", '[lemma="koč.*" misc/corpus_stats/absolute_count>"20000"]'): {"kočka", "kočičí", "kočička"},
    ("dcql", '[(lemma=="kočka" or lemma=="kočička") not misc/corpus_stats/absolute_count>"100000"]'): {"kočička"},
    ("dcql", '[lemma=="kočka"'): "expected ']'",
    ("dcql", '[morfeman=".*:koč:.*"]'): "component[",
}


def check(db, cases, key):
    fails = 0
    for q, want in cases.items():
        try:
            ql, query = q if isinstance(q, tuple) else ("lql", q)
            res = lexq.run(db, query, limit=1000, ql=ql)
            got = {r[key] for r in res["rows"]}
            ok = got == want if isinstance(want, set) else False
            detail = f"got {sorted(got)}"
        except lexq.QueryError as e:
            ok = isinstance(want, str) and want in str(e)
            detail = f"error: {e}"
        if not ok:
            fails += 1
            print(f"FAIL {q!r}: want {want!r}, {detail}")
    return fails


def check_letters():
    """letters(F): digits count, spaces and hyphens do not"""
    fails = 0
    for rel, value, term, want in (("<=", "BE850", "butterfly", 0), ("<=", "butter", "butterfly", 1), ("<=", "but-ter fly", "butterfly", 1),
                                   ("==", "listen", "SILENT", 1), (">=", "résumé", "emu", 1), ("==", "a1", "a", 0)):
        got = lexq._lxletters(rel, value, term)
        if got != want:
            fails += 1
            print(f"FAIL letters {value!r} {rel} {term!r}: {got}")
    return fails, 6


def check_list(db):
    """; list KIND: the parts that matched"""
    fails = 0
    for q, want in (("example[ text = *light* ] ; list example", 2), ("lemma = light ; list sense", 3), ("* ; list example", 7)):
        res = lexq.run(db, q)
        if res.get("list") is None or res["total"] != want or len(res["rows"]) != want:
            fails += 1
            print(f"FAIL {q}: {res.get('total')} {res.get('list')}, wanted {want}")
    for q, want in (("* ; sort by length(lemma)", ["l-a", "vx-ucit", "light#NOUN", "učitel#NOUN", "light bulb#NOUN"]),
                    ("* ; sort by length(lemma) desc", ["light bulb#NOUN", "učitel#NOUN", "light#NOUN", "vx-ucit", "l-a"]),
                    ("* ; sort by lemma", ["l-a", "light#NOUN", "light bulb#NOUN", "vx-ucit", "učitel#NOUN"]),
                    ("example[ text = light ] ; list example ; sort by lemma desc", ["light#NOUN/s1/x1", "light#NOUN/s2/x1"])):
        got = [r.get("id") or r["entry"]["id"] for r in lexq.run(db, q)["rows"]]
        if got != want:
            fails += 1
            print(f"FAIL {q}: {got}")
    try:
        lexq.run(db, "* ; count by pos ; sort by lemma")
        fails += 1
        print("FAIL count by with sort by should be an error")
    except lexq.QueryError:
        pass
    return fails, 8


def check_pairs(db):
    """count by two fields: values of one part are paired, not those of different parts"""
    fails = 0
    res = lexq.run(db, "lemma == naučit ; count by functor, forms")
    got = {(a, b) for a, b, _ in res["rows"]}
    functors = {r[0] for r in lexq.run(db, "lemma == naučit ; count by functor")["rows"]}
    forms = {r[0] for r in lexq.run(db, "lemma == naučit ; count by forms")["rows"]}
    if not got or len(got) >= len(functors) * len(forms) or res["part"] != "slot":
        fails += 1
        print(f"FAIL count by functor, forms: {res}")
    for a, b, n in res["rows"]:
        m = lexq.run(db, f'lemma == naučit AND slot[ functor == "{a}" AND forms == "{b}" ]')["total"]
        if m != n:
            fails += 1
            print(f"FAIL pair {a}, {b}: {n} counted, {m} found")
            break
    for q, want in (("* ; count by length(lemma)", [["1", 1], ["4", 1], ["5", 1], ["6", 2], ["10", 1]]),
                    ("* ; count by count(sense)", [["0", 1], ["1", 1], ["2", 2], ["3", 1]])):
        got = lexq.run(db, q)["rows"]
        if got != want:
            fails += 1
            print(f"FAIL {q}: {got}")
    return fails, 4


def check_index(db):
    """a resource's declared index (radicals): the letter row and the list follow it"""
    fails = 0
    row = lexq.letters(db, resource="zh-test")
    if not row.get("declared") or [r[0] for r in row["letters"]] != ["大", "子", "#"]:
        fails += 1
        print(f"FAIL declared index letters: {row}")
    got = [r["headword"] for r in lexq.browse(db, resource="zh-test", letter="子")["rows"]]
    if got != ["学习", "学校", "ＡＢＣ"]:
        fails += 1
        print(f"FAIL declared index, from 子: {got}")
    return fails, 2


def check_export(db):
    """export registry: verdicts, well-formed output, refusals (DeriNet family: entries with links, no concepts)"""
    import io
    import xml.dom.minidom
    import lexexport
    fails = 0

    def fail(msg):
        nonlocal fails
        fails += 1
        print(f"FAIL export: {msg}")
    name = lexexport.rec.resources(db)[0]["name"]
    st = {"uri_base": "https://example.org/lex/"}
    verdict = {f["id"]: f["verdict"] for f in lexexport.listing(db, name, st)["resources"][0]["formats"]}
    if verdict.get("skos") != "no":
        fail(f"skos on a store without concepts: {verdict.get('skos')}")
    if verdict.get("lexjsonl") != "yes" or verdict.get("rdf") not in ("yes", "partly"):
        fail(f"lexjsonl/rdf verdicts: {verdict}")
    for fmt in ("lexjsonl", "rdf", "ontolex", "xdxf", "teilex0"):
        if verdict.get(fmt) in ("no", "needs"):
            continue
        out = io.StringIO()
        lexexport.export(db, name, fmt, out, st)
        text = out.getvalue()
        if not text.strip():
            fail(f"{fmt} is empty")
        if fmt in ("xdxf", "teilex0"):
            try:
                xml.dom.minidom.parseString(text.encode("utf-8"))
            except Exception as e:     # noqa: BLE001
                fail(f"xdxf not well-formed: {e}")
        if fmt in ("rdf", "ontolex"):
            try:
                import rdflib
                rdflib.Graph().parse(data=text, format="turtle")
            except ImportError:
                pass
            except Exception as e:     # noqa: BLE001
                fail(f"{fmt} not valid Turtle: {e}")
    try:
        lexexport.export(db, name, "skos", io.StringIO(), st)
        fail("skos export of a store without concepts was not refused")
    except lexexport.ExportError:
        pass
    return fails, 6


def main():
    files = sorted((HERE.parent / "examples").glob("*.lex.jsonl"))
    deri = [f for f in files if f.name.startswith("derinet-")]
    with tempfile.TemporaryDirectory() as tmp:
        fails = 0
        for name, src, cases, key in (("ex", [f for f in files if f not in deri], CASES, "id"),
                                      ("deri", deri, DERI_CASES, "lemma")):
            db_path = Path(tmp) / f"{name}.db"
            subprocess.run([sys.executable, "-I", str(HERE / "lexstore.py"), str(db_path), *map(str, src)],
                           check=True, capture_output=True)
            fails += check(lexq.connect(db_path), cases, key)
            if name == "ex":
                zh = Path(tmp) / "zh.db"
                subprocess.run([sys.executable, "-I", str(HERE / "lexstore.py"), str(zh),
                                str(HERE.parent / "examples" / "index" / "zh-radical.lex.jsonl")], check=True, capture_output=True)
                zf, zn = check_index(lexq.connect(zh))
                fails += zf
                pn_zh = zn
            if name == "ex":
                pf, pn = check_pairs(lexq.connect(db_path))
                lf, ln = check_list(lexq.connect(db_path))
                xf, xn = check_letters()
                fails, pn = fails + pf + lf + xf, pn + ln + xn
            if name == "deri":
                f, k = check_export(lexq.connect(db_path))
                fails, extra = fails + f, k
        n = len(CASES) + len(DERI_CASES) + extra + pn + pn_zh
        print(f"{n - fails}/{n} passed")
        return 1 if fails else 0

if __name__ == "__main__":
    sys.exit(main())
