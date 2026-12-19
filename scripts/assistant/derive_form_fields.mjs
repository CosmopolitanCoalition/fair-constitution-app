#!/usr/bin/env node
/*
 * Lane N1 (rulings of 2026-12-19: the assistant acts for its person in any act the person may do).
 *
 * The field list of every constitutional form, read from the code that files it:
 *
 *   1. the handler of the form (app/Domain/Forms/Handlers) and every method the handler passes
 *      its payload to: each key the code reads, whether the code refuses the filing without it,
 *      the fixed values it accepts, and the action a key belongs to;
 *   2. the pages and guides that file the form (every ConstitutionalEngine::file('F-...') call
 *      in app/): the type of each value, and whether the page takes it from the item in front.
 *
 * The result is written to app/Services/Assistant/Forms/derived_fields.php. FormFields reads it
 * for every form that has no hand entry. A hand entry or a hint in FormFields wins.
 *
 *   node scripts/assistant/derive_form_fields.mjs            write the file
 *   node scripts/assistant/derive_form_fields.mjs --check    fail when the file is not in step
 *   node scripts/assistant/derive_form_fields.mjs --print F-JDG-014
 *
 * tests/js/derivedFormFields.test.mjs runs the check, so a handler that reads a new key fails
 * the tests until this file is written again.
 */
import { readFileSync, writeFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
export const OUT = 'app/Services/Assistant/Forms/derived_fields.php';
const MAX_DEPTH = 5;

// ------------------------------------------------------------------ reading PHP

const cache = new Map();

/** PHP source with every comment removed. Strings are kept. */
function strip(src) {
    let out = '';
    let i = 0;
    while (i < src.length) {
        const c = src[i];
        const d = src[i + 1];
        if (c === '\'' || c === '"') {
            let j = i + 1;
            while (j < src.length && src[j] !== c) j += src[j] === '\\' ? 2 : 1;
            out += src.slice(i, j + 1);
            i = j + 1;
        } else if (c === '/' && d === '*') {
            const j = src.indexOf('*/', i + 2);
            i = j < 0 ? src.length : j + 2;
            out += ' ';
        } else if ((c === '/' && d === '/') || c === '#' && d !== '[') {
            const j = src.indexOf('\n', i);
            i = j < 0 ? src.length : j;
        } else {
            out += c;
            i++;
        }
    }
    return out;
}

function parse(rel) {
    if (cache.has(rel)) return cache.get(rel);
    const path = join(ROOT, rel);
    if (!existsSync(path)) {
        cache.set(rel, null);
        return null;
    }
    const src = strip(readFileSync(path, 'utf8').replace(/\r\n/g, '\n'));
    const ns = (src.match(/\bnamespace\s+([\w\\]+);/) || [])[1] || '';
    const uses = {};
    const head = src.slice(0, src.search(/\b(final\s+|abstract\s+)?(class|trait|interface)\s+\w+/) >>> 0);
    for (const m of head.matchAll(/\buse\s+([\w\\]+)(?:\s+as\s+(\w+))?;/g)) uses[m[2] || m[1].split('\\').pop()] = m[1];
    const props = {};
    for (const m of src.matchAll(/(?:private|protected|public)\s+(?:readonly\s+)?\??([\w\\]+)\s+\$(\w+)/g)) props[m[2]] = m[1];
    const traits = [];
    const bodyAt = src.search(/\b(class|trait)\s+\w+[^{]*\{/);
    if (bodyAt >= 0) {
        for (const m of src.slice(bodyAt).matchAll(/\n\s{4}use\s+([\w\\, ]+);/g)) traits.push(...m[1].split(',').map(s => s.trim()));
    }
    const parent = (src.match(/\bclass\s+\w+\s+extends\s+([\w\\]+)/) || [])[1] || null;
    const info = { rel, src, ns, uses, props, traits, parent };
    cache.set(rel, info);
    return info;
}

/** The file of a class named in a file, or null. */
function fileOf(info, name) {
    if (!name || ['self', 'static'].includes(name)) return info.rel;
    let fq = name;
    if (name.startsWith('\\')) fq = name.slice(1);
    else if (info.uses[name.split('\\')[0]]) fq = info.uses[name.split('\\')[0]] + name.slice(name.split('\\')[0].length);
    else fq = info.ns + '\\' + name;
    if (!fq.startsWith('App\\')) return null;
    return 'app/' + fq.slice(4).replace(/\\/g, '/') + '.php';
}

/** The text between the bracket at `open` and its partner. Strings are skipped. */
function matched(src, open) {
    const pairs = { '(': ')', '[': ']', '{': '}' };
    const a = src[open];
    const b = pairs[a];
    let depth = 0;
    for (let i = open; i < src.length; i++) {
        const c = src[i];
        if (c === '\'' || c === '"') {
            let j = i + 1;
            while (j < src.length && src[j] !== c) j += src[j] === '\\' ? 2 : 1;
            i = j;
        } else if (c === a) depth++;
        else if (c === b && --depth === 0) return { text: src.slice(open + 1, i), end: i };
    }
    return { text: src.slice(open + 1), end: src.length };
}

/** A list split at the commas that are in no bracket and no string. */
function splitTop(text) {
    const out = [];
    let depth = 0;
    let from = 0;
    for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (c === '\'' || c === '"') {
            let j = i + 1;
            while (j < text.length && text[j] !== c) j += text[j] === '\\' ? 2 : 1;
            i = j;
        } else if ('([{'.includes(c)) depth++;
        else if (')]}'.includes(c)) depth--;
        else if (c === ',' && depth === 0) {
            out.push(text.slice(from, i));
            from = i + 1;
        }
    }
    if (text.slice(from).trim() !== '') out.push(text.slice(from));
    return out;
}

/** One method of a class, looked for in the class, its traits and its parent. */
function method(info, name, seen = new Set()) {
    if (!info || seen.has(info.rel)) return null;
    seen.add(info.rel);
    const m = new RegExp('function\\s+' + name + '\\s*\\(').exec(info.src);
    if (m) {
        const params = matched(info.src, m.index + m[0].length - 1);
        const brace = info.src.indexOf('{', params.end);
        const semi = info.src.indexOf(';', params.end);
        if (brace < 0 || (semi >= 0 && semi < brace)) return null;
        const body = matched(info.src, brace);
        const names = splitTop(params.text).map(p => (p.match(/\$(\w+)/) || [])[1] || '');
        return { info, params: names, body: body.text };
    }
    for (const t of info.traits) {
        const hit = method(parse(fileOf(info, t) || ''), name, seen);
        if (hit) return hit;
    }
    return info.parent ? method(parse(fileOf(info, info.parent) || ''), name, seen) : null;
}

/** The quoted words of a list in the code: ['a', 'b'], self::KINDS, Model::STATES. Null when it cannot be read. */
function wordsOf(info, expr, depth = 0) {
    expr = expr.trim();
    if (depth > 3) return null;
    if (expr.startsWith('[')) {
        const out = [];
        for (const part of splitTop(matched(expr, 0).text)) {
            const p = part.trim();
            const q = p.match(/^'([^']*)'$/);
            if (q) out.push(q[1]);
            else {
                const one = constOf(info, p, depth + 1);
                if (typeof one === 'string') out.push(one);
                else return null;
            }
        }
        return out;
    }
    const got = constOf(info, expr, depth + 1);
    return Array.isArray(got) ? got : null;
}

/** The value of a class constant: a word or a list of words. */
function constOf(info, expr, depth = 0) {
    const m = expr.trim().match(/^(\\?[\w\\]+)::([A-Z][A-Z0-9_]*)$/);
    if (!m || depth > 4) return null;
    const target = parse(fileOf(info, m[1]) || '');
    if (!target) return null;
    const c = new RegExp('const\\s+(?:\\w+\\s+)?' + m[2] + '\\s*=\\s*').exec(target.src);
    if (!c) return target.parent ? constOf({ ...target, uses: target.uses }, target.parent + '::' + m[2], depth + 1) : null;
    const rest = target.src.slice(c.index + c[0].length);
    if (rest.startsWith('[')) return wordsOf(target, rest, depth + 1);
    const q = rest.match(/^'([^']*)'\s*;/);
    if (q) return q[1];
    const ref = rest.match(/^(\\?[\w\\]+::[A-Z][A-Z0-9_]*)\s*;/);
    return ref ? constOf(target, ref[1], depth + 1) : null;
}

// ------------------------------------------------------------------ what a handler reads

const esc = s => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/**
 * Every key a method reads from the array in its parameter `p`, with the methods it passes the array to.
 * out: Map key -> { bare: all reads have no fallback, checked: the code refuses without it, choices, when, cast }
 */
function collect(info, name, index, out, cond, depth, seen) {
    const tag = info.rel + '#' + name + '#' + index + '#' + JSON.stringify(cond);
    if (depth > MAX_DEPTH || seen.has(tag)) return;
    seen.add(tag);
    const meth = method(info, name);
    if (!meth || !meth.params[index]) return;
    scan(meth.info, meth.body, meth.params[index], out, cond, depth, seen);
}

function note(out, key, cond) {
    if (!out.has(key)) out.set(key, { reads: 0, fallback: 0, checked: false, choices: null, conds: [], cast: null });
    const k = out.get(key);
    k.conds.push(cond);
    return k;
}

/** How many braces are open at each place of a method body. Zero is the plain run of the method. */
function depths(body) {
    const at = new Int16Array(body.length + 1);
    let d = 0;
    for (let i = 0; i < body.length; i++) {
        const c = body[i];
        if (c === '\'' || c === '"') {
            let j = i + 1;
            while (j < body.length && body[j] !== c) j += body[j] === '\\' ? 2 : 1;
            for (let x = i; x <= j && x < body.length; x++) at[x] = d;
            i = j;
            continue;
        }
        if (c === '}') d--;
        at[i] = d;
        if (c === '{') d++;
    }
    return at;
}

function scan(info, body, p, out, cond, depth, seen) {
    const P = '\\$' + esc(p);
    const level = depths(body);
    const vars = new Map(); // a variable that holds one key of the array
    // A variable set from one key: $reason = trim((string) ($payload['reason'] ?? ''));
    for (const m of body.matchAll(/\$(\w+)\s*=\s*([^;]+);/g)) {
        const keys = new Set([...m[2].matchAll(new RegExp(P + "\\[\\s*'([A-Za-z0-9_]+)'\\s*\\]", 'g'))].map(x => x[1]));
        if (keys.size === 1 && m[1] !== p) vars.set(m[1], [...keys][0]);
    }
    // A record looked up by such a variable: $case = CourtCase::query()->find($caseId);
    for (const m of body.matchAll(/\$(\w+)\s*=\s*([^;]*\b(?:find|findOrFail|first|firstOrFail|firstWhere|value)\([^;]*);/g)) {
        if (vars.has(m[1])) continue;
        const hit = [...vars.keys()].filter(v => new RegExp('\\$' + v + '\\b').test(m[2]));
        if (hit.length === 1) vars.set(m[1], vars.get(hit[0]));
    }
    const subject = expr => {
        const direct = [...expr.matchAll(new RegExp(P + "\\[\\s*'([A-Za-z0-9_]+)'\\s*\\]", 'g'))].map(x => x[1]);
        if (new Set(direct).size === 1) return direct[0];
        const v = expr.trim().match(/^\(?(?:\(\w+\)\s*)?\$(\w+)\)?$/);
        return v && vars.has(v[1]) ? vars.get(v[1]) : null;
    };
    const armChoices = [];
    const arms = []; // the parts of the body that run for some values of one key only
    for (const m of body.matchAll(/\bmatch\s*\(/g)) {
        const subj = matched(body, m.index + m[0].length - 1);
        const k = subject(subj.text);
        const brace = body.indexOf('{', subj.end);
        if (!k || brace < 0 || body.slice(subj.end + 1, brace).trim() !== '') continue;
        const block = matched(body, brace);
        const words = [];
        let at = brace + 1;
        for (const arm of splitTop(block.text)) {
            const arrow = topArrow(arm);
            if (arrow < 0) { at += arm.length + 1; continue; }
            const labels = [];
            let literal = true;
            for (const l of splitTop(arm.slice(0, arrow))) {
                const q = l.trim().match(/^'([^']*)'$/);
                const c = q ? q[1] : constOf(info, l.trim());
                if (typeof c === 'string') labels.push(c);
                else literal = false;
            }
            if (literal && labels.length) {
                words.push(...labels);
                arms.push({ from: at + arrow, to: at + arm.length, cond: { [k]: labels } });
            }
            at += arm.length + 1;
        }
        if (words.length > 1) armChoices.push([k, words]);
    }
    // Reads of a key.
    for (const m of body.matchAll(new RegExp(P + "\\[\\s*'([A-Za-z0-9_]+)'\\s*\\]", 'g'))) {
        const after = body.slice(m.index + m[0].length, m.index + m[0].length + 12);
        if (/^\s*=[^=]/.test(after)) continue; // the code sets the key
        const before = body.slice(Math.max(0, m.index - 40), m.index);
        const inArm = arms.find(a => m.index >= a.from && m.index < a.to && !(m[1] in a.cond));
        const k = note(out, m[1], cond || (inArm ? inArm.cond : null));
        k.reads++;
        // A read with no fallback counts only in the plain run of the method: inside a block or a choice it may not be reached.
        const stmt = body.slice(body.lastIndexOf(';', m.index) + 1, m.index);
        if (/^\s*\?\?/.test(after) || /(isset|empty|array_key_exists|filled|blank)\(\s*$/.test(before) || /^\s*\[/.test(after) || level[m.index] > 0 || /\?|\bmatch\b|\bfn\b|\bfunction\b/.test(stmt)) k.fallback++;
        const cast = before.match(/\((bool|int|float|array|string)\)\s*\(?\s*$/) || before.match(/\b(is_array|array_values|array_map|array_filter|is_bool|is_numeric|filter_var)\(\s*(?:[^()]*,\s*)?\(?\s*$/);
        if (cast && !k.cast) k.cast = cast[1];
        if (/^\s*\[/.test(after) && !k.cast) k.cast = 'array';
    }
    for (const m of body.matchAll(new RegExp("(?:array_key_exists\\(\\s*'([a-z0-9_]+)'\\s*,\\s*" + P + "\\b|(?:Arr::get|data_get|Arr::has)\\(\\s*" + P + "\\s*,\\s*'([a-z0-9_]+)')", 'g'))) {
        const k = note(out, m[1] || m[2], cond);
        k.reads++;
        k.fallback++;
    }
    for (const [k, words] of armChoices) if (out.has(k) && !out.get(k).choices) out.get(k).choices = words;
    // The code refuses the filing when the value is absent: if (<empty test>) { throw ... }
    for (const m of body.matchAll(/\bif\s*\(/g)) {
        if (level[m.index] > 0) continue;
        const c = matched(body, m.index + m[0].length - 1);
        const then = body.slice(c.end + 1, c.end + 260);
        if (!/^\s*\{?\s*(throw\b|\$this->(refuse|fail|deny|violation)\w*\(|self::(refuse|fail)\w*\()/.test(then)) continue;
        const tests = c.text.split(/\|\||\bor\b/);
        if (c.text.includes('&&')) continue;
        for (const t of tests) {
            let key = null;
            const names = [...vars.keys()].map(esc).join('|');
            const V = names ? '\\$(' + names + ')\\b(?!\\s*(?:->|\\[|\\())' : null;
            const tt = t.trim();
            let v;
            if (V && (v = tt.match(new RegExp('^\\(?' + V + "\\s*===\\s*(?:''|null|\\[\\]|0)\\)?$")))) key = vars.get(v[1]);
            else if (V && (v = tt.match(new RegExp('^!\\s*' + V + '$')))) key = vars.get(v[1]);
            else if (V && (v = tt.match(new RegExp('^(?:empty|blank)\\(\\s*' + V + '\\s*\\)$')))) key = vars.get(v[1]);
            else if (V && (v = tt.match(new RegExp('^!\\s*(?:\\\\?Illuminate\\\\Support\\\\)?(?:Str::isUuid|is_string|is_array|is_numeric|filled)\\(\\s*' + V + '\\s*\\)$')))) key = vars.get(v[1]);
            else if (V && (v = tt.match(new RegExp('^!\\s*' + V + '\\s+instanceof\\b')))) key = vars.get(v[1]);
            else if ((v = tt.match(new RegExp('^(?:!\\s*isset|empty|blank)\\(\\s*' + P + "\\[\\s*'([a-z0-9_]+)'\\s*\\]\\s*\\)$")))) key = v[1];
            else if ((v = tt.match(new RegExp('^\\(?\\(?(?:\\(\\w+\\)\\s*)?\\(?' + P + "\\[\\s*'([a-z0-9_]+)'\\s*\\]\\s*\\?\\?\\s*(?:''|null|\\[\\])\\)?\\)?\\s*===\\s*(?:''|null|\\[\\])\\)?$")))) key = v[1];
            else if ((v = tt.match(/^!\s*in_array\(/))) {
                const args = splitTop(matched(tt, tt.indexOf('(')).text);
                const k = subject(args[0] || '');
                const words = wordsOf(info, args[1] || '');
                if (k && words && words.length) {
                    out.get(k).choices = out.get(k).choices || words;
                    key = k;
                }
            }
            if (key && out.has(key)) out.get(key).checked = true;
        }
    }
    for (const m of body.matchAll(/\bfindOrFail\(\s*([^;]*?)\)\s*;/g)) {
        const k = subject(m[1]);
        if (k && out.has(k)) out.get(k).checked = true;
    }
    // The fixed values: in_array($kind, [...]) anywhere, and the arms of a match.
    for (const m of body.matchAll(/\bin_array\(/g)) {
        const args = splitTop(matched(body, m.index + m[0].length - 1).text);
        const k = subject(args[0] || '');
        const words = k ? wordsOf(info, args[1] || '') : null;
        if (k && words && words.length && out.has(k) && !out.get(k).choices) out.get(k).choices = words;
    }
    // The values of "action" the code compares it with: $action === 'revoke', with the value it takes when none is given.
    for (const [v, key] of vars) {
        if (key !== 'action' || !out.has(key) || out.get(key).choices) continue;
        const words = new Set();
        const first = body.match(new RegExp(P + "\\[\\s*'action'\\s*\\]\\s*\\?\\?\\s*'([a-z_-]+)'"));
        if (first) words.add(first[1]);
        for (const c of body.matchAll(new RegExp('\\$' + esc(v) + "\\s*[!=]==\\s*'([a-z_-]+)'|'([a-z_-]+)'\\s*[!=]==\\s*\\$" + esc(v) + '\\b', 'g'))) words.add(c[1] || c[2]);
        if (words.size > 1) {
            out.get(key).choices = [...words];
            if (first) out.get(key).preset = first[1];
        }
    }
    // Where the array is passed on whole.
    const call = new RegExp('(\\$this->(\\w+)->|\\$this->|(\\\\?[A-Z][\\w\\\\]*)::|self::|static::|app\\(\\\\?([\\w\\\\]+)::class\\)->)(\\w+)\\(', 'g');
    for (const m of body.matchAll(call)) {
        const args = splitTop(matched(body, m.index + m[0].length - 1).text).map(a => a.trim());
        const at = args.findIndex(a => a === '$' + p || a === '(array) $' + p);
        if (at < 0) continue;
        let target = info;
        if (m[2]) target = parse(fileOf(info, info.props[m[2]] || '') || '');
        else if (m[3]) target = parse(fileOf(info, m[3]) || '');
        else if (m[4]) target = parse(fileOf(info, m[4].startsWith('App') ? '\\' + m[4] : m[4]) || '');
        if (!target) continue;
        const arm = arms.find(a => m.index >= a.from && m.index < a.to);
        collect(target, m[5], at, out, cond || (arm ? arm.cond : null), depth + 1, seen);
    }
}

/** The place of the `=>` of a match arm that is in no bracket. */
function topArrow(arm) {
    let depth = 0;
    for (let i = 0; i < arm.length - 1; i++) {
        const c = arm[i];
        if (c === '\'' || c === '"') {
            let j = i + 1;
            while (j < arm.length && arm[j] !== c) j += arm[j] === '\\' ? 2 : 1;
            i = j;
        } else if ('([{'.includes(c)) depth++;
        else if (')]}'.includes(c)) depth--;
        else if (c === '=' && arm[i + 1] === '>' && depth === 0) return i;
    }
    return -1;
}

// ------------------------------------------------------------------ the pages that file a form

function phpFiles(dir, out = []) {
    for (const name of readdirSync(join(ROOT, dir))) {
        const rel = dir + '/' + name;
        if (statSync(join(ROOT, rel)).isDirectory()) phpFiles(rel, out);
        else if (name.endsWith('.php')) out.push(rel);
    }
    return out;
}

/** form id -> key -> the expressions the pages and guides send for it. */
function sites() {
    const out = {};
    const files = [...phpFiles('app/Http/Controllers'), ...phpFiles('app/Services')].filter(f => !f.startsWith('app/Services/Assistant/')).sort();
    for (const rel of files) {
        const info = parse(rel);
        if (!info || !info.src.includes("'F-")) continue;
        for (const m of info.src.matchAll(/\bfile\(\s*'(F-[A-Z]+-\d{3})'\s*,/g)) {
            const args = splitTop(matched(info.src, info.src.indexOf('(', m.index)).text);
            let lit = (args[2] || '').trim();
            const v = lit.match(/^\$(\w+)$/);
            if (v) {
                const before = info.src.slice(0, m.index);
                const set = before.lastIndexOf('$' + v[1] + ' = [');
                lit = set >= 0 ? '[' + matched(before + info.src.slice(m.index), set + v[1].length + 4).text + ']' : '';
            }
            if (!lit.startsWith('[')) continue;
            for (const entry of splitTop(matched(lit, 0).text)) {
                const e = entry.trim().match(/^'([A-Za-z0-9_]+)'\s*=>\s*([\s\S]+)$/);
                if (!e) continue;
                ((out[m[1]] ||= {})[e[1]] ||= []).push(e[2].trim());
            }
        }
    }
    return out;
}

// ------------------------------------------------------------------ one field

const LONG = /^(body|text|law_text|content|contents|reason|reasons|statement|description|terms|grounds|note|notes|summary|message|rationale|justification|findings|opinion|minutes|testimony|details|argument|arguments|purpose|scope|charter|mandate|remedy|relief|claim|policy|rule_text|order_text|question|question_text|motion_text|report|platform_statement|qualifications_note|contract_terms|.*_(text|body|reason|statement|note|notes|summary|rationale|description|terms|grounds|findings))$/;
const BOOL = /^(is_|has_|allow|confirm|accept|agree|public$|revoke$|.*_(consent|attested|confirmed|accepted|agreed|enabled|public|required)$)/;
const NUMBER = /(^|_)(amount|count|seats|quantity|number|days|months|years|price|percent|pct|numerator|denominator|size|limit|shares|rate|total|minutes_long|hours)$/;

function field(key, k, exprs) {
    const text = exprs.join(' ; ');
    let type = 'text';
    if (/_ids$|^(position_tags|tags|scale|signers|members|member_ids)$/.test(key)) type = 'list';
    else if (/_id$/.test(key) || key === 'id') type = 'id';
    else if (k.cast === 'bool' || k.cast === 'is_bool' || k.cast === 'filter_var' || /\(bool\)|->boolean\(/.test(text) || BOOL.test(key)) type = 'boolean';
    else if (k.cast === 'int' || k.cast === 'float' || k.cast === 'is_numeric' || /\((int|float)\)|->integer\(|->float\(/.test(text) || NUMBER.test(key)) type = 'number';
    else if (['array', 'is_array', 'array_values', 'array_map', 'array_filter'].includes(k.cast) || /^\(array\)|^array_values\(|^array_map\(|->input\('\w+',\s*\[\]\)/.test(text)) type = 'object';
    else if (LONG.test(key)) type = 'longtext';
    if (k.choices && ['text', 'longtext'].includes(type)) type = 'choice';
    // The page takes the value from the item in front when no page reads it from what the person typed.
    const typed = exprs.some(e => /\$(request|data|validated|input|v|fields|answers|state|form|args|values)\b/.test(e));
    const model = exprs.some(e => /->(id|getKey\(\)|\w+_id)\b/.test(e));
    const source = type === 'choice' ? 'choice' : ((type === 'id' && !typed) || (exprs.length && !typed && model) ? 'in_front' : 'typed');
    const all = k.conds.every(c => c !== null) ? k.conds : null;
    let when = null;
    if (all) {
        when = {};
        for (const c of all) for (const [other, words] of Object.entries(c)) when[other] = [...new Set([...(when[other] || []), ...words])];
    }
    const must = ((k.reads > 0 && k.fallback === 0) || k.checked || k.leads === true) && !k.preset;
    const f = { name: key, type, required: must && !when, label: label(key, type), source };
    if (type === 'choice') f.choices = k.choices;
    if (when) {
        f.only_when = when;
        if (must) f.needed_when = when;
    }
    return f;
}

function label(key, type) {
    let words = key.replace(/_ids$/, 's').replace(/_id$/, '').replace(/_/g, ' ').trim();
    if (words === '') words = 'item';
    if (type === 'boolean') words = words.replace(/^is /, '');
    return words[0].toUpperCase() + words.slice(1);
}

function place(id, names) {
    if (names.includes('case_id') || names.includes('judiciary_id') || /^F-(JDG|ADV)-/.test(id)) return 'court';
    if (/^F-ORG-/.test(id) || (names.includes('organization_id') && !names.includes('legislature_id'))) return 'organization';
    return 'community';
}

// ------------------------------------------------------------------ all forms

export function derive() {
    const registry = parse('app/Domain/Forms/FormRegistry.php');
    const handlers = registry.src.slice(registry.src.indexOf('const HANDLERS'));
    const filed = sites();
    const out = {};
    for (const m of handlers.matchAll(/'(F-[A-Z]+-\d{3})'\s*=>\s*Handlers\\(\w+)::class/g)) {
        const rel = 'app/Domain/Forms/Handlers/' + m[2] + '.php';
        const info = parse(rel);
        if (!info) continue;
        const keys = new Map();
        collect(info, 'handle', 1, keys, null, 0, new Set());
        const fields = [];
        // A key whose value decides which other keys are read is always needed.
        for (const k of keys.values()) for (const c of k.conds) for (const other of Object.keys(c || {})) if (keys.has(other)) keys.get(other).leads = true;
        for (const [key, k] of keys) fields.push(field(key, k, (filed[m[1]] || {})[key] || []));
        // A key that decides which other keys are read comes first.
        const leads = new Set(fields.flatMap(f => Object.keys(f.only_when || {})));
        fields.sort((a, b) => (leads.has(b.name) - leads.has(a.name)) || (b.required - a.required));
        out[m[1]] = { place: place(m[1], fields.map(f => f.name)), handler: rel, pages: Object.keys(filed[m[1]] || {}).length > 0, fields };
    }
    return out;
}

// ------------------------------------------------------------------ PHP text

function php(value, indent) {
    const pad = ' '.repeat(indent);
    if (value === null) return 'null';
    if (typeof value === 'boolean') return value ? 'true' : 'false';
    if (typeof value === 'number') return String(value);
    if (typeof value === 'string') return "'" + value.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
    if (Array.isArray(value)) {
        if (value.every(v => typeof v !== 'object' || v === null)) return '[' + value.map(v => php(v, 0)).join(', ') + ']';
        return '[\n' + value.map(v => pad + '    ' + php(v, indent + 4) + ',\n').join('') + pad + ']';
    }
    const flat = Object.values(value).every(v => typeof v !== 'object' || v === null || (Array.isArray(v) && v.every(x => typeof x !== 'object')) || (!Array.isArray(v) && Object.values(v).every(x => Array.isArray(x) && x.every(y => typeof y !== 'object'))));
    if (flat) return '[' + Object.entries(value).map(([k, v]) => php(k, 0) + ' => ' + php(v, 0)).join(', ') + ']';
    return '[\n' + Object.entries(value).map(([k, v]) => pad + '    ' + php(k, 0) + ' => ' + php(v, indent + 4) + ',\n').join('') + pad + ']';
}

export function render(forms) {
    return '<?php\n\n'
        + '/*\n'
        + ' * The field list of each constitutional form, read from the handler of the form and from the pages that file it.\n'
        + ' * Written by: node scripts/assistant/derive_form_fields.mjs. Do not change it by hand; a correction goes in\n'
        + ' * FormFields::HINTS or FormFields::FORMS. tests/js/derivedFormFields.test.mjs fails when this file is not in step.\n'
        + ' */\n\n'
        + 'return ' + php(forms, 0) + ';\n';
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const forms = derive();
    const at = process.argv.indexOf('--print');
    if (at > 0) {
        console.log(JSON.stringify(process.argv[at + 1] ? forms[process.argv[at + 1]] : forms, null, 1));
    } else if (process.argv.includes('--check')) {
        const now = existsSync(join(ROOT, OUT)) ? readFileSync(join(ROOT, OUT), 'utf8').replace(/\r\n/g, '\n') : '';
        if (now !== render(forms)) {
            console.error(OUT + ' is not in step with the form handlers. Run: node scripts/assistant/derive_form_fields.mjs');
            process.exit(1);
        }
        console.log(OUT + ' is in step.');
    } else {
        writeFileSync(join(ROOT, OUT), render(forms));
        console.log(OUT + ': ' + Object.keys(forms).length + ' forms, ' + Object.values(forms).reduce((n, f) => n + f.fields.length, 0) + ' fields.');
    }
}
