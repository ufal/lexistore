// lexsearch query builder (DRAFT): builds a query from what the lexicon contains.
// Input: LXB_SCHEMA (lexq.py --schema: per unit kind its fields, with the values of closed fields,
// texts, parts and links). Output: the query, written into the search box on every change.
(function () {
	var S = window.LXB_SCHEMA, box = document.getElementById('lxb'), ta = document.querySelector('#lx-form textarea');
	if ( !S || !box || !ta ) return;

	var KINDNAME = {entry: 'entry', sense: 'sense', form: 'form', component: 'morph', example: 'example',
		translation: 'translation', etymology: 'etymology', slot: 'slot'};
	var PARTWORD = {component: 'morph'};    // the name used in the query
	// text types as query fields, per unit kind (examples and translations are searched by their part name)
	function textField ( kind, t ) {
		if ( t == 'text' && kind == 'example' ) return 'citation';
		if ( t == 'text' && kind == 'translation' ) return 'translation';
		return t;
	}
	var OPS = {
		is: {label: 'is', closed: true}, not: {label: 'is not', closed: true},
		word: {label: 'contains the word'}, starts: {label: 'starts with'}, ends: {label: 'ends with'},
		re: {label: 'matches the pattern'}
	};
	var TEXTOPS = ['word', 're'];

	// ── model ──
	function group ( kind ) { return {type: 'group', kind: kind, join: 'AND', neg: false, items: []}; }
	var root = group('entry'), countBy = '';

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
				t = inner ? name + '[ ' + inner + ' ]' : '';    // an empty bracket says nothing yet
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
		var q = groupText(root);
		if ( q && countBy ) q += ' ; count by ' + countBy;
		ta.value = q;
	}

	// ── rendering ──
	function el ( tag, attrs, kids ) {
		var e = document.createElement(tag);
		for ( var k in (attrs || {}) ) { if ( k == 'text' ) e.textContent = attrs[k]; else if ( k.slice(0, 2) == 'on' ) e[k] = attrs[k]; else e.setAttribute(k, attrs[k]); }
		(kids || []).forEach(function ( c ) { if ( c ) e.appendChild(c); });
		return e;
	}
	function kindInfo ( kind ) { return S.kinds[kind] || {fields: [], texts: [], parts: [], links: []}; }
	function fieldInfo ( kind, name ) {
		var k = kindInfo(kind), f = null;
		k.fields.forEach(function ( x ) { if ( x.name == name ) f = x; });
		if ( f ) return f;
		k.texts.forEach(function ( t ) { if ( textField(kind, t) == name ) f = {name: name, text: true}; });
		return f || {name: name};
	}
	function fieldSelect ( kind, c, rerender ) {
		var s = el('select', {'aria-label': 'Field'});
		s.appendChild(el('option', {value: '', text: 'choose a field…'}));
		var k = kindInfo(kind), plain = el('optgroup', {label: 'values'}), src = el('optgroup', {label: 'source values'}), tx = el('optgroup', {label: 'texts'});
		k.fields.forEach(function ( f ) {
			var label = f.name + (f.closed ? ' (' + f.values.length + ' values)' : '');
			(f.source ? src : plain).appendChild(el('option', {value: f.name, text: label}));
		});
		k.texts.forEach(function ( t ) { tx.appendChild(el('option', {value: textField(kind, t), text: textField(kind, t)})); });
		[plain, tx, src].forEach(function ( g ) { if ( g.children.length ) s.appendChild(g); });
		s.value = c.field || '';
		s.onchange = function () {
			c.field = s.value; c.value = '';
			var f = fieldInfo(kind, c.field);
			c.op = f.text ? 'word' : 'is';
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
	function valueInput ( kind, c ) {
		var f = fieldInfo(kind, c.field);
		if ( f.closed && (c.op == 'is' || c.op == 'not') ) {
			var s = el('select', {'aria-label': 'Value'});
			s.appendChild(el('option', {value: '', text: 'choose…'}));
			f.values.forEach(function ( v ) { s.appendChild(el('option', {value: v[0], text: v[0] + '  (' + v[1].toLocaleString() + ')'})); });
			s.value = c.value; s.onchange = function () { c.value = s.value; update(); };
			return s;
		}
		var i = el('input', {type: 'text', 'aria-label': 'Value', placeholder: c.op == 're' ? 'pattern' : 'value', value: c.value});
		i.oninput = function () { c.value = i.value; update(); };
		return i;
	}
	function removeBtn ( list, it ) {
		return el('button', {type: 'button', 'class': 'lxb-x', title: 'Remove', 'aria-label': 'Remove', text: '×', onclick: function () { list.splice(list.indexOf(it), 1); render(); }});
	}
	function renderGroup ( g, parentList, parent ) {
		var kind = g.link ? 'entry' : g.kind;
		var head = el('div', {'class': 'lxb-head'});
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
				row.appendChild(fieldSelect(kind, it, rr));
				if ( it.field ) { row.appendChild(opSelect(kind, it)); row.appendChild(valueInput(kind, it)); }
				row.appendChild(removeBtn(g.items, it));
				body.appendChild(row);
			} else body.appendChild(renderGroup(it, g.items, g));
		});
		// adders: a condition, a part of this unit, a link from it
		var add = el('div', {'class': 'lxb-add'});
		add.appendChild(el('button', {type: 'button', text: '+ condition', onclick: function () { g.items.push({type: 'cond', field: '', op: 'is', value: ''}); render(); }}));
		var k = kindInfo(kind);
		if ( k.parts.length ) {
			var ps = el('select', {'aria-label': 'Add a part'});
			ps.appendChild(el('option', {value: '', text: '+ part…'}));
			k.parts.forEach(function ( p ) { ps.appendChild(el('option', {value: p, text: (KINDNAME[p] || p) + ' (' + (kindInfo(p).units || 0).toLocaleString() + ')'})); });
			ps.onchange = function () { if ( ps.value ) { var ng = group(ps.value); g.items.push(ng); render(); } };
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
				var ng = group('entry'); ng.back = ls.value[0] == '^'; ng.link = ls.value.replace(/^\^/, '');
				g.items.push(ng); render();
			};
			add.appendChild(ls);
		}
		body.appendChild(add);
		return el('div', {'class': 'lxb-group' + (g === root ? ' root' : '')}, [head, body]);
	}
	function render () {
		box.innerHTML = '';
		box.appendChild(renderGroup(root, null, null));
		// count by: any field of any kind, or the resource
		var cs = el('select', {'aria-label': 'Count by'});
		cs.appendChild(el('option', {value: '', text: 'list the entries'}));
		cs.appendChild(el('option', {value: 'resource', text: 'count entries per resource'}));
		var seen = {};
		Object.keys(S.kinds).forEach(function ( kd ) {
			S.kinds[kd].fields.forEach(function ( f ) {
				if ( seen[f.name] || f.source ) return; seen[f.name] = 1;
				cs.appendChild(el('option', {value: f.name, text: 'count entries per ' + f.name}));
			});
		});
		cs.value = countBy; cs.onchange = function () { countBy = cs.value; update(); };
		box.appendChild(el('div', {'class': 'lxb-row lxb-count'}, [el('span', {text: 'Show: '}), cs]));
		update();
	}
	root.items.push({type: 'cond', field: '', op: 'is', value: ''});
	document.getElementById('lxb-toggle').onclick = function () {
		var open = box.hasAttribute('hidden');
		if ( open ) { box.removeAttribute('hidden'); render(); } else box.setAttribute('hidden', '');
		this.classList.toggle('on', open);
	};
})();
