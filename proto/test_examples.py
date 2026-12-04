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
    "light": {"light#NOUN", "light bulb#NOUN"},
    "bulb": {"light bulb#NOUN"},
    "lemma == bulb": set(),
    "lemma = osvětlení": set(),                                       # LexFCS lemma is the headword
    "translation = osvětlení": {"light#NOUN"},
    "entry[ lemma == light ]": {"light#NOUN"},                        # the headword only
    "entry[ lemma = osvětlení ]": set(),
    "entry[ lemma == light AND pos is NOUN ]": {"light#NOUN"},
    'lemma == "light bulb"': {"light bulb#NOUN"},
    "lemma == Light": set(),
    "lemma ==/ignoreCase Light": {"light#NOUN"},
    "lemma == lig*": {"light#NOUN", "light bulb#NOUN"},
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
    "subentry[ lemma = bulb ]": {"light#NOUN"},
    "^subentry[ lemma = light ]": {"light bulb#NOUN"},
    "main-entry[ lemma == light ]": {"light bulb#NOUN"},
    "any = žárovka": {"light bulb#NOUN"},
    "light OR učitel": {"light#NOUN", "light bulb#NOUN", "učitel#NOUN"},
    "light NOT bulb": {"light#NOUN"},
    "colour = red": "unknown field",
    "sens[ pos is NOUN ]": "did you mean sense",
    "lemma = a\\b": "backslash",
}


def main():
    with tempfile.TemporaryDirectory() as tmp:
        db_path = Path(tmp) / "ex.db"
        subprocess.run([sys.executable, "-I", str(HERE / "lexstore.py"), str(db_path),
                        *map(str, sorted((HERE.parent / "examples").glob("*.lex.jsonl")))],
                       check=True, capture_output=True)
        db = lexq.connect(db_path)
        fails = 0
        for q, want in CASES.items():
            try:
                res = lexq.run(db, q, limit=1000)
                got = {r["id"] for r in res["rows"]}
                ok = got == want if isinstance(want, set) else False
                detail = f"got {sorted(got)}"
            except lexq.QueryError as e:
                ok = isinstance(want, str) and want in str(e)
                detail = f"error: {e}"
            if not ok:
                fails += 1
                print(f"FAIL {q!r}: want {want!r}, {detail}")
        print(f"{len(CASES) - fails}/{len(CASES)} passed")
        return 1 if fails else 0


if __name__ == "__main__":
    sys.exit(main())
