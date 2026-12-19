#!/usr/bin/env python3
"""
CGA - docs/plans/ui/tools/apply_work_plan.py
Apply the grand plan record (work_plan.json) to the one list (work.json).

work_plan.json is the durable desk record of four things:

  stages, fleets   the six stages and fourteen fleets of the grand plan, with
                   the lanes of each fleet as the plan states them
  rows             one new work row per lane that no existing row covers
  links            for every open row that existed before the plan: its fleet
                   (or none), the lanes it covers, its blocker and the basis
  merges           duplicate rows folded into the row that survives

Run:

    python3 docs/plans/ui/tools/apply_work_plan.py

What one run does, in this order:

  1. Each fleet becomes a phase of work.json (with its stage, its needs and
     its lanes). The stages are stored under "stages".
  2. Each merge copies the history, sources, evidence, dependencies and
     done-when of the duplicate row into the surviving row. The duplicate is
     set moot through work_overrides.json, the same record the operator's
     exported changes use, with a note that names the surviving row.
  3. Each plan row that is absent is created. A row that exists is left as it
     is: after creation a row changes through the Work tab export only.
  4. Each linked row moves to its fleet phase and takes its blocker. One
     history line records the former phase, order and blocker and the basis.
  5. A closed row (done or moot) that still holds a phase and an order moves
     to the done phase.
  6. The open rows are numbered again: fleet order, then lane, then id. Rows
     with no fleet follow in their former order.
  7. gen_app_rubric.py --check runs, then the page is regenerated.

The run is idempotent: a second run changes nothing.

A blocker names the real outside part an open row waits on:

  second_node        a second machine on another network
  provider_account   an account at an outside service (model, mail, telephone,
                     domain, certificate, streaming, posting)
  device             hardware (a TV, a speaker, a microphone, a phone, a car
                     screen, a kiosk, a blank machine)
  operator_run       a run, a walk or a go that only the operator gives
  none               nothing outside; desk or build work

The fleets after F14 (desk 2026-12-19)

The full run above was last made on 2026-12-13. Rows, fleets F15 to F31 and
many blockers were written to work.json after that date, and the full run
would move them back. Use the --fleets path for those fleets:

    python3 docs/plans/ui/tools/apply_work_plan.py --fleets

It reads "later_fleets" of work_plan.json (id, stage and short name of each
fleet after F14) and "desk_order", and does two things only:

  a. Each later fleet takes its name and stage in work.json. Its goal, needs
     and lanes stay as work.json holds them. A fleet that is not a phase of
     work.json is refused.
  b. The open rows are numbered in the desk order, "what the desk does next":
     first the fleets whose open rows need nothing from the operator
     (needs.json group none), then the other fleets. Inside each group the
     fleets follow the stage order of work.json. Inside a fleet the rows that
     need nothing come first, then the rows that wait for the operator, then
     the deferred rows; ties keep the lane order and the former order.

Options:
  --fleets     names of the later fleets and the desk order only
  --dry-run    report, write nothing
  --selftest   run the built-in checks
"""
import copy
import io
import json
import os
import subprocess
import sys

_HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, _HERE)

ACTIONABLE = ('open', 'blocked', 'awaiting_go', 'deferred')
CLOSED = ('done', 'moot')
BLOCKERS = ('none', 'second_node', 'provider_account', 'device', 'operator_run')
DONE_PHASE = 'done'


def _hist(item, date, note):
    """Append one history line unless the same line is already there. Returns True when added."""
    for h in item.setdefault('history', []):
        if isinstance(h, dict) and h.get('date') == date and h.get('note') == note:
            return False
    item['history'].append({'date': date, 'note': note})
    return True


def check_plan(plan, work):
    """Return a list of fault strings for the plan record against the list. Empty means valid."""
    faults = []
    by_id = {it['id']: it for it in work.get('items', [])}
    fleets = {f['id']: f for f in plan.get('fleets', [])}
    staged = [fid for s in plan.get('stages', []) for fid in s.get('fleets', [])]
    if sorted(staged) != sorted(fleets):
        faults.append('stages and fleets do not name the same fleets')
    for f in plan.get('fleets', []):
        if f.get('stage') not in {s['id'] for s in plan.get('stages', [])}:
            faults.append('%s: unknown stage %r' % (f['id'], f.get('stage')))
    row_ids = set()
    covered = set()
    for r in plan.get('rows', []):
        if r['id'] in row_ids:
            faults.append('%s: plan row listed twice' % r['id'])
        row_ids.add(r['id'])
        f = fleets.get(r.get('fleet'))
        if f is None:
            faults.append('%s: unknown fleet %r' % (r['id'], r.get('fleet')))
            continue
        if not isinstance(r.get('lane'), int) or not 1 <= r['lane'] <= len(f['lanes']):
            faults.append('%s: lane %r is not a lane of %s' % (r['id'], r.get('lane'), f['id']))
        covered.add((r['fleet'], r.get('lane')))
        if r.get('blocker') not in BLOCKERS:
            faults.append('%s: unknown blocker %r' % (r['id'], r.get('blocker')))
        if r.get('status') not in ACTIONABLE:
            faults.append('%s: a plan row starts open or deferred, not %r' % (r['id'], r.get('status')))
        if not (r.get('done_when') or '').strip():
            faults.append('%s: plan row has no done_when' % r['id'])
    merged_from = {m['from'] for m in plan.get('merges', [])}
    for m in plan.get('merges', []):
        for k in ('from', 'into'):
            if m[k] not in by_id:
                faults.append('merge %s -> %s: %s is not in the list' % (m['from'], m['into'], m[k]))
        if m['into'] in merged_from:
            faults.append('merge %s -> %s: the surviving row is itself merged away' % (m['from'], m['into']))
    for wid, l in plan.get('links', {}).items():
        if wid not in by_id:
            faults.append('link %s: not in the list' % wid)
        if wid in row_ids:
            faults.append('link %s: a plan row needs no link' % wid)
        if l.get('blocker') not in BLOCKERS:
            faults.append('link %s: unknown blocker %r' % (wid, l.get('blocker')))
        if not (l.get('basis') or '').strip():
            faults.append('link %s: no basis' % wid)
        f = fleets.get(l.get('fleet'))
        if l.get('fleet') is not None and f is None:
            faults.append('link %s: unknown fleet %r' % (wid, l.get('fleet')))
        for n in l.get('lanes', []):
            if f is None or not 1 <= n <= len(f['lanes']):
                faults.append('link %s: lane %r is not a lane of %s' % (wid, n, l.get('fleet')))
            else:
                covered.add((l['fleet'], n))
    all_ids = set(by_id) | row_ids
    for r in plan.get('rows', []):
        for d in r.get('depends_on', []):
            if d not in all_ids:
                faults.append('%s: depends_on %s does not resolve' % (r['id'], d))
            if d in merged_from:
                faults.append('%s: depends_on %s is merged away' % (r['id'], d))
    for f in plan.get('fleets', []):
        for n in range(1, len(f['lanes']) + 1):
            if (f['id'], n) not in covered:
                faults.append('%s lane %d has no row: %s' % (f['id'], n, f['lanes'][n - 1]))
    return faults


def lane_rows(plan):
    """{(fleet, lane): [row ids]} from the plan rows and the links."""
    out = {}
    for r in plan.get('rows', []):
        out.setdefault((r['fleet'], r['lane']), []).append(r['id'])
    for wid, l in sorted(plan.get('links', {}).items()):
        for n in l.get('lanes', []):
            out.setdefault((l['fleet'], n), []).append(wid)
    return out


def _merge_note(date, src):
    return ('Desk %s: %s (%s) merged into this row. Its history is copied here with the prefix "From %s". Its done-when is added to this row.'
            % (date, src['id'], src['title'], src['id']))


def merge_overrides(plan, overrides, by_id, only=None):
    """Write the moot record of each merged row into the overrides dict. Returns the ids written.

    only: the ids of the duplicate rows to write; None writes all.
    """
    date = plan['date']
    changed = []
    for m in plan.get('merges', []):
        if only is not None and m['from'] not in only:
            continue
        src, dst = by_id[m['from']], by_id[m['into']]
        note = ('Desk %s, cleanup fleet. Duplicate of %s (%s). Merged into %s: its history, sources and done-when are kept there.'
                % (date, dst['id'], dst['title'], dst['id']))
        rec = {'status': 'moot', 'note': note, 'date': date, 'title': src['title']}
        if overrides['items'].get(src['id']) != rec:
            overrides['items'][src['id']] = rec
            changed.append(src['id'])
    return changed


def apply_plan(work, plan, overrides=None):
    """Apply the plan to a work dict in place. Returns a report dict of counts.

    overrides is the work_overrides.json dict; the merged rows are set moot through
    it (apply_overrides), so the record of a status change stays in one place.
    """
    from apply_work_changes import apply_overrides
    date = plan['date']
    rep = {'phases_added': 0, 'rows_added': 0, 'merged': 0, 'linked': 0, 'blockers_set': 0,
           'closed_normalized': 0, 'reordered': 0}
    if overrides is None:
        overrides = {'items': {}}

    # 1. stages and fleet phases
    work['stages'] = copy.deepcopy(plan['stages'])
    lanes_by = lane_rows(plan)
    phases = work.setdefault('phases', [])
    for f in plan['fleets']:
        ph = {'id': f['id'], 'name': f['name'], 'goal': f['goal'], 'stage': f['stage'], 'needs': f['needs'],
              'lanes': [{'n': n, 'text': t, 'rows': lanes_by.get((f['id'], n), [])}
                        for n, t in enumerate(f['lanes'], 1)]}
        cur = next((p for p in phases if p.get('id') == f['id']), None)
        if cur is None:
            at = next((i for i, p in enumerate(phases) if p.get('id') == DONE_PHASE), len(phases))
            phases.insert(at, ph)
            rep['phases_added'] += 1
        elif cur != ph:
            cur.clear()
            cur.update(ph)
    if not any(p.get('id') == DONE_PHASE for p in phases):
        phases.append({'id': DONE_PHASE, 'name': 'Done and moot', 'goal': 'Closed work, kept for the archive.'})
    if plan.get('asOf'):
        work['asOf'] = plan['asOf']
    if plan.get('head'):
        work['head'] = plan['head']

    by_id = {it['id']: it for it in work['items']}

    # 2. merges: copy into the surviving row, then set the duplicate moot through the overrides
    merged_into = {m['from']: m['into'] for m in plan.get('merges', [])}
    fresh = set()
    for m in plan.get('merges', []):
        src, dst = by_id[m['from']], by_id[m['into']]
        # A merge is made once. The surviving row carries the record of it. After that the
        # duplicate changes through the Work tab export only: a status the operator gives it
        # later (a re-open, for example) is kept, and its later history is not copied again.
        if any(isinstance(h, dict) and h.get('note') == _merge_note(date, src) for h in dst.get('history', [])):
            continue
        fresh.add(src['id'])
        added = False
        for h in src.get('history', []):
            if not isinstance(h, dict):
                continue
            n = h.get('note') or ''
            if n.startswith('Operator set moot. Desk %s, cleanup fleet. Duplicate of' % date):
                continue
            added = _hist(dst, h.get('date') or '', 'From %s: %s' % (src['id'], n)) or added
        for s in src.get('sources', []):
            if s not in dst.setdefault('sources', []):
                dst['sources'].append(s)
        mark = {'list': 'merged', 'ref': src['id'], 'title': src['title'], 'wave': ''}
        if mark not in dst['sources']:
            dst['sources'].append(mark)
        for e in src.get('evidence', []):
            if e not in dst.setdefault('evidence', []):
                dst['evidence'].append(e)
        for d in src.get('depends_on', []):
            d = merged_into.get(d, d)
            if d != dst['id'] and d not in dst.setdefault('depends_on', []):
                dst['depends_on'].append(d)
        tail = ' Also, from %s: %s' % (src['id'], (src.get('done_when') or '').strip())
        if (src.get('done_when') or '').strip() and tail not in (dst.get('done_when') or ''):
            dst['done_when'] = (dst.get('done_when') or '').rstrip() + tail
        if _hist(dst, date, _merge_note(date, src)) or added:
            rep['merged'] += 1
    # no row may depend on a row that was merged away
    for it in work['items']:
        deps = it.get('depends_on')
        if isinstance(deps, list) and any(d in merged_into for d in deps):
            new = []
            for d in deps:
                d = merged_into.get(d, d)
                if d != it['id'] and d not in new:
                    new.append(d)
            it['depends_on'] = new
    merge_overrides(plan, overrides, by_id, only=fresh)
    apply_overrides(work, overrides)

    # 3. plan rows: create when absent
    fleets = {f['id']: f for f in plan['fleets']}
    for r in plan.get('rows', []):
        if r['id'] in by_id:
            continue
        f = fleets[r['fleet']]
        it = {
            'id': r['id'], 'title': r['title'], 'phase': r['fleet'], 'order': None, 'kind': r['kind'],
            'status': r['status'], 'blocker': r['blocker'], 'detail': r['detail'], 'done_when': r['done_when'],
            'depends_on': list(r.get('depends_on', [])),
            'sources': [{'list': 'grand_plan', 'ref': '%s lane %d: %s' % (r['fleet'], r['lane'], f['lanes'][r['lane'] - 1]),
                         'title': f['name'], 'wave': r['fleet']}],
            'evidence': [],
            'history': [{'date': date, 'note': 'Desk %s: added from the grand plan, fleet %s, lane %d.' % (date, r['fleet'], r['lane'])}],
        }
        work['items'].append(it)
        by_id[it['id']] = it
        rep['rows_added'] += 1

    # 4. links: fleet phase and blocker for every row that existed before the plan
    for wid, l in sorted(plan.get('links', {}).items()):
        it = by_id[wid]
        if it.get('status') not in ACTIONABLE:
            continue
        old_phase, old_order, old_blocker = it.get('phase'), it.get('order'), it.get('blocker')
        if l.get('fleet'):
            where = 'linked to fleet %s (was phase %s, order %s)' % (l['fleet'], old_phase, old_order)
        else:
            where = 'no fleet on the grand plan (phase %s stays)' % old_phase
        note = 'Desk %s: %s. Blocker: %s (was %s). Basis: %s' % (date, where, l['blocker'], old_blocker or 'empty', l['basis'])
        tag = 'Desk %s: ' % date
        done_before = any(isinstance(h, dict) and h.get('date') == date and (h.get('note') or '').startswith(tag)
                          and ' Blocker: ' in (h.get('note') or '') and ' Basis: ' in (h.get('note') or '')
                          for h in it.get('history', []))
        if l.get('fleet') and it.get('phase') != l['fleet']:
            it['phase'] = l['fleet']
            rep['linked'] += 1
        if it.get('blocker') != l['blocker']:
            it['blocker'] = l['blocker']
            rep['blockers_set'] += 1
        if not done_before:
            it.setdefault('history', []).append({'date': date, 'note': note})

    # 5. a closed row holds no phase and no order
    for it in work['items']:
        if it.get('status') in CLOSED and (it.get('phase') != DONE_PHASE or it.get('order') is not None):
            _hist(it, date, 'Desk %s: closed row moved to the done phase (it still held phase %s and order %s).'
                  % (date, it.get('phase'), it.get('order')))
            it['phase'] = DONE_PHASE
            it['order'] = None
            rep['closed_normalized'] += 1

    # 6. one order of operations: fleet, then lane, then id; rows with no fleet keep their relative order after
    fleet_idx = {f['id']: i for i, f in enumerate(plan['fleets'])}
    lane_of = {r['id']: r['lane'] for r in plan.get('rows', [])}
    for wid, l in plan.get('links', {}).items():
        if l.get('lanes'):
            lane_of[wid] = min(l['lanes'])

    def key(it):
        if it.get('phase') in fleet_idx:
            return (0, fleet_idx[it['phase']], lane_of.get(it['id'], 99), 0, it['id'])
        o = it.get('order')
        return (1, 0, 0, o if isinstance(o, int) else 10 ** 9, it['id'])

    acts = sorted([it for it in work['items'] if it.get('status') in ACTIONABLE], key=key)
    for n, it in enumerate(acts, 1):
        if it.get('order') != n:
            it['order'] = n
            rep['reordered'] += 1
    return rep


def apply_fleets(work, plan, needs):
    """Names of the later fleets and the desk order. Returns a report dict; 'faults' lists refusals."""
    rep = {'named': 0, 'reordered': 0, 'faults': [], 'desk_first': [], 'then': []}
    phases = {p['id']: p for p in work.get('phases', [])}
    stage_ids = {s['id'] for s in work.get('stages', [])}
    for f in plan.get('later_fleets', []):
        ph = phases.get(f['id'])
        if ph is None:
            rep['faults'].append('%s: not a phase of work.json' % f['id'])
            continue
        if f.get('stage') not in stage_ids:
            rep['faults'].append('%s: unknown stage %r' % (f['id'], f.get('stage')))
            continue
        if ph.get('name') != f['name'] or ph.get('stage') != f['stage']:
            ph['name'] = f['name']
            ph['stage'] = f['stage']
            rep['named'] += 1
    if rep['faults']:
        return rep
    fleet_pos = {}
    for si, s in enumerate(work.get('stages', [])):
        for fi, fid in enumerate(s.get('fleets', [])):
            fleet_pos[fid] = (si, fi)
    lane_of = {}
    for p in work.get('phases', []):
        for ln in p.get('lanes', []):
            for r in ln.get('rows', []):
                lane_of.setdefault((p['id'], r), ln.get('n', 99))

    def group(it):
        return (needs.get(it['id']) or {}).get('group', 'none')

    acts = [it for it in work['items'] if it.get('status') in ACTIONABLE]
    waits = set()
    for it in acts:
        if it.get('status') != 'deferred' and group(it) != 'none':
            waits.add(it.get('phase'))

    def key(it):
        ph = it.get('phase')
        o = it.get('order') if isinstance(it.get('order'), int) else 10 ** 9
        if ph not in fleet_pos:
            return (2, 0, 0, 0, 0, o, it['id'])
        row = 2 if it.get('status') == 'deferred' else (0 if group(it) == 'none' else 1)
        return (1 if ph in waits else 0,) + fleet_pos[ph] + (row, lane_of.get((ph, it['id']), 99), o, it['id'])

    acts.sort(key=key)
    for n, it in enumerate(acts, 1):
        if it.get('order') != n:
            it['order'] = n
            rep['reordered'] += 1
    for it in acts:
        ph = it.get('phase')
        tgt = rep['then'] if ph in waits else rep['desk_first']
        if ph in fleet_pos and ph not in tgt:
            tgt.append(ph)
    rule = (plan.get('desk_order') or {}).get('rule')
    if rule:
        # Other keys of the record (the snapshot order the operator gave) go to the page as written.
        order = {k: v for k, v in (plan.get('desk_order') or {}).items() if k not in ('desk_first', 'then')}
        order.update({'desk_first': rep['desk_first'], 'then': rep['then']})
        work['desk_order'] = order
    return rep


def _dump_work(work):
    return json.dumps(work, ensure_ascii=False, indent=2) + '\n'


def main(argv):
    if '--selftest' in argv:
        return selftest()
    dry = '--dry-run' in argv
    from apply_work_changes import load_overrides
    plan_path = os.path.join(_HERE, 'work_plan.json')
    work_path = os.path.join(_HERE, 'work.json')
    if '--fleets' in argv:
        plan = json.load(io.open(plan_path, encoding='utf-8'))
        work = json.load(io.open(work_path, encoding='utf-8'))
        needs = json.load(io.open(os.path.join(_HERE, 'needs.json'), encoding='utf-8'))
        before = _dump_work(work)
        rep = apply_fleets(work, plan, needs)
        if rep['faults']:
            print('later_fleets REFUSED:')
            for x in rep['faults']:
                print('  -', x)
            return 1
        after = _dump_work(work)
        print('fleets applied: named %d, reordered %d' % (rep['named'], rep['reordered']))
        print('desk first:', ' '.join(rep['desk_first']))
        print('then:', ' '.join(rep['then']))
        if dry:
            print('DRY RUN: nothing written (work.json %s)' % ('would change' if after != before else 'unchanged'))
            return 0
        if after != before:
            io.open(work_path, 'w', encoding='utf-8', newline='\n').write(after)
        gen = os.path.join(_HERE, 'gen_app_rubric.py')
        r = subprocess.run([sys.executable, gen, '--check'], capture_output=True, text=True, errors='replace')
        print((r.stdout or '').strip() or (r.stderr or '').strip())
        if r.returncode != 0:
            return r.returncode
        r = subprocess.run([sys.executable, gen], capture_output=True, text=True, errors='replace')
        print((r.stdout or '').strip() or (r.stderr or '').strip())
        return r.returncode
    ovr_path = os.path.join(_HERE, 'work_overrides.json')
    plan = json.load(io.open(plan_path, encoding='utf-8'))
    work = json.load(io.open(work_path, encoding='utf-8'))
    overrides = load_overrides(ovr_path)
    faults = check_plan(plan, work)
    if faults:
        print('work_plan.json REFUSED:')
        for x in faults:
            print('  -', x)
        return 1
    before = _dump_work(work)
    ovr_before = json.dumps(overrides, ensure_ascii=False, indent=1) + '\n'
    rep = apply_plan(work, plan, overrides)
    after = _dump_work(work)
    ovr_after = json.dumps(overrides, ensure_ascii=False, indent=1) + '\n'
    print('plan applied:', ', '.join('%s %d' % (k, v) for k, v in rep.items()))
    acts = [it for it in work['items'] if it.get('status') in ACTIONABLE]
    by_b = {}
    for it in acts:
        by_b[it.get('blocker')] = by_b.get(it.get('blocker'), 0) + 1
    print('items', len(work['items']), '| open', len(acts), '| by blocker',
          ', '.join('%s %d' % (k, by_b[k]) for k in sorted(by_b, key=str)))
    if dry:
        print('DRY RUN: nothing written (work.json %s, work_overrides.json %s)'
              % ('would change' if after != before else 'unchanged',
                 'would change' if ovr_after != ovr_before else 'unchanged'))
        return 0
    if ovr_after != ovr_before:
        io.open(ovr_path, 'w', encoding='utf-8', newline='\n').write(ovr_after)
    if after != before:
        io.open(work_path, 'w', encoding='utf-8', newline='\n').write(after)
    print('work.json', 'written' if after != before else 'unchanged', '| work_overrides.json',
          'written' if ovr_after != ovr_before else 'unchanged')
    gen = os.path.join(_HERE, 'gen_app_rubric.py')
    r = subprocess.run([sys.executable, gen, '--check'], capture_output=True, text=True)
    print((r.stdout or '').strip() or (r.stderr or '').strip())
    if r.returncode != 0:
        return r.returncode
    r = subprocess.run([sys.executable, gen], capture_output=True, text=True)
    print((r.stdout or '').strip() or (r.stderr or '').strip())
    return r.returncode


def selftest_fleets():
    work = {'stages': [{'id': 'SA', 'name': 'a', 'fleets': ['F2', 'F1']}],
            'phases': [{'id': 'F1', 'name': 'old', 'stage': 'SA', 'lanes': [{'n': 1, 'rows': ['W-0002', 'W-0001']}]},
                       {'id': 'F2', 'name': 'F2', 'stage': 'SA'}],
            'items': [{'id': 'W-0001', 'phase': 'F1', 'order': 1, 'status': 'open'},
                      {'id': 'W-0002', 'phase': 'F1', 'order': 2, 'status': 'deferred'},
                      {'id': 'W-0003', 'phase': 'F2', 'order': 3, 'status': 'open'},
                      {'id': 'W-0004', 'phase': 'F2', 'order': 4, 'status': 'open'}]}
    needs = {'W-0002': {'group': 'other'}, 'W-0003': {'group': 'device'}}
    plan = {'later_fleets': [{'id': 'F1', 'stage': 'SA', 'name': 'F1 new'}], 'desk_order': {'rule': 'r'}}
    rep = apply_fleets(work, plan, needs)
    # F1 needs nothing (its deferred row does not count), so it comes first although F2 leads the stage
    assert rep['desk_first'] == ['F1'] and rep['then'] == ['F2'] and rep['named'] == 1, rep
    assert [(it['id'], it['order']) for it in work['items']] == [('W-0001', 1), ('W-0002', 2), ('W-0003', 4), ('W-0004', 3)]
    assert work['phases'][0]['name'] == 'F1 new' and work['desk_order']['desk_first'] == ['F1']
    snap = json.dumps(work, sort_keys=True)
    rep = apply_fleets(work, plan, needs)
    assert json.dumps(work, sort_keys=True) == snap and rep['reordered'] == 0
    assert apply_fleets(work, {'later_fleets': [{'id': 'F9', 'stage': 'SA', 'name': 'x'}]}, needs)['faults']


def selftest():
    selftest_fleets()
    def item(i, phase, order, status, **kw):
        d = {'id': i, 'title': 't' + i, 'phase': phase, 'order': order, 'kind': 'build', 'status': status,
             'blocker': 'none', 'detail': '', 'done_when': 'dw ' + i, 'depends_on': [], 'sources': [],
             'evidence': [], 'history': []}
        d.update(kw)
        return d
    work = {'asOf': 'x', 'head': 'h',
            'phases': [{'id': 'N1', 'name': 'Old', 'goal': ''}, {'id': 'done', 'name': 'Done', 'goal': ''}],
            'items': [
                item('W-0001', 'N1', 5, 'open', blocker='operator_go', history=[{'date': 'd0', 'note': 'first'}]),
                item('W-0002', 'N1', 6, 'open', depends_on=['W-0001'], evidence=['a.php'],
                     history=[{'date': 'd1', 'note': 'dup note'}]),
                item('W-0003', 'N1', 7, 'open', depends_on=['W-0002']),
                item('W-0004', 'N1', 8, 'done'),
                item('W-0005', 'N1', 9, 'deferred'),
            ]}
    plan = {'date': '2026-01-01', 'asOf': '2026-01-01', 'head': 'abc',
            'stages': [{'id': 'S0', 'name': 'Stage 0', 'fleets': ['F1']}, {'id': 'S1', 'name': 'Stage 1', 'fleets': ['F2']}],
            'fleets': [{'id': 'F1', 'stage': 'S0', 'name': 'F1', 'goal': 'g', 'needs': 'n', 'lanes': ['lane a', 'lane b']},
                       {'id': 'F2', 'stage': 'S1', 'name': 'F2', 'goal': 'g', 'needs': 'n', 'lanes': ['lane c']}],
            'merges': [{'from': 'W-0002', 'into': 'W-0001'}],
            'links': {'W-0001': {'fleet': 'F2', 'lanes': [1], 'blocker': 'second_node', 'basis': 'two boxes'},
                      'W-0003': {'fleet': None, 'lanes': [], 'blocker': 'none', 'basis': 'nothing'},
                      'W-0005': {'fleet': 'F1', 'lanes': [2], 'blocker': 'device', 'basis': 'a TV'}},
            'rows': [{'id': 'W-0010', 'fleet': 'F1', 'lane': 1, 'title': 'new', 'kind': 'build', 'status': 'open',
                      'blocker': 'none', 'detail': 'd', 'done_when': 'run it', 'depends_on': ['W-0001']}]}
    assert check_plan(plan, work) == [], check_plan(plan, work)
    bad = copy.deepcopy(plan)
    bad['rows'][0]['lane'] = 2
    bad['links']['W-0005']['lanes'] = []
    bad['links']['W-0001']['blocker'] = 'someday'
    f = check_plan(bad, work)
    assert any('lane 1 has no row' in x for x in f), f
    assert any('unknown blocker' in x for x in f), f
    ovr = {'items': {}}
    rep = apply_plan(work, plan, ovr)
    b = {it['id']: it for it in work['items']}
    assert [p['id'] for p in work['phases']] == ['N1', 'F1', 'F2', 'done'], work['phases']
    assert work['phases'][1]['lanes'][0]['rows'] == ['W-0010'] and work['phases'][2]['lanes'][0]['rows'] == ['W-0001']
    assert work['stages'][0]['id'] == 'S0' and work['asOf'] == '2026-01-01' and work['head'] == 'abc'
    # merge: duplicate is moot through the overrides, the survivor carries its history, evidence and done-when
    assert b['W-0002']['status'] == 'moot' and b['W-0002']['phase'] == 'done' and b['W-0002']['order'] is None
    assert ovr['items']['W-0002']['status'] == 'moot' and 'W-0001' in ovr['items']['W-0002']['note']
    assert any(h['note'] == 'From W-0002: dup note' for h in b['W-0001']['history'])
    assert b['W-0001']['evidence'] == ['a.php'] and 'Also, from W-0002: dw W-0002' in b['W-0001']['done_when']
    assert b['W-0001']['depends_on'] == [], b['W-0001']['depends_on']
    assert b['W-0003']['depends_on'] == ['W-0001'], b['W-0003']['depends_on']
    # links
    assert b['W-0001']['phase'] == 'F2' and b['W-0001']['blocker'] == 'second_node'
    assert 'was phase N1, order 5' in b['W-0001']['history'][-1]['note'] and 'was operator_go' in b['W-0001']['history'][-1]['note']
    assert b['W-0003']['phase'] == 'N1' and 'phase N1 stays' in b['W-0003']['history'][-1]['note']
    assert b['W-0005']['phase'] == 'F1' and b['W-0005']['blocker'] == 'device' and b['W-0005']['status'] == 'deferred'
    # closed row normalized, new row created
    assert b['W-0004']['phase'] == 'done' and b['W-0004']['order'] is None
    assert b['W-0010']['phase'] == 'F1' and b['W-0010']['sources'][0]['list'] == 'grand_plan'
    # order: F1 lane 1, F1 lane 2, F2 lane 1, then the row with no fleet
    order = [it['id'] for it in sorted((it for it in work['items'] if it['order'] is not None), key=lambda x: x['order'])]
    assert order == ['W-0010', 'W-0005', 'W-0001', 'W-0003'], order
    assert rep['rows_added'] == 1 and rep['phases_added'] == 2 and rep['closed_normalized'] == 1
    # idempotent
    snap, osnap = _dump_work(work), json.dumps(ovr, sort_keys=True)
    rep2 = apply_plan(work, plan, ovr)
    assert _dump_work(work) == snap and json.dumps(ovr, sort_keys=True) == osnap, 'second run changed the list'
    assert rep2['rows_added'] == 0 and rep2['linked'] == 0 and rep2['reordered'] == 0, rep2
    # a status the operator set after the plan is kept: the plan never reopens or re-links a closed row
    b['W-0005']['status'] = 'done'
    apply_plan(work, plan, ovr)
    assert b['W-0005']['status'] == 'done' and b['W-0005']['phase'] == 'done' and b['W-0005']['order'] is None
    # the operator re-opens a merged row through the export: the next plan run keeps it open
    ovr['items']['W-0002'] = {'status': 'open', 'date': '2026-02-01', 'title': 'tW-0002'}
    apply_plan(work, plan, ovr)
    assert b['W-0002']['status'] == 'open' and ovr['items']['W-0002']['status'] == 'open', b['W-0002']
    assert not any('Operator set open' in h['note'] for h in b['W-0001']['history'])
    # the real files, if present, must pass the plan check
    pp, wp = os.path.join(_HERE, 'work_plan.json'), os.path.join(_HERE, 'work.json')
    if os.path.exists(pp) and os.path.exists(wp):
        rf = check_plan(json.load(io.open(pp, encoding='utf-8')), json.load(io.open(wp, encoding='utf-8')))
        assert rf == [], ('real work_plan.json failed its check', rf[:10])
    print('apply_work_plan selftest OK')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
