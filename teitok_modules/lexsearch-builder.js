// lexsearch query builder (DRAFT): builds a query from what the lexicon contains.
// Input: LXB_SCHEMA (lexq.py --schema: per unit kind its fields, with the values of closed fields, texts, parts and
// links), LXB_LABELS (field names as the dictionary's people give them, display settings), LXB_API (this page, for
// act=suggest and act=parse). Output: the query, written into the search box on every change.
//
// After flexicorp's builder: every main field is a row from the start (fill in what you need, empty rows say nothing),
// open fields suggest values while typing, a typed or pasted query is read back into the form as far as the form can
// show it, and a part can be folded to a one-line summary.
(function () {
	var S = window.LXB_SCHEMA, LABELS = window.LXB_LABELS || {}, API = window.LXB_API || '';
	var box = document.getElementById('lxb'), ta = document.querySelector('#lx-form textarea');
	if ( !S || !box || !ta ) return;

	var KINDNAME = {entry: 'entry', sense: 'sense', form: 'form', component: 'morph', example: 'example',
		translation: 'translation', etymology: 'etymology', slot: 'slot'};
	var PARTWORD = {component: 'morph'};    // the name used in the query
	var ROWS = 5;                            // rows shown from the start, per part
	function textField ( kind, t ) {
		if ( t == 'text' && kind == 'example' ) return 'citation';
		if ( t == 'text' && kind == 'translation' ) return 'translation';
		return t;
	}
	function label ( f ) { return LABELS[f] || LABELS[String(f).toLowerCase()] || f; }
	var OPS = {
		is: {label: 'is'}, not: {label: 'is not'},
		word: {label: 'contains the word'}, starts: {label: 'starts with'}, ends: {label: 'ends with'},
		re: {label: 'matches the pattern'}
	};
	var TEXTOPS = ['word', 're'];

	// ── model ──
	function kindInfo ( kind ) { return S.kinds[kind] || {fields: [], texts: [], parts: [], links: []}; }
	function fieldInfo ( kind, name ) {
		var k = kindInfo(kind), f = null, low = String(name).toLowerCase();
		k.fields.forEach(function ( x ) { if ( x.name.toLowerCase() == low ) f = x; });
		if ( f ) return f;
		k.texts.forEach(function ( t ) { if ( textField(kind, t) == name ) f = {name: name, text: true}; });
		return f || {name: name};
	}
	// the fields a part shows from the start: the headword fields of an entry, then texts, then closed fields
	function mainFields ( kind ) {
		var k = kindInfo(kind), out = [];
		var add = function ( n ) { if ( out.indexOf(n) < 0 && out.length < ROWS ) out.push(n); };
		if ( kind == 'entry' ) ['lemma', 'pos', 'lang'].forEach(function ( n ) { if ( k.fields.some(function ( f ) { return f.name == n; }) ) add(n); });
		k.texts.forEach(function ( t ) { add(textField(kind, t)); });
		k.fields.filter(function ( f ) { return !f.source && f.closed; }).forEach(function ( f ) { add(f.name); });
		k.fields.filter(function ( f ) { return !f.source && !f.closed; }).forEach(function ( f ) { add(f.name); });
		return out;
	}
	function cond ( kind, field, op, value, fixed ) {
		var f = fieldInfo(kind, field);
		return {type: 'cond', field: f.name || field, op: op || (f.text ? 'word' : 'is'), value: value || '', fixed: !!fixed};
	}
	function group ( kind, withRows ) {
		var g = {type: 'group', kind: kind, join: 'AND', neg: false, items: [], folded: false};
		if ( withRows !== false ) addRows(g);
		return g;
	}
	function addRows ( g ) {    // the main fields as rows, those that are not there yet
		var kind = g.link ? 'entry' : g.kind;
		mainFields(kind).forEach(function ( n ) {
			if ( !g.items.some(function ( it ) { return it.type == 'cond' && it.field.toLowerCase() == n.toLowerCase(); }) ) g.items.push(cond(kind, n, null, '', true));
		});
	}
	var root = group('entry'), countBy = '', fromText = false;

	// ── query text ──
	function quote ( v ) { return /^[\w\-.:]+$/.test(v) && !/^(and|or|not|is)$/i.test(v) ? v : '"' + v.replace(/"/g, '') + '"'; }
	function reEsc ( v ) { return v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
	function condText ( c ) {
		if ( !c.field || c.value === '' ) return '';
		var v = c.value;
		switch ( c.op ) {
			case 'is': return c.field + ' == ' + quote(v);
			case 'not': return c.field + ' <> ' + quote(v);
			case 'word': return c.field + ' = ' + quote(v);
			case 'starts': return c.field + ' =/regexp "^' + reEsc(v).replace(/"/g, '') + '"';
			case 'ends': return c.field + ' =/regexp "' + reEsc(v).replace(/"/g, '') + '$"';
			case 're': return c.field + ' =/regexp "' + v.replace(/"/g, '') + '"';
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
	function update () {
		if ( fromText ) return;    // the text was typed: leave it as it is
		var q = groupText(root);
		if ( q && countBy ) q += ' ; count by ' + countBy;
		ta.value = q;
	}

	// ── reading a typed query back (lexq --parse): null when the form cannot show it ──
	var RE_META = /[.*+?^${}()|[\]\\]/;
	function toCond ( n, kind, negated ) {
		var field = n[1], rel = n[2], mods = Array.isArray(n[3]) ? {} : (n[3] || {}), term = n[4];
		var other = Object.keys(mods).filter(function ( m ) { return m != 'regexp'; });
		if ( other.length ) return null;    // ignoreCase, lang, … : not in the form
		var op;
		if ( rel == '==' || rel == 'is' ) op = 'is';
		else if ( rel == '<>' ) op = 'not';
		else if ( rel == '=' && mods.regexp ) {
			var unesc = function ( s ) { return s.replace(/\\(.)/g, '$1'); };
			if ( /^\^/.test(term) && !RE_META.test(term.slice(1).replace(/\\./g, '')) ) { op = 'starts'; term = unesc(term.slice(1)); }
			else if ( /\$$/.test(term) && !RE_META.test(term.slice(0, -1).replace(/\\./g, '')) ) { op = 'ends'; term = unesc(term.slice(0, -1)); }
			else op = 're';
		} else if ( rel == '=' ) op = 'word';
		else return null;
		if ( negated ) { if ( op != 'is' ) return null; op = 'not'; }
		if ( field.toLowerCase() == 'cql.serverchoice' ) field = 'lemma';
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
		if ( n[0] == 'NOTPART' ) return neg ? null : toItem(n[1], kind, true);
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
		var items = flat(n, op, []);
		if ( op == 'OR' && items.some(function ( x ) { return x[0] == '__NEG' || x[0] == 'NOTPART'; }) ) return false;
		for ( var i = 0; i < items.length; i++ ) {
			var it = toItem(items[i], kind, false);
			if ( !it ) return false;
			g.items.push(it);
		}
		g.join = op;
		addRows(g);
		return true;
	}
	var note = null, timer = null;
	function readText () {
		var q = ta.value.trim();
		if ( q === '' ) { root = group('entry'); countBy = ''; setNote(''); render(); return; }
		fetch(API + '&act=parse&q=' + encodeURIComponent(q)).then(function ( r ) { return r.json(); }).then(function ( d ) {
			if ( d.error ) { setNote('The query is not complete yet: ' + d.error); return; }
			var g = group('entry', false);
			var cmd = d.cmd ? d.cmd.join(' ') : '';
			var m = /^count by (\S+)$/i.exec(cmd);
			if ( cmd && !m ) { setNote('The form cannot show "; ' + cmd + '"; the text is kept as you typed it.'); return; }
			if ( !fill(g, d.tree, 'entry') ) { setNote('This query has parts the form cannot show (brackets mixing AND and OR, modifiers such as /ignoreCase); the text is kept as you typed it.'); return; }
			root = g; countBy = m ? m[1] : ''; setNote('');
			fromText = true; render(); fromText = false;
		}).catch(function () {});
	}
	function setNote ( s ) { if ( note ) { note.textContent = s; note.style.display = s ? '' : 'none'; } }

	// ── rendering ──
	function el ( tag, attrs, kids ) {
		var e = document.createElement(tag);
		for ( var k in (attrs || {}) ) { if ( k == 'text' ) e.textContent = attrs[k]; else if ( k.slice(0, 2) == 'on' ) e[k] = attrs[k]; else e.setAttribute(k, attrs[k]); }
		(kids || []).forEach(function ( c ) { if ( c ) e.appendChild(c); });
		return e;
	}
	function fieldSelect ( kind, c, rerender ) {
		var s = el('select', {'aria-label': 'Field'});
		s.appendChild(el('option', {value: '', text: 'choose a field…'}));
		var k = kindInfo(kind), plain = el('optgroup', {label: 'values'}), src = el('optgroup', {label: 'source values'}), tx = el('optgroup', {label: 'texts'});
		k.fields.forEach(function ( f ) {
			var t = label(f.name) + (f.closed ? ' (' + f.values.length + ' values)' : '');
			(f.source ? src : plain).appendChild(el('option', {value: f.name, text: t}));
		});
		k.texts.forEach(function ( t ) { tx.appendChild(el('option', {value: textField(kind, t), text: label(textField(kind, t))})); });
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
		if ( f.closed && (c.op == 'is' || c.op == 'not') ) {
			var s = el('select', {'aria-label': 'Value'});
			s.appendChild(el('option', {value: '', text: 'any'}));
			f.values.forEach(function ( v ) { s.appendChild(el('option', {value: v[0], text: v[0] + '  (' + v[1].toLocaleString() + ')'})); });
			if ( c.value !== '' && !f.values.some(function ( v ) { return v[0] == c.value; }) ) s.appendChild(el('option', {value: c.value, text: c.value}));
			s.value = c.value; s.onchange = function () { c.value = s.value; update(); };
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
		if ( g === root ) head.appendChild(el('span', {'class': 'lxb-title', text: 'Entries'}));
		else {
			var hs = el('select', {'aria-label': 'Has or has not'});
			hs.appendChild(el('option', {value: '0', text: g.link ? (g.back ? 'is ' + g.link + ' of' : g.link) : 'with a'}));
			hs.appendChild(el('option', {value: '1', text: g.link ? (g.back ? 'is not ' + g.link + ' of' : 'not ' + g.link) : 'with no'}));
			// "with no" is "and not": it cannot be one of several alternatives
			if ( parent && parent.join == 'OR' ) { g.neg = false; hs.options[1].disabled = true; }
			hs.value = g.neg ? '1' : '0'; hs.onchange = function () { g.neg = hs.value == '1'; update(); };
			head.appendChild(hs);
			head.appendChild(el('span', {'class': 'lxb-title', text: g.link ? 'an entry' : (KINDNAME[g.kind] || g.kind)}));
		}
		if ( g.folded ) {
			head.appendChild(el('code', {'class': 'lxb-sum', text: groupText(g) || '(no conditions yet)'}));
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
		g.items.forEach(function ( it ) {
			if ( it.type == 'cond' ) {
				var row = el('div', {'class': 'lxb-row'});
				var rr = function () { render(); };
				// a main field has its name as a label; an added condition chooses one
				row.appendChild(it.fixed ? el('span', {'class': 'lxb-label', title: it.field, text: label(it.field)}) : fieldSelect(kind, it, rr));
				if ( it.field ) { row.appendChild(opSelect(kind, it)); row.appendChild(valueInput(kind, it)); }
				row.appendChild(removeBtn(g.items, it));
				body.appendChild(row);
			} else body.appendChild(renderGroup(it, g.items, g));
		});
		// adders: a condition on another field, a part of this unit, a link from it
		var add = el('div', {'class': 'lxb-add'});
		add.appendChild(el('button', {type: 'button', text: '+ another field', onclick: function () { g.items.push({type: 'cond', field: '', op: 'is', value: ''}); render(); }}));
		var k = kindInfo(kind);
		if ( k.parts.length ) {
			var ps = el('select', {'aria-label': 'Add a part'});
			ps.appendChild(el('option', {value: '', text: '+ part…'}));
			k.parts.forEach(function ( p ) { ps.appendChild(el('option', {value: p, text: (KINDNAME[p] || p) + ' (' + (kindInfo(p).units || 0).toLocaleString() + ')'})); });
			ps.onchange = function () { if ( ps.value ) { g.items.push(group(ps.value)); render(); } };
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
	function render () {
		box.innerHTML = '';
		note = el('div', {'class': 'lxb-note'}); note.style.display = 'none';
		box.appendChild(note);
		box.appendChild(renderGroup(root, null, null));
		// count by: any field of any kind, or the resource
		var cs = el('select', {'aria-label': 'Count by'});
		cs.appendChild(el('option', {value: '', text: 'list the entries'}));
		cs.appendChild(el('option', {value: 'resource', text: 'count entries per resource'}));
		var seen = {};
		Object.keys(S.kinds).forEach(function ( kd ) {
			S.kinds[kd].fields.forEach(function ( f ) {
				if ( seen[f.name] || f.source ) return; seen[f.name] = 1;
				cs.appendChild(el('option', {value: f.name, text: 'count entries per ' + label(f.name)}));
			});
		});
		if ( countBy && !seen[countBy] && countBy != 'resource' ) cs.appendChild(el('option', {value: countBy, text: 'count entries per ' + countBy}));
		cs.value = countBy; cs.onchange = function () { countBy = cs.value; update(); };
		box.appendChild(el('div', {'class': 'lxb-row lxb-count'}, [el('span', {text: 'Show: '}), cs]));
		update();
	}
	// the text box: what is typed there is read back into the form while it is open
	ta.addEventListener('input', function () {
		if ( box.hasAttribute('hidden') ) return;
		clearTimeout(timer); timer = setTimeout(readText, 600);
	});
	document.getElementById('lxb-toggle').onclick = function () {
		var open = box.hasAttribute('hidden');
		// with a query in the box: show the form without touching the text, then read the text into it
		if ( open ) { box.removeAttribute('hidden'); if ( ta.value.trim() ) { fromText = true; render(); fromText = false; readText(); } else render(); }
		else box.setAttribute('hidden', '');
		this.classList.toggle('on', open);
	};
})();
