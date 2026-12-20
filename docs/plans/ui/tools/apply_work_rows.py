#!/usr/bin/env python3
"""
CGA - docs/plans/ui/tools/apply_work_rows.py
Add new work rows from a desk record (work_rows.json) to the one list (work.json).

work_rows.json holds batches. Each batch has a date, a basis, an optional
fleet (a new phase with its stage, goal, needs and lanes), the new rows, and
"reuse": open rows that already cover an item of the batch.

What one run does:
  1. A stage or fleet of a batch that is absent is created. A stage is placed
     after the stage named in "after".
     A batch may hold "fleet_update" for a fleet that exists: a new goal, new
     needs text, and "add_lanes" (lane texts added after the present lanes).
     The rows of that batch name their lane by its number in that fleet.
  2. Each row that is absent is created with status open or deferred, one
     source that names where it came from, and one history line. A row that
     exists is left as it is: after creation a row changes through the Work
     tab export or a desk review.
  3. Each new row gets its needs.json entry.
  4. Each reused row gets the source and one history line. A reused row may
     take a new title and done_when; the former text goes into the history.
     A reused row may take "detail_add": text added to the end of its detail,
     once, with the same history line.
  5. The lanes of the fleet list their rows.
  6. A new row takes the next free order number. apply_work_plan.py --fleets
     then puts the whole list in the desk order.
  7. gen_app_rubric.py --check runs, then the page is regenerated.

The run is idempotent: a second run changes nothing.

Options:
  --dry-run    report, write nothing
  --selftest   run the built-in checks
"""
import io
import json
import os
import subprocess
import sys

_HERE = os.path.dirname(os.path.abspath(__file__))
ACTIONABLE = ('open', 'blocked', 'awaiting_go', 'deferred')
NOTHING = {'group': 'none', 'thing': 'Nothing from the operator', 'step': 'Nothing.'}


def _hist(item, date, note):
    for h in item.setdefault('history', []):
        if isinstance(h, dict) and h.get('date') == date and h.get('note') == note:
            return False
    item['history'].append({'date': date, 'note': note})
    return True


def apply_rows(work, record, needs):
    rep = {'stages_added': 0, 'fleets_added': 0, 'rows_added': 0, 'rows_reused': 0}
    by_id = {it['id']: it for it in work['items']}
    for b in record.get('batches', []):
        date = b['date']
        st = b.get('stage')
        if st and not any(s['id'] == st['id'] for s in work.setdefault('stages', [])):
            at = next((i + 1 for i, s in enumerate(work['stages']) if s['id'] == st.get('after')), len(work['stages']))
            work['stages'].insert(at, {'id': st['id'], 'name': st['name'], 'fleets': list(st['fleets'])})
            rep['stages_added'] += 1
        f = b.get('fleet')
        ph = None
        if f:
            ph = next((p for p in work['phases'] if p['id'] == f['id']), None)
            if ph is None:
                ph = {'id': f['id'], 'name': f['name'], 'stage': f['stage'], 'goal': f['goal'], 'needs': f['needs'],
                      'lanes': [{'n': n, 'text': t, 'rows': [], 'kind': 'desk'} for n, t in enumerate(f['lanes'], 1)]}
                at = next((i for i, p in enumerate(work['phases']) if p['id'] == 'done'), len(work['phases']))
                work['phases'].insert(at, ph)
                rep['fleets_added'] += 1
        fu = b.get('fleet_update')
        if fu:
            # An existing fleet takes a new goal, new needs text and more lanes. A lane is matched by its text.
            ph = next(p for p in work['phases'] if p['id'] == fu['id'])
            for k in ('goal', 'needs'):
                if fu.get(k) and ph.get(k) != fu[k]:
                    ph[k] = fu[k]
                    rep['fleets_updated'] = rep.get('fleets_updated', 0) + 1
            for t in fu.get('add_lanes', []):
                if not any(l['text'] == t for l in ph.setdefault('lanes', [])):
                    ph['lanes'].append({'n': len(ph['lanes']) + 1, 'text': t, 'rows': [], 'kind': 'desk'})
                    rep['fleets_updated'] = rep.get('fleets_updated', 0) + 1
        for r in b.get('rows', []):
            if r['id'] not in by_id:
                live = [x['order'] for x in work['items'] if isinstance(x.get('order'), int)]
                it = {'id': r['id'], 'title': r['title'], 'phase': r['fleet'], 'order': (max(live) + 1) if live else 1,
                      'kind': r['kind'], 'status': r['status'], 'blocker': r.get('blocker', 'none'),
                      'detail': r['detail'], 'done_when': r['done_when'], 'depends_on': list(r.get('depends_on', [])),
                      'sources': [dict(s) for s in r['sources']], 'evidence': list(r.get('evidence', [])),
                      'history': [{'date': date, 'note': 'Desk %s: added. %s' % (date, r['why'])}]}
                work['items'].append(it)
                by_id[it['id']] = it
                rep['rows_added'] += 1
                need = dict(NOTHING)
                need.update(r.get('need', {}))
                need.setdefault('desk_can', 'Build it and test it.')
                needs[r['id']] = need
            if ph is not None and r.get('lane'):
                rows = ph['lanes'][r['lane'] - 1]['rows']
                if r['id'] not in rows:
                    rows.append(r['id'])
        for u in b.get('reuse', []):
            it = by_id[u['id']]
            changed = False
            for s in u.get('sources', []):
                if s not in it.setdefault('sources', []):
                    it['sources'].append(dict(s))
                    changed = True
            note = 'Desk %s: %s' % (date, u['why'])
            if u.get('title') or u.get('done_when'):
                note += ' Former title: %s. Former done-when: %s' % (u['old_title'], u['old_done_when'])
            if _hist(it, date, note):
                changed = True
                if u.get('title'):
                    it['title'] = u['title']
                if u.get('done_when'):
                    it['done_when'] = u['done_when']
                if u.get('detail_add'):
                    it['detail'] = ((it.get('detail') or '').rstrip() + ' ' + u['detail_add']).strip()
            if u.get('need') and needs.get(u['id']) != u['need']:
                needs[u['id']] = u['need']
                changed = True
            if ph is not None and u.get('lane'):
                rows = ph['lanes'][u['lane'] - 1]['rows']
                if u['id'] not in rows:
                    rows.append(u['id'])
                    changed = True
            if changed:
                rep['rows_reused'] += 1
    return rep


def selftest():
    work = {'stages': [{'id': 'S0', 'name': 's', 'fleets': ['F1']}],
            'phases': [{'id': 'F1', 'name': 'F1'}, {'id': 'done', 'name': 'Done'}],
            'items': [{'id': 'W-0001', 'title': 'a', 'phase': 'F1', 'order': 1, 'status': 'open', 'done_when': 'x',
                       'sources': [], 'history': []}]}
    rec = {'batches': [{'date': 'd', 'stage': {'id': 'SR', 'name': 'r', 'fleets': ['F2'], 'after': 'S0'},
                        'fleet': {'id': 'F2', 'name': 'F2 new', 'stage': 'SR', 'goal': 'g', 'needs': 'n', 'lanes': ['one']},
                        'rows': [{'id': 'W-0002', 'fleet': 'F2', 'lane': 1, 'title': 'b', 'kind': 'build', 'status': 'open',
                                  'detail': 'd', 'done_when': 'y', 'sources': [{'list': 'rubric', 'ref': 'q'}], 'why': 'From q.'}],
                        'reuse': [{'id': 'W-0001', 'lane': 1, 'why': 'Covers q.', 'sources': [{'list': 'rubric', 'ref': 'q'}],
                                   'title': 'a2', 'old_title': 'a', 'old_done_when': 'x'}]}]}
    needs = {}
    rep = apply_rows(work, rec, needs)
    assert rep == {'stages_added': 1, 'fleets_added': 1, 'rows_added': 1, 'rows_reused': 1}, rep
    assert [s['id'] for s in work['stages']] == ['S0', 'SR'] and [p['id'] for p in work['phases']] == ['F1', 'F2', 'done']
    new = work['items'][1]
    assert new['order'] == 2 and new['history'][0]['note'] == 'Desk d: added. From q.' and needs['W-0002']['group'] == 'none'
    assert work['items'][0]['title'] == 'a2' and work['phases'][1]['lanes'][0]['rows'] == ['W-0002', 'W-0001']
    rec['batches'].append({'date': 'e', 'fleet_update': {'id': 'F2', 'goal': 'g2', 'add_lanes': ['two']},
                           'rows': [{'id': 'W-0003', 'fleet': 'F2', 'lane': 2, 'title': 'c', 'kind': 'build', 'status': 'open',
                                     'detail': 'd', 'done_when': 'z', 'sources': [], 'why': 'Later.'}]})
    rep = apply_rows(work, rec, needs)
    f2 = work['phases'][1]
    assert f2['goal'] == 'g2' and [l['text'] for l in f2['lanes']] == ['one', 'two'] and f2['lanes'][1]['rows'] == ['W-0003'], f2
    rec['batches'].append({'date': 'f', 'reuse': [{'id': 'W-0003', 'why': 'Found more.', 'detail_add': 'More: x.'}]})
    rep = apply_rows(work, rec, needs)
    assert work['items'][2]['detail'] == 'd More: x.' and rep['rows_reused'] == 1, (work['items'][2], rep)
    snap = json.dumps([work, needs], sort_keys=True)
    rep = apply_rows(work, rec, needs)
    assert json.dumps([work, needs], sort_keys=True) == snap and sum(rep.values()) == 0, rep
    print('apply_work_rows selftest OK')
    return 0


def main(argv):
    if '--selftest' in argv:
        return selftest()
    dry = '--dry-run' in argv
    wp, rp, np_ = (os.path.join(_HERE, n) for n in ('work.json', 'work_rows.json', 'needs.json'))
    work = json.load(io.open(wp, encoding='utf-8'))
    record = json.load(io.open(rp, encoding='utf-8'))
    needs = json.load(io.open(np_, encoding='utf-8'))
    before = json.dumps([work, needs], ensure_ascii=False)
    rep = apply_rows(work, record, needs)
    print('rows applied:', ', '.join('%s %d' % (k, v) for k, v in rep.items()))
    if dry:
        print('DRY RUN: nothing written')
        return 0
    if json.dumps([work, needs], ensure_ascii=False) != before:
        io.open(wp, 'w', encoding='utf-8', newline='\n').write(json.dumps(work, ensure_ascii=False, indent=2) + '\n')
        io.open(np_, 'w', encoding='utf-8', newline='\n').write(json.dumps(needs, ensure_ascii=False, indent=1) + '\n')
    gen = os.path.join(_HERE, 'gen_app_rubric.py')
    r = subprocess.run([sys.executable, gen, '--check'], capture_output=True, text=True, errors='replace')
    print((r.stdout or '').strip() or (r.stderr or '').strip())
    if r.returncode != 0:
        return r.returncode
    r = subprocess.run([sys.executable, gen], capture_output=True, text=True, errors='replace')
    print((r.stdout or '').strip() or (r.stderr or '').strip())
    return r.returncode


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
