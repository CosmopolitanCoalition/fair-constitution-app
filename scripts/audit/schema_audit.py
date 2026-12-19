#!/usr/bin/env python3
"""
The schema audit: what the code under app/ writes, compared with what PostgreSQL allows.

The PHP tests run on sqlite fixture tables. A rule that only the PostgreSQL baseline holds is not
seen there. This script reads the rules (scripts/audit/schema_rules.py: the baseline plus every
migration, no database) and the code, and reports:

  A  a value the code writes into a column that a CHECK value list refuses   (a failure on a box)
  B  a value of a CHECK value list that no code writes                       (a note)
  C  a row inserted where a partial unique index can already hold a match    (to read by hand)
  D  an insert that leaves out a NOT NULL column that has no default         (to read by hand)
  D2 an explicit null written to a NOT NULL column, on insert and on update  (a failure on a box)
  FK a constant, or the id of a row of another table, in a foreign key       (a failure on a box)
  LEN a text that can be longer than its varchar(n) column                   (a failure on a box)
  RNG a number constant outside the range of a CHECK                         (a failure on a box)

The four classes D2, FK, LEN, RNG are in scripts/audit/schema_audit_values.py. A finding of them is
`certain` (the value is in the written expression) or `possible` (through a parameter, a `?->`
chain, or an input with no rule in the file).

How a write is found: a call of create / insert / update / firstOrCreate / updateOrCreate / fill /
forceFill (and their kin) with an array, `new Model([...])`, and `$model->column = value`. The
table is the model at the start of the call chain (Model::, a typed variable, a relation, $this in
a model) or DB::table('name'). A value is a text, a class constant, an enum case, both arms of a
ternary or of ??, a match, a local variable, or a parameter. A parameter is followed to the calls
of its method (three levels). A value that is built at run time is counted as "not read".

A finding is a place to read, not a verdict: scripts/audit/reviewed.json holds the verdict of a
person for each finding that was read (a defect and its fix, a question for the operator, or why
the finding is not a defect). A finding with no verdict makes `--strict` fail.

    python scripts/audit/schema_audit.py              the report
    python scripts/audit/schema_audit.py --json       the same as JSON
    python scripts/audit/schema_audit.py --strict     exit 1 when a class A, D2, FK, LEN or RNG finding has no verdict
    python scripts/audit/schema_audit.py --self-check exit 1 when the auditor does not find a defect it must find
    python scripts/audit/schema_audit.py --table cases   one table
"""
from __future__ import annotations

import json
import re
import sys
from collections import defaultdict
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import schema_rules as sr  # noqa: E402
import schema_audit_values as sv  # noqa: E402

ROOT = sr.ROOT
APP = ROOT / 'app'
REVIEWED = Path(__file__).resolve().parent / 'reviewed.json'

INSERTS = {'create', 'forceCreate', 'createQuietly', 'forceCreateQuietly', 'insert', 'insertOrIgnore', 'insertGetId',
           'firstOrCreate', 'updateOrCreate', 'updateOrInsert', 'upsert', 'createOrFirst'}
UPDATES = {'update', 'updateQuietly', 'forceFill', 'fill', 'make', 'firstOrNew'}
TWO_ARRAYS = {'firstOrCreate', 'updateOrCreate', 'updateOrInsert', 'firstOrNew', 'createOrFirst'}
RELATIONS = 'hasMany|hasOne|belongsTo|belongsToMany|morphMany|morphOne|hasManyThrough|hasOneThrough|morphToMany|morphedByMany'


def mask_strings(src: str) -> str:
    """The text with the inside of every string made blank (same length)."""
    out = list(src)
    i, n = 0, len(src)
    while i < n:
        ch = src[i]
        if ch in '\'"':
            j = i + 1
            while j < n and src[j] != ch:
                if src[j] == '\\':
                    out[j] = ' '
                    j += 1
                    if j < n and out[j] != '\n':
                        out[j] = ' '
                    j += 1
                    continue
                if out[j] != '\n':
                    out[j] = ' '
                j += 1
            i = j + 1
        elif src.startswith('<<<', i):
            m = re.match(r"<<<\s*(['\"]?)(\w+)\1\r?\n", src[i:])
            if not m:
                i += 3
                continue
            e = re.search(r'\n[ \t]*' + m.group(2) + r'\b', src[i + m.end() - 1:])
            j = i + m.end() - 1 + (e.end() if e else 0) if e else n
            for k in range(i, j):
                if out[k] != '\n':
                    out[k] = ' '
            i = j
        else:
            i += 1
    return ''.join(out)


def match_back(mask: str, close: int) -> int:
    pairs = {')': '(', ']': '[', '}': '{'}
    want = pairs[mask[close]]
    depth = 0
    i = close
    while i >= 0:
        ch = mask[i]
        if ch == mask[close]:
            depth += 1
        elif ch == want:
            depth -= 1
            if depth == 0:
                return i
        i -= 1
    return -1


def match_fwd(mask: str, open_: int) -> int:
    pairs = {'(': ')', '[': ']', '{': '}'}
    want = pairs[mask[open_]]
    depth = 0
    for i in range(open_, len(mask)):
        ch = mask[i]
        if ch == mask[open_]:
            depth += 1
        elif ch == want:
            depth -= 1
            if depth == 0:
                return i
    return -1


def split_args(src: str, mask: str, a: int, b: int) -> list[tuple[int, int]]:
    """Top-level comma split of src[a:b]: a list of (start, end)."""
    out, depth, start = [], 0, a
    for i in range(a, b):
        ch = mask[i]
        if ch in '([{':
            depth += 1
        elif ch in ')]}':
            depth -= 1
        elif ch == ',' and depth == 0:
            out.append((start, i))
            start = i + 1
    if src[start:b].strip():
        out.append((start, b))
    return out


def plural(word: str) -> str:
    irregular = {'person': 'people', 'child': 'children', 'status': 'statuses', 'settings': 'settings', 'data': 'data',
                 'evidence': 'evidence', 'equipment': 'equipment', 'information': 'information', 'series': 'series',
                 'media': 'media', 'criterion': 'criteria', 'index': 'indices', 'matrix': 'matrices', 'quiz': 'quizzes'}
    if word in irregular:
        return irregular[word]
    if re.search(r'[^aeiou]y$', word):
        return word[:-1] + 'ies'
    if re.search(r'(s|x|z|ch|sh)$', word):
        return word + 'es'
    return word + 's'


def snake(name: str) -> str:
    return re.sub(r'(?<!^)(?=[A-Z])', '_', name).lower()


class PhpFile:
    def __init__(self, path: Path):
        self.path = path
        self.rel = path.relative_to(ROOT).as_posix()
        self.raw = path.read_text(encoding='utf-8', errors='replace')
        self.src = sr.blank_comments(self.raw)
        self.mask = mask_strings(self.src)
        m = re.search(r'^namespace\s+([\w\\]+);', self.mask, flags=re.M)
        self.namespace = m.group(1) if m else ''
        self.uses = {}
        for u in re.finditer(r'^use\s+([\w\\]+)(?:\s+as\s+(\w+))?;', self.mask, flags=re.M):
            self.uses[u.group(2) or u.group(1).split('\\')[-1]] = u.group(1)
        m = re.search(r'^(?:final\s+|abstract\s+|readonly\s+)*(class|trait|enum|interface)\s+(\w+)(?:\s*:\s*\w+)?(?:\s+extends\s+([\w\\]+))?', self.mask, flags=re.M)
        self.kind = m.group(1) if m else None
        self.cls = m.group(2) if m else None
        self.parent = m.group(3).split('\\')[-1] if m and m.group(3) else None
        self.fqn = (self.namespace + '\\' + self.cls) if self.cls else None
        self.traits = []
        if m:
            body = self.mask[m.end():]
            for t in re.finditer(r'^\s{4}use\s+([\w\\,\s]+);', body, flags=re.M):
                self.traits += [x.strip().split('\\')[-1] for x in t.group(1).split(',')]
        self.functions = []
        for f in re.finditer(r'\bfunction\s+(\w+)\s*\(', self.mask):
            pc = match_fwd(self.mask, f.end() - 1)
            if pc < 0:
                continue
            after = re.match(r'\s*(?::\s*(\??[\w\\|]+))?\s*(\{|;)', self.mask[pc + 1:pc + 200])
            if not after or after.group(2) == ';':
                continue
            bo = pc + 1 + after.end() - 1
            bc = match_fwd(self.mask, bo)
            if bc < 0:
                continue
            params = []
            for (a, b) in split_args(self.src, self.mask, f.end(), pc):
                pm = re.search(r'(?:(\??[\w\\|]+)\s+)?(?:\.\.\.)?&?\$(\w+)', self.mask[a:b])
                if pm:
                    typ = pm.group(1)
                    if typ in ('public', 'private', 'protected', 'readonly'):
                        typ = None
                    params.append((typ, pm.group(2)))
            self.functions.append({'name': f.group(1), 'start': f.start(), 'body': (bo, bc), 'params': params,
                                   'ret': after.group(1), 'sig': (f.end(), pc)})
        self._consts = None

    def func_at(self, pos: int):
        best = None
        for f in self.functions:
            if f['start'] <= pos <= f['body'][1] and (best is None or f['start'] < best['start']):
                best = f  # the outermost named function holds the local variables
        return best

    def line(self, pos: int) -> int:
        return self.src.count('\n', 0, pos) + 1

    def consts(self) -> dict[str, str]:
        if self._consts is None:
            self._consts = {}
            for m in re.finditer(r'\bconst\s+(?:(?:string|array|int)\s+)?([A-Za-z_0-9]+)\s*=\s*', self.mask):
                end = self.mask.find(';', m.end())
                self._consts[m.group(1)] = self.src[m.end():end]
            if self.kind == 'enum':
                for m in re.finditer(r'\bcase\s+([A-Za-z_0-9]+)\s*=\s*', self.mask):
                    end = self.mask.find(';', m.end())
                    self._consts[m.group(1)] = self.src[m.end():end]
        return self._consts


class Code:
    def __init__(self):
        self.files = [PhpFile(p) for p in sorted(APP.rglob('*.php'))]
        self.by_short = defaultdict(list)
        self.by_fqn = {}
        for f in self.files:
            if f.cls:
                self.by_short[f.cls].append(f)
                self.by_fqn[f.fqn] = f
        self.model_table = {}
        self.calls = None

    def resolve_class(self, ctx: PhpFile, name: str):
        name = name.lstrip('\\')
        if name in ('self', 'static'):
            return ctx
        if '\\' in name:
            if name in self.by_fqn:
                return self.by_fqn[name]
            head = name.split('\\')[0]
            if head in ctx.uses:
                return self.by_fqn.get(ctx.uses[head] + name[len(head):])
            return self.by_fqn.get(ctx.namespace + '\\' + name)
        if name in ctx.uses:
            return self.by_fqn.get(ctx.uses[name])
        same = self.by_fqn.get(ctx.namespace + '\\' + name)
        if same:
            return same
        cands = self.by_short.get(name, [])
        return cands[0] if len(cands) == 1 else None

    def is_model(self, f: PhpFile | None) -> bool:
        seen = 0
        while f is not None and seen < 6:
            if f.parent in ('Model', 'Authenticatable', 'Pivot', 'MorphPivot'):
                return True
            f = self.resolve_class(f, f.parent) if f.parent else None
            seen += 1
        return False

    def table_of(self, f: PhpFile, schema) -> str | None:
        if f.fqn in self.model_table:
            return self.model_table[f.fqn]
        t = None
        g = f
        hops = 0
        while g is not None and hops < 5 and t is None:
            m = re.search(r"protected\s+\$table\s*=\s*'([a-z_0-9]+)'", g.src)
            if m:
                t = m.group(1)
            g = self.resolve_class(g, g.parent) if g.parent else None
            hops += 1
        if t is None:
            words = snake(f.cls).split('_')
            words[-1] = plural(words[-1])
            t = '_'.join(words)
        self.model_table[f.fqn] = t
        return t

    def method(self, f: PhpFile, name: str):
        hops = 0
        while f is not None and hops < 6:
            for fn in f.functions:
                if fn['name'] == name:
                    return f, fn
            for t in f.traits:
                tf = self.resolve_class(f, t)
                if tf:
                    for fn in tf.functions:
                        if fn['name'] == name:
                            return tf, fn
            f = self.resolve_class(f, f.parent) if f.parent else None
            hops += 1
        return None, None

    def call_sites(self, name: str):
        if self.calls is None:
            self.calls = defaultdict(list)
            for f in self.files:
                for m in re.finditer(r'(?:->|::)(\w+)\s*\(', f.mask):
                    self.calls[m.group(1)].append((f, m.end() - 1))
                for m in re.finditer(r'\bnew\s+([\w\\]+)\s*\(', f.mask):
                    self.calls['new ' + m.group(1).split('\\')[-1]].append((f, m.end() - 1))
        return self.calls.get(name, [])


class Auditor:
    def __init__(self, without=()):
        self.schema = sr.load(tuple(without))
        self.rules = sr.rules(self.schema)
        self.code = Code()
        self.models = {}  # fqn -> table
        self.table_models = defaultdict(list)
        self.unmapped_models = []
        for f in self.code.files:
            if f.kind == 'class' and self.code.is_model(f):
                t = self.code.table_of(f, self.schema)
                if t in self.schema.tables:
                    self.models[f.fqn] = t
                    self.table_models[t].append(f)
                else:
                    self.unmapped_models.append((f.rel, t))
        self.writes = []       # resolved and unresolved writes
        self.dynamic = defaultdict(int)
        self._vt = {}
        self._pv = {}
        self._mentions = {}

    # ---------------------------------------------------------------- values
    def const_value(self, ctx: PhpFile, cls: str, name: str, depth: int):
        f = self.code.resolve_class(ctx, cls)
        hops = 0
        while f is not None and hops < 6:
            if name in f.consts():
                return self.ev(f, None, f.consts()[name], depth + 1)
            for t in f.traits:
                tf = self.code.resolve_class(f, t)
                if tf and name in tf.consts():
                    return self.ev(tf, None, tf.consts()[name], depth + 1)
            f = self.code.resolve_class(f, f.parent) if f.parent else None
            hops += 1
        return set(), True

    def ev(self, f: PhpFile, fn, expr: str, depth: int = 0, pos: int | None = None):
        """The values an expression can take: (set of texts, True when a part is built at run time)."""
        if depth > 6:
            return set(), True
        e = expr.strip()
        while True:
            m = re.match(r'\((string|int|bool|array|float)\)\s*', e)
            if m:
                e = e[m.end():].strip()
                continue
            if e.startswith('(') and sr.balanced(e, 0) == len(e) - 1:
                e = e[1:-1].strip()
                continue
            break
        if not e:
            return set(), True
        mask = mask_strings(e)
        if re.fullmatch(r"'(?:[^'\\]|\\.)*'", e, flags=re.S):
            return {sr.php_string(e, {})}, False
        if re.fullmatch(r'"(?:[^"\\]|\\.)*"', e, flags=re.S):
            v = sr.php_string(e, {})
            return (set(), True) if sr.UNKNOWN in v else ({v}, False)
        if re.fullmatch(r'-?\d+(\.\d+)?|null|true|false', e, flags=re.I):
            return set(), False
        # match (...) { a => x, b => y }
        mm = re.match(r'match\s*\(', mask)
        if mm:
            pc = match_fwd(mask, mm.end() - 1)
            bo = mask.find('{', pc)
            bc = match_fwd(mask, bo) if bo > 0 else -1
            if bc == len(e) - 1:
                vals, dyn = set(), False
                for (a, b) in split_args(e, mask, bo + 1, bc):
                    arrow = self.top_find(mask, '=>', a, b)
                    if arrow < 0:
                        continue
                    v, d = self.ev(f, fn, e[arrow + 2:b], depth + 1, pos)
                    vals |= v
                    dyn |= d
                return vals, dyn
        # ternary and ??
        q = self.top_ternary(mask)
        if q is not None:
            qi, ci = q
            vals, dyn = set(), False
            parts = [e[qi + 1:ci], e[ci + 1:]] if ci > qi + 1 else [e[:qi], e[ci + 1:]]
            for part in parts:
                v, d = self.ev(f, fn, part, depth + 1, pos)
                vals |= v
                dyn |= d
            return vals, dyn
        c = self.top_find(mask, '??', 0, len(mask))
        if c >= 0:
            v1, d1 = self.ev(f, fn, e[:c], depth + 1, pos)
            v2, d2 = self.ev(f, fn, e[c + 2:], depth + 1, pos)
            return v1 | v2, d1 or d2
        if mask.startswith('['):
            if match_fwd(mask, 0) == len(mask) - 1:
                vals, dyn = set(), False
                for (a, b) in split_args(e, mask, 1, len(e) - 1):
                    arrow = self.top_find(mask, '=>', a, b)
                    v, d = self.ev(f, fn, e[(arrow + 2 if arrow >= 0 else a):b], depth + 1, pos)
                    vals |= v
                    dyn |= d
                return vals, dyn
        m = re.fullmatch(r'(\\?[\w\\]+)::([A-Za-z_][A-Za-z_0-9]*)(?:->value)?', e)
        if m and m.group(2) != 'class':
            return self.const_value(f, m.group(1), m.group(2), depth)
        m = re.fullmatch(r'\$(\w+)', e)
        if m and fn is not None:
            return self.var_values(f, fn, m.group(1), depth, pos)
        m = re.fullmatch(r"\$(\w+)\[\s*'(\w+)'\s*\]", e)
        if m and fn is not None:
            return self.array_key_values(f, fn, m.group(1), m.group(2), depth, pos)
        return set(), True

    @staticmethod
    def top_find(mask: str, tok: str, a: int, b: int) -> int:
        depth = 0
        i = a
        while i < b:
            ch = mask[i]
            if ch in '([{':
                depth += 1
            elif ch in ')]}':
                depth -= 1
            elif depth == 0 and mask.startswith(tok, i):
                return i
            i += 1
        return -1

    @staticmethod
    def top_ternary(mask: str):
        depth = 0
        qi = None
        nest = 0
        i = 0
        n = len(mask)
        while i < n:
            ch = mask[i]
            if ch in '([{':
                depth += 1
            elif ch in ')]}':
                depth -= 1
            elif depth == 0:
                if ch == '?':
                    if mask.startswith('??', i):
                        i += 2
                        continue
                    if mask.startswith('?->', i):
                        i += 3
                        continue
                    if qi is None:
                        qi = i
                    else:
                        nest += 1
                elif ch == ':' and not mask.startswith('::', i) and mask[i - 1] != ':':
                    if qi is not None:
                        if nest == 0:
                            return qi, i
                        nest -= 1
            i += 1
        return None

    def var_values(self, f, fn, var, depth, pos):
        vals, dyn, found = set(), False, False
        bo, bc = fn['body']
        for m in re.finditer(r'\$' + re.escape(var) + r'\s*(\?\?)?=(?![=>])\s*', f.mask[bo:bc]):
            start = bo + m.end()
            end = self.statement_end(f.mask, start, bc)
            found = True
            v, d = self.ev(f, fn, f.src[start:end], depth + 1, pos)
            vals |= v
            dyn |= d
        for i, (typ, name) in enumerate(fn['params']):
            if name == var:
                found = True
                v, d = self.param_values(f, fn, i, name, None, depth)
                vals |= v
                dyn |= d
        if not found:
            return set(), True
        return vals, dyn

    @staticmethod
    def statement_end(mask, start, limit):
        depth = 0
        for i in range(start, limit):
            ch = mask[i]
            if ch in '([{':
                depth += 1
            elif ch in ')]}':
                depth -= 1
                if depth < 0:
                    return i
            elif ch == ';' and depth == 0:
                return i
        return limit

    def array_key_values(self, f, fn, var, key, depth, pos):
        """The values of $var['key'] where $var is a local array or an array parameter."""
        vals, dyn, found = set(), False, False
        bo, bc = fn['body']
        for m in re.finditer(r'\$' + re.escape(var) + r"\[\s*'" + re.escape(key) + r"'\s*\]\s*=(?![=>])\s*", f.mask[bo:bc].replace(' ' * len(key), key) if False else f.src[bo:bc]):
            start = bo + m.end()
            end = self.statement_end(f.mask, start, bc)
            found = True
            v, d = self.ev(f, fn, f.src[start:end], depth + 1, pos)
            vals |= v
            dyn |= d
        for m in re.finditer(r'\$' + re.escape(var) + r'\s*=(?![=>])\s*', f.mask[bo:bc]):
            start = bo + m.end()
            end = self.statement_end(f.mask, start, bc)
            got = self.key_in_array_expr(f, fn, start, end, key, depth, pos)
            if got is not None:
                found = True
                vals |= got[0]
                dyn |= got[1]
        for i, (typ, name) in enumerate(fn['params']):
            if name == var:
                found = True
                v, d = self.param_values(f, fn, i, name, key, depth)
                vals |= v
                dyn |= d
        if not found:
            return set(), True
        return vals, dyn

    def key_in_array_expr(self, f, fn, a, b, key, depth, pos):
        """The value of 'key' in the array expression src[a:b], or None when the key is not set there."""
        src, mask = f.src, f.mask
        while a < b and src[a].isspace():
            a += 1
        while b > a and src[b - 1].isspace():
            b -= 1
        if a >= b:
            return None
        if mask[a] == '[' and match_fwd(mask, a) == b - 1:
            got = None
            open_ = False
            for (x, y) in split_args(src, mask, a + 1, b - 1):
                arrow = self.top_find(mask, '=>', x, y)
                if arrow < 0:
                    if src[x:y].strip().startswith('...'):
                        inner = src[x:y].strip()[3:]
                        m = re.fullmatch(r'\$(\w+)', inner.strip())
                        sub = self.array_key_values(f, fn, m.group(1), key, depth + 1, pos) if m and fn and depth < 5 else (set(), True)
                        if got is None and (sub[0] or not sub[1]):
                            got = sub
                        else:
                            open_ = True
                    continue
                k = src[x:arrow].strip()
                if k == "'" + key + "'":
                    got = self.ev(f, fn, src[arrow + 2:y], depth + 1, pos)
            if got is None and open_:
                return set(), True
            return got
        m = re.fullmatch(r'\$(\w+)', src[a:b])
        if m and fn is not None and depth < 5:
            return self.array_key_values(f, fn, m.group(1), key, depth + 1, pos)
        m = re.match(r'array_merge\s*\(', mask[a:b])
        if m and match_fwd(mask, a + m.end() - 1) == b - 1:
            got = None
            for (x, y) in split_args(src, mask, a + m.end(), b - 1):
                sub = self.key_in_array_expr(f, fn, x, y, key, depth + 1, pos)
                if sub is not None:
                    got = sub if got is None or not (sub[1] and not sub[0]) else got
            return got if got is not None else (set(), True)
        return set(), True

    def param_values(self, f, fn, index, name, key, depth):
        """The values the callers pass for a parameter (or for one key of an array parameter)."""
        if depth > 4:
            return set(), True
        pk = (f.rel, fn['start'], index, key)
        if pk in self._pv:
            return self._pv[pk]
        self._pv[pk] = (set(), True)
        self._pv[pk] = got = self._param_values(f, fn, index, name, key, depth)
        return got

    def _param_values(self, f, fn, index, name, key, depth):
        sites = []
        if fn['name'] == '__construct':
            sites = self.code.call_sites('new ' + f.cls)
        else:
            for (cf, pos) in self.code.call_sites(fn['name']):
                if cf is f or (f.kind == 'trait') or (f.cls and self.mentions(cf, f.cls)):
                    sites.append((cf, pos))
        vals, dyn = set(), False
        if not sites:
            return set(), True
        for (cf, pos) in sites:
            pc = match_fwd(cf.mask, pos)
            if pc < 0:
                continue
            if fn['name'] != '__construct' and not self.call_fits(cf, pos, f):
                continue
            args = split_args(cf.src, cf.mask, pos + 1, pc)
            chosen = None
            for (a, b) in args:
                nm = re.match(r'\s*(\w+)\s*:(?!:)\s*', cf.mask[a:b])
                if nm and nm.group(1) == name:
                    chosen = (a + nm.end(), b)
            if chosen is None and index < len(args):
                a, b = args[index]
                if not re.match(r'\s*\w+\s*:(?!:)', cf.mask[a:b]):
                    chosen = (a, b)
            if chosen is None:
                continue  # the default of the parameter, or a call of another method of this name
            cfn = cf.func_at(pos)
            if key is None:
                v, d = self.ev(cf, cfn, cf.src[chosen[0]:chosen[1]], depth + 1, pos)
            else:
                got = self.key_in_array_expr(cf, cfn, chosen[0], chosen[1], key, depth + 1, pos)
                v, d = got if got is not None else (set(), False)
            vals |= v
            dyn |= d
        return vals, dyn

    def inherits(self, r, target) -> bool:
        seen = 0
        while r is not None and seen < 6:
            if r is target or target.cls in r.traits:
                return True
            r = self.code.resolve_class(r, r.parent) if r.parent else None
            seen += 1
        return False

    def call_fits(self, cf, paren, callee) -> bool:
        """False when the call at `paren` is known to go to another class than `callee`."""
        m = re.search(r'(->|::)\s*\w+\s*$', cf.mask[:paren])
        if not m:
            return True
        start, segs = self.chain(cf, m.start())
        got = None
        if start is None:
            return True
        fn = cf.func_at(paren)
        if start[0] == 'var':
            if start[1] == 'this' and len(segs) == 1 and segs[0][2] is None:
                pm = re.search(r'(\\?[A-Z][\w\\]*)\s+\$' + re.escape(segs[0][1]) + r'\b', cf.mask)
                got = self.code.resolve_class(cf, pm.group(1)) if pm else None
                if pm and got is None:
                    return False   # a class outside app/
            elif not segs:
                got = self.var_type(cf, fn, start[1])
            else:
                return True
        elif start[0] == 'class' and not segs:
            if start[1] in ('parent',):
                return True
            got = self.code.resolve_class(cf, start[1])
            if got is None:
                return False
        else:
            return True
        if got is None:
            return True
        if got.kind == 'interface' or callee.kind == 'trait':
            return True
        return self.inherits(got, callee) or self.inherits(callee, got)

    def mentions(self, cf, cls):
        k = (cf.rel, cls)
        if k not in self._mentions:
            self._mentions[k] = re.search(r'\b' + re.escape(cls) + r'\b', cf.mask) is not None
        return self._mentions[k]

    # ---------------------------------------------------------------- receivers
    def chain(self, f: PhpFile, arrow: int):
        """Walks back from the `->` or `::` before a method: (start, segments)."""
        mask = f.mask
        segs = []
        i = arrow - 1
        while i >= 0:
            while i >= 0 and mask[i].isspace():
                i -= 1
            call = False
            if mask[i] == ')':
                o = match_back(mask, i)
                if o < 0:
                    return None, segs
                call_args = (o, i)
                i = o - 1
                while i >= 0 and mask[i].isspace():
                    i -= 1
                call = True
                if not (mask[i].isalnum() or mask[i] == '_'):
                    return ('paren', f.src[call_args[0] + 1:call_args[1]]), segs
            elif mask[i] == ']':
                o = match_back(mask, i)
                i = o - 1
                continue
            if not (mask[i].isalnum() or mask[i] == '_'):
                return None, segs
            e = i
            while i >= 0 and (mask[i].isalnum() or mask[i] in '_\\'):
                i -= 1
            name = mask[i + 1:e + 1]
            args = f.src[call_args[0] + 1:call_args[1]] if call else None
            if mask[i] == '$':
                return ('var', name), segs
            j = i
            while j >= 0 and mask[j].isspace():
                j -= 1
            if mask[j - 1:j + 1] == '->':
                segs.insert(0, ('->', name, args))
                i = j - 2
                if mask[i] == '?':
                    i -= 1
                continue
            if mask[j - 1:j + 1] == '::':
                segs.insert(0, ('::', name, args))
                i = j - 2
                continue
            if re.search(r'\bnew\s*$', mask[max(0, j - 5):j + 1]):
                return ('new', name), segs
            return ('class' if not call else 'func', name, args), segs
        return None, segs

    def relation_target(self, mf: PhpFile, name: str):
        owner, fn = self.code.method(mf, name)
        if fn is None:
            return None
        body = owner.src[fn['body'][0]:fn['body'][1]]
        m = re.search(r'\$this->(?:' + RELATIONS + r')\(\s*(\\?[\w\\]+)::class', body)
        if m:
            return self.code.resolve_class(owner, m.group(1))
        if fn['ret']:
            return self.code.resolve_class(owner, fn['ret'].lstrip('?'))
        return None

    def var_type(self, f, fn, var, depth=0):
        if var == 'this':
            return f
        if fn is None or depth > 3:
            return None
        key = (f.rel, fn['start'], var)
        if key not in self._vt:
            self._vt[key] = None
            self._vt[key] = self._var_type(f, fn, var, depth)
        return self._vt[key]

    def _var_type(self, f, fn, var, depth=0):
        bo, bc = fn['body']
        scope_src = f.src[fn['sig'][0]:bc]
        scope_mask = f.mask[fn['sig'][0]:bc]
        m = re.search(r'(\\?[A-Z][\w\\]*)\s+(?:\.\.\.)?&?\$' + re.escape(var) + r'\b', scope_mask)
        if m:
            got = self.code.resolve_class(f, m.group(1))
            if got:
                return got
        m = re.search(r'@var\s+\\?([\w\\]+)(?:\|null)?\s+\$' + re.escape(var) + r'\b', f.raw[fn['start']:bc])
        if m:
            got = self.code.resolve_class(f, m.group(1))
            if got:
                return got
        for m in re.finditer(r'\$' + re.escape(var) + r'\s*=(?![=>])\s*', scope_mask):
            rest = scope_mask[m.end():m.end() + 400]
            n = re.match(r'new\s+(\\?[\w\\]+)', rest)
            if n:
                got = self.code.resolve_class(f, n.group(1))
                if got:
                    return got
            n = re.match(r'(\\?[A-Z][\w\\]*)::', rest)
            if n:
                got = self.code.resolve_class(f, n.group(1))
                if got and self.code.is_model(got):
                    return got
            n = re.match(r'\$this->(\w+)\(', rest)
            if n:
                owner, mfn = self.code.method(f, n.group(1))
                if mfn and mfn['ret']:
                    got = self.code.resolve_class(owner, mfn['ret'].lstrip('?'))
                    if got:
                        return got
            n = re.match(r'\$(\w+)->(\w+)\(', rest)
            if n and n.group(1) != var:
                base = self.var_type(f, fn, n.group(1), depth + 1)
                if base is not None and self.code.is_model(base):
                    got = self.relation_target(base, n.group(2))
                    if got:
                        return got
        return None

    def receiver(self, f: PhpFile, arrow: int):
        """The table a write goes to: (table or None, via_relation)."""
        start, segs = self.chain(f, arrow)
        if start is None:
            return None, False
        fn = self.func_at_cached(f, arrow)
        cur = None
        via_relation = False
        if start[0] == 'var':
            cur = self.var_type(f, fn, start[1])
        elif start[0] == 'new':
            cur = self.code.resolve_class(f, start[1])
        elif start[0] == 'paren':
            m = re.match(r'\s*new\s+(\\?[\w\\]+)', start[1])
            cur = self.code.resolve_class(f, m.group(1)) if m else None
        elif start[0] == 'func':
            return None, False
        i = 0
        if start[0] == 'class':
            if start[1] == 'DB':
                tables = [g for g in segs if g[1] == 'table' and g[2]]
                return (self.table_arg(f, fn, tables[0][2]) if tables else None), False
            cur = self.code.resolve_class(f, start[1])
        elif cur is None:
            if start[0] == 'var' and fn is not None:
                # $query = DB::table('name')...; $query->update([...])
                tables = [g for g in segs if g[1] == 'table' and g[2]]
                if tables:
                    return self.table_arg(f, fn, tables[0][2]), False
                for am in re.finditer(r'\$' + re.escape(start[1]) + r'\s*=(?![=>])\s*(?:\\?DB::|\$this->\w+\(\)->|\$\w+->)(?:connection\([^)]*\)->)?table\(', f.mask[fn['body'][0]:arrow]):
                    o = fn['body'][0] + am.end() - 1
                    c = match_fwd(f.mask, o)
                    return self.table_arg(f, fn, f.src[o + 1:c]), False
            return None, False
        for seg in segs[i:]:
            if cur is None:
                return None, False
            op, name, args = seg
            if self.code.is_model(cur):
                if name == 'table' and False:
                    pass
                owner, mfn = self.code.method(cur, name)
                if mfn is not None:
                    tgt = self.relation_target(cur, name)
                    if tgt is not None and self.code.is_model(tgt):
                        if tgt is not cur:
                            via_relation = True
                        cur = tgt
                    elif mfn['name'].startswith('scope') or mfn['ret'] in (None, 'Builder', 'static', 'self', '?static', '?self'):
                        continue
                    else:
                        return None, False
                else:
                    scope, _ = self.code.method(cur, 'scope' + name[:1].upper() + name[1:])
                    continue
            else:
                owner, mfn = self.code.method(cur, name)
                if mfn is not None and mfn['ret'] and args is not None:
                    cur = self.code.resolve_class(owner, mfn['ret'].lstrip('?'))
                elif args is None:
                    m = re.search(r'(\\?[A-Z][\w\\]*)\s+\$' + re.escape(name) + r'\b', cur.mask)
                    cur = self.code.resolve_class(cur, m.group(1)) if m else None
                else:
                    return None, False
        if cur is not None and cur.fqn in self.models:
            return self.models[cur.fqn], via_relation
        return None, False

    def can_match(self, t, where, w, state) -> bool:
        """False when the row of this insert is known to be outside the WHERE rule of the index (an AND of plain tests)."""
        e = re.sub(r"=\s*ANY\s*\(\s*\(?\s*ARRAY\[((?:'(?:[^']|'')*'|[^\]'])*)\]\s*\)?\s*\)", lambda m: 'IN (' + m.group(1) + ')', where)
        e = re.sub(r"<>\s*ALL\s*\(\s*\(?\s*ARRAY\[((?:'(?:[^']|'')*'|[^\]'])*)\]\s*\)?\s*\)", lambda m: 'NOT IN (' + m.group(1) + ')', e)
        if re.search(r'\bOR\b', re.sub(r"'(?:[^']|'')*'", '', e)):
            return True
        cols = self.schema.tables[t]['columns']
        for col in cols:
            given = col in w['entries']
            known = state.get(col) if given else None
            default = cols[col]['default']
            c = re.escape(col)
            m = re.search(r'\(?\b' + c + r"\)?\s*(=|<>|!=)\s*'((?:[^']|'')*)'", e)
            if m and known:
                ok = [v for v in known if (v == m.group(2)) == (m.group(1) == '=')]
                if not ok:
                    return False
            if m and not given and default is not None:
                d = re.match(r"'((?:[^']|'')*)'", default)
                if d and (d.group(1) == m.group(2)) != (m.group(1) == '='):
                    return False
            m = re.search(r'\(?\b' + c + r"\)?\s*(NOT )?IN \(([^)]*)\)", e)
            if m and known:
                vals = sr.sql_values(m.group(2))
                ok = [v for v in known if (v in vals) != bool(m.group(1))]
                if not ok:
                    return False
            if m and not given and default is not None:
                d = re.match(r"'((?:[^']|'')*)'", default)
                if d and (d.group(1) in sr.sql_values(m.group(2))) == bool(m.group(1)):
                    return False
            if not given:
                if re.search(r'\b' + c + r'\s+IS NOT NULL', e) and default is None:
                    return False
                if cols[col]['type'].startswith('bool') and default in ('false', 'FALSE') and re.search(r'(?:^|AND\s+|\()\s*' + c + r'\s*(?:=\s*true\s*)?(?:\)|AND|$)', e):
                    return False
        return True

    def table_arg(self, f, fn, args):
        first = args.split(',')[0]
        vals, dyn = self.ev(f, fn, first, 0)
        if len(vals) == 1 and not dyn:
            t = next(iter(vals)).split(' as ')[0].strip()
            return t if t in self.schema.tables else None
        return None

    def func_at_cached(self, f, pos):
        return f.func_at(pos)

    # ---------------------------------------------------------------- writes
    def array_entries(self, f, fn, a, b, depth=0):
        """(entries {key: (expr_start, expr_end)}, closed) of the array expression src[a:b]; None when it is not an array."""
        src, mask = f.src, f.mask
        while a < b and src[a].isspace():
            a += 1
        while b > a and src[b - 1].isspace():
            b -= 1
        if a >= b:
            return None
        if mask[a] == '[' and match_fwd(mask, a) == b - 1:
            entries, closed, rows = {}, True, []
            for (x, y) in split_args(src, mask, a + 1, b - 1):
                arrow = self.top_find(mask, '=>', x, y)
                if arrow < 0:
                    piece = src[x:y].strip()
                    if piece.startswith('['):
                        sub = self.array_entries(f, fn, x, y, depth + 1)
                        if sub:
                            rows.append(sub)
                            continue
                    closed = False
                    continue
                k = src[x:arrow].strip()
                km = re.fullmatch(r"'([A-Za-z_0-9]+)'", k)
                if km:
                    entries[km.group(1)] = (f, fn, arrow + 2, y)
                else:
                    closed = False
            if rows and not entries:
                merged = {}
                for (e2, c2) in rows:
                    merged.update(e2)
                    closed = closed and c2
                return merged, closed
            return entries, closed
        m = re.fullmatch(r'\$(\w+)', src[a:b])
        if m and fn is not None and depth < 2:
            bo, bc = fn['body']
            entries, closed, found = {}, True, False
            for am in re.finditer(r'\$' + re.escape(m.group(1)) + r'\s*=(?![=>])\s*', mask[bo:a]):
                start = bo + am.end()
                end = self.statement_end(mask, start, bc)
                sub = self.array_entries(f, fn, start, end, depth + 1)
                if sub is None:
                    closed = False
                    continue
                found = True
                entries.update(sub[0])
                closed = closed and sub[1]
            for am in re.finditer(r'\$' + re.escape(m.group(1)) + r"\[\s*'(\w+)'\s*\]\s*=(?![=>])\s*", src[bo:bc]):
                start = bo + am.end()
                end = self.statement_end(mask, start, bc)
                entries[am.group(1)] = (f, fn, start, end)
                found = True
            # rows pushed one by one: $rows[] = [...]
            pushes = list(re.finditer(r'\$' + re.escape(m.group(1)) + r'\[\s*\]\s*=(?![=>])\s*', mask[bo:bc]))
            for am in pushes:
                start = bo + am.end()
                end = self.statement_end(mask, start, bc)
                sub = self.array_entries(f, fn, start, end, depth + 1)
                if sub is None or not sub[0]:
                    closed = False
                    continue
                found = True
                entries.update(sub[0])
                closed = closed and sub[1]
            if not entries or re.search(r'\$' + re.escape(m.group(1)) + r'\s*(?:\+=|=\s*array_|=\s*\$)', mask[bo:bc]) \
                    or re.search(r'&\s*\$' + re.escape(m.group(1)) + r'\b|foreach\s*\([^)]*\bas\b[^)]*\$' + re.escape(m.group(1)) + r'\b', mask[fn['sig'][0]:bc]):
                closed = False
            if any(n == m.group(1) for _, n in fn['params']):
                closed = False
            return (entries, closed) if found else ({}, False)
        return {}, False

    def collect(self):
        methods = '|'.join(sorted(INSERTS | UPDATES))
        for f in self.code.files:
            for m in re.finditer(r'(->|::)(' + methods + r')\s*\(', f.mask):
                method = m.group(2)
                po = m.end() - 1
                pc = match_fwd(f.mask, po)
                if pc < 0:
                    continue
                args = split_args(f.src, f.mask, po + 1, pc)
                if not args:
                    continue
                fn = f.func_at(m.start())
                use = args[:2] if method in TWO_ARRAYS else args[:1]
                entries, closed, is_array = {}, True, False
                for (a, b) in use:
                    got = self.array_entries(f, fn, a, b)
                    if got is None:
                        closed = False
                        continue
                    is_array = True
                    entries.update(got[0])
                    closed = closed and got[1]
                if not is_array or (not entries and not closed):
                    if not entries:
                        continue
                table, via_rel = self.receiver(f, m.start())
                self.writes.append({'file': f, 'pos': m.start(), 'method': method, 'table': table, 'entries': entries,
                                    'closed': closed, 'insert': method in INSERTS, 'via_relation': via_rel, 'fn': fn})
            for m in re.finditer(r'\bnew\s+(\\?[\w\\]+)\s*\(\s*\[', f.mask):
                cls = self.code.resolve_class(f, m.group(1))
                if cls is None or cls.fqn not in self.models:
                    continue
                po = f.mask.find('(', m.start())
                pc = match_fwd(f.mask, po)
                fn = f.func_at(m.start())
                got = self.array_entries(f, fn, po + 1, pc)
                if got:
                    self.writes.append({'file': f, 'pos': m.start(), 'method': 'new', 'table': self.models[cls.fqn], 'entries': got[0],
                                        'closed': False, 'insert': False, 'via_relation': False, 'fn': fn})
            # $model->column = value;
            for m in re.finditer(r'\$(\w+)->(\w+)\s*=(?![=>])\s*', f.mask):
                fn = f.func_at(m.start())
                if fn is None:
                    continue
                typ = self.var_type(f, fn, m.group(1))
                if typ is None or typ.fqn not in self.models:
                    continue
                end = self.statement_end(f.mask, m.end(), fn['body'][1])
                self.writes.append({'file': f, 'pos': m.start(), 'method': 'set', 'table': self.models[typ.fqn],
                                    'entries': {m.group(2): (f, fn, m.end(), end)}, 'closed': False, 'insert': False,
                                    'via_relation': False, 'fn': fn})
            # protected $attributes = [...]
            if f.fqn in self.models:
                m = re.search(r'protected\s+\$attributes\s*=\s*\[', f.mask)
                if m:
                    o = m.end() - 1
                    c = match_fwd(f.mask, o)
                    got = self.array_entries(f, None, o, c + 1)
                    if got:
                        self.writes.append({'file': f, 'pos': m.start(), 'method': '$attributes', 'table': self.models[f.fqn],
                                            'entries': got[0], 'closed': False, 'insert': False, 'via_relation': False, 'fn': None})

    # ---------------------------------------------------------------- the report
    def run(self, only_table=None):
        self.collect()
        closed_cols = defaultdict(dict)   # table -> column -> [(rule, values, nullable)]
        for t, r in self.rules.items():
            for name, c in r['closed_lists'].items():
                closed_cols[t].setdefault(c['column'], []).append((name, c['values'], c['nullable'], c['source']))
        col_tables = defaultdict(set)
        for t, cols in closed_cols.items():
            for c in cols:
                col_tables[c].add(t)

        A, unattributed = [], []
        written = defaultdict(set)   # (table, column) -> values
        unread = defaultdict(int)
        for w in self.writes:
            for col, (f, fn, a, b) in w['entries'].items():
                t = w['table']
                if t is not None and col in closed_cols.get(t, {}):
                    vals, dyn = self.ev(f, fn, f.src[a:b], 0, a)
                    vals.discard('')   # the fallback of `?? ''`: a value that was not given
                    if dyn:
                        unread[(t, col)] += 1
                    written[(t, col)] |= vals
                    for (rule, allowed, nullable, source) in closed_cols[t][col]:
                        for v in sorted(vals - set(allowed)):
                            A.append({'table': t, 'column': col, 'value': v, 'rule': rule, 'rule_source': source,
                                      'allowed': allowed, 'at': '%s:%d' % (w['file'].rel, w['file'].line(w['pos'])),
                                      'how': w['method']})
                elif t is None and col in col_tables:
                    vals, dyn = self.ev(f, fn, f.src[a:b], 0, a)
                    cands = [x for x in col_tables[col] if any(self.mentions(w['file'], mf.cls) for mf in self.table_models.get(x, []))
                             or ("'" + x + "'") in w['file'].src]
                    if not cands or not vals:
                        continue
                    fits = [x for x in cands if all(vals <= set(al) for (_, al, _, _) in closed_cols[x][col])]
                    if not fits:
                        unattributed.append({'column': col, 'values': sorted(vals), 'tables': sorted(cands),
                                             'at': '%s:%d' % (w['file'].rel, w['file'].line(w['pos'])), 'how': w['method']})
                    elif len(cands) == 1:
                        written[(cands[0], col)] |= vals

        # model constants named after the column
        consts_bad = []
        for t, cols in closed_cols.items():
            for mf in self.table_models.get(t, []):
                for cname, expr in mf.consts().items():
                    for col, rules in cols.items():
                        prefix = col.upper() + '_'
                        if cname.startswith(prefix):
                            vals, dyn = self.ev(mf, None, expr, 0)
                            if len(vals) == 1 and not expr.strip().startswith('['):
                                written[(t, col)] |= set()  # a constant is not a write
                                for (rule, allowed, _, source) in rules:
                                    for v in vals - set(allowed):
                                        consts_bad.append({'table': t, 'column': col, 'value': v, 'rule': rule,
                                                           'at': '%s (const %s)' % (mf.rel, cname)})

        B = []
        for t, cols in closed_cols.items():
            for col, rules in cols.items():
                consts = set()
                for mf in self.table_models.get(t, []):
                    for cname, expr in mf.consts().items():
                        v, _ = self.ev(mf, None, expr, 0)
                        consts |= v
                for (rule, allowed, _, _) in rules:
                    missing = [v for v in allowed if v not in written[(t, col)]]
                    if missing:
                        B.append({'table': t, 'column': col, 'rule': rule, 'never_written': missing,
                                  'named_by_a_model_constant': [v for v in missing if v in consts],
                                  'writes_not_read': unread[(t, col)]})

        # C: partial unique indexes
        C = []
        for t, r in self.rules.items():
            for name, u in r['partial_uniques'].items():
                where = sr.strip_casts(u['where'])
                cols_in_where = set(re.findall(r'\b([a-z_][a-z_0-9]*)\b', re.sub(r"'(?:[^']|'')*'", '', where))) & set(self.schema.tables[t]['columns'])
                state_cols = sorted(c for c in cols_in_where if c != 'deleted_at')
                only_live = not state_cols
                for w in self.writes:
                    if w['table'] != t or not w['insert'] or w['method'] in ('firstOrCreate', 'updateOrCreate', 'updateOrInsert', 'upsert', 'createOrFirst', 'insertOrIgnore'):
                        continue
                    f, fn = w['file'], w['fn']
                    guard = False
                    if fn is not None:
                        before = f.mask[fn['body'][0]:w['pos']]
                        names = [mf.cls for mf in self.table_models.get(t, [])]
                        for nm in names:
                            if re.search(r'\b' + re.escape(nm) + r'::', before):
                                guard = True
                        if ("'" + t + "'") in f.src[fn['body'][0]:w['pos']]:
                            guard = True
                    state = {}
                    for c in state_cols:
                        if c in w['entries']:
                            ff, ffn, a, b = w['entries'][c]
                            got = self.ev(ff, ffn, ff.src[a:b], 0, a)
                            state[c] = None if got[1] else sorted(got[0])
                    if not self.can_match(t, where, w, state):
                        continue
                    C.append({'table': t, 'index': name, 'columns': u['columns'], 'where': u['where'], 'only_live_rows': only_live,
                              'at': '%s:%d' % (f.rel, f.line(w['pos'])), 'how': w['method'],
                              'reads_the_table_first': guard, 'state_at_insert': state})

        # D: inserts that leave out a required column
        D = []
        d_checked = 0
        for w in self.writes:
            t = w['table']
            if t is None or not w['insert'] or not w['closed'] or w['method'] in ('upsert',):
                continue
            d_checked += 1
            required = set(self.rules[t]['required'])
            auto = {'id', 'created_at', 'updated_at', 'seq'}
            for mf in self.table_models.get(t, []):
                m = re.search(r'protected\s+\$attributes\s*=\s*\[', mf.mask)
                if m:
                    c = match_fwd(mf.mask, m.end() - 1)
                    auto |= set(re.findall(r"'([a-z_0-9]+)'\s*=>", mf.src[m.end():c]))
                for fn in mf.functions:
                    if fn['name'] in ('boot', 'booted') or fn['name'].startswith('boot'):
                        body = mf.src[fn['body'][0]:fn['body'][1]]
                        auto |= set(re.findall(r'->([a-z_0-9]+)\s*(?:\?\?)?=', body)) | set(re.findall(r"'([a-z_0-9]+)'", body))
                for tr in mf.traits:
                    tf = self.code.resolve_class(mf, tr)
                    if tf:
                        auto |= set(re.findall(r'->([a-z_0-9]+)\s*(?:\?\?)?=(?!=)', tf.src)) | set(re.findall(r"'([a-z_0-9]+)'", tf.src))
            if w['method'] in ('insert', 'insertOrIgnore', 'insertGetId', 'updateOrInsert') and '::table' in w['file'].mask[max(0, w['pos'] - 300):w['pos']]:
                auto = {'seq'}
            missing = sorted(required - set(w['entries']) - auto)
            if w['via_relation']:
                missing = [c for c in missing if not (c.endswith('_id') or c.endswith('_type'))]
            if missing:
                D.append({'table': t, 'missing': missing, 'at': '%s:%d' % (w['file'].rel, w['file'].line(w['pos'])), 'how': w['method']})

        values = sv.Values(self, mask_strings, match_fwd, split_args)
        D2 = values.explicit_nulls()
        FK = values.foreign_keys()
        LEN = values.lengths()
        RNG = values.ranges()
        if only_table:
            D2, FK, LEN, RNG = ([x for x in rows if x['table'] == only_table] for rows in (D2, FK, LEN, RNG))
            A = [x for x in A if x['table'] == only_table]
            B = [x for x in B if x['table'] == only_table]
            C = [x for x in C if x['table'] == only_table]
            D = [x for x in D if x['table'] == only_table]
            unattributed = [x for x in unattributed if only_table in x['tables']]
            consts_bad = [x for x in consts_bad if x['table'] == only_table]
        covered = sorted({w['table'] for w in self.writes if w['table']})
        return {
            'counts': {
                'tables': len(self.rules),
                'checks': sum(r['checks'] for r in self.rules.values()),
                'closed_lists': sum(len(r['closed_lists']) for r in self.rules.values()),
                'partial_uniques': sum(len(r['partial_uniques']) for r in self.rules.values()),
                'required_columns': sum(len(r['required']) for r in self.rules.values()),
                'models': len(self.models), 'writes_read': len(self.writes),
                'writes_with_a_table': sum(1 for w in self.writes if w['table']),
                'tables_with_a_write': len(covered), 'inserts_checked_for_required_columns': d_checked,
                'inserts_checked_against_partial_uniques': len(C),
                'tables_with_a_closed_list_and_a_write': len([t for t in covered if self.rules[t]['closed_lists']]),
                'not_null_columns': sum(1 for tb in self.schema.tables.values() for c in tb['columns'].values() if c['notnull']),
                'foreign_keys': sum(len(tb['fks']) for tb in self.schema.tables.values()),
                'varchar_columns': sum(1 for tb in self.schema.tables.values() for c in tb['columns'].values() if c['len']),
                'range_rules': values.range_rules,
                'writes_to_a_not_null_column_read_for_null': values.read['D2'],
                'writes_to_a_foreign_key_read': values.read['FK'], 'writes_to_a_foreign_key_not_read': values.read['FK_not_read'],
                'writes_to_a_varchar_read': values.read['LEN'], 'free_text_writes_to_a_varchar': values.read['LEN_free_text'],
                'free_text_writes_with_no_rule_in_the_file': values.read['LEN_no_rule'],
                'writes_to_a_range_column_read': values.read['RNG'], 'writes_to_a_range_column_not_read': values.read['RNG_not_read'],
            },
            'D2_explicit_null': D2, 'FK_not_a_row': FK, 'LEN_too_long': LEN, 'RNG_out_of_range': RNG,
            'A_refused_values': A, 'A_constants': consts_bad, 'A_unattributed': unattributed,
            'B_never_written': B, 'C_partial_unique_inserts': C, 'D_missing_required': D,
            'models_without_a_table': self.unmapped_models,
            'statements_not_read': [list(x) for x in self.schema.unparsed],
        }


def key_of(kind: str, x: dict) -> str:
    if kind == 'A':
        return 'A|%s.%s=%s|%s' % (x['table'], x['column'], x['value'], x['at'].rsplit(':', 1)[0])
    if kind == 'AC':
        return 'AC|%s.%s=%s' % (x['table'], x['column'], x['value'])
    if kind == 'AU':
        return 'AU|%s=%s|%s' % (x['column'], ','.join(x['values']), x['at'].rsplit(':', 1)[0])
    if kind == 'C':
        return 'C|%s|%s' % (x['index'], x['at'].rsplit(':', 1)[0])
    if kind == 'D2':
        return 'D2|%s.%s|%s' % (x['table'], x['column'], x['at'].rsplit(':', 1)[0])
    if kind == 'FK':
        return 'FK|%s.%s|%s' % (x['table'], x['column'], x['at'].rsplit(':', 1)[0])
    if kind == 'LEN':
        return 'LEN|%s.%s|%s' % (x['table'], x['column'], x['at'].rsplit(':', 1)[0])
    if kind == 'RNG':
        return 'RNG|%s=%s|%s' % (x['rule'], x['value'], x['at'].rsplit(':', 1)[0])
    return 'D|%s|%s|%s' % (x['table'], ','.join(x['missing']), x['at'].rsplit(':', 1)[0])


MUST_FIND = [
    # (migration left out, class, table, column, file): the defect the first set missed (found by hand, 2026-12-19).
    ('2027_01_14_150000_candidacies_residency_attested_may_be_empty', 'D2_explicit_null', 'candidacies', 'residency_attested_at',
     'app/Domain/Forms/Handlers/CandidacyRegistration.php'),
]


def self_check() -> int:
    """The auditor reads the rules as they were before a fix, and must report the defect the fix closed."""
    failed = 0
    for (migration, name, table, column, file) in MUST_FIND:
        result = Auditor(without=(migration,)).run(table)
        hits = [x for x in result[name] if x['column'] == column and x['at'].startswith(file + ':')]
        today = [x for x in Auditor().run(table)[name] if x['column'] == column and x['at'].startswith(file + ':')]
        ok = bool(hits) and not today
        failed += 0 if ok else 1
        print('%s  %s.%s at %s, rules without %s: %s; rules of today: %s' % (
            'ok  ' if ok else 'FAIL', table, column, hits[0]['at'] if hits else file, migration,
            'reported (%s)' % hits[0]['level'] if hits else 'NOT reported', 'reported' if today else 'not reported'))
    return 1 if failed else 0


def main(argv):
    if '--self-check' in argv:
        return self_check()
    only = argv[argv.index('--table') + 1] if '--table' in argv else None
    result = Auditor().run(only)
    reviewed = json.loads(REVIEWED.read_text(encoding='utf-8')) if REVIEWED.exists() else {}
    verdicts = reviewed.get('verdicts', {})

    def verdict(kind, x):
        return verdicts.get(key_of(kind, x))

    open_a = 0
    open_v = 0
    for kind, name in (('A', 'A_refused_values'), ('AC', 'A_constants'), ('AU', 'A_unattributed'), ('C', 'C_partial_unique_inserts'), ('D', 'D_missing_required'),
                       ('D2', 'D2_explicit_null'), ('FK', 'FK_not_a_row'), ('LEN', 'LEN_too_long'), ('RNG', 'RNG_out_of_range')):
        for x in result[name]:
            x['key'] = key_of(kind, x)
            x['verdict'] = verdict(kind, x)
            if kind in ('A', 'AC', 'AU') and x['verdict'] is None:
                open_a += 1
            if kind in ('D2', 'FK', 'LEN', 'RNG') and x['verdict'] is None:
                open_v += 1
    result['counts']['class_A_without_a_verdict'] = open_a
    result['counts']['class_D2_FK_LEN_RNG_without_a_verdict'] = open_v
    open_a += open_v
    if '--json' in argv:
        print(json.dumps(result, indent=1, sort_keys=True))
        return 1 if ('--strict' in argv and open_a) else 0
    c = result['counts']
    print('Rules read: %(tables)d tables, %(checks)d CHECK (%(closed_lists)d closed value lists), %(partial_uniques)d partial unique indexes, %(required_columns)d NOT NULL columns without a default.' % c)
    print('Inserts checked for a left-out NOT NULL column: %(inserts_checked_for_required_columns)d.' % c)
    print('Also read: %(not_null_columns)d NOT NULL columns, %(foreign_keys)d foreign keys, %(varchar_columns)d varchar(n) columns, %(range_rules)d number ranges of a CHECK.' % c)
    print('Writes read for an explicit null: %(writes_to_a_not_null_column_read_for_null)d. Foreign key writes read: %(writes_to_a_foreign_key_read)d (not read: %(writes_to_a_foreign_key_not_read)d). '
          'Varchar writes read: %(writes_to_a_varchar_read)d (free text: %(free_text_writes_to_a_varchar)d, of them with no rule in the file: %(free_text_writes_with_no_rule_in_the_file)d). '
          'Range writes read: %(writes_to_a_range_column_read)d (not read: %(writes_to_a_range_column_not_read)d).' % c)
    print('Code read: %(models)d models, %(writes_read)d writes (%(writes_with_a_table)d with a known table), %(tables_with_a_write)d tables written, %(tables_with_a_closed_list_and_a_write)d of them with a closed value list.' % c)

    def show(title, rows, fmt, kinds_open_only=False):
        todo = [x for x in rows if x.get('verdict') is None]
        done = [x for x in rows if x.get('verdict') is not None]
        print('\n== %s: %d (%d with a verdict, %d to read)' % (title, len(rows), len(done), len(todo)))
        for x in (todo if kinds_open_only and '--all' not in argv else rows):
            print('  ' + fmt(x) + ('' if x.get('verdict') is None else '\n      verdict: ' + x['verdict']))

    show('A  values the code writes that a CHECK refuses', result['A_refused_values'],
         lambda x: "%(table)s.%(column)s = '%(value)s' at %(at)s (%(how)s); rule %(rule)s [%(rule_source)s]" % x)
    show('A  model constants outside the value list of their column', result['A_constants'],
         lambda x: "%(table)s.%(column)s = '%(value)s' at %(at)s; rule %(rule)s" % x)
    show('A  writes with no known table whose value fits no candidate table', result['A_unattributed'],
         lambda x: "%s = %s at %s (%s); candidate tables %s" % (x['column'], x['values'], x['at'], x['how'], ', '.join(x['tables'])))
    if '--notes' in argv or only:
        print('\n== B  rule values no code writes (a note): %d rules' % len(result['B_never_written']))
        for x in result['B_never_written']:
            print('  %s.%s: %s%s' % (x['table'], x['column'], x['never_written'],
                                     ' (%d writes not read)' % x['writes_not_read'] if x['writes_not_read'] else ''))
    else:
        print('\n== B  rule values no code writes (a note): %d rules, %d values. Listed with --notes.'
              % (len(result['B_never_written']), sum(len(x['never_written']) for x in result['B_never_written'])))
    state = [x for x in result['C_partial_unique_inserts'] if not x['only_live_rows']]
    show('C  inserts into a table with a partial unique index on a state (to read by hand)', state,
         lambda x: "%s [%s (%s) WHERE %s] at %s (%s) reads first: %s state: %s" % (x['table'], x['index'], x['columns'], x['where'], x['at'], x['how'], x['reads_the_table_first'], x['state_at_insert']),
         kinds_open_only=True)
    show('D  inserts that leave out a NOT NULL column without a default (to read by hand)', result['D_missing_required'],
         lambda x: "%s misses %s at %s (%s)" % (x['table'], x['missing'], x['at'], x['how']), kinds_open_only=True)
    show('D2 an explicit null written to a NOT NULL column', result['D2_explicit_null'],
         lambda x: "%(level)s: %(table)s.%(column)s at %(at)s (%(how)s, on %(on)s): %(how_null)s; rule %(rule)s (default %(default)s)" % x)
    show('FK a value that is no row of the referenced table', result['FK_not_a_row'],
         lambda x: "%(level)s: %(table)s.%(column)s at %(at)s (%(how)s) writes %(writes)s (%(value)s); rule %(rule)s -> %(references)s [%(rule_source)s]" % x)
    show('LEN a text that can be longer than its column', result['LEN_too_long'],
         lambda x: "%(level)s: %(table)s.%(column)s at %(at)s (%(how)s): %(why)s; rule %(rule)s" % x)
    show('RNG a number constant outside a CHECK range', result['RNG_out_of_range'],
         lambda x: "%(level)s: %(table)s.%(column)s = %(value)s at %(at)s (%(how)s); rule %(rule)s [%(rule_source)s]: %(check)s" % x)
    if result['models_without_a_table']:
        print('\n== models whose table the rules do not hold: %d' % len(result['models_without_a_table']))
        for rel, t in result['models_without_a_table']:
            print('  %s -> %s' % (rel, t))
    print('\nClass A findings without a verdict: %d. Class D2, FK, LEN, RNG findings without a verdict: %d.' % (open_a - open_v, open_v))
    return 1 if ('--strict' in argv and open_a) else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
