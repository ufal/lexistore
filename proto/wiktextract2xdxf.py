#!/usr/bin/env python3
"""Kaikki.org Wiktextract JSONL -> logical XDXF, for xdxf2lex.py.

Usage:
  wiktextract2xdxf.py FILE.jsonl[.gz] OUT.xdxf [--title T] [--url U] [--lang ISO] [--limit N]

One Wiktextract object (one part of speech of one word) becomes one <ar>.
Glosses are senses, examples are <ex>, IPA pronunciations are one <tr>,
etymology_text is <etm>. A hard redirect is a see-entry (<kref>).
Translations, when the extract has them, are <dtrn xml:lang="…"> on the
sense whose gloss matches, else on the first sense. xdxf2lex.py keeps that
language (MAPPINGS.md §4).

POS labels are the ones xdxf2lex.py already maps to UD (noun, verb, name, …).
Inflection tables are left out: LexFCS has no form field, and this XDXF
mapping has nowhere to put them. Synonyms become <kref>s in the sense.
"""
import gzip
import json
import sys

# Wiktextract pos -> a grammar label xdxf2lex.py's table already knows
POS = {"noun": "noun", "verb": "verb", "adj": "adjective", "adv": "adverb", "prep": "prep.",
       "conj": "conj.", "intj": "interj.", "pron": "pron.", "det": "det", "name": "name",
       "phrase": "phrase", "symbol": "symbol", "num": "num.", "number": "num."}
SYN_CAP = 8


def esc(s):
    return (s or "").replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")


def clean(s):
    return " ".join((s or "").split())


def open_in(path):
    if path.endswith(".gz"):
        return gzip.open(path, "rt", encoding="utf-8")
    return open(path, encoding="utf-8")


def pron(sounds):
    parts = []
    for s in sounds or []:
        ipa = clean(s.get("ipa"))
        if not ipa:
            continue
        tags = ", ".join(s.get("tags") or [])
        parts.append(f"{ipa} ({tags})" if tags else ipa)
    return "; ".join(dict.fromkeys(parts))


def glosses(sense):
    return list(dict.fromkeys(clean(g) for g in (sense.get("glosses") or []) if clean(g)))


def examples(sense):
    out = []
    for ex in sense.get("examples") or []:
        text = ex if isinstance(ex, str) else (ex.get("text") or ex.get("example") or "")
        text = clean(text)
        if text:
            out.append(text)
    return list(dict.fromkeys(out))


def synonyms(sense, entry):
    words = []
    for src in (sense.get("synonyms") or []) + (entry.get("synonyms") or []):
        w = clean(src.get("word") if isinstance(src, dict) else src)
        if w and w not in words:
            words.append(w)
        if len(words) >= SYN_CAP:
            break
    return words


def sense_for(senses, hint):
    """which sense a translation belongs to; the hint is Wiktextract's sense gloss, often not exact"""
    if not hint or not senses:
        return 0
    h = hint.casefold()
    for i, s in enumerate(senses):
        for g in glosses(s):
            if h == g.casefold() or h in g.casefold() or g.casefold() in h:
                return i
    return 0


def translations(entry, senses):
    """per sense, the (lang, word) pairs. Entry-level translations carry a sense hint."""
    by = [[] for _ in senses] or [[]]
    seen = set()
    for tr in entry.get("translations") or []:
        word, code = clean(tr.get("word")), clean(tr.get("code") or tr.get("lang_code"))
        if not word or not code or code == entry.get("lang_code"):
            continue
        key = (code, word.casefold())
        if key in seen:
            continue
        seen.add(key)
        by[sense_for(senses, tr.get("sense"))].append((code, word))
    return by


def article(entry):
    word = clean(entry.get("word") or entry.get("title"))
    if not word:
        return None
    lang = clean(entry.get("lang_code") or "")
    lang_attr = f' xml:lang="{esc(lang)}"' if lang else ""
    if entry.get("pos") == "hard-redirect" or (entry.get("redirect") and not entry.get("senses")):
        target = clean(entry.get("redirect") or "")
        if not target:
            return None
        return (f"<ar{lang_attr}><k>{esc(word)}</k><def><deftext>See <kref>{esc(target)}</kref>.</deftext></def></ar>",
                "redirect")
    senses = [s for s in (entry.get("senses") or []) if glosses(s) or examples(s)]
    if not senses:
        return None
    label = POS.get(entry.get("pos") or "", entry.get("pos") or "")
    trans = translations(entry, senses)
    parts = [f"<ar{lang_attr}>", f"<k>{esc(word)}</k>"]
    ipa = pron(entry.get("sounds"))
    if ipa:
        parts.append(f"<tr>{esc(ipa)}</tr>")
    etym = clean(entry.get("etymology_text"))
    if etym:
        parts.append(f"<etm>{esc(etym)}</etm>")
    parts.append("<def>")
    if label:
        parts.append(f"<gr><abbr>{esc(label)}</abbr></gr>")
    for i, s in enumerate(senses):
        parts.append("<def>")
        tags = [clean(t) for t in (s.get("tags") or s.get("raw_tags") or []) if clean(t)]
        note = f"<note>{esc(', '.join(dict.fromkeys(tags)))}</note> " if tags else ""
        body = esc(" ".join(glosses(s)))
        syns = synonyms(s, entry if i == 0 else {})
        if syns:
            krefs = ", ".join(f"<kref>{esc(w)}</kref>" for w in syns)
            body = (body + " " if body else "") + "Synonyms: " + krefs + "."
        dtrns = "".join(
            f'<dtrn xml:lang="{esc(code)}">{esc(w)}</dtrn>'
            for code, w in (trans[i] if i < len(trans) else []))
        parts.append(f"<deftext>{note}{body}{dtrns}</deftext>")
        for ex in examples(s):
            parts.append(f"<ex><ex_orig>{esc(ex)}</ex_orig></ex>")
        parts.append("</def>")
    parts.append("</def></ar>")
    return ("".join(parts), "entry")


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d   # noqa: E731
    src, out = argv[0], argv[1]
    limit = int(opt("--limit", "0"))
    title = opt("--title", "Simple English Wiktionary")
    url = opt("--url", "https://simple.wiktionary.org/")
    lang_from = {"en": "ENG", "cs": "CES", "de": "DEU", "fr": "FRA", "es": "SPA", "ru": "RUS"}.get(opt("--lang", "en"), "UND")
    n_in = n_entry = n_redir = n_skip = 0
    with open_in(src) as fin, open(out, "w", encoding="utf-8") as fout:
        fout.write('<?xml version="1.0" encoding="UTF-8"?>\n')
        fout.write(f'<xdxf lang_from="{lang_from}" format="logical" revision="033">\n<meta_info>\n')
        fout.write(f"<title>{esc(title)}</title>\n<full_title>{esc(title)}</full_title>\n")
        fout.write("<description>Wiktextract extract published by Kaikki.org. "
                   "Glosses are from the Wiktionary edition named in the title.</description>\n")
        fout.write(f'<dict_src_url><a href="{esc(url)}">{esc(title)}</a></dict_src_url>\n')
        fout.write("</meta_info>\n<lexicon>\n")
        for line in fin:
            line = line.strip()
            if not line:
                continue
            if limit and n_entry + n_redir >= limit:
                break
            n_in += 1
            try:
                obj = json.loads(line)
            except json.JSONDecodeError:
                n_skip += 1
                continue
            made = article(obj)
            if not made:
                n_skip += 1
                continue
            xml, kind = made
            fout.write(xml + "\n")
            if kind == "redirect":
                n_redir += 1
            else:
                n_entry += 1
        fout.write("</lexicon>\n</xdxf>\n")
    print(f"{n_in:8}  objects read")
    print(f"{n_entry:8}  articles")
    print(f"{n_redir:8}  redirects")
    print(f"{n_skip:8}  skipped")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
