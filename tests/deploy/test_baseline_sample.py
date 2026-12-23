"""The spec of a small baseline (W-0813, W-0794): the tables and the columns are those of the full
baseline, only the row filter is narrower.  Run: python tests/deploy/test_baseline_sample.py
"""
import os
import subprocess
import sys

R = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'scripts', 'baseline')
G = os.path.join(R, 'gen_sample_spec.py')


def run(*args):
    return subprocess.run([sys.executable, G, *args], capture_output=True, encoding='utf8')


full = [l.split('\t') for l in open(os.path.join(R, 'baseline_spec.tsv'), encoding='utf8').read().splitlines()]
r = run('SMR')
assert r.returncode == 0, r.stderr
small = [l.split('\t') for l in r.stdout.splitlines()]
assert [f[:3] for f in full] == [s[:3] for s in small], 'the order, the tables or the columns differ'
for f, s in zip(full, small):
    head = f[3].split(' FROM public."%s"' % f[1])[0]
    assert s[3].startswith(head + ' FROM public."%s" WHERE ' % f[1]), 'the columns read from %s differ' % f[1]
    where = f[3][len(head) + len(' FROM public."%s"' % f[1]):].strip()
    if where:
        assert where[6:] in s[3], 'the filter of the full baseline is lost for %s' % f[1]
for bad in (["smr"], ["SMR' OR 1=1"], [], ['SMR', 'DEU']):
    assert run(*bad).returncode != 0, 'accepted: %r' % bad
print('ok: %d tables, the same columns, a narrower filter, a wrong country code is refused' % len(small))
