#!/usr/bin/env python3
"""CLDF Wordlist -> lexjsonl 0.1 (prototype reader). Generic: any CLDF Wordlist (Lexibank, …).

Usage:
  cldf2lex.py METADATA.json OUTDIR --resource ID [--split language|doculect|none] [--same-concept COLUMN] [--drop COL,COL] [--native COL,COL] [--headword COLUMN] [--no-collection]
              [--resource-props NAME=COLUMN,…]
              [--title T] [--short-name S]
              [--licence L] [--citation C] [--url U]

Tables and columns are found by their CLDF terms (dc:conformsTo, propertyUrl), not by name:
LanguageTable, ParameterTable, FormTable; id, name, glottocode, iso639P3code, latitude, longitude,
languageReference, parameterReference, value, form, comment, source, segments, concepticonReference.
Any other column is kept as `x_<column name, lower-cased>`.

Mapping (MAPPINGS.md, CLDF Wordlist):
- ParameterTable row -> `concept` (in the resource ID/concepts): id = the parameter ID, `gloss` text = Name
  (lang en unless the metadata says otherwise), Concepticon ID -> `concepticon`, other columns x_.
  A column holding another parameter's ID (Same_As, …) becomes a `related` link.
- FormTable rows -> the `sense`s of the entry for their form (one entry per form per language), ONE SENSE PER
  CONCEPT: all rows that give this form for one concept attest the same sense. Parameters that are the same
  concept in different schemes are joined through --same-concept COLUMN (default: the Concepticon reference
  where filled); the first of a group in the ParameterTable stands for it. Sense id = <entry>/<concept>;
  `gloss` text = that concept's name; one `concept` link. What the rows said is kept as lists without
  repeats where it is searched: x_doculect_name, `pron` (IPA column or Segments), other columns x_ (except
  --drop and --native ones), x_source (the source's title); Comment -> `note` texts. One source -> the unit's
  `source`. The CLDF rows behind an entry are its `native` record (CSV with header): form IDs, doculect IDs,
  raw values, every parameter the form was listed under, source keys. Kept whole, compressed by the store,
  and not searchable values: a lexicon of half a million forms stays small and quick.
- --headword COLUMN: a row whose column is filled is filed under that word (its entry), its own spelling kept
  as x_variant (a spelling variant), or, when it is the row's ASJP pronunciation, only there.
- A CognateTable, when there is one, puts each form's cognate set id on its sense as `x_cognateset`
  (a doubtful judgement is left out). The set is the one the dataset records. When the cognate set
  gives a root form, the sense also gets `x_cognate`: that form, and the root's language in parentheses.
- LanguageTable row (the doculect) -> sense props x_doculect, x_doculect_name; the entry gets `lang`
  (ISO 639-3, the BCP 47 tag) and x_glottocode.
- --split language (default): one resource per Glottocode (else per doculect), so the headword list is in
  that language's order; doculects of one language share entries, and each sense keeps its own ID and
  source. --split doculect: one resource per doculect. --split none: one resource.
  All parts share `resource.parent` = ID, with the dataset described as the `collection`.
Nothing is merged across concepts or guessed: a form is one entry per language; its senses are what the
rows say.
"""
import collections
import csv
import io
import json
import os
import re
import sys

T = 'http://cldf.clld.org/v1.0/terms.rdf#'
csv.field_size_limit(10 ** 8)


def term(x):
    return (x or '').split('#')[-1]


def table(meta, kind):
    for t in meta.get('tables', []):
        if term(t.get('dc:conformsTo')) == kind:
            return t
    return None


def cols(t):
    """column name -> CLDF term (or '' for a column without one)"""
    return {c['name']: term(c.get('propertyUrl', '')) for c in t['tableSchema']['columns']}


def by_term(colmap, wanted):
    return next((n for n, tt in colmap.items() if tt == wanted), None)


def read(path, t):
    with open(os.path.join(os.path.dirname(path), t['url']), encoding='utf-8', newline='') as f:
        yield from csv.DictReader(f)


def bib_index(path):
    """BibTeX key -> {title, url, note}, read loosely (one field per line)"""
    out, key = {}, None
    if not os.path.exists(path):
        return out
    for line in open(path, encoding='utf-8'):
        m = re.match(r'@\w+\{([^,]+),', line)
        if m:
            key = m.group(1); out[key] = {}
            continue
        m = re.match(r'\s*(\w+)\s*=\s*\{(.*)\},?\s*$', line)
        if key and m:
            out[key][m.group(1)] = re.sub(r'[{}]', '', m.group(2))
    return out


def safe(s):
    return re.sub(r'[^A-Za-z0-9_.-]+', '-', s).strip('-') or 'x'


def main(argv):
    if len(argv) < 2 or '--resource' not in argv:
        print(__doc__); return 2
    meta_path, outdir = argv[0], argv[1]
    opt = lambda k, d=None: argv[argv.index(k) + 1] if k in argv else d  # noqa: E731
    rid = opt('--resource')
    split = opt('--split', 'language')
    # resource-level props from LanguageTable columns: name=COLUMN,… (a value with ' / ' is a list)
    resprops = dict(x.split('=', 1) for x in (opt('--resource-props') or '').split(',') if '=' in x)
    meta = json.load(open(meta_path, encoding='utf-8'))
    os.makedirs(outdir, exist_ok=True)
    report = collections.Counter()

    lt, pt, ft = table(meta, 'LanguageTable'), table(meta, 'ParameterTable'), table(meta, 'FormTable')
    if not ft:
        print('no FormTable: not a CLDF Wordlist'); return 1
    lc, pc, fc = cols(lt) if lt else {}, cols(pt) if pt else {}, cols(ft)
    bib = bib_index(os.path.join(os.path.dirname(meta_path), meta.get('dc:source', 'sources.bib')))

    # languages (doculects)
    langs = {}
    if lt:
        L = {k: by_term(lc, k) for k in ('id', 'name', 'glottocode', 'iso639P3code', 'latitude', 'longitude', 'macroarea')}
        for r in read(meta_path, lt):
            rp = {}
            for k, col in resprops.items():
                v = (r.get(col) or '').strip()
                if v:
                    rp[k] = [x.strip() for x in v.split(' / ')] if ' / ' in v else v
            langs[r[L['id']]] = {'name': r.get(L['name'] or '', ''), 'glottocode': r.get(L['glottocode'] or '', ''),
                                 'iso': r.get(L['iso639P3code'] or '', ''),
                                 'macroarea': r.get(L['macroarea'] or '', '') if L['macroarea'] else '',
                                 'lat': r.get(L['latitude'] or '', '') if L['latitude'] else '',
                                 'lon': r.get(L['longitude'] or '', '') if L['longitude'] else '',
                                 'props': rp, 'x': {f'x_{k.lower()}': v for k, v in r.items() if v and not lc.get(k)}}

    # concepts
    concepts, cres = {}, f'{rid}/concepts'
    P = {k: by_term(pc, k) for k in ('id', 'name', 'concepticonReference')}
    pids = set()
    if pt:
        rows = list(read(meta_path, pt))
        pids = {r[P['id']] for r in rows}
        for r in rows:
            props, links = {}, []
            if P['concepticonReference'] and r.get(P['concepticonReference']):
                props['concepticon'] = r[P['concepticonReference']]
            for k, v in r.items():
                if not v or pc.get(k):
                    continue
                if v in pids and v != r[P['id']]:
                    links.append({'type': 'related', 'target': v, 'label': k})
                else:
                    props[f'x_{k.lower()}'] = v
            c = {'type': 'concept', 'id': r[P['id']], 'props': props,
                 'texts': [{'type': 'gloss', 'value': r[P['name']], 'lang': 'en'}] if r.get(P['name']) else []}
            if links:
                c['links'] = links
            concepts[r[P['id']]] = c

    # which parameters are the same concept: a ParameterTable column that says so (--same-concept COLUMN;
    # default the Concepticon reference where it is filled). The first parameter of a group (table order) stands
    # for it; the others are kept on the sense as x_concept.
    drop = set(filter(None, (opt('--drop') or '').split(',')))   # per-row columns that mean nothing on a merged sense
    hw_col = opt('--headword')       # a column naming the word a row is filed under (spelling variants)
    asjp_col = next((n for n in fc if n.lower() == 'pronunciation_asjp'), None)
    prov = set(filter(None, (opt('--native') or '').split(',')))  # columns only kept in the native record
    same = {}
    scol = opt('--same-concept') or (P['concepticonReference'] if pt and any(
        c['props'].get('concepticon') for c in concepts.values()) else None)
    if pt and scol:
        first = {}
        for r in read(meta_path, pt):
            k = (r.get(scol) or '').strip()
            if k:
                same[r[P['id']]] = first.setdefault(k, r[P['id']])

    # cognate sets the dataset itself records (CognateTable), by form id. A doubtful judgement is left out.
    cog = collections.defaultdict(list)
    ct = table(meta, 'CognateTable')
    if ct:
        cc = cols(ct)
        C = {k: by_term(cc, k) for k in ('formReference', 'cognatesetReference')}
        doubt_col = next((n for n, tt in cc.items() if n.lower() == 'doubt' or tt.lower() == 'doubt'), None)
        if C['formReference'] and C['cognatesetReference']:
            for r in read(meta_path, ct):
                if doubt_col and (r.get(doubt_col) or '').strip().lower() == 'true':
                    continue
                fid = (r.get(C['formReference']) or '').strip()
                sid = (r.get(C['cognatesetReference']) or '').strip()
                if fid and sid and sid not in cog[fid]:
                    cog[fid].append(sid)
    # the cognate itself, where the set records a root: "*u̯ed- (Proto-Indo-European)"
    roots = {}
    cst = table(meta, 'CognatesetTable')
    if cst:
        for r in read(meta_path, cst):
            sid = (r.get('ID') or r.get('id') or '').strip()
            form = (r.get('Root_Form') or r.get('Root_Form_calc') or '').strip()
            lang = (r.get('Root_Language') or r.get('Root_Language_calc') or '').strip()
            if len(lang) > 2 and lang[0] == '[' and lang[-1] == ']':
                lang = lang[1:-1].strip()
            if sid and form:
                roots[sid] = f'{form} ({lang})' if lang else form

    # forms -> entries per part
    F = {k: by_term(fc, k) for k in ('id', 'languageReference', 'parameterReference', 'value', 'form',
                                     'comment', 'source', 'segments')}
    ipa_col = next((n for n in fc if n.lower() == 'ipa'), None)
    parts = collections.defaultdict(dict)       # part key -> entry id -> entry
    part_lang = {}
    doculects_of = collections.defaultdict(set)
    for r in read(meta_path, ft):
        lid = r[F['languageReference']]
        lg = langs.get(lid, {'name': lid, 'glottocode': '', 'iso': '', 'x': {}})
        form = (r.get(F['form']) or '').strip()
        if not form:
            report['form row without Form'] += 1; continue
        key = {'none': rid, 'doculect': lid}.get(split) or (lg['glottocode'] or lid)
        part_lang.setdefault(key, lg)
        doculects_of[key].add(lid)
        hw = (r.get(hw_col) or '').strip() if hw_col else ''
        eid = hw or form      # a spelling variant is filed under its headword
        e = parts[key].get(eid)
        if not e:
            props = {'lemma': form}
            if split == 'none':   # several languages in one resource: the entry says which
                if lg['iso']:
                    props['lang'] = lg['iso']
                if lg['glottocode']:
                    props['x_glottocode'] = lg['glottocode']
            e = parts[key][eid] = {'type': 'entry', 'id': eid, 'props': props, 'units': [], '_senses': {}, '_rows': []}
        pid = r[F['parameterReference']]
        canon = same.get(pid, pid)
        c = concepts.get(canon) or concepts.get(pid)
        if not c:
            report['form row with an unknown parameter'] += 1
        sense = e['_senses'].get(canon)
        if not sense:   # one sense per concept: every row that gives this form for it attests the same sense
            sense = e['_senses'][canon] = {'kind': 'sense', 'id': f'{eid}/{canon}', 'props': collections.defaultdict(list),
                                           'texts': [dict(c['texts'][0])] if c and c['texts'] else [],
                                           'links': [{'type': 'concept', 'target': {'resource': cres, 'id': canon}}]}
            report['senses'] += 1
        sp = sense['props']

        def put(k, v):
            if v and v not in sp[k]:
                sp[k].append(v)
        if hw and hw != form:
            if asjp_col and r.get(asjp_col) == form:
                pass                      # an ASJP code: already its pronunciation
            else:
                put('x_variant', form)    # another spelling of the headword
        put('pron', (r.get(ipa_col) if ipa_col else '') or (r.get(F['segments']) if F['segments'] else ''))
        if F['id']:
            for sid in cog.get((r.get(F['id']) or '').strip(), ()):
                put('x_cognateset', sid)
                if roots.get(sid):
                    put('x_cognate', roots[sid])
        for k, v in r.items():
            if not fc.get(k) and k != ipa_col and k not in drop and k not in prov:
                put(f'x_{k.lower()}', v)
        # the rows themselves are the entry's source record: kept whole in `native` (compressed by the store),
        # not as searchable values. Form IDs, doculect IDs, raw values and source keys are read from there.
        e['_rows'].append(r)
        if F['comment'] and r.get(F['comment']):
            if not any(t['type'] == 'note' and t['value'] == r[F['comment']] for t in sense['texts']):
                sense['texts'].append({'type': 'note', 'value': r[F['comment']], 'lang': 'en'})
        # the sources are traces: in the native record (Source column), not searchable values
        report['rows'] += 1

    # senses: lists of one value become that value; one source becomes the unit's source
    fnames = [c['name'] for c in ft['tableSchema']['columns']]
    for es in parts.values():
        for e in es.values():
            buf = io.StringIO()
            w = csv.DictWriter(buf, fieldnames=fnames, extrasaction='ignore', lineterminator='\n')
            w.writeheader()
            w.writerows(e.pop('_rows'))
            e['native'] = buf.getvalue().rstrip('\n')
            for sense in e.pop('_senses').values():
                sp = {k: (v[0] if len(v) == 1 else v) for k, v in sense['props'].items() if v}
                sense['props'] = sp
                e['units'].append(sense)

    # write
    collection = {'id': rid, 'title': opt('--title', meta.get('dc:title', rid)),
                  'short_name': opt('--short-name', meta.get('dc:title', rid)),
                  'description': meta.get('dc:description', ''), 'licence': opt('--licence', meta.get('dc:license', ''))}
    for k in ('citation', 'url'):
        if opt('--' + k):
            collection[k] = opt('--' + k)
    collection = {k: v for k, v in collection.items() if v}
    sense_props = sorted({p for es in parts.values() for e in es.values() for u in e['units'] for p in u['props']})

    flat = '--no-collection' in argv   # each language is its own dictionary, not a part of one collection
    def header(res_id, part, langs_, short, declares, props=None):
        resource = {'id': res_id, 'short_name': short, 'title': short, 'langs': langs_,
                    **({'props': props} if props else {}),
                    **({'licence': collection['licence']} if collection.get('licence') else {}),
                    'source': os.path.abspath(meta_path)}
        if flat:
            for k in ('citation', 'url', 'description'):
                if collection.get(k):
                    resource[k] = collection[k]
        else:
            resource.update(parent=rid, part=part, collection=collection)
        return {'type': 'header', 'format': 'lexjsonl', 'version': '0.1',
                'resource': resource,
                'conversion': {'reader': 'cldf2lex.py', 'mapping': 'cldf-wordlist', 'mapping_version': '0.1',
                               'split': split},
                'ids': {'entry': 'the form', 'sense': '<entry>/<concept> (the CLDF form IDs in the native record)', 'concept': 'the CLDF ParameterTable ID'},
                'declares': declares}

    files = []
    path = os.path.join(outdir, safe(cres) + '.lex.jsonl')
    with open(path, 'w', encoding='utf-8') as f:
        f.write(json.dumps(header(cres, 'concepts', ['en'], 'Concepts',
                                  {'concept': {'props': sorted({p for c in concepts.values() for p in c['props']}),
                                               'texts': ['gloss'], 'links': ['related']}}), ensure_ascii=False) + '\n')
        for c in concepts.values():
            f.write(json.dumps(c, ensure_ascii=False) + '\n')
    files.append(path)
    for key, entries in sorted(parts.items()):
        lg = part_lang[key]
        res_id = rid if split == 'none' else f'{rid}/{key}'
        short = lg['name'] if split != 'none' else collection.get('short_name', rid)
        if split == 'language' and lg['glottocode']:
            names = sorted({langs.get(r_lid, {}).get('name', '') for r_lid in doculects_of[key]} - {''})
            short = names[0] if len(names) == 1 else (lg['x'].get('x_glottolog_name') or names[0] if names else key)
        lang_tags = ([lg['iso']] if lg['iso'] else []) if split != 'none' else \
            sorted({e['props']['lang'] for e in entries.values() if 'lang' in e['props']})
        lang_tags = lang_tags or ['und']
        rprops = None
        if split != 'none':   # one language: its data belong to the resource, not to every entry
            rprops = {k: v for k, v in (('lang', lg['iso']), ('glottocode', lg['glottocode']),
                                        ('macroarea', lg['macroarea']), ('latitude', lg.get('lat', '')),
                                        ('longitude', lg.get('lon', ''))) if v}
            rprops.update(lg.get('props', {}))
        path = os.path.join(outdir, safe(res_id) + '.lex.jsonl')
        with open(path, 'w', encoding='utf-8') as f:
            f.write(json.dumps(header(res_id, key, lang_tags, short,
                                      {'entry': {'props': ['lemma'] + (['lang', 'x_glottocode'] if split == 'none' else []),
                                                 'units': ['sense']},
                                       'sense': {'props': sense_props, 'texts': ['gloss', 'note'], 'links': ['concept']}},
                                      rprops),
                               ensure_ascii=False) + '\n')
            for e in entries.values():
                f.write(json.dumps(e, ensure_ascii=False) + '\n')
        files.append(path)
        report['entries'] += len(entries)
    report['resources'] = len(files)
    for k, v in sorted(report.items()):
        print(f'{v:9}  {k}')
    with open(os.path.join(outdir, 'files.txt'), 'w') as f:
        f.write('\n'.join(files) + '\n')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
