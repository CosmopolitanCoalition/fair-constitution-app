"""Assign every open row to a future wave, a desk batch or a waiting group. Writes status.json key `plan`.
The list is frozen: the plan holds the rows open on the freeze date; a row is added only on the operator's word."""
import json, io, sys, importlib.util
CAP, DESK_CAP = 24, 12
FIRST = ['F28', 'F29', 'F30', 'F31', 'F32']
def letters(i):
    s = ''
    i += 1
    while i: i, r = divmod(i - 1, 26); s = chr(65 + r) + s
    return s
def main():
    spec = importlib.util.spec_from_file_location('g', 'gen_app_rubric.py'); g = importlib.util.module_from_spec(spec)
    argv, sys.argv = sys.argv, ['x']
    try: spec.loader.exec_module(g)
    except SystemExit: pass
    sys.argv = argv
    w = json.load(io.open('work.json', encoding='utf-8')); items = w['items'] if isinstance(w, dict) else w
    needs = json.load(io.open('needs.json', encoding='utf-8')); fo = g.fleet_of_rows(w)
    st = json.load(io.open('status.json', encoding='utf-8')); old = st.get('plan') or {}
    frozen = set(old.get('baseline_ids') or [r['id'] for r in items if r.get('status') in ('open', 'deferred')])
    byid = {r['id']: r for r in items}
    fnum = lambda f: int(f[1:]) if f[1:].isdigit() else 999
    def key(i):
        f = fo.get(i, 'F999'); return (0 if f in FIRST else 1, fnum(f), i)
    running = [r for l in (st.get('now') or {}).get('lanes', []) for r in l.get('rows', [])]
    code, desk, wait, deferred = [], [], {}, []
    for i in sorted(frozen, key=key):
        r = byid.get(i)
        if not r: continue
        if r.get('status') == 'deferred': deferred.append(i); continue
        grp = (needs.get(i) or {}).get('group', 'none')
        if grp != 'none': wait.setdefault(grp, []).append(i); continue
        (desk if (r.get('kind') in ('verify', 'ops') or fo.get(i) == 'F19') else code).append(i)
    waves = old.get('waves')
    if not waves:  # the first run fixes the assignment; later runs keep it
        t = [i for i in running if i in code]
        for f in ('F28', 'F29', 'F30'):
            t += [i for i in code if fo.get(i) == f and i not in t][:6 if f != 'F30' else 2]
        rest = [i for i in code if i not in t]
        waves = [{'name': 'Wave T', 'kind': 'code', 'rows': t}]
        for n in range(0, len(rest), CAP): waves.append({'name': 'Wave ' + letters(20 + n // CAP), 'kind': 'code', 'rows': rest[n:n + CAP]})
        for n in range(0, len(desk), DESK_CAP): waves.append({'name': 'Desk batch %d' % (n // DESK_CAP + 1), 'kind': 'desk', 'rows': desk[n:n + DESK_CAP]})
    names = {'account': 'an account of his', 'provider_account': 'a provider account', 'device': 'a device', 'second_node': 'a second box', 'operator_run': 'his decision or his run', 'other': 'another step of his (see the row)'}
    st['plan'] = {'frozen_at': old.get('frozen_at', '2026-12-20'), 'baseline_ids': sorted(frozen), 'baseline': len(frozen),
        'rule': 'The list is frozen from 2026-12-20 (operator order). No row is added unless the operator says so. What a wave does not finish stays in its own row, and the row stays open. A fault found in new code is repaired in the same wave or reported to the operator. Every open row has a wave, a desk batch or a waiting group below. A code wave is planned at %d rows (4 lanes of 6); waves Q and R closed 15 and 18.' % CAP,
        'waves': waves, 'waiting': [{'group': names.get(k, k), 'rows': v} for k, v in sorted(wait.items())], 'deferred': deferred}
    json.dump(st, io.open('status.json', 'w', encoding='utf-8', newline='\n'), ensure_ascii=False, indent=1)
    cw = [x for x in waves if x['kind'] == 'code']; dw = [x for x in waves if x['kind'] == 'desk']
    print('baseline', len(frozen), 'code waves', len(cw), sum(len(x['rows']) for x in cw), 'desk batches', len(dw), sum(len(x['rows']) for x in dw), 'waiting', {k: len(v) for k, v in wait.items()}, 'deferred', len(deferred))
if __name__ == '__main__': main()
