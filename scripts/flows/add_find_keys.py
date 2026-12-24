#!/usr/bin/env python3
"""Lane GF13: add the finder's `keywords` and the `starter` mark to the flow files on main.

One scripted edit. Each list is small and literal. The line goes right after `spoken_names`, so
the rest of each file keeps its own layout. A file that already holds the key is left alone, so a
second run changes nothing. Flow files of other lanes are not named here and are not touched.

    python3 scripts/flows/add_find_keys.py
"""
import json
import pathlib
import re

ROOT = pathlib.Path(__file__).resolve().parents[2] / 'resources' / 'flows'

KEYWORDS = {
    'add-task': ['todo', 'chore', 'reminder', 'list'],
    'advocate-first-case': ['lawyer', 'represent', 'counsel', 'defend'],
    'become-resident': ['home', 'address', 'move', 'live here', 'register'],
    'board-chair-vote': ['chair', 'board', 'organization', 'elect'],
    'calendar-event': ['calendar', 'appointment', 'schedule', 'date'],
    'certify-election': ['results', 'count', 'tally', 'election board'],
    'chamber-vote': ['legislature', 'motion', 'yes or no', 'bill vote'],
    'committee-meeting': ['agenda', 'minutes', 'call a meeting'],
    'committee-preferences': ['committee', 'rank', 'preference'],
    'court-hearing': ['judge', 'trial', 'court'],
    'department-governors': ['governor', 'department'],
    'emergency-powers': ['emergency', 'disaster', 'crisis'],
    'executive-order': ['decree', 'order', 'executive'],
    'file-appeal': ['higher court', 'review', 'judgement'],
    'invite-household': ['family', 'invite', 'member', 'household'],
    'judge-verdict': ['judgement', 'ruling', 'decide', 'sentence'],
    'jury-service': ['jury', 'summons', 'trial'],
    'make-routine': ['automation', 'morning', 'every day'],
    'bluetooth-speaker': ['bluetooth', 'headset', 'headphones', 'speaker', 'gamepad', 'usb'],
    'pair-screen': ['tv', 'display', 'tablet', 'monitor'],
    'propose-bill': ['law', 'legislation', 'draft'],
    'ranked-ballot': ['election', 'rank', 'candidates', 'stv'],
    'sign-petition': ['signature', 'initiative', 'sign'],
    'speaker-session': ['speaker', 'floor', 'agenda'],
    'stand-for-office': ['candidate', 'campaign', 'nominate'],
    'start-organization': ['company', 'business', 'nonprofit', 'party', 'cooperative'],
    'start-petition': ['initiative', 'collect signatures'],
    'vote-referendum': ['yes or no', 'ballot question', 'measure'],
    'witness-testimony': ['testify', 'evidence', 'statement'],
    'meeting-transcript': ['transcript', 'captions', 'subtitles', 'translation'],
    # Lane GF12: the flows inside an organization.
    'board-election': ['directors', 'board seats', 'shareholders', 'governance'],
    'endorse-candidate': ['support', 'recommend', 'back a candidate'],
    'issue-trade-shares': ['stock', 'equity', 'owner', 'exchange', 'investor'],
    'join-organization': ['membership', 'job', 'employer', 'hire'],
    'make-agreement': ['contract', 'deal', 'terms', 'promise'],
    'worker-representation': ['employees', 'union', 'labor', 'codetermination'],
    # Lane GF14: the role flows.
    'file-case': ['court', 'case', 'lawsuit', 'claim', 'sue'],
    'budget-act': ['budget', 'money', 'spending', 'appropriation'],
    'nominate-judge': ['judge', 'court', 'nominate', 'bench'],
    'department-report': ['report', 'department', 'governor', 'board'],
    'schedule-election': ['election', 'dates', 'schedule', 'board'],
}

STARTERS = ['become-resident', 'ranked-ballot', 'sign-petition']


def insert_after_spoken_names(text: str, lines: list[str]) -> str:
    rows = text.split('\n')
    at = next(i for i, r in enumerate(rows) if r.lstrip().startswith('"spoken_names"'))
    end = at
    while ']' not in rows[end]:
        end += 1
    indent = re.match(r'\s*', rows[at]).group(0)
    return '\n'.join(rows[:end + 1] + [indent + line for line in lines] + rows[end + 1:])


def main() -> None:
    for fid in sorted(set(KEYWORDS) | set(STARTERS)):
        path = ROOT / (fid + '.json')
        text = path.read_text(encoding='utf-8')
        data = json.loads(text)
        lines = []
        if 'keywords' not in data and fid in KEYWORDS:
            lines.append('"keywords": ' + json.dumps(KEYWORDS[fid]) + ',')
        if 'starter' not in data and fid in STARTERS:
            lines.append('"starter": true,')
        if not lines:
            continue
        out = insert_after_spoken_names(text, lines)
        json.loads(out)  # still one sound file
        path.write_text(out, encoding='utf-8', newline='\n')
        print('added to', fid)


if __name__ == '__main__':
    main()
