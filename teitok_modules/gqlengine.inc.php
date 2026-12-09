<?php
// gqlengine (PROTOTYPE): a small subset of GQL / Cypher read straight on a lexistore SQLite store.
//
//   MATCH (a)-[:derived-from]->(b) WHERE a.lemma = 'učit' RETURN a.lemma, b.lemma LIMIT 20
//
// A node is an entry, a relationship is a link of the entry or of one of its parts (a component, a sense) to another
// entry; node properties are the entry's own values (lemma, pos, …). Everything is translated into one SELECT over the
// store's tables (unit, val, link), with bound parameters: the query text never reaches SQL. The store is opened
// read-only. What is supported:
//   MATCH   (a), (a:resource), (a {lemma: 'x'}), -[r:type|type]->, <-[:type]-, -->, chains and comma-separated patterns
//   WHERE   AND OR NOT ( ), = <> < <= > >=, CONTAINS, STARTS WITH, ENDS WITH, =~ (whole-value regex), IN [..],
//           IS NULL, IS NOT NULL on a.prop, id(a), type(r)
//   RETURN  [DISTINCT] a, a.prop, id(a), type(r), count(*), count([DISTINCT] x), AS, ORDER BY name [DESC], SKIP, LIMIT
// Not supported (reported, not guessed): variable-length paths (*1..3), undirected edges, OPTIONAL MATCH, WITH, CREATE/SET,
// arithmetic, sum/avg, properties of relationships. A property with several values matches when any value does.

class GqlError extends Exception {}

class Gql {
	private $t = array(), $i = 0, $n = 0;
	public $nodes = array(), $edges = array(), $where = array(), $ret = array(), $order = array();
	public $distinct = false, $skip = 0, $limit = null;
	private $p = array(), $pc = 0;

	// ── tokens ──
	static function tokens ( $s ) {
		$o = array(); $len = strlen($s); $i = 0;
		while ( $i < $len ) {
			$rest = substr($s, $i);
			if ( preg_match('/^\s+/u', $rest, $m) ) { $i += strlen($m[0]); continue; };
			if ( preg_match('/^\/\/[^\n]*/', $rest, $m) ) { $i += strlen($m[0]); continue; };
			if ( preg_match('/^\'((?:[^\'\\\\]|\\\\.)*)\'|^"((?:[^"\\\\]|\\\\.)*)"/su', $rest, $m) ) {
				$v = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
				$o[] = array('s', preg_replace('/\\\\(.)/su', '$1', $v)); $i += strlen($m[0]); continue;
			};
			if ( preg_match('/^\d+(?:\.\d+)?/', $rest, $m) ) { $o[] = array('n', $m[0] + 0); $i += strlen($m[0]); continue; };
			if ( preg_match('/^`([^`]*)`/u', $rest, $m) ) { $o[] = array('i', $m[1], true); $i += strlen($m[0]); continue; };
			// identifiers may hold hyphens (link types such as derived-from): a hyphen followed by a letter continues the name
			if ( preg_match('/^[\p{L}_][\p{L}\p{N}_]*(?:-(?=[\p{L}])[\p{L}\p{N}_]*)*/u', $rest, $m) ) { $o[] = array('i', $m[0], false); $i += strlen($m[0]); continue; };
			if ( preg_match('/^(<-|->|<>|!=|<=|>=|=~|\.\.)/', $rest, $m) ) { $o[] = array('p', $m[0]); $i += 2; continue; };
			if ( strpos('()[]{},:.|*=<>-', $rest[0]) !== false ) { $o[] = array('p', $rest[0]); $i++; continue; };
			throw new GqlError("unexpected character '" . mb_substr($rest, 0, 1) . "'");
		};
		return $o;
	}
	private function peek ( $k = 0 ) { return $this->t[$this->i + $k] ?? null; }
	private function isp ( $v, $k = 0 ) { $t = $this->peek($k); return $t && $t[0] == 'p' && $t[1] === $v; }
	private function isk ( $v, $k = 0 ) { $t = $this->peek($k); return $t && $t[0] == 'i' && empty($t[2]) && strcasecmp($t[1], $v) == 0; }
	private function eatp ( $v ) { if ( $this->isp($v) ) { $this->i++; return true; }; return false; }
	private function eatk ( $v ) { if ( $this->isk($v) ) { $this->i++; return true; }; return false; }
	private function show ( $t ) { return $t ? (string)$t[1] : 'the end of the query'; }
	private function needp ( $v ) { if ( !$this->eatp($v) ) throw new GqlError("expected '$v' but found " . $this->show($this->peek())); }
	private function needk ( $v ) { if ( !$this->eatk($v) ) throw new GqlError("expected $v but found " . $this->show($this->peek())); }
	private function ident ( $what ) {
		$t = $this->peek(); if ( !$t || $t[0] != 'i' ) throw new GqlError("expected $what but found " . $this->show($t));
		$this->i++; return $t[1];
	}

	// ── parsing ──
	static function parse ( $text ) {
		$q = new Gql(); $q->t = self::tokens($text);
		if ( !$q->t ) throw new GqlError('empty query');
		$q->statement();
		return $q;
	}
	private function statement () {
		if ( $this->isk('OPTIONAL') ) throw new GqlError('OPTIONAL MATCH is not supported');
		if ( !$this->isk('MATCH') ) throw new GqlError('a query starts with MATCH');
		while ( $this->eatk('MATCH') ) {
			do { $this->pattern(); } while ( $this->eatp(',') );
			if ( $this->eatk('WHERE') ) $this->where[] = $this->orx();
		};
		foreach ( array('WITH', 'CREATE', 'SET', 'DELETE', 'MERGE', 'UNWIND', 'CALL') as $k ) if ( $this->isk($k) ) throw new GqlError("$k is not supported: queries only read (MATCH … RETURN)");
		$this->needk('RETURN');
		$this->distinct = $this->eatk('DISTINCT');
		do { $this->ret[] = $this->retitem(); } while ( $this->eatp(',') );
		if ( $this->eatk('ORDER') ) {
			$this->needk('BY');
			do {
				$name = $this->retname();
				$desc = $this->eatk('DESC') || $this->eatk('DESCENDING');
				if ( !$desc ) { $this->eatk('ASC') || $this->eatk('ASCENDING'); };
				$this->order[] = array($name, $desc);
			} while ( $this->eatp(',') );
		};
		if ( $this->eatk('SKIP') ) $this->skip = $this->intval();
		if ( $this->eatk('LIMIT') ) $this->limit = $this->intval();
		if ( $this->peek() ) throw new GqlError('unexpected ' . $this->show($this->peek()));
	}
	private function intval () { $t = $this->peek(); if ( !$t || $t[0] != 'n' || $t[1] != floor($t[1]) ) throw new GqlError('expected a whole number'); $this->i++; return (int)$t[1]; }
	private function newvar () { return '_n' . (++$this->n); }
	private function pattern () {
		$left = $this->node();
		while ( $this->isp('-') || $this->isp('<-') ) {
			$in = $this->isp('<-'); $this->i++;
			$id = null; $types = array();
			if ( $this->eatp('[') ) {
				$t = $this->peek(); $nx = $this->peek(1);
				if ( $t && $t[0] == 'i' && !($nx && $nx[0] == 'p' && ($nx[1] == '|')) && !$this->isp(':') ) { $id = $t[1]; $this->i++; };
				if ( $this->eatp(':') ) { do { $this->eatp(':'); $types[] = $this->ident('a link type'); } while ( $this->eatp('|') ); };
				if ( $this->isp('*') ) throw new GqlError('variable-length paths (*1..3) are not supported; write each hop');
				$this->needp(']');
			};
			if ( $in ) { $this->needp('-'); }
			elseif ( $this->eatp('->') ) { }
			else throw new GqlError('undirected relationships are not supported: use -[…]-> or <-[…]-');
			$right = $this->node();
			$this->edges[] = array('id' => $id ?? ('_e' . (count($this->edges) + 1)), 'named' => $id !== null, 'types' => $types, 's' => $in ? $right : $left, 't' => $in ? $left : $right);
			$left = $right;
		};
	}
	private function node () {
		$this->needp('('); $var = null; $label = null; $props = array();
		$t = $this->peek(); if ( $t && $t[0] == 'i' ) { $var = $t[1]; $this->i++; };
		if ( $this->eatp(':') ) $label = $this->ident('a label');
		if ( $this->eatp('{') ) {
			do { $k = $this->ident('a property'); $this->needp(':'); $props[] = array('prop', null, $k, $this->literal()); } while ( $this->eatp(',') );
			$this->needp('}');
		};
		$this->needp(')');
		$var = $var ?? $this->newvar();
		if ( !isset($this->nodes[$var]) ) $this->nodes[$var] = array('label' => null, 'props' => array());
		if ( $label !== null ) $this->nodes[$var]['label'] = $label;
		foreach ( $props as $p ) $this->nodes[$var]['props'][] = $p;
		return $var;
	}
	private function literal () {
		$neg = $this->eatp('-'); $t = $this->peek();
		if ( $t && $t[0] == 's' ) { $this->i++; return array('lit', $t[1], 's'); };
		if ( $t && $t[0] == 'n' ) { $this->i++; return array('lit', $neg ? -$t[1] : $t[1], 'n'); };
		if ( $t && $t[0] == 'i' && empty($t[2]) && in_array(strtolower($t[1]), array('true', 'false'), true) ) { $this->i++; return array('lit', strtolower($t[1]), 'b'); };
		throw new GqlError('expected a value (a string, a number, true or false) but found ' . $this->show($t));
	}
	private function operand () {
		$t = $this->peek();
		if ( $t && $t[0] == 'i' && $this->isp('(', 1) && in_array(strtolower($t[1]), array('id', 'type'), true) ) {
			$this->i += 2; $v = $this->ident('a variable'); $this->needp(')'); return array('fn', strtolower($t[1]), $v);
		};
		if ( $t && $t[0] == 'i' && !in_array(strtolower($t[1]), array('true', 'false'), true) ) {
			$this->i++; $v = $t[1];
			if ( $this->eatp('.') ) return array('prop', $v, mb_strtolower($this->ident('a property'), 'UTF-8'));
			return array('var', $v);
		};
		if ( $this->isp('[') ) {
			$this->i++; $l = array();
			if ( !$this->isp(']') ) { do { $l[] = $this->literal(); } while ( $this->eatp(',') ); };
			$this->needp(']'); return array('list', $l);
		};
		return $this->literal();
	}
	private function orx () { $a = $this->andx(); while ( $this->eatk('OR') ) $a = array('or', $a, $this->andx()); return $a; }
	private function andx () { $a = $this->notx(); while ( $this->eatk('AND') ) $a = array('and', $a, $this->notx()); return $a; }
	private function notx () { if ( $this->eatk('NOT') ) return array('not', $this->notx()); return $this->cmp(); }
	private function cmp () {
		if ( $this->isp('(') ) { $this->i++; $e = $this->orx(); $this->needp(')'); return $e; };
		$l = $this->operand();
		if ( $this->eatk('IS') ) { $not = $this->eatk('NOT'); $this->needk('NULL'); return array('null', $l, $not); };
		if ( $this->eatk('IN') ) return array('cmp', 'in', $l, $this->operand());
		if ( $this->eatk('CONTAINS') ) return array('cmp', 'contains', $l, $this->operand());
		if ( $this->eatk('STARTS') ) { $this->needk('WITH'); return array('cmp', 'starts', $l, $this->operand()); };
		if ( $this->eatk('ENDS') ) { $this->needk('WITH'); return array('cmp', 'ends', $l, $this->operand()); };
		foreach ( array('=~', '<>', '!=', '<=', '>=', '=', '<', '>') as $op ) if ( $this->eatp($op) ) return array('cmp', $op == '!=' ? '<>' : $op, $l, $this->operand());
		throw new GqlError('expected a comparison (=, <>, <, >, CONTAINS, IS NULL …) after ' . $this->describe($l));
	}
	private function describe ( $o ) { return $o[0] == 'prop' ? "$o[1].$o[2]" : ($o[0] == 'var' ? $o[1] : $o[0]); }
	private function retitem () {
		if ( $this->isk('count') && $this->isp('(', 1) ) {
			$this->i += 2; $dist = $this->eatk('DISTINCT');
			if ( $this->eatp('*') ) { $arg = null; } else $arg = $this->operand();
			$this->needp(')');
			$e = array('count', $dist, $arg); $name = 'count(' . ($dist ? 'DISTINCT ' : '') . ($arg ? $this->describe($arg) : '*') . ')';
		} else { $e = $this->operand(); $name = $e[0] == 'fn' ? "$e[1]($e[2])" : ($e[0] == 'lit' ? (string)$e[1] : $this->describe($e)); };
		if ( $this->eatk('AS') ) $name = $this->ident('a name');
		return array($e, $name);
	}
	private function retname () {
		$t = $this->peek(); if ( !$t || $t[0] != 'i' ) throw new GqlError('ORDER BY names a returned column: ' . $this->show($t));
		$it = $this->retitem();
		return $it[1];
	}

	// ── SQL ──
	private function bind ( $v ) { $k = ':p' . (++$this->pc); $this->p[$k] = $v; return $k; }
	private function nodevar ( $v ) { if ( !isset($this->nodes[$v]) ) throw new GqlError("unknown variable '$v'" . (isset($this->edgebyid[$v]) ? ' (a relationship, not an entry)' : '')); return 'n_' . $this->alias($v); }
	private function alias ( $v ) { return preg_replace('/[^A-Za-z0-9_]/', '_', $v) . '_' . substr(md5($v), 0, 4); }
	private function propsql ( $v, $field ) {
		return "(SELECT group_concat(value, ', ') FROM val WHERE uid = " . $this->nodevar($v) . ".uid AND eid = " . $this->nodevar($v) . ".uid AND field = " . $this->bind($field) . ")";
	}
	private function special ( $field ) { return false; }
	// the literal's casefolded form speeds up an equality through the index on val.norm; skipped where full case folding
	// differs from lowercasing (ß, final sigma, ligatures …), so a hint never hides a match
	private function hint ( $s ) {
		if ( preg_match('/[ßẞςſİıŉǰΐΰևẖẗẘẙẚ\x{FB00}-\x{FB06}\x{1F80}-\x{1FFF}]/u', $s) ) return null;
		return mb_strtolower($s, 'UTF-8');
	}
	// one comparison: the property operands become EXISTS over val (some value matches), the rest is plain SQL
	private function cmpsql ( $op, $l, $r ) {
		$from = array(); $cond = array(); $vals = array();
		$numeric = in_array($op, array('=', '<>', '<', '<=', '>', '>='), true) && ( ($l[0] == 'lit' && $l[2] == 'n') || ($r[0] == 'lit' && $r[2] == 'n') );
		$ops = array('l' => $l, 'r' => $r); $sql = array(); $k = 0;
		foreach ( $ops as $side => $o ) {
			if ( $o[0] == 'prop' ) {
				$a = 'x' . (++$k) . '_' . $this->pc; $nv = $this->nodevar($o[1]);
				$from[] = "val $a"; $cond[] = "$a.uid = $nv.uid AND $a.eid = $nv.uid AND $a.field = " . $this->bind($o[2]);
				$sql[$side] = $numeric ? "CAST($a.value AS REAL)" : "$a.value";
				if ( $op == '=' && $o[0] == 'prop' ) $vals[$side] = $a;
			} elseif ( $o[0] == 'fn' ) {
				if ( $o[1] == 'id' ) { $sql[$side] = $this->nodevar($o[2]) . ".lid"; }
				else { $e = $this->edgevar($o[2]); $sql[$side] = "$e.type"; };
			} elseif ( $o[0] == 'lit' ) {
				$sql[$side] = $o[2] == 'n' ? "CAST(" . $this->bind($o[1]) . " AS REAL)" : $this->bind($o[1]);
			} elseif ( $o[0] == 'list' ) {
				$sql[$side] = '(' . implode(', ', array_map(function ( $x ) { return $this->bind($x[1]); }, $o[1])) . ')';
			} else throw new GqlError("a comparison needs a property, id(), type() or a value, not '" . $this->describe($o) . "'");
		};
		$x = $sql['l']; $y = $sql['r'];
		switch ( $op ) {
			case 'contains': $c = "instr($x, $y) > 0"; break;
			case 'starts': $c = "substr($x, 1, length($y)) = $y"; break;
			case 'ends': $c = "(length($x) >= length($y) AND substr($x, -length($y)) = $y)"; break;
			case '=~': $c = "$x REGEXP $y"; break;
			case 'in': if ( $r[0] != 'list' ) throw new GqlError('IN needs a list: IN [\'a\', \'b\']'); $c = "$x IN $y"; break;
			default: $c = "$x $op $y";
		};
		if ( $op == '=' && $l[0] == 'lit' && $l[2] == 'b' ) $c = "lower($y) = $x";
		if ( $op == '=' && $r[0] == 'lit' && $r[2] == 'b' ) $c = "lower($x) = $y";
		// the indexed shortcut: an equality against a string
		if ( $op == '=' ) foreach ( array(array('l', 'r'), array('r', 'l')) as $pr ) {
			if ( isset($vals[$pr[0]]) && $ops[$pr[1]][0] == 'lit' && $ops[$pr[1]][2] == 's' && ($h = $this->hint($ops[$pr[1]][1])) !== null ) $c .= " AND " . $vals[$pr[0]] . ".norm = " . $this->bind($h);
		};
		$c = $from ? "EXISTS (SELECT 1 FROM " . implode(', ', $from) . " WHERE " . implode(' AND ', $cond) . " AND $c)" : $c;
		return $c;
	}
	private $edgebyid = array();
	private function edgevar ( $v ) { if ( !isset($this->edgebyid[$v]) ) throw new GqlError("unknown relationship variable '$v'" . (isset($this->nodes[$v]) ? ' (an entry, not a relationship)' : '')); return 'l_' . $this->alias($v); }
	private function exprsql ( $e ) {
		switch ( $e[0] ) {
			case 'or': return '(' . $this->exprsql($e[1]) . ' OR ' . $this->exprsql($e[2]) . ')';
			case 'and': return '(' . $this->exprsql($e[1]) . ' AND ' . $this->exprsql($e[2]) . ')';
			case 'not': return 'NOT (' . $this->exprsql($e[1]) . ')';
			case 'null':
				if ( $e[1][0] != 'prop' ) throw new GqlError('IS NULL is for a property: a.pos IS NULL');
				$nv = $this->nodevar($e[1][1]);
				return ($e[2] ? '' : 'NOT ') . "EXISTS (SELECT 1 FROM val WHERE uid = $nv.uid AND eid = $nv.uid AND field = " . $this->bind($e[1][2]) . ")";
			case 'cmp': return $this->cmpsql($e[1], $e[2], $e[3]);
		};
		throw new GqlError('cannot read this condition');
	}
	private function conjuncts ( $e ) { return $e[0] == 'and' ? array_merge($this->conjuncts($e[1]), $this->conjuncts($e[2])) : array($e); }
	// a condition of the WHERE (or a property map): an equality of a property with a string becomes a join on val, which
	// the planner can start from (an entry by its lemma); every other condition is a test on the rows found
	private function condition ( $e, &$from, &$where ) {
		if ( $e[0] == 'cmp' && $e[1] == '=' ) {
			foreach ( array(array(2, 3), array(3, 2)) as $pr ) {
				$a = $e[$pr[0]]; $b = $e[$pr[1]];
				if ( $a[0] == 'prop' && $b[0] == 'lit' && $b[2] == 's' && ($h = $this->hint($b[1])) !== null ) {
					$nv = $this->nodevar($a[1]); $x = 'sd' . (++$this->pc) . '_' . $this->alias($a[1]);
					$from[] = "val $x";
					$where[] = "$x.uid = $nv.uid AND $x.eid = $nv.uid AND $x.field = " . $this->bind($a[2]) . " AND $x.norm = " . $this->bind($h) . " AND $x.value = " . $this->bind($b[1]);
					return;
				};
			};
		};
		$where[] = $this->exprsql($e);
	}
	// a returned item: its SQL columns [expr, …] and how to show them
	private function retsql ( $e ) {
		switch ( $e[0] ) {
			case 'var':
				if ( isset($this->nodes[$e[1]]) ) { $nv = $this->nodevar($e[1]); return array('kind' => 'node', 'cols' => array("$nv.uid", $this->propsql($e[1], 'lemma')), 'group' => array("$nv.uid")); };
				if ( isset($this->edgebyid[$e[1]]) ) { $ev = $this->edgevar($e[1]); return array('kind' => 'edge', 'cols' => array("$ev.type"), 'group' => array("$ev.type")); };
				throw new GqlError("unknown variable '$e[1]'");
			case 'prop': $s = $this->propsql($e[1], $e[2]); return array('kind' => 'value', 'cols' => array($s), 'group' => array($s));
			case 'fn':
				if ( $e[1] == 'id' ) { $s = $this->nodevar($e[2]) . '.lid'; } else { $s = $this->edgevar($e[2]) . '.type'; };
				return array('kind' => 'value', 'cols' => array($s), 'group' => array($s));
			case 'lit': $s = $e[2] == 'n' ? "CAST(" . $this->bind($e[1]) . " AS REAL)" : $this->bind($e[1]); return array('kind' => 'value', 'cols' => array($s), 'group' => array());
			case 'count':
				if ( $e[2] === null ) return array('kind' => 'count', 'cols' => array('count(*)'), 'group' => null);
				$a = $e[2];    // the thing counted: an entry by its key, a relationship by its type, else the value
				if ( $a[0] == 'var' && isset($this->nodes[$a[1]]) ) $x = $this->nodevar($a[1]) . '.uid';
				elseif ( $a[0] == 'var' && isset($this->edgebyid[$a[1]]) ) $x = $this->edgevar($a[1]) . '.rowid';
				else { $r = $this->retsql($a); $x = $r['cols'][0]; };
				return array('kind' => 'count', 'cols' => array('count(' . ($e[1] ? 'DISTINCT ' : '') . $x . ')'), 'group' => null);
		};
		throw new GqlError('cannot return this');
	}
	// the query as SQL: array(sql, params, columns); columns = [name, kind, index of the first SQL column]
	function sql ( $maxrows ) {
		$this->p = array(); $this->pc = 0; $this->edgebyid = array();
		foreach ( $this->edges as $e ) { if ( $e['named'] ) { if ( isset($this->edgebyid[$e['id']]) || isset($this->nodes[$e['id']]) ) throw new GqlError("the name '$e[id]' is used twice"); }; $this->edgebyid[$e['id']] = true; };
		$from = array(); $where = array();
		foreach ( $this->nodes as $v => $n ) {
			$a = $this->nodevar($v); $from[] = "unit $a"; $where[] = "$a.kind = 'entry'";
			if ( $n['label'] !== null ) $where[] = "$a.rid IN (SELECT rid FROM resource WHERE name = " . $this->bind($n['label']) . ")";
			foreach ( $n['props'] as $pr ) $this->condition(array('cmp', '=', array('prop', $v, mb_strtolower($pr[2], 'UTF-8')), $pr[3]), $from, $where);
		};
		foreach ( $this->edges as $e ) {
			$l = 'l_' . $this->alias($e['id']); $s = $this->nodevar($e['s']); $t = $this->nodevar($e['t']);
			$from[] = "link $l";
			// the link is on the source entry or on one of its parts; its target is the entry or one of its parts
			// (equalities through the parts' entry ids when the walk goes forwards, ranges on the link indexes when it goes backwards)
			$su = 'su_' . $this->alias($e['id']); $tu = 'tu_' . $this->alias($e['id']);
			$from[] = "unit $su"; $from[] = "unit $tu";
			$where[] = "$su.uid = $l.uid"; $where[] = "$s.uid = $su.eid"; $where[] = "$tu.uid = $l.target"; $where[] = "$t.uid = $tu.eid";
			$where[] = "$l.uid BETWEEN $s.uid AND $s.last"; $where[] = "$l.target BETWEEN $t.uid AND $t.last";
			if ( $e['types'] ) $where[] = "$l.type IN (" . implode(', ', array_map(function ( $x ) { return $this->bind($x); }, $e['types'])) . ")";
		};
		// patterns that do not connect would multiply their results
		$seen = array(); $todo = array(array_key_first($this->nodes));
		while ( $todo ) { $v = array_pop($todo); if ( isset($seen[$v]) ) continue; $seen[$v] = 1; foreach ( $this->edges as $e ) { if ( $e['s'] == $v ) $todo[] = $e['t']; if ( $e['t'] == $v ) $todo[] = $e['s']; }; };
		if ( count($seen) < count($this->nodes) ) throw new GqlError('the patterns are not connected (they share no variable): that would pair every entry with every entry');
		foreach ( $this->where as $w ) foreach ( $this->conjuncts($w) as $c ) $this->condition($c, $from, $where);
		$cols = array(); $meta = array(); $group = array(); $agg = false;
		foreach ( $this->ret as $r ) {
			$x = $this->retsql($r[0]); $meta[] = array('name' => $r[1], 'kind' => $x['kind'], 'at' => count($cols));
			foreach ( $x['cols'] as $c ) $cols[] = $c;
			if ( $x['group'] === null ) $agg = true; else foreach ( $x['group'] as $g ) $group[] = $g;
		};
		$sel = array(); foreach ( $cols as $k => $c ) $sel[] = "$c AS c$k";
		$sql = "SELECT " . ($this->distinct ? "DISTINCT " : "") . implode(', ', $sel) . " FROM " . implode(', ', $from) . " WHERE " . implode(' AND ', $where ?: array('1'));
		if ( $agg && $group ) $sql .= " GROUP BY " . implode(', ', $group);
		if ( $this->order ) {
			$ord = array();
			foreach ( $this->order as $o ) {
				$m = null; foreach ( $meta as $mm ) if ( strcasecmp($mm['name'], $o[0]) == 0 ) { $m = $mm; break; };
				if ( !$m ) throw new GqlError("ORDER BY '$o[0]': name a column that RETURN has (or give it a name with AS)");
				$ord[] = 'c' . ($m['kind'] == 'node' ? $m['at'] + 1 : $m['at']) . ($o[1] ? ' DESC' : '');
			};
			$sql .= " ORDER BY " . implode(', ', $ord);
		};
		$lim = min($this->limit ?? 100, $maxrows);
		$sql .= " LIMIT " . ($lim + 1) . ($this->skip ? " OFFSET " . $this->skip : "");   // one more row than shown: tells whether there is more
		return array($sql, $this->p, $meta, $lim);
	}
}

// open a store read-only: array(db, kind) with kind 'pdo' or 'sqlite3' (the PHP of some servers has only the second)
function gql_open ( $path ) {
	$re = function ( $pat, $val ) {
		return @preg_match('/^(?:' . str_replace('/', '\\/', (string)$pat) . ')$/u', (string)$val) === 1 ? 1 : 0;
	};
	if ( in_array('sqlite', class_exists('PDO') ? PDO::getAvailableDrivers() : array(), true) ) {
		$db = method_exists('PDO', 'connect') ? PDO::connect('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION))
			: new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
		$db->exec('PRAGMA query_only = 1');
		if ( method_exists($db, 'createFunction') ) $db->createFunction('regexp', $re, 2); else $db->sqliteCreateFunction('regexp', $re, 2);
		return array($db, 'pdo');
	};
	if ( class_exists('SQLite3') ) { $db = new SQLite3($path, SQLITE3_OPEN_READONLY); $db->createFunction('regexp', $re, 2); return array($db, 'sqlite3'); };
	throw new GqlError("this server's PHP has no SQLite support (neither pdo_sqlite nor sqlite3); on Debian/Ubuntu: apt install php-sqlite3, then restart the web server");
}
function gql_fetch ( $dbk, $sql, $params = array() ) {
	list($db, $kind) = $dbk;
	if ( $kind == 'pdo' ) { $st = $db->prepare($sql); foreach ( $params as $k => $v ) $st->bindValue($k, $v); $st->execute(); return $st->fetchAll(PDO::FETCH_NUM); };
	$st = $db->prepare($sql); foreach ( $params as $k => $v ) $st->bindValue($k, $v);
	$res = $st->execute(); $rows = array(); while ( $r = $res->fetchArray(SQLITE3_NUM) ) $rows[] = $r;
	return $rows;
}
// the link types of a store with their numbers, most frequent first: one pass over the link index (not a query through the engine)
function gql_linktypes ( $path ) {
	try { $rows = gql_fetch(gql_open($path), "SELECT type, count(*) AS n FROM link GROUP BY type ORDER BY n DESC"); } catch ( Throwable $e ) { return array(); }
	return array_map(function ( $r ) { return array($r[0], (int)$r[1]); }, $rows);
}

// run a GQL query on a store file: array(columns, rows, more, sql, seconds) or array(error)
function gql_run ( $path, $text, $maxrows = 1000 ) {
	try {
		$q = Gql::parse($text);
		list($sql, $params, $meta, $lim) = $q->sql($maxrows);
		$dbk = gql_open($path);
		@set_time_limit(20);
		$t0 = microtime(true);
		$rows = gql_fetch($dbk, $sql, $params);
		$more = count($rows) > $lim; if ( $more ) array_pop($rows);
		return array('meta' => $meta, 'rows' => $rows, 'more' => $more, 'limit' => $lim, 'sql' => $sql, 'params' => $params, 'seconds' => microtime(true) - $t0);
	} catch ( GqlError $e ) { return array('error' => $e->getMessage());
	} catch ( Throwable $e ) { return array('error' => 'the store could not answer: ' . $e->getMessage()); }
}
