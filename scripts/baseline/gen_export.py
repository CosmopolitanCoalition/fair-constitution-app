"""Writes baseline_spec.tsv (load order, table, column list, SELECT) from spec.json and cols.tsv."""
import json, re, os
D = os.path.dirname(os.path.abspath(__file__))
S = json.load(open(D + '/spec.json', encoding='utf8'))
cols = {}
for l in open(D + '/cols.tsv', encoding='utf8').read().strip().split('\n'):
    t, c = l.split('\t', 1)
    cols[t] = [x.split(':', 1)[0] for x in re.split(r' (?=[a-z_0-9]+:)', c)]
ORDER = ['jurisdictions', 'geoboundary_metadata', 'worldpop_rasters', 'constitutional_settings', 'jurisdiction_centroids', 'jurisdiction_simplified', 'jurisdiction_adjacency', 'jurisdiction_adjacency_parents', 'legislatures', 'executives', 'judiciaries', 'election_boards', 'social_spaces', 'election_board_members', 'legislature_district_maps', 'district_subdivisions', 'legislature_districts', 'legislature_district_jurisdictions', 'legislature_type_b_groupings', 'legislature_type_b_panels', 'legislature_type_b_panel_jurisdictions', 'apportionment_ledger', 'apportionment_ledger_scopes', 'district_shape_stats']
kept = {t['table']: t for t in S['tables'] if t['class'] in ('KEEP_ALL', 'KEEP_ROWS')}
assert set(kept) == set(ORDER), (set(kept) ^ set(ORDER))
SCRUB = "CASE WHEN status = 'failed' OR reason LIKE 'transient%' OR reason LIKE '%SQLSTATE%' THEN NULL ELSE reason END"
out = []
for i, t in enumerate(ORDER, 1):
    k = kept[t]; reset = {r['column']: r['to'] for r in (k.get('reset_columns') or [])}
    for c in reset: assert c in cols[t], (t, c)
    if t in ('apportionment_ledger', 'apportionment_ledger_scopes'):
        assert 'reason' in cols[t], t
        reset['reason'] = SCRUB if 'status' in cols[t] else SCRUB.replace("status = 'failed'", "map_status = 'failed' OR compute_status = 'failed'")
    sel = ', '.join(('%s AS "%s"' % (reset[c], c)) if c in reset else '"%s"' % c for c in cols[t])
    q = 'SELECT %s FROM public."%s"' % (sel, t) + (' WHERE ' + k['where'] if k.get('where') else '')
    assert '\t' not in q and '\n' not in q
    out.append('%02d\t%s\t%s\t%s' % (i, t, ', '.join('"%s"' % c for c in cols[t]), q))
open(D + '/baseline_spec.tsv', 'w', encoding='utf8', newline='\n').write('\n'.join(out) + '\n')
print(len(out), 'tables')
