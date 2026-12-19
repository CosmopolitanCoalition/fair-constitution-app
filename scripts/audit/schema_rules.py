#!/usr/bin/env python3
"""
The schema rules of a real box, read without a database.

Reads database/schema/pgsql-schema.sql and then every file of database/migrations in order, and
holds for each table: the columns (NOT NULL, default), the CHECK constraints, and the unique rules
(with the WHERE rule of a partial index). A CHECK that is a closed list of values on one column
(status, kind, type, mode, filed_via_form) is read as that list.

Used by scripts/audit/schema_audit.py (the comparison with the code) and by the standing test
tests/Feature/Schema/SchemaRulesAgreeTest.php (through scripts/audit/schema_rules.json).

    python scripts/audit/schema_rules.py            a short count
    python scripts/audit/schema_rules.py --write    writes scripts/audit/schema_rules.json
    python scripts/audit/schema_rules.py --check    fails when schema_rules.json is not current
"""
from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
BASELINE = ROOT / 'database' / 'schema' / 'pgsql-schema.sql'
MIGRATIONS = ROOT / 'database' / 'migrations'
RULES_JSON = Path(__file__).resolve().parent / 'schema_rules.json'

UNKNOWN = '\x00'  # a piece of a statement that PHP builds at run time

CAST = (r'::(?:character varying|timestamp(?:\(\d\))? with(?:out)? time zone|double precision|[a-z_0-9]+)'
        r'(?:\(\d+(?:,\s*\d+)?\))?(?:\[\])?')


# --------------------------------------------------------------------------------------------
# small text tools
# --------------------------------------------------------------------------------------------

def balanced(s: str, start: int, open_ch: str = '(', close_ch: str = ')') -> int:
    """Index of the bracket that closes the one at s[start], or -1. Texts in quotes are skipped."""
    depth = 0
    i = start
    n = len(s)
    quote = None
    while i < n:
        ch = s[i]
        if quote:
            if ch == '\\' and quote != 'sql':
                i += 2
                continue
            if (quote == 'sql' and ch == "'") or (quote != 'sql' and ch == quote):
                quote = None
        elif ch == "'" or ch == '"':
            quote = ch
        elif ch == open_ch:
            depth += 1
        elif ch == close_ch:
            depth -= 1
            if depth == 0:
                return i
        i += 1
    return -1


def sql_balanced(s: str, start: int) -> int:
    depth = 0
    quote = False
    for i in range(start, len(s)):
        ch = s[i]
        if ch == "'":
            quote = not quote
        elif not quote and ch == '(':
            depth += 1
        elif not quote and ch == ')':
            depth -= 1
            if depth == 0:
                return i
    return -1


def split_top(s: str, sep: str = ',') -> list[str]:
    """Splits on sep outside brackets and quotes (SQL quoting)."""
    out, depth, quote, cur = [], 0, False, []
    for ch in s:
        if ch == "'":
            quote = not quote
        elif not quote and ch in '([':
            depth += 1
        elif not quote and ch in ')]':
            depth -= 1
        if ch == sep and depth == 0 and not quote:
            out.append(''.join(cur))
            cur = []
        else:
            cur.append(ch)
    if ''.join(cur).strip():
        out.append(''.join(cur))
    return out


def strip_casts(expr: str) -> str:
    parts = re.split(r"('(?:[^']|'')*')", expr)
    for i in range(0, len(parts), 2):
        parts[i] = re.sub(CAST, '', parts[i])
    return ''.join(parts)


def sql_values(listing: str) -> list[str]:
    return [m.replace("''", "'") for m in re.findall(r"'((?:[^']|'')*)'", listing)]


def closed_list(expr: str | None):
    """
    A CHECK read as a closed list on one column: (column, values, nullable) or None.
    Read: col IN (...), col = ANY (ARRAY[...]), col = 'x', each with or without "col IS NULL OR".
    """
    if expr is None or UNKNOWN in expr:
        return None
    e = strip_casts(expr)
    e = re.sub(r"=\s*ANY\s*\(\s*\(?\s*ARRAY\[((?:'(?:[^']|'')*'|[^\]'])*)\]\s*\)?\s*\)", lambda m: 'IN (' + m.group(1) + ')', e)
    lists: list[str] = []

    def keep(m):
        lists.append(m.group(1))
        return ' IN §%d§' % (len(lists) - 1)

    e = re.sub(r"\s+IN\s*\(((?:'(?:[^']|'')*'|[^()'])*)\)", keep, e, flags=re.I)
    e = e.replace('(', ' ').replace(')', ' ').replace('"', '')
    e = re.sub(r'\s+', ' ', e).strip()
    m = re.fullmatch(r"(?:(\w+) IS NULL OR )?(\w+) IN §(\d+)§(?: OR (\w+) IS NULL)?", e, flags=re.I)
    if m and (m.group(1) in (None, m.group(2))) and (m.group(4) in (None, m.group(2))):
        vals = sql_values(lists[int(m.group(3))])
        if vals and len(vals) == len(split_top(lists[int(m.group(3))])):
            return m.group(2), vals, bool(m.group(1) or m.group(4))
    m = re.fullmatch(r"(?:(\w+) IS NULL OR )?(\w+) = '((?:[^']|'')*)'", e, flags=re.I)
    if m and m.group(1) in (None, m.group(2)):
        return m.group(2), [m.group(3).replace("''", "'")], bool(m.group(1))
    return None


# --------------------------------------------------------------------------------------------
# the schema
# --------------------------------------------------------------------------------------------

class Schema:
    def __init__(self):
        self.tables: dict[str, dict] = {}
        self.index_table: dict[str, str] = {}
        self.unparsed: list[tuple[str, str]] = []  # (file, statement head) a statement not read

    def table(self, name: str, create: bool = False):
        if name not in self.tables and create:
            self.tables[name] = {'columns': {}, 'checks': {}, 'uniques': {}, 'source': {}, 'fks': {}}
        return self.tables.get(name)

    # -- columns --
    def add_column(self, t, name, notnull, default, typ='', length=None):
        tb = self.table(t)
        if tb is not None:
            if length is None:
                length = type_length(typ)
            tb['columns'][name] = {'notnull': bool(notnull), 'default': default, 'type': typ, 'len': length}

    def add_fk(self, t, name, col, ref_table, ref_col, src):
        tb = self.table(t)
        if tb is not None and col in tb['columns']:
            tb['fks'][col] = {'name': name, 'table': ref_table, 'column': ref_col, 'source': src}

    def drop_fk(self, t, name=None, col=None):
        tb = self.table(t)
        if tb is not None:
            for c in [c for c, k in tb['fks'].items() if k['name'] == name or c == col]:
                del tb['fks'][c]

    def drop_table(self, t):
        if t in self.tables:
            for ix in list(self.tables[t]['uniques']):
                self.index_table.pop(ix, None)
            del self.tables[t]

    def add_unique(self, t, name, cols, where, src):
        tb = self.table(t)
        if tb is None:
            return
        tb['uniques'][name] = {'columns': cols, 'where': where, 'source': src}
        self.index_table[name] = t

    def drop_unique(self, name):
        t = self.index_table.pop(name, None)
        if t and t in self.tables:
            self.tables[t]['uniques'].pop(name, None)
        else:
            for tb in self.tables.values():
                tb['uniques'].pop(name, None)

    def add_check(self, t, name, expr, src):
        tb = self.table(t)
        if tb is not None:
            tb['checks'][name] = {'expr': expr, 'source': src}

    def drop_constraint(self, t, name):
        tb = self.table(t)
        if tb is not None:
            self.drop_fk(t, name=name)
            tb['checks'].pop(name, None)
            if name in tb['uniques']:
                tb['uniques'].pop(name)
                self.index_table.pop(name, None)


def type_length(typ: str):
    """The most characters a column of this SQL type holds, or None when the type has no such limit."""
    m = re.match(r'(?:character varying|varchar|character|char|bpchar)\s*\((\d+)\)', typ or '', flags=re.I)
    return int(m.group(1)) if m else None


def parse_column_line(line: str):
    m = re.match(r'"?([a-z_0-9]+)"?\s+(.*)$', line)
    if not m:
        return None
    name, rest = m.group(1), m.group(2)
    if name.upper() in ('CONSTRAINT', 'PRIMARY', 'UNIQUE', 'FOREIGN', 'CHECK', 'EXCLUDE'):
        return None
    notnull = bool(re.search(r'\bNOT NULL\b', rest)) or bool(re.search(r'\bPRIMARY KEY\b', rest))
    d = re.search(r'\bDEFAULT (.+?)(?:\s+NOT NULL|\s+PRIMARY KEY|\s+REFERENCES\b.*|\s+CHECK\b.*)?$', rest)
    default = d.group(1).strip() if d else None
    if re.search(r'\bGENERATED\b', rest) or re.match(r'(big)?serial\b', rest, flags=re.I):
        default = default or 'generated'
    typ = re.split(r'\s+(?:DEFAULT|NOT NULL|GENERATED|PRIMARY|REFERENCES|CHECK)\b', rest)[0].strip()
    return name, notnull, default, typ


def read_create_table(schema: Schema, name: str, body: str, src: str):
    schema.drop_table(name)
    tb = schema.table(name, create=True)
    for raw in split_top(body):
        line = re.sub(r'\s+', ' ', raw).strip()
        if not line:
            continue
        m = re.match(r'CONSTRAINT "?(\S+?)"? CHECK \((.*)\)(?: NOT VALID)?$', line)
        if m:
            schema.add_check(name, m.group(1), m.group(2), src)
            continue
        m = re.match(r'(?:CONSTRAINT "?(\S+?)"? )?(UNIQUE|PRIMARY KEY) \(([^)]*)\)', line)
        if m:
            schema.add_unique(name, m.group(1) or (name + '_' + m.group(2).lower().replace(' ', '_')), m.group(3).replace('"', ''), None, src)
            continue
        col = parse_column_line(line)
        if col:
            schema.add_column(name, *col)
            if re.search(r'\bPRIMARY KEY\b', line):
                schema.add_unique(name, name + '_pkey', col[0], None, src)
            elif re.search(r'\bUNIQUE\b', line):
                schema.add_unique(name, name + '_' + col[0] + '_key', col[0], None, src)
            m = re.search(r'\bCHECK \((.*)\)', line)
            if m:
                schema.add_check(name, name + '_' + col[0] + '_check', m.group(1), src)
    return tb


def read_sql(schema: Schema, sql: str, src: str):
    """Reads the statements of one SQL text (the baseline, or one statement of a migration)."""
    s = sql
    for m in re.finditer(r'CREATE (?:UNLOGGED )?TABLE (?:IF NOT EXISTS )?(?:public\.)?"?([a-z_0-9]+)"?\s*\(', s, flags=re.I):
        end = sql_balanced(s, m.end() - 1)
        if end > 0:
            read_create_table(schema, m.group(1), s[m.end():end], src)
    for m in re.finditer(r'DROP TABLE (?:IF EXISTS )?(?:public\.)?"?([a-z_0-9]+)"?', s, flags=re.I):
        schema.drop_table(m.group(1))
    for m in re.finditer(r'ALTER TABLE (?:IF EXISTS )?(?:ONLY )?(?:public\.)?"?([a-z_0-9\x00]+)"?\s', s, flags=re.I):
        t = m.group(1)
        stop = s.find(';', m.end())
        rest = s[m.end(): stop if stop > 0 else len(s)]
        if UNKNOWN in t:
            schema.unparsed.append((src, re.sub(r'\s+', ' ', s[m.start():m.start() + 140])))
            continue
        for a in re.finditer(r'(ADD CONSTRAINT "?([a-z_0-9\x00]+)"?\s+(CHECK|UNIQUE|PRIMARY KEY)\s*\(|DROP CONSTRAINT (?:IF EXISTS )?"?([a-z_0-9\x00]+)"?'
                             r'|ALTER COLUMN "?([a-z_0-9]+)"?\s+(SET NOT NULL|DROP NOT NULL|SET DEFAULT\s+[^,;]+|DROP DEFAULT|ADD GENERATED|TYPE\s+[a-z ]+(?:\(\d+\))?)'
                             r'|ADD COLUMN (?:IF NOT EXISTS )?("?[a-z_0-9]+"?\s+[^;]*?)(?=,\s*(?:ADD|DROP|ALTER)\b|$)'
                             r'|DROP COLUMN (?:IF EXISTS )?"?([a-z_0-9]+)"?'
                             r'|RENAME COLUMN "?([a-z_0-9]+)"? TO "?([a-z_0-9]+)"?|RENAME TO "?([a-z_0-9]+)"?)', rest, flags=re.I | re.S):
            g = a.groups()
            if g[1]:
                o = a.end() - 1
                c = sql_balanced(rest, o)
                inner = rest[o + 1:c] if c > 0 else None
                if UNKNOWN in g[1]:
                    schema.unparsed.append((src, 'ALTER TABLE %s %s' % (t, re.sub(r'\s+', ' ', a.group(0))[:100])))
                elif g[2].upper() == 'CHECK':
                    schema.add_check(t, g[1], None if inner is None or UNKNOWN in inner else re.sub(r'\s+', ' ', inner).strip(), src)
                else:
                    schema.add_unique(t, g[1], (inner or '').replace('"', ''), None, src)
            elif g[3]:
                schema.drop_constraint(t, g[3])
            elif g[4]:
                col = (schema.table(t) or {'columns': {}})['columns'].get(g[4])
                if col is not None:
                    act = g[5].upper()
                    if act == 'SET NOT NULL':
                        col['notnull'] = True
                    elif act == 'DROP NOT NULL':
                        col['notnull'] = False
                    elif act == 'DROP DEFAULT':
                        col['default'] = None
                    elif act == 'ADD GENERATED':
                        col['default'] = 'identity'  # the database gives the number
                    elif act.startswith('TYPE'):
                        col['type'] = g[5][4:].strip()
                        col['len'] = type_length(col['type'])
                    else:
                        col['default'] = g[5][len('SET DEFAULT'):].strip()
            elif g[6]:
                col = parse_column_line(re.sub(r'\s+', ' ', g[6]).strip())
                if col and schema.table(t) is not None and col[0] not in schema.table(t)['columns']:
                    schema.add_column(t, *col)
            elif g[7]:
                if schema.table(t) is not None:
                    schema.table(t)['columns'].pop(g[7], None)
                    schema.drop_fk(t, col=g[7])
            elif g[8]:
                tb = schema.table(t)
                if tb is not None and g[8] in tb['columns']:
                    tb['columns'][g[9]] = tb['columns'].pop(g[8])
            elif g[10]:
                if t in schema.tables:
                    schema.tables[g[10]] = schema.tables.pop(t)
                    for ix, owner in list(schema.index_table.items()):
                        if owner == t:
                            schema.index_table[ix] = g[10]
    for m in re.finditer(r'ALTER TABLE (?:IF EXISTS )?(?:ONLY )?(?:public\.)?"?([a-z_0-9]+)"?\s+ADD CONSTRAINT "?([a-z_0-9]+)"?\s+FOREIGN KEY\s*\(\s*"?([a-z_0-9]+)"?\s*\)'
                         r'\s*REFERENCES\s+(?:public\.)?"?([a-z_0-9]+)"?\s*\(\s*"?([a-z_0-9]+)"?\s*\)', s, flags=re.I):
        schema.add_fk(m.group(1), m.group(2), m.group(3), m.group(4), m.group(5), src)
    for m in re.finditer(r'CREATE UNIQUE INDEX (?:CONCURRENTLY )?(?:IF NOT EXISTS )?"?([a-z_0-9\x00]+)"?\s+ON\s+(?:ONLY )?(?:public\.)?"?([a-z_0-9\x00]+)"?\s*(?:USING \w+\s*)?\(', s, flags=re.I):
        o = m.end() - 1
        c = sql_balanced(s, o)
        if c < 0 or UNKNOWN in m.group(1) or UNKNOWN in m.group(2):
            schema.unparsed.append((src, re.sub(r'\s+', ' ', s[m.start():m.start() + 140])))
            continue
        tail = s[c + 1:]
        tail = tail[:tail.find(';')] if ';' in tail else tail
        w = re.match(r'\s*(?:NULLS NOT DISTINCT\s*)?WHERE\s+(.*)$', tail, flags=re.I | re.S)
        where = re.sub(r'\s+', ' ', w.group(1)).strip() if w else None
        if where and where.startswith('(') and sql_balanced(where, 0) == len(where) - 1:
            where = where[1:-1]
        schema.add_unique(m.group(2), m.group(1), re.sub(r'\s+', ' ', s[o + 1:c]).replace('"', ''), where, src)
    for m in re.finditer(r'DROP INDEX (?:CONCURRENTLY )?(?:IF EXISTS )?(?:public\.)?"?([a-z_0-9\x00]+)"?', s, flags=re.I):
        if UNKNOWN not in m.group(1):
            schema.drop_unique(m.group(1))


# --------------------------------------------------------------------------------------------
# the migrations (PHP)
# --------------------------------------------------------------------------------------------

def blank_comments(src: str) -> str:
    """The PHP text with comments made blank (same length, same lines). Texts are kept."""
    out = list(src)
    i, n = 0, len(src)
    while i < n:
        ch = src[i]
        if ch in '\'"':
            j = i + 1
            while j < n and src[j] != ch:
                j += 2 if src[j] == '\\' else 1
            i = j + 1
        elif src.startswith('<<<', i):
            m = re.match(r"<<<\s*(['\"]?)(\w+)\1\r?\n", src[i:])
            if not m:
                i += 3
                continue
            e = re.search(r'\n[ \t]*' + m.group(2) + r'\b', src[i + m.end() - 1:])
            i = i + m.end() - 1 + (e.end() if e else 0) if e else n
        elif src.startswith('//', i) or ch == '#' and not src.startswith('#[', i):
            j = src.find('\n', i)
            j = n if j < 0 else j
            for k in range(i, j):
                out[k] = ' '
            i = j
        elif src.startswith('/*', i):
            j = src.find('*/', i + 2)
            j = n if j < 0 else j + 2
            for k in range(i, j):
                if out[k] != '\n':
                    out[k] = ' '
            i = j
        else:
            i += 1
    return ''.join(out)


def php_string(expr: str, consts: dict[str, str]) -> str:
    """The text a PHP string expression makes. A piece built at run time becomes UNKNOWN."""
    out = []
    i, n = 0, len(expr)
    while i < n:
        ch = expr[i]
        if ch.isspace() or ch == '.':
            i += 1
        elif ch == "'":
            j = i + 1
            buf = []
            while j < n and expr[j] != "'":
                if expr[j] == '\\' and j + 1 < n and expr[j + 1] in "'\\":
                    j += 1
                buf.append(expr[j])
                j += 1
            out.append(''.join(buf))
            i = j + 1
        elif ch == '"':
            j = i + 1
            buf = []
            while j < n and expr[j] != '"':
                if expr[j] == '\\' and j + 1 < n:
                    buf.append({'n': '\n', 't': '\t'}.get(expr[j + 1], expr[j + 1]))
                    j += 2
                    continue
                buf.append(expr[j])
                j += 1
            out.append(interpolate(''.join(buf), consts))
            i = j + 1
        elif expr.startswith('<<<', i):
            m = re.match(r"<<<\s*(['\"]?)(\w+)\1\r?\n", expr[i:])
            if not m:
                out.append(UNKNOWN)
                break
            e = re.search(r'\r?\n[ \t]*' + m.group(2) + r'\b', expr[i + m.end() - 1:])
            if not e:
                out.append(UNKNOWN)
                break
            body = expr[i + m.end(): i + m.end() - 1 + e.start()]
            out.append(body if m.group(1) == "'" else interpolate(body, consts))
            i = i + m.end() - 1 + e.end()
        else:
            m = re.match(r'(?:self|static)::([A-Z_0-9]+)', expr[i:])
            if m and m.group(1) in consts:
                out.append(consts[m.group(1)])
                i += m.end()
                continue
            m = re.match(r'\$(\w+)(?![\w\[(]|->)', expr[i:])
            if m and ('$' + m.group(1)) in consts:
                out.append(consts['$' + m.group(1)])
                i += m.end()
                continue
            # anything else (a variable, a call): unknown up to the next top-level dot
            depth = 0
            j = i
            while j < n:
                c = expr[j]
                if c in '([':
                    depth += 1
                elif c in ')]':
                    depth -= 1
                elif c in '\'"' and depth == 0:
                    break
                elif c == '.' and depth == 0 and not expr[j - 1].isdigit():
                    break
                j += 1
            out.append(UNKNOWN)
            i = max(j, i + 1)
    return ''.join(out)


def interpolate(s: str, consts: dict[str, str]) -> str:
    def one(m):
        name = m.group(1) or m.group(2)
        return consts.get('$' + name, UNKNOWN) if name else UNKNOWN
    return re.sub(r'\{\$(\w+)\}|\$(\w+)(?![\w\[]|->)|\{\$[^}]*\}|\$\w+(?:->\w+)?', one, s)


COLUMN_METHODS = {
    'uuid', 'foreignUuid', 'foreignId', 'string', 'char', 'text', 'longText', 'mediumText', 'integer', 'unsignedInteger',
    'smallInteger', 'unsignedSmallInteger', 'tinyInteger', 'unsignedTinyInteger', 'bigInteger', 'unsignedBigInteger',
    'boolean', 'timestampTz', 'timestamp', 'dateTimeTz', 'dateTime', 'date', 'json', 'jsonb', 'decimal', 'float', 'double',
    'binary', 'ulid', 'time', 'timeTz', 'year', 'ipAddress', 'macAddress', 'geometry', 'geography', 'enum',
}
GENERATED = {'id', 'bigIncrements', 'increments'}


def read_blueprint(schema: Schema, table: str, body: str, src: str, creating: bool):
    for m in re.finditer(r'\$\w+->(\w+)\(', body):
        method = m.group(1)
        o = m.end() - 1
        c = balanced(body, o)
        if c < 0:
            continue
        args = body[o + 1:c]
        stop = body.find(';', c)
        chain = body[c + 1: stop if stop > 0 else len(body)]
        first = re.match(r"\s*'([a-z_0-9]+)'", args)
        nullable = '->nullable(' in chain
        default = None
        d = re.search(r'->default\(', chain)
        if d:
            dc = balanced(chain, d.end() - 1)
            default = chain[d.end():dc].strip() if dc > 0 else 'set'
        if '->useCurrent(' in chain:
            default = 'CURRENT_TIMESTAMP'
        length = None
        if method in ('string', 'char') and first:
            ln = re.match(r"\s*'[a-z_0-9]+'\s*,\s*(\d+)", args)
            length = int(ln.group(1)) if ln else (255 if re.fullmatch(r"\s*'[a-z_0-9]+'\s*", args) else None)
        if method in COLUMN_METHODS and first:
            if '->change(' in chain:
                col = (schema.table(table) or {'columns': {}})['columns'].get(first.group(1))
                if col is not None:
                    col['notnull'] = not nullable
                    if default is not None:
                        col['default'] = default
                    if method in ('string', 'char'):
                        col['len'] = length
                continue
            tb = schema.table(table)
            if tb is not None and (creating or first.group(1) not in tb['columns']):
                schema.add_column(table, first.group(1), not nullable, default, method, length)
                fk = re.search(r"->constrained\(\s*(?:'([a-z_0-9]+)')?", chain)
                on = re.search(r"->references\(\s*'([a-z_0-9]+)'\s*\)\s*->on\(\s*'([a-z_0-9]+)'", chain)
                if fk:
                    ref = fk.group(1) or plural_table(first.group(1))
                    schema.add_fk(table, '%s_%s_foreign' % (table, first.group(1)), first.group(1), ref, 'id', src)
                elif on:
                    schema.add_fk(table, '%s_%s_foreign' % (table, first.group(1)), first.group(1), on.group(2), on.group(1), src)
            if '->primary(' in chain:
                schema.add_unique(table, table + '_pkey', first.group(1), None, src)
            if '->unique(' in chain:
                schema.add_unique(table, '%s_%s_unique' % (table, first.group(1)), first.group(1), None, src)
        elif method in GENERATED:
            schema.add_column(table, first.group(1) if first else 'id', True, 'generated', method)
        elif method in ('timestampsTz', 'timestamps', 'nullableTimestamps', 'nullableTimestampsTz'):
            for col in ('created_at', 'updated_at'):
                schema.add_column(table, col, False, None, method)
        elif method in ('softDeletesTz', 'softDeletes'):
            schema.add_column(table, first.group(1) if first else 'deleted_at', False, None, method)
        elif method in ('morphs', 'uuidMorphs', 'nullableMorphs', 'nullableUuidMorphs') and first:
            for suffix in ('_type', '_id'):
                schema.add_column(table, first.group(1) + suffix, not method.startswith('nullable'), None, method)
        elif method == 'rememberToken':
            schema.add_column(table, 'remember_token', False, None, method)
        elif method in ('unique', 'primary'):
            cols = ', '.join(re.findall(r"'([a-z_0-9]+)'", args.split(']')[0] if '[' in args else args.split(',')[0]))
            named = re.search(r"\]\s*,\s*'([a-z_0-9]+)'", args) or (re.match(r"\s*'[a-z_0-9]+'\s*,\s*'([a-z_0-9]+)'", args))
            name = named.group(1) if named else '%s_%s_%s' % (table, cols.replace(', ', '_'), 'unique' if method == 'unique' else 'primary')
            schema.add_unique(table, name, cols, None, src)
        elif method == 'foreign' and first:
            on = re.search(r"->references\(\s*'([a-z_0-9]+)'\s*\)\s*->on\(\s*'([a-z_0-9]+)'", chain)
            if on:
                schema.add_fk(table, '%s_%s_foreign' % (table, first.group(1)), first.group(1), on.group(2), on.group(1), src)
        elif method == 'dropForeign':
            for col in re.findall(r"'([a-z_0-9]+)'", args):
                schema.drop_fk(table, name=col, col=col)
        elif method in ('dropUnique', 'dropPrimary', 'dropIndex'):
            if first:
                schema.drop_unique(first.group(1))
            else:
                cols = re.findall(r"'([a-z_0-9]+)'", args)
                schema.drop_unique('%s_%s_unique' % (table, '_'.join(cols)))
        elif method == 'dropColumn':
            tb = schema.table(table)
            for col in re.findall(r"'([a-z_0-9]+)'", args):
                if tb is not None:
                    tb['columns'].pop(col, None)
                    schema.drop_fk(table, col=col)
        elif method == 'renameColumn':
            names = re.findall(r"'([a-z_0-9]+)'", args)
            tb = schema.table(table)
            if tb is not None and len(names) == 2 and names[0] in tb['columns']:
                tb['columns'][names[1]] = tb['columns'].pop(names[0])
        elif method in ('dropSoftDeletes', 'dropSoftDeletesTz'):
            tb = schema.table(table)
            if tb is not None:
                tb['columns'].pop('deleted_at', None)
        elif method in ('dropTimestamps', 'dropTimestampsTz'):
            tb = schema.table(table)
            if tb is not None:
                tb['columns'].pop('created_at', None)
                tb['columns'].pop('updated_at', None)


def plural_table(column: str) -> str:
    """The table `constrained()` names for a column: user_id -> users, category_id -> categories."""
    word = column[:-3] if column.endswith('_id') else column
    if re.search(r'[^aeiou]y$', word):
        return word[:-1] + 'ies'
    if re.search(r'(s|x|z|ch|sh)$', word):
        return word + 'es'
    return word + 's'


def without_down(src: str) -> str:
    m = re.search(r'public function down\s*\([^)]*\)\s*(?::\s*\w+\s*)?\{', src)
    if not m:
        return src
    end = balanced(src, m.end() - 1, '{', '}')
    return src[:m.start()] + (' ' * ((end if end > 0 else len(src)) - m.start())) + (src[end:] if end > 0 else '')


def read_migration(schema: Schema, path: Path):
    src = without_down(blank_comments(path.read_text(encoding='utf-8')))
    name = path.name
    consts = {}
    for m in re.finditer(r"const\s+([A-Z_0-9]+)\s*=\s*('(?:[^'\\]|\\.)*'|\"(?:[^\"\\]|\\.)*\")\s*;", src):
        consts[m.group(1)] = php_string(m.group(2), {})
    # A loop over a fixed list of names: foreach (self::TABLES as $table) { Schema::table($table, ...); DB::statement('... "'.$table.'" ...'); }
    lists = {}
    for m in re.finditer(r"const\s+([A-Z_0-9]+)\s*=\s*\[((?:\s*'[a-z_0-9]+'\s*,?)+)\]\s*;", src):
        lists[m.group(1)] = re.findall(r"'([a-z_0-9]+)'", m.group(2))
    loops = []
    for m in re.finditer(r"foreach\s*\(\s*(?:(?:self|static)::([A-Z_0-9]+)|\[((?:\s*'[a-z_0-9]+'\s*,?)+)\])\s+as\s+\$(\w+)\s*\)\s*\{", src):
        values = lists.get(m.group(1)) if m.group(1) else re.findall(r"'([a-z_0-9]+)'", m.group(2))
        end = balanced(src, m.end() - 1, '{', '}')
        if values and end > 0:
            loops.append((m.end(), end, '$' + m.group(3), values))

    def turns(pos):
        """The values of the loop variables at a place of the file: one dict per turn of the loops around it."""
        out = [dict(consts)]
        for (a, b, var, values) in loops:
            if a <= pos < b:
                out = [dict(d, **{var: v}) for d in out for v in values]
        return out

    ops = []
    for m in re.finditer(r"Schema::(create|table)\(\s*(?:'([a-z_0-9]+)'|(\$\w+))\s*,", src):
        b = src.find('{', m.end())
        arrow = re.match(r'\s*fn\s*\([^)]*\)\s*=>', src[m.end():])
        if arrow:
            c = balanced(src, src.find('(', m.start()))
            body = src[m.end() + arrow.end():c] + ';' if c > 0 else None
        else:
            e = balanced(src, b, '{', '}') if b > 0 else -1
            body = src[b + 1:e] if e > 0 else None
        if body is None:
            continue
        if m.group(2):
            ops.append((m.start(), m.group(1), m.group(2), body))
        else:
            for k, values in enumerate(turns(m.start())):
                if m.group(3) in values:
                    ops.append((m.start() + k * 1e-6, m.group(1), values[m.group(3)], body))
    for m in re.finditer(r"Schema::(drop|dropIfExists)\(\s*'([a-z_0-9]+)'", src):
        ops.append((m.start(), 'drop', m.group(2), ''))
    for m in re.finditer(r"Schema::rename\(\s*'([a-z_0-9]+)'\s*,\s*'([a-z_0-9]+)'", src):
        ops.append((m.start(), 'rename', m.group(1), m.group(2)))
    for m in re.finditer(r'(?:DB::(?:connection\([^)]*\)->)?|\$\w+->)(?:statement|unprepared)\(', src):
        o = m.end() - 1
        c = balanced(src, o)
        if c > 0:
            arg = src[o + 1:c]
            parts = split_php_args(arg)
            for k, values in enumerate(turns(m.start())):
                ops.append((m.start() + k * 1e-6, 'sql', '', php_string(parts[0] if parts else arg, values)))
    for pos, kind, a, b in sorted(ops, key=lambda x: x[0]):
        if kind == 'create':
            schema.drop_table(a)
            schema.table(a, create=True)
            read_blueprint(schema, a, b, name, True)
        elif kind == 'table':
            read_blueprint(schema, a, b, name, False)
        elif kind == 'drop':
            schema.drop_table(a)
        elif kind == 'rename':
            if a in schema.tables:
                schema.tables[b] = schema.tables.pop(a)
        else:
            sql = b
            if re.search(r'\b(ADD CONSTRAINT|DROP CONSTRAINT|UNIQUE INDEX|DROP INDEX|ALTER COLUMN|CREATE TABLE|DROP TABLE|ADD COLUMN|DROP COLUMN)\b', sql, flags=re.I):
                read_sql(schema, sql, name)


def split_php_args(arg: str) -> list[str]:
    out, depth, cur, i, n = [], 0, [], 0, len(arg)
    while i < n:
        ch = arg[i]
        if ch in '\'"':
            j = i + 1
            while j < n and arg[j] != ch:
                j += 2 if arg[j] == '\\' else 1
            cur.append(arg[i:j + 1])
            i = j + 1
            continue
        if arg.startswith('<<<', i):
            m = re.match(r"<<<\s*(['\"]?)(\w+)\1\r?\n", arg[i:])
            e = re.search(r'\r?\n[ \t]*' + m.group(2) + r'\b', arg[i + m.end() - 1:]) if m else None
            if e:
                j = i + m.end() - 1 + e.end()
                cur.append(arg[i:j])
                i = j
                continue
        if ch in '([{':
            depth += 1
        elif ch in ')]}':
            depth -= 1
        if ch == ',' and depth == 0:
            out.append(''.join(cur))
            cur = []
        else:
            cur.append(ch)
        i += 1
    if ''.join(cur).strip():
        out.append(''.join(cur))
    return out


def load(without: tuple[str, ...] = ()) -> Schema:
    """The rules of a box. `without`: parts of migration file names to leave out (the self-check of the auditor)."""
    schema = Schema()
    read_sql(schema, BASELINE.read_text(encoding='utf-8'), 'pgsql-schema.sql')
    # A sequence default of the baseline (ALTER COLUMN ... SET DEFAULT nextval) is read by read_sql.
    for path in sorted(MIGRATIONS.glob('*.php')):
        if any(part in path.name for part in without):
            continue
        read_migration(schema, path)
    return schema


def rules(schema: Schema) -> dict:
    """What the standing test and the auditor read: per table, closed lists, partial uniques, NOT NULL without default."""
    out = {}
    for t in sorted(schema.tables):
        tb = schema.tables[t]
        closed = {}
        for name in sorted(tb['checks']):
            got = closed_list(tb['checks'][name]['expr'])
            if got and got[0] in tb['columns']:
                closed[name] = {'column': got[0], 'values': got[1], 'nullable': got[2], 'source': tb['checks'][name]['source']}
        partial = {n: {'columns': u['columns'], 'where': u['where'], 'source': u['source']}
                   for n, u in sorted(tb['uniques'].items()) if u['where']}
        required = sorted(c for c, d in tb['columns'].items() if d['notnull'] and d['default'] is None)
        out[t] = {'closed_lists': closed, 'partial_uniques': partial, 'required': required,
                  'checks': len(tb['checks']), 'uniques': len(tb['uniques'])}
    return out


def dumps(r: dict) -> str:
    return json.dumps({'tables': r}, indent=1, sort_keys=True, ensure_ascii=True) + '\n'


def main(argv: list[str]) -> int:
    schema = load()
    r = rules(schema)
    text = dumps(r)
    if '--write' in argv:
        RULES_JSON.write_text(text, encoding='utf-8', newline='\n')
    if '--check' in argv:
        if not RULES_JSON.exists() or RULES_JSON.read_text(encoding='utf-8').replace('\r\n', '\n') != text:
            print('scripts/audit/schema_rules.json is not current. Run: python scripts/audit/schema_rules.py --write')
            return 1
    checks = sum(t['checks'] for t in r.values())
    closed = sum(len(t['closed_lists']) for t in r.values())
    partial = sum(len(t['partial_uniques']) for t in r.values())
    required = sum(len(t['required']) for t in r.values())
    print('tables %d, CHECK %d (closed value lists %d), unique rules %d (partial %d), NOT NULL columns without a default %d'
          % (len(r), checks, closed, sum(t['uniques'] for t in r.values()), partial, required))
    if schema.unparsed:
        print('statements a migration builds at run time (not read): %d' % len(schema.unparsed))
        if '-v' in argv:
            for f, s in schema.unparsed:
                print('  %s: %s' % (f, s.replace(UNKNOWN, '<?>')))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
