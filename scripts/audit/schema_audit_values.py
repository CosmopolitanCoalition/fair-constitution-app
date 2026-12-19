#!/usr/bin/env python3
"""
The second set of classes of the schema audit (lane R2). Used by schema_audit.py.

  D2   an explicit null written to a NOT NULL column, on insert and on update. The first set (D)
       only saw a column that was LEFT OUT; `'column' => $x !== null ? null : now()` was not seen
       (candidacies.residency_attested_at, 2026-12-19).
  FK   a value written to a foreign key column that cannot be a row of the referenced table by
       design: a constant, or the id of a row of another table.
  LEN  a text written to a varchar(n) column that can be longer than n: a constant, or a free
       text whose validation rule allows more than n characters, or has no limit.
  RNG  a number constant written to a column whose CHECK holds a range (>= 0, BETWEEN, <= 90).

Every finding names the writing line and the rule. A finding is `certain` when the value is in
the written expression itself, and `possible` when it comes through a parameter, a `?->` chain or
a rule that was not found. A verdict in reviewed.json is written after the path was READ.
"""
from __future__ import annotations

import re

import schema_rules as sr

CASTS = r'\((?:string|int|integer|bool|boolean|array|float|double)\)\s*'
# A validation word that bounds the length of the input by itself.
BOUNDED = ('in', 'uuid', 'ulid', 'date', 'date_format', 'boolean', 'bool', 'integer', 'int', 'numeric', 'exists', 'digits',
           'digits_between', 'timezone', 'ip', 'ipv4', 'ipv6', 'mac_address', 'size', 'array', 'accepted', 'declined', 'enum',
           'regex', 'alpha_num:ascii', 'file', 'image', 'decimal', 'hex_color', 'json', 'current_password', 'same', 'confirmed_only')
RULE_WORDS = ('required', 'nullable', 'string', 'sometimes', 'present', 'filled', 'email', 'url', 'max', 'min', 'alpha', 'alpha_dash',
              'alpha_num', 'confirmed', 'unique', 'not_in', 'starts_with', 'ends_with', 'lowercase', 'uppercase', 'active_url', 'prohibited',
              'required_if', 'required_with', 'required_without', 'required_unless', 'exclude_if', 'bail', 'not_regex') + BOUNDED


def strip_parens(e: str) -> str:
    e = e.strip()
    while e.startswith('(') and sr.balanced(e, 0) == len(e) - 1:
        e = e[1:-1].strip()
    return e


def parse_bounds(expr: str | None, columns) -> dict:
    """
    The number ranges of a CHECK, per column: {column: [(op, number)]}. Read: an AND of tests, each
    `col >= n`, `col > n`, `col <= n`, `col < n`, `col = n`, `col BETWEEN a AND b`, with or without
    `col IS NULL OR` in front. A test of another shape in the AND is left alone (the AND still holds
    the range). A rule with another OR is not read.
    """
    if expr is None or sr.UNKNOWN in expr:
        return {}
    e = sr.strip_casts(expr)
    e = re.sub(r"'(?:[^']|'')*'", "''", e)
    e = re.sub(r'\(\s*(-?\d+(?:\.\d+)?)\s*\)', r'\1', e)
    e = re.sub(r'\s+', ' ', e).strip()
    e = strip_parens(e)
    m = re.match(r'\(?\s*"?(\w+)"?\s+IS NULL\s*\)?\s+OR\s+(.*)$', e, flags=re.I)
    null_col = None
    if m:
        null_col, e = m.group(1), strip_parens(m.group(2))
    e = re.sub(r'\b"?(\w+)"? BETWEEN (-?\d+(?:\.\d+)?) AND (-?\d+(?:\.\d+)?)', r'\1 >= \2 AND \1 <= \3', e, flags=re.I)
    if re.search(r'\bOR\b', e, flags=re.I):
        return {}
    out = {}
    for part in re.split(r'\bAND\b', e, flags=re.I):
        p = strip_parens(part.replace('"', ''))
        m = re.fullmatch(r'\(?\s*(\w+)\s*\)?\s*(>=|<=|>|<|=)\s*(-?\d+(?:\.\d+)?)', p)
        if m and m.group(1) in columns:
            out.setdefault(m.group(1), []).append((m.group(2), float(m.group(3))))
    if null_col is not None:
        out = {c: v for c, v in out.items() if c == null_col}
    return out


def breaks(op: str, bound: float, value: float) -> bool:
    return not {'>=': value >= bound, '>': value > bound, '<=': value <= bound, '<': value < bound, '=': value == bound}[op]


class Values:
    def __init__(self, auditor, mask_strings, match_fwd, split_args):
        self.au = auditor
        self.mask = mask_strings
        self.au_match_fwd = match_fwd
        self.split = split_args
        self.code = auditor.code
        self.schema = auditor.schema
        self._auto = {}
        self._http_rules = {}
        self.read = {'D2': 0, 'FK': 0, 'FK_not_read': 0, 'LEN': 0, 'LEN_free_text': 0, 'LEN_no_rule': 0, 'RNG': 0, 'RNG_not_read': 0}

    # ---------------------------------------------------------------- shared
    def auto_columns(self, t: str) -> set:
        """Columns a model fills by itself (a boot hook, a trait, $attributes): a null given there is replaced."""
        if t in self._auto:
            return self._auto[t]
        auto = set()
        for mf in self.au.table_models.get(t, []):
            for fn in mf.functions:
                if fn['name'] in ('boot', 'booted') or fn['name'].startswith('boot'):
                    body = mf.src[fn['body'][0]:fn['body'][1]]
                    auto |= set(re.findall(r'->([a-z_0-9]+)\s*(?:\?\?)?=(?!=)', body)) | set(re.findall(r"'([a-z_0-9]+)'", body))
            for tr in mf.traits:
                tf = self.code.resolve_class(mf, tr)
                if tf:
                    auto |= set(re.findall(r'->([a-z_0-9]+)\s*(?:\?\?)?=(?!=)', tf.src)) | set(re.findall(r"'([a-z_0-9]+)'", tf.src))
            # a mutator: setXAttribute, or an Attribute with a set:
            for fn in mf.functions:
                m = re.fullmatch(r'set([A-Z]\w*)Attribute', fn['name'])
                if m:
                    auto.add(re.sub(r'(?<!^)(?=[A-Z])', '_', m.group(1)).lower())
        self._auto[t] = auto
        return auto

    def at(self, w) -> str:
        return '%s:%d' % (w['file'].rel, w['file'].line(w['pos']))

    def line_of(self, f, pos) -> str:
        return '%s:%d' % (f.rel, f.line(pos))

    def arms(self, e: str, mask: str):
        """The parts of an expression that give its value: the arms of a match, a ternary or ??. None when it is none of these."""
        mm = re.match(r'match\s*\(', mask)
        if mm:
            pc = self.au_match_fwd(mask, mm.end() - 1)
            bo = mask.find('{', pc)
            bc = self.au_match_fwd(mask, bo) if bo > 0 else -1
            if bc == len(e) - 1:
                out = []
                for (a, b) in self.split(e, mask, bo + 1, bc):
                    arrow = self.au.top_find(mask, '=>', a, b)
                    if arrow >= 0:
                        out.append(e[arrow + 2:b])
                return out
        q = self.au.top_ternary(mask)
        if q is not None:
            qi, ci = q
            # `a ?: b` gives a only when a is true, so not null: the right part alone can be null.
            return [e[qi + 1:ci], e[ci + 1:]] if e[qi + 1:ci].strip() else [e[ci + 1:]]
        c = self.au.top_find(mask, '??', 0, len(mask))
        if c >= 0:
            return [e[:c], e[c + 2:]]
        return None

    def assignments(self, f, fn, var, pos=None):
        """
        The right sides of the `$var = ...` of the function that can reach the place `pos`: [(start, end)].
        With a place: only the ones before it; and when the last one before it is in a block that
        holds the place (`$id = null; if (...) { $id = uuid(); insert(['id' => $id]); }`), that one alone.
        """
        bo, bc = fn['body']
        out = []
        for m in re.finditer(r'\$' + re.escape(var) + r'\s*=(?![=>])\s*', f.mask[bo:bc]):
            start = bo + m.end()
            out.append((start, self.au.statement_end(f.mask, start, bc)))
        if pos is None:
            return out
        before = [x for x in out if x[1] <= pos]
        if before:
            depth = 0
            for ch in f.mask[before[-1][1]:pos]:
                if ch == '{':
                    depth += 1
                elif ch == '}':
                    depth -= 1
                    if depth < 0:
                        return before
            return before[-1:]
        return before or out

    # ---------------------------------------------------------------- D2: an explicit null
    def tested_for_null(self, f, fn, var) -> bool:
        """True when the function tests the variable in a way that can keep a null from the write."""
        v = r'\$' + re.escape(var) + r'\b'
        scope = f.mask[fn['sig'][1]:fn['body'][1]]
        return re.search(v + r'\s*(?:===|!==|==|!=)\s*null|null\s*(?:===|!==|==|!=)\s*' + v + r'|!\s*' + v + r'(?!\s*(?:->|\[))'
                         r'|\b(?:is_\w+|empty|blank|filled|isset|throw_if|throw_unless|abort_if|abort_unless|isUuid|require|assert\w*)\s*\(\s*!?\s*' + v
                         + r'|' + v + r'\s*\?\?=|' + v + r'\s+instanceof\b|\bif\s*\(\s*' + v + r'\s*\)|' + v + r'\s*(?:&&|\|\||\?(?![?-]))'
                         + r'|(?:&&|\|\|)\s*' + v + r'\s*[)&|]', scope) is not None

    def nullness(self, f, fn, expr: str, depth: int = 0, pos=None):
        """(level, how) when the expression can give null, else None. level: certain, possible."""
        if depth > 5:
            return None
        e = strip_parens(expr)
        if not e or re.match(CASTS, e):
            return None   # a cast to a plain type never gives null
        if e.lower() == 'null':
            return 'certain', 'the value null'
        mask = self.mask(e)
        arms = self.arms(e, mask)
        if arms is not None:
            if self.au.top_ternary(mask) is None and not re.match(r'match\s*\(', mask):
                arms = arms[-1:]   # a ?? b is null only when b is
            best = None
            for part in arms:
                got = self.nullness(f, fn, part, depth + 1, pos)
                if got and (best is None or (got[0] == 'certain' and best[0] != 'certain')):
                    best = got
            return (best[0], 'an arm of the expression gives ' + best[1] if depth == 0 and not best[1].startswith('an arm') else best[1]) if best else None
        m = re.fullmatch(r'\$(\w+)', e)
        if m and fn is not None and m.group(1) != 'this':
            var = m.group(1)
            if self.tested_for_null(f, fn, var):
                return None
            best = None
            for (a, b) in self.assignments(f, fn, var, pos):
                got = self.nullness(f, fn, f.src[a:b], depth + 1, a)
                if got and (best is None or (got[0] == 'certain' and best[0] != 'certain')):
                    best = (got[0], '$%s is set at line %d: %s' % (var, f.line(a), got[1]))
            if best:
                return best
            if not self.assignments(f, fn, var):
                sig = f.mask[fn['sig'][0]:fn['sig'][1]]
                pm = re.search(r'(\??[\w\\|]+)?\s*\$' + re.escape(var) + r'\b(\s*=\s*null\b)?', sig)
                if pm and ((pm.group(1) or '').startswith('?') or 'null' in (pm.group(1) or '').lower().split('|') or pm.group(2)):
                    return 'possible', 'the parameter $%s of %s() can be null' % (var, fn['name'])
            return None
        if self.au.top_find(mask, '?->', 0, len(mask)) >= 0 and re.fullmatch(r'\$\w+(?:\??->\w+(?:\([^()]*\))?)+', mask):
            return 'possible', 'a ?-> chain gives null when its start is null'
        return None

    def explicit_nulls(self):
        out = []
        for w in self.au.writes:
            t = w['table']
            if t is None or w['method'] == '$attributes':
                continue
            cols = self.schema.tables[t]['columns']
            for col, (f, fn, a, b) in w['entries'].items():
                if col not in cols or not cols[col]['notnull']:
                    continue
                self.read['D2'] += 1
                if col in self.auto_columns(t):
                    continue
                got = self.nullness(f, fn, f.src[a:b], 0, a)
                if got is None:
                    continue
                out.append({'table': t, 'column': col, 'level': got[0], 'how_null': got[1], 'at': self.line_of(f, a),
                            'how': w['method'], 'rule': '%s.%s is NOT NULL' % (t, col),
                            'default': cols[col]['default'], 'on': 'insert' if w['insert'] else 'update'})
        return out

    # ---------------------------------------------------------------- FK: a value that is no row of the referenced table
    def fk_sources(self, f, fn, expr: str, depth: int = 0, pos=None):
        """What the expression gives: [('const', text) | ('table', name, how)], and True when a part was not read."""
        if depth > 5:
            return [], True
        e = strip_parens(expr)
        while True:
            m = re.match(CASTS, e)
            if not m:
                break
            e = strip_parens(e[m.end():])
        if not e:
            return [], True
        if e.lower() == 'null':
            return [], False
        mask = self.mask(e)
        arms = self.arms(e, mask)
        if arms is not None:
            out, unread = [], False
            for part in arms:
                got, u = self.fk_sources(f, fn, part, depth + 1, pos)
                out += got
                unread |= u
            return out, unread
        if e in ("''", '""'):
            return [], False   # the fallback of `?? ''`: a value that was not given, tested before the write
        if re.fullmatch(r"'(?:[^'\\]|\\.)*'|-?\d+", e, flags=re.S):
            return [('const', e)], False
        m = re.fullmatch(r'\$(\w+)\??->(\w+)(\(\s*\))?', e)
        if m and fn is not None or (m and m.group(1) == 'this'):
            typ = self.au.var_type(f, fn, m.group(1)) if fn is not None else f
            if typ is None or typ.fqn not in self.au.models:
                return [], True
            tab = self.au.models[typ.fqn]
            name = m.group(2)
            if (name == 'id' and not m.group(3)) or (name == 'getKey' and m.group(3)):
                if self.union_typed(f, fn, m.group(1)):
                    return [], True
                return [('table', tab, '$%s is a %s' % (m.group(1), typ.cls))], False
            fk = self.schema.tables[tab]['fks'].get(name) if not m.group(3) else None
            if fk and fk['column'] == 'id':
                return [('table', fk['table'], '$%s->%s of a %s names a row of %s' % (m.group(1), name, typ.cls, fk['table']))], False
            return [], True
        m = re.fullmatch(r'\$(\w+)', e)
        if m and fn is not None:
            asg = self.assignments(f, fn, m.group(1), pos)
            if not asg or any(n == m.group(1) for _, n in fn['params']):
                return [], True
            out, unread = [], False
            for (a, b) in asg:
                got, u = self.fk_sources(f, fn, f.src[a:b], depth + 1, a)
                out += got
                unread |= u
            return out, unread
        m = re.fullmatch(r'(\\?[\w\\]+)::([A-Z][A-Z_0-9]*)', e)
        if m:
            vals, dyn = self.au.const_value(f, m.group(1), m.group(2), 0)
            if len(vals) == 1 and not dyn:
                return [('const', "%s = '%s'" % (e, next(iter(vals))))], False
        return [], True

    def union_typed(self, f, fn, var) -> bool:
        """True when the variable is declared with a union type, or tested with instanceof: its class at the write is not known."""
        if fn is None:
            return False
        scope = f.mask[fn['sig'][0]:fn['body'][1]]
        return re.search(r'[\w\\]+\s*\|\s*[\w\\|]*\s+\$' + re.escape(var) + r'\b|\$' + re.escape(var) + r'\s+instanceof\b', scope) is not None

    def same_rows(self, a: str, b: str) -> bool:
        """True when a row of table a can be a row of table b: the same table, or models of one class line."""
        if a == b:
            return True
        for ma in self.au.table_models.get(a, []):
            for mb in self.au.table_models.get(b, []):
                if self.au.inherits(ma, mb) or self.au.inherits(mb, ma):
                    return True
        return False

    def foreign_keys(self):
        out = []
        for w in self.au.writes:
            t = w['table']
            if t is None:
                continue
            fks = self.schema.tables[t]['fks']
            for col, (f, fn, a, b) in w['entries'].items():
                fk = fks.get(col)
                if fk is None:
                    continue
                got, unread = self.fk_sources(f, fn, f.src[a:b], 0, a)
                if not got:
                    self.read['FK_not_read'] += 1
                    continue
                self.read['FK'] += 1
                for src in got:
                    if src[0] == 'const':
                        what, value = 'a constant', src[1]
                    elif not self.same_rows(src[1], fk['table']):
                        what, value = 'a row of ' + src[1], src[2]
                    else:
                        continue
                    out.append({'table': t, 'column': col, 'references': '%s(%s)' % (fk['table'], fk['column']), 'rule': fk['name'],
                                'rule_source': fk['source'], 'writes': what, 'value': value, 'level': 'certain',
                                'at': self.line_of(f, a), 'how': w['method']})
        return out

    # ---------------------------------------------------------------- LEN: a text longer than varchar(n)
    def input_key(self, f, fn, expr: str, depth: int = 0):
        """(holder variable, key, position) when the expression is a free text read from an input array or a request."""
        if depth > 3:
            return None
        e = strip_parens(expr)
        while True:
            m = re.match(CASTS, e) or re.match(r'(?:trim|strip_tags|e)\s*\((?=.*\)$)', e, flags=re.S)
            if not m:
                break
            if m.group(0).endswith('(') and sr.balanced(e, m.end() - 1) != len(e) - 1:
                break
            e = strip_parens(e[m.end():-1] if m.group(0).endswith('(') else e[m.end():])
        mask = self.mask(e)
        c = self.au.top_find(mask, '??', 0, len(mask))
        if c >= 0 and self.au.top_ternary(mask) is None:
            right = e[c + 2:].strip()
            if not re.fullmatch(r"null|''|\"\"", right, flags=re.I):
                return None
            e = e[:c].strip()
        m = re.fullmatch(r"\$(\w+)\[\s*'(\w+)'\s*\]", e)
        if m:
            return m.group(1), m.group(2)
        m = re.fullmatch(r"\$(\w+)->(?:input|string|str|get|post|query|validated|safe)\(\s*'(\w+)'\s*\)(?:->(?:toString|value|trim)\(\s*\))*", e)
        if m:
            return m.group(1), m.group(2)
        m = re.fullmatch(r'\$(\w+)', e)
        if m and fn is not None:
            asg = self.assignments(f, fn, m.group(1))
            if len(asg) == 1:
                return self.input_key(f, fn, f.src[asg[0][0]:asg[0][1]], depth + 1)
        return None

    def rule_for(self, f, key: str, fn=None):
        """
        The validation words of 'key' in this file (also as 'list.*.key'): {words, max, bounded, line}, or
        None when the file holds no rule for it. A rule inside the writing function is taken before another.
        """
        found = None
        for got in self.rules_in(f, key):
            if fn is not None and fn['start'] <= got['pos'] <= fn['body'][1]:
                return got
            found = found or got
        return found

    def rules_in(self, f, key: str):
        for m in re.finditer(r"'(?:[\w*]+\.)*" + re.escape(key) + r"'\s*=>\s*", f.src):
            start = m.end()
            if f.mask[start] == '[':
                close = self.au_match_fwd(f.mask, start)
                body = f.src[start:close + 1]
                words = re.findall(r"'((?:[^'\\]|\\.)*)'", body)
                extra = re.findall(r'Rule::(\w+)|new\s+(\w+)|\b(\w+)::(?:enum|class)\b', self.mask(body))
            elif f.mask[start] in '\'"':
                end = f.mask.find(f.mask[start], start + 1)
                words = f.src[start + 1:end].split('|')
                extra = []
            else:
                continue
            names = [w.split(':')[0] for w in words]
            if not any(n in RULE_WORDS for n in names):
                continue
            limit = None
            for w in words:
                mm = re.fullmatch(r'max:(\d+)', w)
                if mm:
                    limit = int(mm.group(1))
            bounded = any(n in BOUNDED for n in names) or bool(extra)
            yield {'words': words, 'max': limit, 'bounded': bounded, 'line': f.line(m.start()), 'pos': m.start(), 'file': f.rel}

    def rules_of_the_requests(self, key: str):
        """Every rule of 'key' in app/Http: what a form handler's payload passed before it came to the handler."""
        if key not in self._http_rules:
            self._http_rules[key] = [got for f in self.code.files if f.rel.startswith('app/Http/') for got in self.rules_in(f, key)]
        return self._http_rules[key]

    def length_guard(self, f, fn, holder: str, key: str, expr: str = '') -> bool:
        """True when the function bounds the text: a length test or a cut, or a test against a closed list, of the key or of the variable written."""
        if fn is None:
            return False
        body = f.src[fn['body'][0]:fn['body'][1]]
        names = [re.escape(key)]
        m = re.fullmatch(r'\$(\w+)', strip_parens(expr))
        if m:
            names.append(re.escape(m.group(1)))
        who = r'\b(?:' + '|'.join(names) + r')\b'
        return re.search(r"(?:mb_strlen|strlen|Str::length|Str::limit|mb_substr|substr|mb_strimwidth|in_array|isUuid|array_key_exists|preg_match|tryFrom)\s*\([^;]*" + who, body) is not None \
            or re.search(who + r"[^;\n]*(?:===|!==)\s*(?:[\w\\]+::[A-Z_]+|'[^']+')", body) is not None \
            or re.search(r'match\s*\(\s*\$?' + who, body) is not None

    def is_request(self, f, fn, holder: str) -> bool:
        if fn is None:
            return False
        sig = f.mask[fn['sig'][0]:fn['sig'][1]]
        return re.search(r'\b\w*Request\s+\$' + re.escape(holder) + r'\b', sig) is not None

    def lengths(self):
        out = []
        for w in self.au.writes:
            t = w['table']
            if t is None:
                continue
            cols = self.schema.tables[t]['columns']
            for col, (f, fn, a, b) in w['entries'].items():
                n = cols.get(col, {}).get('len')
                if not n:
                    continue
                self.read['LEN'] += 1
                expr = f.src[a:b]
                vals, _ = self.au.ev(f, fn, expr, 0, a)
                for v in sorted(vals):
                    if len(v) > n:
                        out.append({'table': t, 'column': col, 'limit': n, 'level': 'certain', 'at': self.line_of(f, a), 'how': w['method'],
                                    'rule': '%s.%s is varchar(%d)' % (t, col, n),
                                    'why': "the constant '%s' is %d characters" % (v if len(v) < 60 else v[:57] + '...', len(v))})
                got = self.input_key(f, fn, expr)
                if got is None:
                    continue
                holder, key = got
                self.read['LEN_free_text'] += 1
                if self.length_guard(f, fn, holder, key, expr):
                    continue
                rule = self.rule_for(f, key, fn)
                if rule is None:
                    self.read['LEN_no_rule'] += 1
                    why = None
                    if self.is_request(f, fn, holder):
                        why = "the request input '%s' has no validation rule in this file" % key
                    elif f.rel.startswith('app/Domain/Forms/Handlers/') and holder == 'payload':
                        # The payload of a form: the rule is in the controller that files the form.
                        seen = self.rules_of_the_requests(key)
                        wide = [r for r in seen if not r['bounded'] and (r['max'] is None or r['max'] > n)]
                        if not seen:
                            why = "the form input '%s' has no validation rule in app/Http and no length test in the handler" % key
                        elif wide:
                            why = "the form input '%s': the rule at %s:%d allows %s" % (
                                key, wide[0]['file'], wide[0]['line'], 'any length' if wide[0]['max'] is None else 'max:%d' % wide[0]['max'])
                        self.read['LEN_form_inputs'] = self.read.get('LEN_form_inputs', 0) + 1
                    if why:
                        out.append({'table': t, 'column': col, 'limit': n, 'level': 'possible', 'at': self.line_of(f, a), 'how': w['method'],
                                    'rule': '%s.%s is varchar(%d)' % (t, col, n), 'why': why})
                    continue
                if rule['bounded']:
                    continue
                if rule['max'] is None:
                    why = "the rule of '%s' (line %d: %s) has no max" % (key, rule['line'], '|'.join(rule['words']))
                elif rule['max'] > n:
                    why = "the rule of '%s' (line %d) allows max:%d" % (key, rule['line'], rule['max'])
                else:
                    continue
                out.append({'table': t, 'column': col, 'limit': n, 'level': 'certain', 'at': self.line_of(f, a), 'how': w['method'],
                            'rule': '%s.%s is varchar(%d)' % (t, col, n), 'why': why})
        return out

    # ---------------------------------------------------------------- RNG: a number outside a CHECK range
    def numbers(self, f, fn, expr: str, depth: int = 0, pos=None):
        """The number constants an expression can give, and True when a part was not read."""
        if depth > 5:
            return set(), True
        e = strip_parens(expr)
        while True:
            m = re.match(CASTS, e)
            if not m:
                break
            e = strip_parens(e[m.end():])
        if re.fullmatch(r'-?\s*\d+(?:\.\d+)?', e):
            return {float(e.replace(' ', ''))}, False
        if re.fullmatch(r"'-?\d+(?:\.\d+)?'", e):
            return {float(e[1:-1])}, False
        if e.lower() == 'null' or not e:
            return set(), False
        mask = self.mask(e)
        arms = self.arms(e, mask)
        if arms is not None:
            vals, unread = set(), False
            for part in arms:
                v, u = self.numbers(f, fn, part, depth + 1, pos)
                vals |= v
                unread |= u
            return vals, unread
        m = re.fullmatch(r'(\\?[\w\\]+)::([A-Z][A-Z_0-9]*)', e)
        if m:
            target = self.code.resolve_class(f, m.group(1))
            hops = 0
            while target is not None and hops < 6:
                if m.group(2) in target.consts():
                    return self.numbers(target, None, target.consts()[m.group(2)], depth + 1)
                target = self.code.resolve_class(target, target.parent) if target.parent else None
                hops += 1
            return set(), True
        m = re.fullmatch(r'\$(\w+)', e)
        if m and fn is not None:
            asg = self.assignments(f, fn, m.group(1), pos)
            if not asg or any(n == m.group(1) for _, n in fn['params']):
                return set(), True
            vals, unread = set(), False
            for (a, b) in asg:
                v, u = self.numbers(f, fn, f.src[a:b], depth + 1, a)
                vals |= v
                unread |= u
            return vals, unread
        return set(), True

    def ranges(self):
        out = []
        bounds = {}
        for t, tb in self.schema.tables.items():
            for name, c in tb['checks'].items():
                for col, tests in parse_bounds(c['expr'], tb['columns']).items():
                    bounds.setdefault(t, {}).setdefault(col, []).append((name, tests, c['expr'], c['source']))
        self.range_rules = sum(len(v) for b in bounds.values() for v in b.values())
        for w in self.au.writes:
            t = w['table']
            if t is None or t not in bounds:
                continue
            for col, (f, fn, a, b) in w['entries'].items():
                if col not in bounds[t]:
                    continue
                vals, unread = self.numbers(f, fn, f.src[a:b], 0, a)
                if not vals:
                    self.read['RNG_not_read'] += 1
                    continue
                self.read['RNG'] += 1
                for (name, tests, expr, source) in bounds[t][col]:
                    for v in sorted(vals):
                        bad = [(op, bound) for (op, bound) in tests if breaks(op, bound, v)]
                        if bad:
                            out.append({'table': t, 'column': col, 'value': ('%g' % v), 'rule': name, 'rule_source': source,
                                        'check': expr, 'level': 'certain', 'at': self.line_of(f, a), 'how': w['method']})
        return out
