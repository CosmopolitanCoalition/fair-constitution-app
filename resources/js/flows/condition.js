/**
 * Lane GF1: the condition language of a flow file. One evaluator here, one in PHP
 * (App\Services\Flows\Condition). The two give the same answer for the same input; the linter and
 * the tests hold them together.
 *
 * A condition is data:
 *   true | false
 *   { "eq":  [ref, value] }      the value at ref equals value
 *   { "ne":  [ref, value] }      it does not (a missing value is not equal to anything)
 *   { "in":  [ref, [values]] }   it is one of the values
 *   { "has": [ref, value] }      the value at ref is a list that holds value
 *   { "set": ref }               the value is there: not missing, null, false, "" or an empty list
 *   { "unset": ref }             the opposite of set
 *   { "all": [cond, ...] }       every condition holds (an empty list holds)
 *   { "any": [cond, ...] }       one condition holds (an empty list does not)
 *   { "not": cond }
 * A ref is a dotted path: "answers.<step id>.<key>..." or "facts.<name>...".
 */

export const OPS = Object.freeze(['eq', 'ne', 'in', 'has', 'set', 'unset', 'all', 'any', 'not']);
export const ROOTS = Object.freeze(['answers', 'facts']);
const REF = /^(answers|facts)(\.[A-Za-z0-9_-]+)+$/;

/** True when the string is a ref the language reads. */
export function isRef(ref) {
    return typeof ref === 'string' && REF.test(ref);
}

/** The value at a ref, or undefined. */
export function read(ref, scope = {}) {
    if (!isRef(ref)) return undefined;
    let v = scope;
    for (const part of ref.split('.')) {
        if (v === null || typeof v !== 'object' || Array.isArray(v)) return undefined;
        v = v[part];
    }
    return v;
}

function present(v) {
    if (v === undefined || v === null || v === false || v === '') return false;
    if (Array.isArray(v)) return v.length > 0;
    return true;
}

/* Strict equality of plain values (text, number, true, false, null). A list or an object never
   equals a value; "has" reads a list. A missing value reads as null, as it does in PHP. */
function same(a, b) {
    return (a === undefined ? null : a) === (b === undefined ? null : b);
}

/**
 * The answer of a condition over { answers, facts }. A malformed condition throws: the linter
 * refuses it before it can ship, so a throw here is a defect, never a quiet false.
 */
export function evaluate(cond, scope = {}) {
    if (cond === true || cond === false) return cond;
    if (cond === undefined || cond === null) return true;
    if (typeof cond !== 'object' || Array.isArray(cond)) throw new TypeError('A condition is an object, true or false.');
    const keys = Object.keys(cond);
    if (keys.length !== 1 || !OPS.includes(keys[0])) throw new TypeError('A condition has one operator: ' + OPS.join(', ') + '.');
    const op = keys[0];
    const arg = cond[op];
    switch (op) {
        case 'eq': return same(read(arg[0], scope), arg[1]);
        case 'ne': return !same(read(arg[0], scope), arg[1]);
        case 'in': return Array.isArray(arg[1]) && arg[1].some((x) => same(read(arg[0], scope), x));
        case 'has': {
            const v = read(arg[0], scope);
            return Array.isArray(v) && v.some((x) => same(x, arg[1]));
        }
        case 'set': return present(read(arg, scope));
        case 'unset': return !present(read(arg, scope));
        case 'all': return arg.every((c) => evaluate(c, scope));
        case 'any': return arg.some((c) => evaluate(c, scope));
        case 'not': return !evaluate(arg, scope);
        default: throw new TypeError('Unknown operator.');
    }
}

/**
 * The faults of a condition: a list of sentences, empty when it is well formed. `known` names the
 * refs it may read: { answers: Set of step ids, facts: Set of fact names }.
 */
export function check(cond, known = { answers: new Set(), facts: new Set() }, where = 'condition') {
    const out = [];
    const ref = (r) => {
        if (!isRef(r)) { out.push(where + ': "' + r + '" is not a ref (answers.<step>... or facts.<name>...).'); return; }
        const [root, head] = r.split('.');
        const set = root === 'answers' ? known.answers : known.facts;
        if (set && !set.has(head)) out.push(where + ': ' + r + ' names no known ' + (root === 'answers' ? 'answer' : 'fact') + '.');
    };
    const walk = (c) => {
        if (c === true || c === false) return;
        if (!c || typeof c !== 'object' || Array.isArray(c)) { out.push(where + ': a condition is an object, true or false.'); return; }
        const keys = Object.keys(c);
        if (keys.length !== 1 || !OPS.includes(keys[0])) { out.push(where + ': one operator of ' + OPS.join(', ') + '.'); return; }
        const op = keys[0];
        const arg = c[op];
        if (['eq', 'ne', 'has'].includes(op)) {
            if (!Array.isArray(arg) || arg.length !== 2) { out.push(where + ': ' + op + ' takes [ref, value].'); return; }
            ref(arg[0]);
        } else if (op === 'in') {
            if (!Array.isArray(arg) || arg.length !== 2 || !Array.isArray(arg[1])) { out.push(where + ': in takes [ref, [values]].'); return; }
            ref(arg[0]);
        } else if (op === 'set' || op === 'unset') {
            ref(arg);
        } else if (op === 'all' || op === 'any') {
            if (!Array.isArray(arg)) { out.push(where + ': ' + op + ' takes a list.'); return; }
            arg.forEach(walk);
        } else if (op === 'not') {
            walk(arg);
        }
    };
    walk(cond);
    return out;
}

/** Every ref a condition reads, in order. */
export function refs(cond) {
    const out = [];
    const walk = (c) => {
        if (!c || typeof c !== 'object' || Array.isArray(c)) return;
        const [op] = Object.keys(c);
        const arg = c[op];
        if (['eq', 'ne', 'has', 'in'].includes(op) && Array.isArray(arg)) out.push(arg[0]);
        else if (op === 'set' || op === 'unset') out.push(arg);
        else if ((op === 'all' || op === 'any') && Array.isArray(arg)) arg.forEach(walk);
        else if (op === 'not') walk(arg);
    };
    walk(cond);
    return out.filter((r) => typeof r === 'string');
}
