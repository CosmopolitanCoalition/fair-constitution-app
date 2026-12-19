#!/usr/bin/env python3
"""
CGA - docs/plans/ui/tools/apply_desk_review.py
Apply a desk review of open rows against the code to the one list (work.json).

The record is desk_review.json beside this file. It is the durable record of
each desk review: the date, and for each reviewed row a verdict with its
evidence in the code (file paths and test names, never a plan document).

  done     the row closes: status done, phase done, no order. The evidence is
           added to the row. One history line states the close and the basis.
  partly   the row stays open. Its title and done_when are rewritten to what is
           left. The former title and done_when go into the history line. The
           evidence for the built part is added to the row.
  open     the row is unchanged, but one history line records that the review
           found it open, with the note.
  note     one history line only.

A row may also carry "need": a new needs.json entry for the row (group none,
account, device or other), used when a review changes what the row waits on.

Run:
    python3 docs/plans/ui/tools/apply_desk_review.py
Options:
    --dry-run    report, write nothing
    --selftest   run the built-in checks

The run is idempotent: a second run changes nothing. After the write it runs
gen_app_rubric.py --check and regenerates the page.
"""
import io
import json
import os
import subprocess
import sys

_HERE = os.path.dirname(os.path.abspath(__file__))
ACTIONABLE = ('open', 'blocked', 'awaiting_go', 'deferred')


def _hist(item, date, note):
    for h in item.setdefault('history', []):
        if isinstance(h, dict) and h.get('date') == date and h.get('note') == note:
            return False
    item['history'].append({'date': date, 'note': note})
    return True


def apply_review(work, review, needs=None):
    """Apply every review in the record. Returns counts by verdict of rows changed."""
    by_id = {it['id']: it for it in work['items']}
    rep = {'done': 0, 'partly': 0, 'open': 0, 'note': 0, 'unknown': 0}
    for batch in review.get('reviews', []):
        date = batch['date']
        for wid, r in sorted(batch.get('rows', {}).items()):
            it = by_id.get(wid)
            if it is None:
                rep['unknown'] += 1
                continue
            v = r.get('verdict')
            note = (r.get('note') or '').strip()
            changed = False
            for e in r.get('evidence', []):
                if e not in it.setdefault('evidence', []):
                    it['evidence'].append(e)
                    changed = True
            if v == 'done':
                if it.get('status') in ACTIONABLE:
                    it['status'] = 'done'
                    it['phase'] = 'done'
                    it['order'] = None
                    changed = True
                changed = _hist(it, date, 'Desk %s: closed on evidence in the code. %s' % (date, note)) or changed
            elif v == 'partly':
                line = ('Desk %s: partly built. The row is rewritten to what is left. %s Former title: %s. Former done-when: %s'
                        % (date, note, r['old_title'], r['old_done_when']))
                if _hist(it, date, line):
                    it['title'] = r['new_title']
                    it['done_when'] = r['new_done_when']
                    changed = True
            elif v == 'open':
                changed = _hist(it, date, 'Desk %s: checked against the code. Still open. %s' % (date, note)) or changed
            elif v == 'note':
                changed = _hist(it, date, 'Desk %s: %s' % (date, note)) or changed
            if needs is not None and r.get('need') and needs.get(wid) != r['need']:
                needs[wid] = r['need']
                changed = True
            if changed:
                rep[v] = rep.get(v, 0) + 1
    return rep


def selftest():
    work = {'items': [
        {'id': 'W-0001', 'title': 'a', 'phase': 'F1', 'order': 1, 'status': 'open', 'done_when': 'x', 'evidence': [], 'history': []},
        {'id': 'W-0002', 'title': 'b', 'phase': 'F1', 'order': 2, 'status': 'open', 'done_when': 'y', 'evidence': [], 'history': []},
        {'id': 'W-0003', 'title': 'c', 'phase': 'F1', 'order': 3, 'status': 'open', 'done_when': 'z', 'evidence': [], 'history': []}]}
    review = {'reviews': [{'date': 'd', 'rows': {
        'W-0001': {'verdict': 'done', 'note': 'Built.', 'evidence': ['a.php: does it']},
        'W-0002': {'verdict': 'partly', 'note': 'Half.', 'evidence': ['b.php'], 'old_title': 'b', 'old_done_when': 'y',
                   'new_title': 'b2', 'new_done_when': 'y2'},
        'W-0003': {'verdict': 'open', 'note': 'Nothing found.', 'need': {'group': 'none'}}}}]}
    needs = {}
    rep = apply_review(work, review, needs)
    a, b, c = work['items']
    assert a['status'] == 'done' and a['phase'] == 'done' and a['order'] is None and a['evidence'] == ['a.php: does it']
    assert b['status'] == 'open' and b['title'] == 'b2' and b['done_when'] == 'y2' and 'Former title: b.' in b['history'][0]['note']
    assert c['status'] == 'open' and len(c['history']) == 1 and needs == {'W-0003': {'group': 'none'}}
    assert rep['done'] == 1 and rep['partly'] == 1 and rep['open'] == 1
    snap = json.dumps(work, sort_keys=True)
    rep = apply_review(work, review, needs)
    assert json.dumps(work, sort_keys=True) == snap and sum(rep.values()) == 0, rep
    print('apply_desk_review selftest OK')
    return 0


def main(argv):
    if '--selftest' in argv:
        return selftest()
    dry = '--dry-run' in argv
    wp, rp, np_ = (os.path.join(_HERE, n) for n in ('work.json', 'desk_review.json', 'needs.json'))
    work = json.load(io.open(wp, encoding='utf-8'))
    review = json.load(io.open(rp, encoding='utf-8'))
    needs = json.load(io.open(np_, encoding='utf-8'))
    before = json.dumps(work, ensure_ascii=False, indent=2) + '\n'
    nbefore = json.dumps(needs, ensure_ascii=False, indent=1) + '\n'
    rep = apply_review(work, review, needs)
    # a closed row needs nothing from the operator
    closed = {it['id'] for it in work['items'] if it.get('status') not in ACTIONABLE}
    for wid in [k for k in needs if k in closed]:
        del needs[wid]
    after = json.dumps(work, ensure_ascii=False, indent=2) + '\n'
    nafter = json.dumps(needs, ensure_ascii=False, indent=1) + '\n'
    print('desk review applied:', ', '.join('%s %d' % (k, v) for k, v in rep.items()))
    if dry:
        print('DRY RUN: nothing written (work.json %s)' % ('would change' if after != before else 'unchanged'))
        return 0
    if after != before:
        io.open(wp, 'w', encoding='utf-8', newline='\n').write(after)
    if nafter != nbefore:
        io.open(np_, 'w', encoding='utf-8', newline='\n').write(nafter)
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
