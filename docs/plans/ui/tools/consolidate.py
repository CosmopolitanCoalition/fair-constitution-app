"""Operator order 2026-12-20: every open row sits in a future wave; related rows become one row; rows nobody asked for are removed.
One run on the 483-row list. Reads the lanes of themed_plan.py. Writes work.json, needs.json, status.json and waves.json. Adds no row."""
import json, io, sys
src = io.open('themed_plan.py', encoding='utf-8').read().split('def main')[0]
ns = {}; exec(src, ns); R, W, D = ns['R'], ns['W'], ns['D']
T = 'A full test run is not a piece of work. The tests run at every wave close.'
REMOVED = {'W-0841': T, 'W-0842': T, 'W-0901': 'A stale comment in the code. Not a feature.', 'W-0988': 'A check the desk invented. Nobody asked for it.',
 'W-0992': 'A measurement the desk invented. Nobody asked for it.', 'W-1071': 'A note, not work.', 'W-1074': 'A note for later, not work.',
 'W-1090': 'A pointer to other rows. It repeated them.', 'W-1091': 'One slow read on the demo box. The demo box will be wiped.',
 'W-0675': 'A hardware idea of the desk for the demo box. The demo box will be wiped.', 'W-0835': 'A change to a test, not to the product.',
 'W-0848': 'It repeated the security rows.', 'W-1064': 'The two-box proof (W-1063) runs on the same database and proves the same thing.',
 'W-1075': 'A choice the desk left for itself. The settings stay as built.', 'W-1078': 'A change to a desk check tool, not to the product.'}
TO_TRANSL = R('446')
H = [
 ('You sign in on Voyager and Vinculum, then the desk walks first start', 'The whole first-start flow is walked on a real box. It needs one sign-in by you in Edge on each box.', 'operator_run', D[1][3]),
 ('Your decisions, from a chair', 'Each part waits for one decision of yours.', 'other', '1070 1025 1052 1054 1055 689 757 758 759 760 762 764 765 808 713 847 489 511 513 552 538 562 536'),
 ('Things you try with your own voice, TV, phone and camera', 'Each part needs you or a device of yours in the room.', 'device', '844 845 797 989 974 782 784 785 777 925 582 623 730 740 741 805 743 548 549 448 680 673 742 677 675 821'),
 ('Accounts you connect', 'Each part needs an account that only you can create or sign in to. Streaming and Matrix calls are first.', 'account', '986 543 568 501 683 556 606 527 539 498 800 824 781 622 547 532 990 991 724 738 739 564 641 750 748 1037 1038 1040 1041 1042 1046 1050 537 663 666'),
 ('The snapshot and the real installs', 'Each part is a wipe, an install or a release that happens on your command.', 'operator_run', '610 611 616 559 561 722 793 794 796 798 801 802 803 806 829 809 811 815 816 817 649 770 650 540 756'),
 ('Security on the real boxes, pilots with real people, your own data', 'Each part needs the real mesh, real people or your personal data.', 'other', '655 656 657 658 659 660 662 812 652 653 654 664 667 669 819 825 987 818 826 665 643 846'),
]
TRANSL = R('983 515 535 843 855 955 790 776 1068') + TO_TRANSL; LATER = R('968 969 970 1021 502 638 508')
w = json.load(io.open('work.json', encoding='utf-8')); items = w['items']; by = {r['id']: r for r in items}
needs = json.load(io.open('needs.json', encoding='utf-8')); old_needs = dict(needs); st = json.load(io.open('status.json', encoding='utf-8'))
before = [r['id'] for r in items if r.get('status') in ('open', 'deferred')]; assert len(before) == 483, len(before)
note = lambda r, t: r.setdefault('history', []).append({'date': '2026-12-20', 'note': t})
waves = []
for name, label, goal, lanes in W: waves.append({'label': label, 'goal': goal, 'kind': 'code', 'lanes': [(a, c, R(r)) for a, c, r in lanes]})
for i in (0, 2, 3): waves.append({'label': D[i][1], 'goal': D[i][2], 'kind': 'desk', 'lanes': [(D[i][1], D[i][2], R(D[i][3]))]})
for label, goal, grp, rows in H: waves.append({'label': label, 'goal': goal, 'kind': 'human', 'group': grp, 'lanes': [(label, goal, R(rows))]})
waves.append({'label': 'Deferred by you', 'goal': 'These wait until you call for them. The translation pass comes before the multi-household launch.', 'kind': 'deferred',
 'lanes': [('The translation pass', 'Every part is text in the other 75 languages, or the tool that moves that text.', TRANSL)] + [(by[i]['title'], 'Deferred by you.', [i]) for i in LATER]})
seen, out, merged = [], [], 0
for n, wv in enumerate(waves, 1):
    wid = 'N%02d' % n; wname = 'Wave %d: %s' % (n, wv['label']); leads = []; human = wv['kind'] == 'human'
    for k, (area, why, rows) in enumerate(wv['lanes'], 1):
        rows = [i for i in rows if i not in REMOVED and (wv['kind'] == 'deferred' or i not in TO_TRANSL)]; seen += rows; lead = by[rows[0]]
        def line(i):
            nd = old_needs.get(i) or {}; you = (' You: ' + nd['step']) if human and nd.get('step') else ''
            return '- [ ] %s: %s.%s' % (i, by[i]['title'].rstrip('.'), you)
        plines = [line(i) for i in rows]
        for i in rows[1:]:
            r = by[i]; r.update(status='moot', phase='done', order=None, title='[part of %s] %s' % (lead['id'], r['title'])); merged += 1
            note(r, 'Operator order 2026-12-20: consolidated. This row is now a part of %s (%s). It is not done. Its work is counted there.' % (lead['id'], wname))
        if len(rows) > 1 or wv['kind'] != 'deferred':
            lead.update(title=area, done_when='Every part listed in this row is done and checked. A part that is done has [x] in the list.',
              detail='Due by the end of wave %d (%s).\nWhy these parts are one row: %s\nParts (each was its own row until 2026-12-20; its full text is in the Archive tab under its number):\n%s' % (n, wv['label'], why, '\n'.join(plines)))
            note(lead, 'Operator order 2026-12-20: consolidated. %d parts in one row, due by the end of %s.' % (len(rows), wname))
        lead.update(status='deferred' if wv['kind'] == 'deferred' else 'open', phase=wid, order=n * 100 + k, depends_on=[], blocker='operator_run' if human else 'none')
        needs[lead['id']] = {'group': wv['group'], 'thing': wv['label'], 'step': wv['goal'], 'desk_can': 'The desk does its part of each item after your step.'} if human else {'group': 'none'}
        leads.append({'row': lead['id'], 'area': area, 'why': why, 'parts': rows})
    out.append({'id': wid, 'name': 'Wave %d' % n, 'label': wv['label'], 'goal': wv['goal'], 'kind': wv['kind'], 'lanes': leads, 'rows': [l['row'] for l in leads]})
for i, why in REMOVED.items():
    r = by[i]; r.update(status='moot', phase='done', order=None, title='[removed 2026-12-20] ' + r['title']); note(r, 'Operator order 2026-12-20: removed. ' + why); seen.append(i)
assert sorted(seen) == sorted(before), (sorted(set(before) - set(seen)), sorted({i for i in seen if seen.count(i) > 1}), sorted(set(seen) - set(before)))
w['phases'] = [p for p in w['phases'] if not p['id'].startswith('N')] + [{'id': o['id'], 'name': o['name'] + ': ' + o['label'], 'stage': 'SF', 'goal': o['goal'], 'needs': '',
  'lanes': [{'n': k, 'text': l['area'], 'rows': [l['row']], 'kind': 'desk'} for k, l in enumerate(o['lanes'], 1)]} for o in out]
w['stages'] = [s for s in w['stages'] if s['id'] != 'SF'] + [{'id': 'SF', 'name': 'The waves from 2026-12-20, in order (list frozen)', 'fleets': [o['id'] for o in out]}]
desk = [o['id'] for o in out if o['kind'] in ('code', 'desk')]; rest = [o['id'] for o in out if o['kind'] not in ('code', 'desk')]
w['desk_order'].update(rule='Operator order 2026-12-20. The list is frozen. The desk works the waves in order: code waves, then the desk waves on the boxes. The waves that need the operator are last. No wave starts without his order.', desk_first=desk, then=rest)
openids = [l['row'] for o in out for l in o['lanes']]; nparts = sum(len(l['parts']) for o in out for l in o['lanes'])
now = sys.argv[1]
st.update(updated_at=now, now={'name': 'Nothing runs. The operator stopped wave T on 2026-12-20. He ordered the list consolidated. No wave starts until he orders it after his next usage reset.', 'started': now, 'lanes': [], 'close': ''})
st['plan'] = {'frozen_at': '2026-12-20', 'baseline': len(openids), 'baseline_ids': openids, 'parts_total': nparts, 'parts_done': [], 'waves': out, 'waiting': [], 'deferred': [],
 'rule': 'Operator order 2026-12-20. The list is frozen. No row is added without the operator. Every open row is in one wave and is due by the end of that wave. Every fleet and wave of the past is closed. The waves that need the operator are last. Before the order: 483 open rows. %d of them became parts of the row of their lane (a part is not done until it has [x]). %d were removed. Now: %d rows with %d parts.' % (merged, len(REMOVED), len(openids), nparts)}
st['next'] = [{'name': '%s: %s (%d rows, %d parts)' % (o['name'], o['label'], len(o['rows']), sum(len(l['parts']) for l in o['lanes'])), 'what': o['goal'], 'rows': o['rows']} for o in out]
st['expect'] = ['The desk is done after wave 10. Waves 11 to 16 need you. Wave 17 is deferred by you.', 'No wave starts until you order it.',
 '4 questions are open: #q-chamber-size-few-residents, #q-residency-who-verifies, #q-mesh-ballot-copy-hour, #q-mesh-copy-holder-can-read. The desk adds no question.']
json.dump({'date': '2026-12-20', 'before': 483, 'merged': merged, 'removed': REMOVED, 'waves': out}, io.open('waves.json', 'w', encoding='utf-8', newline='\n'), ensure_ascii=False, indent=1)
for p, d in (('work.json', w), ('needs.json', needs), ('status.json', st)): json.dump(d, io.open(p, 'w', encoding='utf-8', newline='\n'), ensure_ascii=False, indent=1)
print('rows', len(openids), 'parts', nparts, 'merged', merged, 'removed', len(REMOVED))
for o in out: print(o['name'], '|', o['kind'], '|', o['label'], '|', ' ; '.join('%s %s (%d)' % (l['row'], l['area'][:44], len(l['parts'])) for l in o['lanes']))
