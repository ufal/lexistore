// lexsearch query builder (DRAFT): builds a query from what the lexicon contains.
// Input: LXB_SCHEMA (lexq.py --schema: per unit kind its fields, with the values of closed fields, texts, parts and
// links), LXB_LABELS (field names as the dictionary's people give them, display settings), LXB_API (this page, for
// act=suggest and act=parse). Output: the query, written into the search box on every change.
//
// After flexicorp's builder: every main field is a row from the start (fill in what you need, empty rows say nothing),
// open fields suggest values while typing, a typed or pasted query is read back into the form as far as the form can
// show it, and a part can be folded to a one-line summary.
//
// Every level of the dictionary is a section with all its fields (entry, then its parts, then theirs: sense > slot,
// example …), as BlueSE and flexicorp show every attribute at once; what is filled in one section is one unit
// (sense[ class = … AND idiom == true ]). Levels and fields carry the names and explanations the dictionary's people
// give them (LXB_KINDS, LXB_DESC, display settings). It opens as a pop-up over the search page.
(function () {
	var S = window.LXB_SCHEMA, HIDE = window.LXB_HIDE || [], LABELS = window.LXB_LABELS || {}, API = window.LXB_API || '';
	var DESC = window.LXB_DESC || {}, KINDS = window.LXB_KINDS || {};
	var MAIN = window.LXB_MAIN || [], FIELDRES = window.LXB_FIELDRES || {};    // the fields a dictionary's people call main; what each resource says about a field
	var RES = window.LXB_RESOURCES || [];    // the lexicons (resources) of this store: {id, name, entries}; the selector is shown for two or more
	var box = document.getElementById('lxb'), ta = document.querySelector('#lx-form textarea');
	if ( !S || !box || !ta ) return;

	var KINDNAME = {entry: 'entry', sense: 'sense', form: 'form', component: 'morph', example: 'example',
		translation: 'translation', etymology: 'etymology', slot: 'slot'};
	var PARTWORD = {component: 'morph'};    // the name used in the query
	var DEPTH = 2;                           // levels shown as sections below the entry (sense, then slot)
	function textField ( kind, t ) {
		if ( t == 'text' && kind == 'example' ) return 'citation';
		if ( t == 'text' && kind == 'translation' ) return 'translation';
		return t;
	}
	function label ( f ) { return LABELS[f] || LABELS[String(f).toLowerCase()] || f; }
	// fields the dictionary's people do not want offered (display settings: not shown); a query that already uses one still works
	function hidden ( f ) { return HIDE.indexOf(f) >= 0; }
	function desc ( f ) { return DESC[f] || DESC[String(f).toLowerCase()] || ''; }
	function kindLabel ( k ) { return (KINDS[k] && KINDS[k].label) || KINDNAME[k] || k; }
	function kindDesc ( k ) { return (KINDS[k] && KINDS[k].description) || ''; }
	// a field whose values are only true and false: yes / no
	function isBool ( f ) { return f && f.closed && f.values && f.values.length && f.values.every(function ( v ) { return v[0] === 'true' || v[0] === 'false'; }); }
	var OPS = {
		is: {label: 'is'}, not: {label: 'is not'},
		word: {label: 'contains the word'}, starts: {label: 'starts with'}, ends: {label: 'ends with'},
		re: {label: 'matches the pattern'},
		any: {label: 'has a value', noval: true}, none: {label: 'has no value', noval: true}
	};
	var TEXTOPS = ['word', 're', 'any', 'none'];
	function isMain ( n ) { var low = String(n).toLowerCase(); return MAIN.some(function ( m ) { return String(m).toLowerCase() == low; }); }
	// what a field is, for a hover: what each dictionary that describes it says (the same words once, with the dictionaries that share them)
	function tip ( f ) {
		var rs = FIELDRES[f] || FIELDRES[String(f).toLowerCase()] || [], by = {}, order = [], out = [];
		rs.forEach(function ( r ) {
			var t = (r[1] && r[1] != f ? r[1] + (r[2] ? ': ' : '') : '') + (r[2] || '');
			if ( !t ) return;
			if ( !by[t] ) { by[t] = []; order.push(t); }
			by[t].push(r[0]);
		});
		order.forEach(function ( t ) { out.push(by[t].join(', ') + (order.length > 1 || rs.length > 1 ? ' - ' : ' ') + t); });
		return out.length ? out.join('\n') : desc(f);
	}
	function knownField ( kind, name ) {
		var k = kindInfo(kind), low = String(name).toLowerCase();
		return k.fields.some(function ( x ) { return x.name.toLowerCase() == low; }) || k.texts.some(function ( t ) { return textField(kind, t) == name; });
	}

	// ── model ──
	function kindInfo ( kind ) { return S.kinds[kind] || {fields: [], texts: [], parts: [], links: []}; }
	function fieldInfo ( kind, name ) {
		var k = kindInfo(kind), f = null, low = String(name).toLowerCase();
		k.fields.forEach(function ( x ) { if ( x.name.toLowerCase() == low ) f = x; });
		if ( f ) return f;
		k.texts.forEach(function ( t ) { if ( textField(kind, t) == name ) f = {name: name, text: true}; });
		return f || {name: name};
	}
	// the fields a section shows: all of them (not the source values x_…): the headword fields of an entry first,
	// then texts, then fields with a list of values, then the open ones
	function mainFields ( kind, all ) {
		var k = kindInfo(kind), out = [];
		var add = function ( n ) { if ( out.indexOf(n) < 0 && !hidden(n) ) out.push(n); };
		if ( kind == 'entry' ) ['lemma', 'pos', 'lang'].forEach(function ( n ) { if ( k.fields.some(function ( f ) { return f.name == n; }) ) add(n); });
		k.texts.forEach(function ( t ) { add(textField(kind, t)); });
		k.fields.filter(function ( f ) { return !f.source && f.closed; }).forEach(function ( f ) { add(f.name); });
		k.fields.filter(function ( f ) { return !f.source && !f.closed; }).forEach(function ( f ) { add(f.name); });
		// where the dictionary's people have marked fields as main for this level, only those are rows from the start (the rest: "+ more fields")
		if ( !all && out.some(function ( n ) { return isMain(n); }) ) out = out.filter(function ( n ) { return isMain(n) || (kind == 'entry' && ['lemma', 'pos', 'lang'].indexOf(n) >= 0); });
		return out;
	}
	function cond ( kind, field, op, value, fixed ) {
		var f = fieldInfo(kind, field);
		return {type: 'cond', kind: kind, field: f.name || field, op: op || (f.text ? 'word' : 'is'), value: value || '', fixed: !!fixed};
	}
	function group ( kind, withRows, depth ) {
		var g = {type: 'group', kind: kind, join: 'AND', neg: false, items: [], folded: false, depth: depth || 0, lexicons: [], all: false};
		if ( withRows !== false ) { addRows(g); addSections(g); }
		return g;
	}
	// the levels below this one, as sections of their own (to DEPTH below the entry); deeper ones start folded
	function addSections ( g ) {
		if ( g.link || g.depth >= DEPTH ) return;
		kindInfo(g.kind).parts.forEach(function ( p ) {
			if ( g.items.some(function ( it ) { return it.type == 'group' && !it.link && it.kind == p; }) ) return;
			var ng = group(p, true, g.depth + 1);
			ng.folded = true;     // every section below the entry starts as one line: the form is long, open what you need
			g.items.push(ng);
		});
	}
	// after reading a query back: every group gets its rows and the sections it does not have yet
	function complete ( g, depth ) {
		g.depth = depth;
		g.items.forEach(function ( it ) { if ( it.type == 'group' ) complete(it, it.link ? 0 : depth + 1); });
		addRows(g); addSections(g);
		if ( depth > 0 || g.link ) g.folded = !groupText(g);   // a query read back opens the sections that have conditions
	}
	function addRows ( g ) {    // the main fields as rows, those that are not there yet
		var kind = g.link ? 'entry' : g.kind;
		mainFields(kind, g.all).forEach(function ( n ) {
			if ( !g.items.some(function ( it ) { return it.type == 'cond' && it.field.toLowerCase() == n.toLowerCase(); }) ) g.items.push(cond(kind, n, null, '', true));
		});
	}
	var root = group('entry'), countBy = '', countBy2 = '', fromText = false;

	// ── query text ──
	// a value that can stand without quotes: unquoted, * and ? are wildcards; quoted, it is a regular expression
	function bare ( v ) { return /^[\p{L}\p{N}_'-]+$/u.test(v) && !/^(and|or|not|is|has)$/i.test(v); }    // plain words only: anything else is written in quotes
	function exact ( v ) { return bare(v) ? v : '"' + v.replace(/["\\]/g, '\\$&') + '"'; }
	function reEsc ( v ) { return v.replace(/[.*+?^${}()|[\]\\"]/g, '\\$&'); }
	function condText ( c ) {
		if ( !c.field ) return '';
		if ( c.op == 'any' ) return 'has ' + c.field;
		if ( c.op == 'none' ) return 'NOT has ' + c.field;
		if ( c.value === '' ) return '';
		var v = c.value;
		switch ( c.op ) {
			case 'is': return c.field + (bare(v) ? ' = ' : ' == ') + exact(v);
			case 'not': return c.field + ' <> ' + exact(v);
			case 'word': return fieldInfo(c.kind, c.field).text && bare(v) ? c.field + ' = ' + v : c.field + ' =/regexp "^' + reEsc(v) + '$"';
			case 'starts': return bare(v) ? c.field + ' = ' + v + '*' : c.field + ' = "' + reEsc(v) + '.*" %c';
			case 'ends': return bare(v) ? c.field + ' = *' + v : c.field + ' = ".*' + reEsc(v) + '" %c';
			case 're': return c.field + ' = "' + v.replace(/(^|[^\\])"/g, '$1\\"') + '"';
		}
		return '';
	}
	function groupText ( g ) {
		var parts = [];
		g.items.forEach(function ( it ) {
			var t = '';
			if ( it.type == 'cond' ) t = condText(it);
			else {
				var inner = groupText(it);
				var name = it.link ? (it.back ? '^' : '') + it.link : (PARTWORD[it.kind] || it.kind);
				t = inner ? name + '[ ' + inner + ' ]' : '';
				if ( t && it.neg ) t = 'NOT ' + t;
			}
			if ( t && g.join == 'OR' && /^NOT /.test(t) ) t = '(' + t + ')';    // "has no value" among alternatives
			if ( t ) parts.push(t);
		});
		var out = '';
		parts.forEach(function ( t, i ) {
			if ( i == 0 ) out = t;
			else if ( /^NOT /.test(t) ) out += ' ' + t;
			else out += ' ' + g.join + ' ' + t;
		});
		return out;
	}
	// the lexicons chosen at the top: one of them, or any of several; none chosen is any
	function lexText () {
		var l = (root.lexicons || []).map(function ( id ) { return 'resource == ' + exact(id); });
		return l.length > 1 ? '(' + l.join(' OR ') + ')' : (l[0] || '');
	}
	function queryText () {
		var lex = lexText(), rest = groupText(root);
		if ( !lex ) return rest;
		if ( !rest ) return lex;
		// alternatives at the top level are one condition among others once a lexicon is chosen
		return lex + ' AND ' + (root.join == 'OR' && / OR /.test(rest) ? '(' + rest + ')' : rest);
	}
	function update () {
		if ( fromText ) { showLive(); return; }    // the text was typed: leave it as it is
		var q = queryText();
		// counting with no conditions counts over everything: * matches every headword
		if ( countBy ) q = (q || '*') + ' ; count by ' + countBy + (countBy2 ? ', ' + countBy2 : '');
		ta.value = q;
		showLive();
	}

	// ── reading a typed query back (lexq --parse): null when the form cannot show it ──
	function toCond ( n, kind, negated ) {
		var field = n[1], rel = n[2], mods = Array.isArray(n[3]) ? {} : (n[3] || {}), term = n[4], quoted = n[5];
		var other = Object.keys(mods).filter(function ( m ) { return m != 'regexp'; });
		if ( other.length ) return null;    // ignoreCase, lang, … : not in the form
		if ( /\(/.test(field) ) return null;    // length(F), count(P): computed numbers, not in the form
		// has FIELD / NOT has FIELD: "has a value" / "has no value" (for a part or a link, "has sense": not a condition of the form)
		if ( rel == '<>' && term === '' ) return knownField(kind, field) ? cond(kind, field, negated ? 'none' : 'any', '', false) : null;
		if ( !quoted && /^[*?]*@[A-Za-z_]/.test(term) ) return null;    // @name: a reference, not text
		var unesc = function ( s ) { return s.replace(/\\(.)/g, '$1'); };
		if ( field.toLowerCase() == 'cql.serverchoice' ) field = 'lemma';
		var op;
		if ( rel == '==' || rel == 'is' || rel == '<>' ) {
			if ( mods.regexp ) return null;
			op = rel == '<>' ? 'not' : 'is'; term = unesc(term);
		} else if ( rel == '=' && mods.regexp ) {    // some word of the value is this
			var w = /^\^(.*)\$$/.exec(term);
			if ( !w || /[.*+?^${}()|[\]]/.test(w[1].replace(/\\./g, '')) ) return null;
			op = 'word'; term = unesc(w[1]);
		} else if ( rel == '=' && quoted ) op = 're';
		else if ( rel == '=' ) {
			var m = /^(\*?)([^*?\\]*)(\*?)$/.exec(term);
			if ( !m || (m[1] && m[3]) ) return null;
			if ( m[3] ) op = 'starts';
			else if ( m[1] ) op = 'ends';
			else op = fieldInfo(kind, field).text ? 'word' : 'is';
			term = m[2];
		} else return null;
		if ( negated ) { if ( op != 'is' ) return null; op = 'not'; }
		return cond(kind, field, op, term, false);
	}
	function flat ( n, op, out ) {    // a chain of one boolean operator; NOT (a AND NOT b) counts as AND
		if ( n[0] == op || (op == 'AND' && n[0] == 'NOT') ) {
			flat(n[1], op, out);
			if ( n[0] == 'NOT' ) out.push(['__NEG', n[2]]); else flat(n[2], op, out);
		} else out.push(n);
		return out;
	}
	function toItem ( n, kind, neg ) {
		if ( n[0] == '__NEG' ) return toItem(n[1], kind, true);
		if ( n[0] == 'NOTPART' && !neg && n[1][0] == 'SEARCH' ) return toCond(n[1], kind, true);
		if ( n[0] == 'NOTPART' ) return neg || n[1][0] != 'PART' && n[1][0] != 'LINK' ? null : toItem(n[1], kind, true);
		if ( n[0] == 'SEARCH' ) return toCond(n, kind, neg);
		if ( n[0] == 'PART' || n[0] == 'LINK' ) {
			var g = n[0] == 'PART' ? group(n[1], false) : group('entry', false);
			if ( n[0] == 'LINK' ) { g.link = n[1]; g.back = !!n[2]; }
			g.neg = !!neg;
			if ( !fill(g, n[0] == 'PART' ? n[2] : n[3], n[0] == 'PART' ? n[1] : 'entry') ) return null;
			return g;
		}
		return null;    // a bracketed mixture of AND and OR inside: not in the form
	}
	function fill ( g, n, kind ) {
		var op = (n[0] == 'OR') ? 'OR' : 'AND';
		return fillItems(g, flat(n, op, []), op, kind);
	}
	function fillItems ( g, items, op, kind ) {
		var noValue = function ( x ) { return x[0] == 'NOTPART' && x[1][0] == 'SEARCH' && x[1][2] == '<>' && x[1][4] === ''; };    // NOT has FIELD: a condition of its own
		if ( op == 'OR' && items.some(function ( x ) { return x[0] == '__NEG' || (x[0] == 'NOTPART' && !noValue(x)); }) ) return false;
		for ( var i = 0; i < items.length; i++ ) {
			var it = toItem(items[i], kind, false);
			if ( !it ) return false;
			g.items.push(it);
		}
		g.join = op;
		addRows(g);
		return true;
	}
	// a condition on the resource that the lexicon selector can show: resource == ID (or = ID), ID being one of this store's
	function resId ( n ) {
		if ( !n || n[0] != 'SEARCH' || String(n[1]).toLowerCase() != 'resource' ) return null;
		if ( n[2] != '==' && n[2] != '=' ) return null;
		if ( !Array.isArray(n[3]) && Object.keys(n[3] || {}).length ) return null;
		var t = String(n[4]).replace(/\\(.)/g, '$1'), hit = null;
		RES.forEach(function ( r ) { if ( r.id == t || (n[2] == '=' && !n[5] && r.id.toLowerCase() == t.toLowerCase()) ) hit = r.id; });
		return hit;
	}
	function resIds ( n ) {    // one condition, or a chain of OR of them: the lexicons it names, or null
		var one = resId(n);
		if ( one ) return [one];
		if ( !n || n[0] != 'OR' ) return null;
		var a = resIds(n[1]), b = resIds(n[2]);
		return a && b ? a.concat(b) : null;
	}
	// the lexicons are taken out of the top level of a typed query (alone, or one condition of an AND chain)
	function takeLexicons ( tree ) {
		if ( RES.length < 2 ) return {lex: [], items: null, tree: tree};
		var alone = resIds(tree);
		if ( alone ) return {lex: alone, items: [], tree: null};
		if ( tree[0] != 'AND' && tree[0] != 'NOT' ) return {lex: [], items: null, tree: tree};
		var items = flat(tree, 'AND', []), lex = [], rest = [];
		items.forEach(function ( it ) { var l = !lex.length && resIds(it); if ( l ) lex = l; else rest.push(it); });
		return lex.length ? {lex: lex, items: rest, tree: null} : {lex: [], items: null, tree: tree};
	}
	var note = null, timer = null;
	function readText () {
		var q = ta.value.trim();
		if ( q === '' ) { root = group('entry'); countBy = countBy2 = ''; setNote(''); render(); return; }
		var all = /^\*\s*(?:;\s*count by ([^\s,]+)(?:\s*,\s*([^\s,]+))?)?$/i.exec(q);    // everything: an empty form
		if ( all ) { root = group('entry'); countBy = all[1] || ''; countBy2 = all[2] || ''; setNote(''); fromText = true; render(); fromText = false; return; }
		fetch(API + '&act=parse&q=' + encodeURIComponent(q)).then(function ( r ) { return r.json(); }).then(function ( d ) {
			if ( d.error ) { setNote('The query is not complete yet: ' + d.error); return; }
			var g = group('entry', false);
			var cmd = d.cmd ? d.cmd.join(' ') : '';
			var m = /^count by ([^\s,]+)(?:[\s,]+([^\s,]+))?$/i.exec(cmd);
			if ( cmd && !m ) { setNote('The form cannot show "; ' + cmd + '"; the text is kept as you typed it.'); return; }
			var tk = takeLexicons(d.tree);
			var okFill = tk.items === null ? fill(g, tk.tree, 'entry') : fillItems(g, tk.items, 'AND', 'entry');
			if ( !okFill ) { setNote('This query has parts the form cannot show (brackets mixing AND and OR, modifiers such as /ignoreCase); the text is kept as you typed it.'); return; }
			complete(g, 0);
			g.lexicons = tk.lex;
			root = g; countBy = m ? m[1] : ''; countBy2 = m && m[2] || ''; setNote('');
			fromText = true; render(); fromText = false;
		}).catch(function () {});
	}
	function setNote ( s ) { if ( note ) { note.textContent = s; note.style.display = s ? '' : 'none'; } }

	// ── rendering ──
	// hover text: the title argument is shown by FX.tip of flexitools-core (flexitools-ui-tip.js, from data-tip), never as a title attribute (convention 18)
	function el ( tag, attrs, kids ) {
		var e = document.createElement(tag);
		for ( var k in (attrs || {}) ) { if ( k == 'text' ) e.textContent = attrs[k]; else if ( k.slice(0, 2) == 'on' ) e[k] = attrs[k]; else if ( k == 'title' ) { if ( attrs[k] ) e.setAttribute('data-tip', attrs[k]); } else e.setAttribute(k, attrs[k]); }
		(kids || []).forEach(function ( c ) { if ( c ) e.appendChild(c); });
		return e;
	}
	function fieldSelect ( kind, c, rerender ) {
		var s = el('select', {'aria-label': 'Field'});
		s.appendChild(el('option', {value: '', text: 'choose a field…'}));
		var k = kindInfo(kind), plain = el('optgroup', {label: 'values'}), src = el('optgroup', {label: 'source values'}), tx = el('optgroup', {label: 'texts'});
		k.fields.forEach(function ( f ) {
			if ( hidden(f.name) && c.field != f.name ) return;
			var t = label(f.name) + (f.closed ? ' (' + f.values.length + ' values)' : '');
			(f.source ? src : plain).appendChild(el('option', {value: f.name, text: t}));
		});
		k.texts.forEach(function ( t ) { if ( hidden(textField(kind, t)) && c.field != textField(kind, t) ) return; tx.appendChild(el('option', {value: textField(kind, t), text: label(textField(kind, t))})); });
		[plain, tx, src].forEach(function ( g ) { if ( g.children.length ) s.appendChild(g); });
		s.value = c.field || '';
		s.onchange = function () {
			c.field = s.value; c.value = '';
			c.op = fieldInfo(kind, c.field).text ? 'word' : 'is';
			rerender();
		};
		return s;
	}
	function opSelect ( kind, c ) {
		var f = fieldInfo(kind, c.field), s = el('select', {'aria-label': 'Comparison'});
		Object.keys(OPS).forEach(function ( o ) {
			if ( f.text && TEXTOPS.indexOf(o) < 0 ) return;
			s.appendChild(el('option', {value: o, text: OPS[o].label}));
		});
		s.value = c.op; s.onchange = function () { c.op = s.value; render(); };
		return s;
	}
	var listN = 0;
	function valueInput ( kind, c ) {
		var f = fieldInfo(kind, c.field);
		if ( isBool(f) ) {
			var b = el('select', {'aria-label': 'Value'});
			// "no" only where the data says false: many dictionaries mark only what is true (an idiom), and leave the rest out
			var has = {}; f.values.forEach(function ( v ) { has[v[0]] = v[1]; });
			[['', 'any'], ['true', 'yes'], ['false', 'no']].forEach(function ( o ) {
				if ( o[0] === '' || has[o[0]] ) b.appendChild(el('option', {value: o[0], text: o[1] + (has[o[0]] ? ' (' + has[o[0]].toLocaleString() + ')' : '')}));
			});
			// no value at all: what a dictionary that marks only what is true says of the rest
			b.appendChild(el('option', {value: '\u2205none', text: '(no value)'}));
			b.appendChild(el('option', {value: '\u2205any', text: '(has a value)'}));
			b.value = c.op == 'none' ? '\u2205none' : c.op == 'any' ? '\u2205any' : c.value;
			b.onchange = function () {
				if ( b.value == '\u2205none' ) { c.op = 'none'; c.value = ''; } else if ( b.value == '\u2205any' ) { c.op = 'any'; c.value = ''; } else { c.value = b.value; c.op = 'is'; }
				update();
			};
			return b;
		}
		if ( f.closed && (c.op == 'is' || c.op == 'not') ) {
			var s = el('select', {'aria-label': 'Value'});
			s.appendChild(el('option', {value: '', text: 'any'}));
			s.appendChild(el('option', {value: '\u2205none', text: '(no value)'}));
			f.values.forEach(function ( v ) { s.appendChild(el('option', {value: v[0], text: v[0] + '  (' + v[1].toLocaleString() + ')'})); });
			if ( c.value !== '' && !f.values.some(function ( v ) { return v[0] == c.value; }) ) s.appendChild(el('option', {value: c.value, text: c.value}));
			s.value = c.value; s.onchange = function () { if ( s.value == '\u2205none' ) { c.op = 'none'; c.value = ''; render(); return; } c.value = s.value; update(); };
			return s;
		}
		var i = el('input', {type: 'text', 'aria-label': 'Value', placeholder: c.op == 're' ? 'pattern' : 'any', value: c.value});
		i.oninput = function () { c.value = i.value; update(); };
		// values of an open field as one types (not for texts, not for patterns)
		if ( !f.text && c.op != 're' && API ) {
			var id = 'lxb-dl-' + (++listN), dl = el('datalist', {id: id});
			i.setAttribute('list', id); i.setAttribute('autocomplete', 'off');
			var t = null;
			i.addEventListener('input', function () {
				clearTimeout(t);
				var q = i.value;
				if ( q.length < 1 ) return;
				t = setTimeout(function () {
					fetch(API + '&act=suggest&field=' + encodeURIComponent(c.field) + '&kind=' + encodeURIComponent(kind) + '&q=' + encodeURIComponent(q))
						.then(function ( r ) { return r.json(); }).then(function ( d ) {
							dl.innerHTML = '';
							(d.values || []).forEach(function ( v ) { dl.appendChild(el('option', {value: v[0], label: v[1].toLocaleString()})); });
						}).catch(function () {});
				}, 200);
			});
			return el('span', {}, [i, dl]);
		}
		return i;
	}
	function removeBtn ( list, it ) {
		return el('button', {type: 'button', 'class': 'lxb-x', title: 'Remove', 'aria-label': 'Remove', text: '×', onclick: function () { list.splice(list.indexOf(it), 1); render(); }});
	}
	function renderGroup ( g, parentList, parent ) {
		var kind = g.link ? 'entry' : g.kind;
		var head = el('div', {'class': 'lxb-head'});
		if ( g !== root ) {
			// fold to a one-line summary
			head.appendChild(el('button', {type: 'button', 'class': 'lxb-fold', title: g.folded ? 'Show' : 'Fold', text: g.folded ? '▸' : '▾',
				onclick: function () { g.folded = !g.folded; render(); }}));
		}
		var kd = g === root || g.link ? '' : kindDesc(g.kind);
		if ( g === root ) head.appendChild(el('span', {'class': 'lxb-title', text: 'Entries'}));
		else {
			var hs = el('select', {'aria-label': 'Has or has not'});
			hs.appendChild(el('option', {value: '0', text: g.link ? (g.back ? 'is ' + g.link + ' of' : g.link) : 'with a'}));
			hs.appendChild(el('option', {value: '1', text: g.link ? (g.back ? 'is not ' + g.link + ' of' : 'not ' + g.link) : 'with no'}));
			// "with no" is "and not": it cannot be one of several alternatives
			if ( parent && parent.join == 'OR' ) { g.neg = false; hs.options[1].disabled = true; }
			hs.value = g.neg ? '1' : '0'; hs.onchange = function () { g.neg = hs.value == '1'; update(); };
			head.appendChild(hs);
			head.appendChild(el('span', {'class': 'lxb-title', title: g.link ? '' : kindDesc(g.kind), text: g.link ? 'an entry' : kindLabel(g.kind)}));
			// a second unit of the same level (another slot, another sense): a section of its own
			if ( !g.link && parentList ) head.appendChild(el('button', {type: 'button', 'class': 'lxb-again', title: 'another ' + kindLabel(g.kind) + ', with conditions of its own',
				text: '+ another', onclick: function () { var ng = group(g.kind, true, g.depth); parentList.splice(parentList.indexOf(g) + 1, 0, ng); render(); }}));
		}
		if ( g.folded ) {
			var nf = g.items.filter(function ( it ) { return it.type == 'cond'; }).length;
			head.appendChild(el('code', {'class': 'lxb-sum', text: groupText(g) || (nf ? nf + ' fields: open to use them' : '(no conditions yet)')}));
			head.style.cursor = 'pointer';
			head.onclick = function ( ev ) { if ( ev.target.closest('select, .lxb-x, .lxb-again, .lxb-fold') ) return; g.folded = false; render(); };
			if ( parentList ) head.appendChild(removeBtn(parentList, g));
			return el('div', {'class': 'lxb-group folded'}, [head]);
		}
		var js = el('select', {'aria-label': 'All or any'});
		js.appendChild(el('option', {value: 'AND', text: 'where all of these hold'}));
		js.appendChild(el('option', {value: 'OR', text: 'where any of these holds'}));
		js.value = g.join; js.onchange = function () { g.join = js.value; render(); };
		head.appendChild(js);
		if ( parentList ) head.appendChild(removeBtn(parentList, g));
		var body = el('div', {'class': 'lxb-body'});
		if ( kd ) body.appendChild(el('div', {'class': 'lxb-kdesc', text: kd}));
		g.items.forEach(function ( it ) {
			if ( it.type == 'cond' ) {
				var row = el('div', {'class': 'lxb-row'});
				var rr = function () { render(); };
				// a main field has its name as a label; an added condition chooses one
				var lab = it.fixed ? el('span', {'class': 'lxb-label' + (tip(it.field) ? ' has-desc' : ''), title: tip(it.field) || it.field, text: label(it.field)}) : fieldSelect(kind, it, rr);
				row.appendChild(lab);
				if ( it.field ) {
					// yes / no fields need no comparison
					if ( !isBool(fieldInfo(kind, it.field)) ) row.appendChild(opSelect(kind, it));
					if ( isBool(fieldInfo(kind, it.field)) || !(OPS[it.op] && OPS[it.op].noval) ) row.appendChild(valueInput(kind, it));
					if ( !it.fixed && tip(it.field) ) lab.setAttribute('data-tip', tip(it.field));
				}
				row.appendChild(removeBtn(g.items, it));
				body.appendChild(row);
			} else body.appendChild(renderGroup(it, g.items, g));
		});
		// adders: a condition on another field, a part of this unit, a link from it
		var add = el('div', {'class': 'lxb-add'});
		var nmore = mainFields(kind, true).length - mainFields(kind, false).length;
		if ( !g.all && nmore > 0 ) add.appendChild(el('button', {type: 'button', title: 'show a row for every field of this level', text: '+ ' + nmore + ' more fields', onclick: function () { g.all = true; addRows(g); render(); }}));
		add.appendChild(el('button', {type: 'button', text: '+ another field', onclick: function () { g.items.push({type: 'cond', field: '', op: 'is', value: ''}); render(); }}));
		var k = kindInfo(kind);
		if ( k.parts.length ) {
			var ps = el('select', {'aria-label': 'Add a part'});
			ps.appendChild(el('option', {value: '', text: '+ part…'}));
			k.parts.forEach(function ( p ) { ps.appendChild(el('option', {value: p, text: kindLabel(p) + ' (' + (kindInfo(p).units || 0).toLocaleString() + ')'})); });
			// the parts of those parts too, from here: the slots of a sense are found at the entry (sense[ slot[ … ] ])
			k.parts.forEach(function ( p ) {
				kindInfo(p).parts.forEach(function ( q ) {
					if ( q == p || k.parts.indexOf(q) >= 0 ) return;
					ps.appendChild(el('option', {value: p + '>' + q, text: kindLabel(q) + ' in a ' + kindLabel(p) + ' (' + (kindInfo(q).units || 0).toLocaleString() + ')'}));
				});
			});
			ps.onchange = function () {
				if ( !ps.value ) return;
				var path = ps.value.split('>'), pg = group(path[0], true, g.depth + 1);
				if ( path[1] ) {
					pg.items.forEach(function ( it ) { if ( it.type == 'group' && !it.link && it.kind == path[1] ) it.folded = false; });
				}
				g.items.push(pg); render();
			};
			add.appendChild(ps);
		}
		if ( k.links.length ) {
			var ls = el('select', {'aria-label': 'Add a link'});
			ls.appendChild(el('option', {value: '', text: '+ link…'}));
			k.links.forEach(function ( l ) {
				ls.appendChild(el('option', {value: l, text: l + ' → an entry'}));
				ls.appendChild(el('option', {value: '^' + l, text: 'is ' + l + ' of ← an entry'}));
			});
			ls.onchange = function () {
				if ( !ls.value ) return;
				var ng = group('entry', false); ng.back = ls.value[0] == '^'; ng.link = ls.value.replace(/^\^/, ''); addRows(ng);
				g.items.push(ng); render();
			};
			add.appendChild(ls);
		}
		body.appendChild(add);
		return el('div', {'class': 'lxb-group' + (g === root ? ' root' : '')}, [head, body]);
	}
	// the lexicons: every one is a checkbox, none checked is any; several checked is any of them
	function lexiconPicker () {
		var chosen = root.lexicons = (root.lexicons || []).filter(function ( id ) { return RES.some(function ( r ) { return r.id == id; }); });
		var list = el('div', {'class': 'lxb-lexlist'});
		var any = el('input', {type: 'checkbox', id: 'lxb-lex-any'});
		any.checked = !chosen.length;
		any.onchange = function () { root.lexicons = []; render(); };
		list.appendChild(el('label', {'class': 'lxb-lex'}, [any, el('span', {text: 'any'})]));
		RES.forEach(function ( r, i ) {
			var cb = el('input', {type: 'checkbox', id: 'lxb-lex-' + i});
			cb.checked = chosen.indexOf(r.id) >= 0;
			cb.onchange = function () {
				var at = root.lexicons.indexOf(r.id);
				if ( cb.checked && at < 0 ) root.lexicons.push(r.id); else if ( !cb.checked && at >= 0 ) root.lexicons.splice(at, 1);
				any.checked = !root.lexicons.length;
				update();
			};
			list.appendChild(el('label', {'class': 'lxb-lex', title: r.id + ' · ' + (r.entries || 0).toLocaleString() + ' entries'},
				[cb, el('span', {text: r.name || r.id}), el('small', {text: ' ' + (r.entries || 0).toLocaleString()})]));
		});
		return el('div', {'class': 'lxb-group lxb-lexicons'}, [el('div', {'class': 'lxb-head'}, [el('span', {'class': 'lxb-title', text: 'Lexicon'}),
			el('span', {'class': 'lxb-lexhint', text: 'search in one or more of the lexicons of this store'})]), list]);
	}
	var live = null;
	function render () {
		var keep = box.querySelector('.lxb-panel') ? box.querySelector('.lxb-panel').scrollTop : 0;
		box.innerHTML = '';
		// the pop-up: a bar with the query as it is now, the form below it
		var bar = el('div', {'class': 'lxb-bar'}, [
			el('b', {text: 'Query builder'}),
			live = el('code', {'class': 'lxb-live'}),
			el('button', {type: 'button', 'class': 'lx-btn', text: 'Search', onclick: function () { close(); document.getElementById('lx-form').submit(); }}),
			el('button', {type: 'button', text: 'Close', onclick: function () { close(); }})
		]);
		var panel = el('div', {'class': 'lxb-panel'});
		note = el('div', {'class': 'lxb-note'}); note.style.display = 'none';
		panel.appendChild(note);
		if ( RES.length > 1 ) panel.appendChild(lexiconPicker());
		panel.appendChild(renderGroup(root, null, null));
		var dlg = el('div', {'class': 'lxb-dialog', role: 'dialog', 'aria-label': 'Query builder'}, [bar, panel]);
		box.appendChild(dlg);
		// show: the entries, or counts; for counts a second list says per what (any field of any kind, or the resource)
		var mode = el('select', {'aria-label': 'Show'});
		mode.appendChild(el('option', {value: '', text: 'list'}));
		mode.appendChild(el('option', {value: 'count', text: 'count'}));
		mode.value = countBy ? 'count' : '';
		mode.onchange = function () { countBy = mode.value ? 'resource' : ''; countBy2 = ''; render(); };
		var show = [el('span', {text: 'Show: '}), mode];
		if ( countBy ) {
			// per what to count, and optionally a second field
			var pick = function ( value, none, set ) {
				var cs = el('select', {'aria-label': none === null ? 'Count by' : 'And by'});
				if ( none !== null ) cs.appendChild(el('option', {value: '', text: none}));
				cs.appendChild(el('option', {value: 'resource', text: 'resource'}));
				var seen = {resource: 1};
				Object.keys(S.kinds).forEach(function ( kd ) {
					S.kinds[kd].fields.forEach(function ( f ) {
						if ( seen[f.name] || f.source || hidden(f.name) ) return; seen[f.name] = 1;
						cs.appendChild(el('option', {value: f.name, text: label(f.name)}));
					});
				});
				if ( value && !seen[value] ) cs.appendChild(el('option', {value: value, text: label(value)}));
				cs.value = value; cs.onchange = function () { set(cs.value); update(); };
				return cs;
			};
			show.push(el('span', {text: ' entries per '}), pick(countBy, null, function ( v ) { countBy = v; }),
				el('span', {text: ' and '}), pick(countBy2, '(nothing)', function ( v ) { countBy2 = v; }));
		}
		panel.appendChild(el('div', {'class': 'lxb-row lxb-count'}, show));
		panel.scrollTop = keep;
		update();
	}
	function showLive () { if ( live ) live.textContent = ta.value || '(fill in what you are looking for)'; }
	function close () { box.setAttribute('hidden', ''); document.getElementById('lxb-toggle').classList.remove('on'); }
	box.addEventListener('click', function ( ev ) { if ( ev.target === box ) close(); });    // a click beside the pop-up
	document.addEventListener('keydown', function ( ev ) { if ( ev.key == 'Escape' && !box.hasAttribute('hidden') ) close(); });
	// the text box: what is typed there is read back into the form while it is open
	ta.addEventListener('input', function () {
		if ( box.hasAttribute('hidden') ) return;
		clearTimeout(timer); timer = setTimeout(readText, 600);
	});
	document.getElementById('lxb-toggle').onclick = function () {
		var open = box.hasAttribute('hidden');
		// with a query in the box: show the form without touching the text, then read the text into it
		if ( open ) { box.removeAttribute('hidden'); if ( ta.value.trim() ) { fromText = true; render(); fromText = false; readText(); } else render(); }
		else close();
		this.classList.toggle('on', open);
	};
})();
