"""Writes the spec of a SMALL baseline: one country with its places, and Earth above it (W-0813, W-0794).

  python3 scripts/baseline/gen_sample_spec.py SMR > /path/to/work/baseline_spec.tsv
  SMALL=1 B=/path/to/work SRC_REPO=$PWD bash scripts/baseline/export_baseline.sh

The rows are the same rows a full baseline holds; only the row filter is narrower. The tables and the
columns are line for line those of baseline_spec.tsv, so the load program takes the small baseline
as it takes the full one. Use: a first start in a virtual machine, a copy between two boxes, and a
stop in the middle of a load, in minutes. It is not a baseline for a box that people use.
"""
import os
import re
import sys

D = os.path.dirname(os.path.abspath(__file__))


def conditions(iso):
    """The row filter of each table. Every table a kept row points at keeps that row too."""
    own = "SELECT id FROM public.jurisdictions WHERE iso_code = '%s'" % iso
    places = "SELECT id FROM public.jurisdictions WHERE iso_code = '%s' OR parent_id IS NULL" % iso
    chambers = "SELECT id FROM public.legislatures WHERE jurisdiction_id IN (%s)" % own
    maps = "SELECT id FROM public.legislature_district_maps WHERE legislature_id IN (%s)" % chambers
    districts = "SELECT id FROM public.legislature_districts WHERE map_id IN (%s)" % maps
    groupings = "SELECT id FROM public.legislature_type_b_groupings WHERE legislature_id IN (%s)" % chambers
    boards = "SELECT id FROM public.election_boards WHERE jurisdiction_id IN (%s)" % places
    at_place = "jurisdiction_id IN (%s)" % places
    in_chamber = "legislature_id IN (%s)" % chambers
    return {
        'jurisdictions': "id IN (%s)" % places,
        'geoboundary_metadata': "iso_code = '%s'" % iso,
        'worldpop_rasters': "iso_code = '%s'" % iso,
        'constitutional_settings': at_place,
        'jurisdiction_centroids': at_place,
        'jurisdiction_simplified': at_place,
        'jurisdiction_adjacency': "parent_id IN (%s)" % own,
        'jurisdiction_adjacency_parents': "parent_id IN (%s)" % own,
        'legislatures': at_place,
        'executives': at_place,
        'judiciaries': at_place,
        'election_boards': at_place,
        'social_spaces': at_place,
        'election_board_members': "election_board_id IN (%s)" % boards,
        'legislature_district_maps': in_chamber,
        'district_subdivisions': "map_id IN (%s)" % maps,
        'legislature_districts': "map_id IN (%s)" % maps,
        'legislature_district_jurisdictions': "district_id IN (%s)" % districts,
        'legislature_type_b_groupings': in_chamber,
        'legislature_type_b_panels': "grouping_id IN (%s)" % groupings,
        'legislature_type_b_panel_jurisdictions': "grouping_id IN (%s)" % groupings,
        'apportionment_ledger': in_chamber,
        'apportionment_ledger_scopes': in_chamber,
        'district_shape_stats': 'false',
    }


def sample_lines(iso, spec_path):
    if not re.fullmatch(r'[A-Z]{3}', iso):
        raise SystemExit('Give the three-letter code of one country, for example SMR.')
    cond, out = conditions(iso), []
    with open(spec_path, encoding='utf8') as f:
        for line in f.read().splitlines():
            n, table, cols, query = line.split('\t')
            if table not in cond:
                raise SystemExit('The table %s has no row filter in gen_sample_spec.py.' % table)
            head, tail = query.split(' FROM public."%s"' % table, 1)
            where = tail.strip()
            if where and not where.startswith('WHERE '):
                raise SystemExit('The query of %s has an unknown form.' % table)
            keep = '(%s) AND (%s)' % (where[6:], cond[table]) if where else cond[table]
            out.append('\t'.join([n, table, cols, '%s FROM public."%s" WHERE %s' % (head, table, keep)]))
    if len(out) != len(cond):
        raise SystemExit('The spec does not name every table of gen_sample_spec.py.')
    return out


if __name__ == '__main__':
    if len(sys.argv) != 2:
        raise SystemExit(__doc__)
    sys.stdout.reconfigure(encoding='utf8', newline='\n')
    print('\n'.join(sample_lines(sys.argv[1], os.path.join(D, 'baseline_spec.tsv'))))
