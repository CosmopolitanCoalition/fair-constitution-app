#!/usr/bin/env python3
"""Writes resources/registry/assistant_parity.json, the list the parity page reads (W-0632, W-0536).

The list holds the feature NAMES of the home assistant, one row each, with:
  - the row ids that name the feature in this repository (J-xxxx and N-xxx ids; "J-0001 to J-0023" is a range),
  - its group (voice, media, home, calendar, messages, assistant, system),
  - the Statecraft page (a page registry id) or tool (an assistant tool id) that does the job, or none,
  - the work row in docs/plans/ui/tools/work.json that tracks it.

The only sources are files in this repository:
  docs/architecture/VOYAGER_INTERFACE_PLAN.md  (the N- rows of its table)
  docs/plans/ui/tools/work.json                (the rows whose title or detail carry J- or N- ids)
The names below are written in plain words from those rows. Nothing is read from another machine.

The script checks each row before it writes:
  - each cited id appears in its source (the plan file, or the title or detail of the work row);
  - each work row exists in work.json;
  - each page id exists in resources/registry/pages.json, each tool id and toolkit in ToolCatalog.php,
    each routine step kind in Routines.php;
  - no text holds an email address, a phone number, an IP address or a web address with a host.
It refuses to write when a check fails.

Run: python3 scripts/registry/build_parity_list.py        (writes the file)
     python3 scripts/registry/build_parity_list.py --check (exits 1 when the file is stale or a check fails)
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / 'resources' / 'registry' / 'assistant_parity.json'
PLAN = ROOT / 'docs' / 'architecture' / 'VOYAGER_INTERFACE_PLAN.md'
WORK = ROOT / 'docs' / 'plans' / 'ui' / 'tools' / 'work.json'
PAGES = ROOT / 'resources' / 'registry' / 'pages.json'
CATALOG = ROOT / 'app' / 'Services' / 'Assistant' / 'ToolCatalog.php'
ROUTINES = ROOT / 'app' / 'Services' / 'Routines' / 'Routines.php'

GROUPS = ['voice', 'media', 'home', 'calendar', 'messages', 'assistant', 'system']

# For the feature package view (W-0536): what each group needs in Statecraft.
#   toolkits       assistant toolkits whose built tools are the group's service
#   pages          page registry ids that are the group's tab
#   spoken         words a person says to open the group's page (read by the page finder at run time)
#   routine_kinds  routine step kinds that serve the group
GROUP_PARTS = {
    'voice': {'toolkits': [], 'pages': ['workspace-voice', 'settings-voice-print'], 'spoken': ['voice'], 'routine_kinds': ['say']},
    'media': {'toolkits': ['media'], 'pages': ['workspace-media', 'workspace-music', 'settings-sound'], 'spoken': ['music', 'media'], 'routine_kinds': []},
    'home': {'toolkits': ['home_devices', 'screens'], 'pages': ['workspace-devices', 'display-home', 'household'], 'spoken': ['household', 'display home'], 'routine_kinds': ['scene']},
    'calendar': {'toolkits': ['calendar', 'tasks', 'timers'], 'pages': ['workspace-calendar', 'workspace-tasks', 'workspace-routines', 'workspace-timers'], 'spoken': ['calendar', 'tasks', 'routines'], 'routine_kinds': ['events', 'tasks_due', 'add_task']},
    'messages': {'toolkits': ['mail', 'phone', 'people', 'messages_posts'], 'pages': ['workspace-inbox', 'workspace-texts', 'workspace-messages', 'workspace-contacts', 'posts'], 'spoken': ['mail', 'texts', 'messages', 'contacts'], 'routine_kinds': ['mail_count']},
    'assistant': {'toolkits': ['notes', 'this', 'daily'], 'pages': ['workspace-jarvis', 'settings-memory', 'settings-tools'], 'spoken': ['notes'], 'routine_kinds': ['say']},
    'system': {'toolkits': ['node'], 'pages': ['node-health', 'node-reach', 'settings-interfaces', 'setup-personal'], 'spoken': ['settings'], 'routine_kinds': []},
}

# One feature per line: id, name, row ids, group, link (page:<id>, tool:<id> or none), work row, source.
# source "work" means the row ids are in the work row's title or detail; "plan" means they are in the plan file.
FEATURES = [
    # W-0551 Voice loop quality (J-0001 to J-0023).
    ('voice-long-listening', 'Long listening that ends on a real pause', ['J-0001 to J-0023'], 'voice', 'page:workspace-voice', 'W-0551', 'work'),
    ('voice-yes-no', 'Yes or no without the wake word', ['J-0001 to J-0023'], 'voice', 'page:workspace-voice', 'W-0551', 'work'),
    ('voice-mic-closes', 'Microphone closes after an answer', ['J-0001 to J-0023'], 'voice', 'page:workspace-voice', 'W-0551', 'work'),
    ('voice-failure-reason', 'Each failure says why', ['J-0001 to J-0023'], 'voice', 'page:workspace-voice', 'W-0551', 'work'),
    ('voice-accuracy', 'Speech accuracy measure', ['J-0001 to J-0023'], 'voice', 'page:node-health', 'W-0551', 'work'),
    # W-0563 One wake word, several microphones (J-0141, J-0142).
    ('voice-one-wake-word', 'One wake word, several microphones', ['J-0141', 'J-0142'], 'voice', 'none', 'W-0563', 'work'),
    # W-0538 (N-voiceid).
    ('voice-speaker-id', 'Speaker identification', ['N-voiceid'], 'voice', 'page:settings-voice-print', 'W-0538', 'work'),
    # W-0554 Media and sound parity (J-0013, J-0064 to J-0068).
    ('media-audio-track', 'Audio track choice', ['J-0013', 'J-0064 to J-0068'], 'media', 'page:workspace-media', 'W-0554', 'work'),
    ('media-full-screen', 'Full-screen player', ['J-0013', 'J-0064 to J-0068'], 'media', 'page:workspace-media', 'W-0554', 'work'),
    ('media-speaker-output', 'Sound output to a speaker', ['J-0013', 'J-0064 to J-0068'], 'media', 'tool:play', 'W-0554', 'work'),
    ('media-music-by-voice', 'Music by voice', ['J-0013', 'J-0064 to J-0068'], 'media', 'tool:mus_play', 'W-0554', 'work'),
    # W-0555 Screens and navigation parity (J-0049 to J-0054, J-0073 to J-0079).
    ('system-tab-groups', 'Tab groups on a display', ['J-0049 to J-0054', 'J-0073 to J-0079'], 'system', 'page:display-home', 'W-0555', 'work'),
    ('system-app-launcher', 'App launcher', ['J-0049 to J-0054', 'J-0073 to J-0079'], 'system', 'page:display-home', 'W-0555', 'work'),
    ('system-screen-keyboard', 'On-screen keyboard', ['J-0049 to J-0054', 'J-0073 to J-0079'], 'system', 'page:display-home', 'W-0555', 'work'),
    ('system-alerts', 'System alerts', ['J-0049 to J-0054', 'J-0073 to J-0079'], 'system', 'page:display-home', 'W-0555', 'work'),
    ('home-device-panel', 'Device control panel', ['J-0049 to J-0054', 'J-0073 to J-0079'], 'home', 'page:workspace-devices', 'W-0555', 'work'),
    # W-0556 Mail, texts, contacts and calendar commands (J-0056 to J-0059).
    ('messages-mailbox', 'Connect a mailbox', ['J-0056 to J-0059'], 'messages', 'page:workspace-services', 'W-0556', 'work'),
    ('messages-mail-aloud', 'Mail read aloud', ['J-0056 to J-0059'], 'messages', 'tool:inbox_summary', 'W-0556', 'work'),
    ('messages-dictate-text', 'Dictate a text reply and send it with a button', ['J-0056 to J-0059'], 'messages', 'tool:texts', 'W-0556', 'work'),
    ('messages-contacts-voice', 'Contacts by voice', ['J-0056 to J-0059'], 'messages', 'tool:contacts', 'W-0556', 'work'),
    ('calendar-commands', 'Calendar commands by voice', ['J-0056 to J-0059'], 'calendar', 'tool:agenda', 'W-0556', 'work'),
    # W-0557 Tasks, routines and dashboards (J-0081 to J-0088).
    ('calendar-one-task-system', 'One task system', ['J-0081 to J-0088'], 'calendar', 'tool:tasks', 'W-0557', 'work'),
    ('calendar-local', 'Local calendar', ['J-0081 to J-0088'], 'calendar', 'page:workspace-calendar', 'W-0557', 'work'),
    ('calendar-routines', 'Routine catalogue', ['J-0081 to J-0088'], 'calendar', 'page:workspace-routines', 'W-0557', 'work'),
    ('calendar-dashboards', 'Dashboards', ['J-0081 to J-0088'], 'calendar', 'none', 'W-0557', 'work'),
    # W-0558 Context awareness and memory (J-0019 to J-0023, J-0027 to J-0034).
    ('assistant-current-screen', 'Knows the current screen', ['J-0019 to J-0023', 'J-0027 to J-0034'], 'assistant', 'tool:this_item', 'W-0558', 'work'),
    ('assistant-recent-pages', 'Knows recent navigation', ['J-0019 to J-0023', 'J-0027 to J-0034'], 'assistant', 'none', 'W-0558', 'work'),
    ('assistant-memory', 'Durable memory the person can edit', ['J-0019 to J-0023', 'J-0027 to J-0034'], 'assistant', 'page:settings-memory', 'W-0558', 'work'),
    # W-0559 Onboarding and setup for a fresh node (J-0126 to J-0133, J-0237).
    ('system-one-command-install', 'Install with one command', ['J-0126 to J-0133', 'J-0237'], 'system', 'none', 'W-0559', 'work'),
    ('system-hardware-check', 'Hardware check of a new box', ['J-0126 to J-0133', 'J-0237'], 'system', 'page:setup-personal', 'W-0559', 'work'),
    ('system-owner-setup', 'Setup walk-through for the owner', ['J-0126 to J-0133', 'J-0237'], 'system', 'page:setup-personal', 'W-0559', 'work'),
    ('system-credential-setup', 'Credential setup', ['J-0126 to J-0133', 'J-0237'], 'system', 'page:workspace-services', 'W-0559', 'work'),
    # W-0560 Screens, satellites and room hardware (J-0134 to J-0160).
    ('home-several-screens', 'More than one screen in one home', ['J-0134 to J-0160'], 'home', 'page:settings-interfaces', 'W-0560', 'work'),
    ('home-several-microphones', 'More than one microphone in one home', ['J-0134 to J-0160'], 'home', 'none', 'W-0560', 'work'),
    # The N- rows of the plan table.
    ('home-household-accounts', 'Household accounts, invites and roles', ['N-hhadmin'], 'home', 'page:household', 'W-0491', 'plan'),
    ('assistant-scopes', 'Private, household and guest scopes', ['N-private'], 'assistant', 'page:settings-audience', 'W-0522', 'plan'),
    ('calendar-shared-spaces', 'Shared household calendar, tasks, notes and media', ['N-spaces'], 'calendar', 'page:household', 'W-0493', 'plan'),
    ('messages-consent-grants', 'Consent grants', ['N-grant'], 'messages', 'page:settings-sharing', 'W-0503', 'plan'),
    ('messages-cross-node', 'Messages across nodes', ['N-xmsg'], 'messages', 'page:workspace-messages', 'W-0528', 'plan'),
    ('system-org-relations', 'Business and organization relationships', ['N-orgrel'], 'system', 'page:org-mine', 'W-0507', 'plan'),
    ('system-operator-onboarding', 'Community operator onboarding', ['N-opboard'], 'system', 'page:setup-operator', 'W-0494', 'plan'),
    ('messages-scoped-posts', 'Community posts with privacy scopes', ['N-capprivacy'], 'messages', 'page:posts', 'W-0541', 'work'),
    ('system-feature-package', 'Data-free feature package', ['N-pkg', 'N-import'], 'system', 'none', 'W-0536', 'work'),
    ('system-client-signin', 'Sign in as a client of this node', ['N-signin', 'N-client'], 'system', 'page:settings-interfaces', 'W-0537', 'work'),
    ('home-many-at-one-screen', 'Several people at one television', ['N-tvmulti'], 'home', 'page:display-picker', 'W-0538', 'work'),
    ('home-guest-mode', 'Guest mode', ['N-guest'], 'home', 'page:display-guest', 'W-0538', 'work'),
    ('home-person-tabs', 'Per-person tabs', ['N-usertabs'], 'home', 'page:display-home', 'W-0538', 'work'),
    ('system-public-access', 'Public access and remote access', ['N-pubaccess', 'N-remote'], 'system', 'page:node-reach', 'W-0539', 'work'),
    ('system-ready-gate', 'Ready gate for the home assistant', ['N-defiant-ready'], 'system', 'none', 'W-0540', 'work'),
    ('system-parity-check', 'Parity check of features', ['N-parity'], 'system', 'none', 'W-0632', 'plan'),
]

# The same patterns as App\Services\Parity\ParityList::problems(). A match means the text holds personal or host data.
PATTERNS = {
    'email': re.compile(r'[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}', re.I),
    'phone': re.compile(r'\+?\d(?:[\s().\-]?\d){8,}'),
    'ipv4': re.compile(r'\b\d{1,3}(?:\.\d{1,3}){3}\b'),
    'ipv6': re.compile(r'\b(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{1,4}\b', re.I),
    'url': re.compile(r'\b[a-z][a-z0-9+.\-]*://[^\s/"\']+|\bwww\.[a-z0-9\-]+', re.I),
}


DAY = re.compile(r'\b\d{4}-\d{2}-\d{2}\b')


def problems(text):
    # A day written as year-month-day is not a phone number. It is taken out before the phone test.
    no_days = DAY.sub(' ', text)
    return [k for k, p in PATTERNS.items() if p.search(no_days if k == 'phone' else text)]


def build():
    errors = []
    plan = PLAN.read_text(encoding='utf-8')
    work = {i['id']: i for i in json.loads(WORK.read_text(encoding='utf-8'))['items']}
    pages = {p['id'] for p in json.loads(PAGES.read_text(encoding='utf-8'))['pages']}
    catalog = CATALOG.read_text(encoding='utf-8')
    tools = set(re.findall(r"\['id' => '([a-z0-9_]+)'", catalog))
    toolkits = set(re.findall(r"^\s*'([a-z_]+)' => \['name' =>", catalog, re.M))
    kinds_line = re.search(r'public const KINDS = \[(.*?)\];', ROUTINES.read_text(encoding='utf-8'))
    kinds = set(re.findall(r"'([a-z_]+)' =>", kinds_line.group(1))) if kinds_line else set()

    seen_ids = set()
    rows = []
    for fid, name, ids, group, link, wrow, source in FEATURES:
        if fid in seen_ids:
            errors.append(f'{fid}: the id is used twice')
        seen_ids.add(fid)
        if group not in GROUPS:
            errors.append(f'{fid}: unknown group {group}')
        if wrow not in work:
            errors.append(f'{fid}: work row {wrow} is not in work.json')
        if source == 'plan':
            text = plan
        else:
            item = work.get(wrow, {})
            text = (item.get('title') or '') + ' ' + (item.get('detail') or '')
        for rid in [part for entry in ids for part in entry.split(' to ')]:
            if not re.search(r'(?<![\w-])' + re.escape(rid) + r'(?![\w-])', text):
                errors.append(f'{fid}: {rid} is not named in its source ({source} {wrow})')
        if link == 'none':
            kind, lid = 'none', None
        else:
            kind, lid = link.split(':', 1)
            if kind == 'page' and lid not in pages:
                errors.append(f'{fid}: page {lid} is not in the page registry')
            if kind == 'tool' and lid not in tools:
                errors.append(f'{fid}: tool {lid} is not in the tool catalogue')
        row = {'id': fid, 'name': name, 'rows': ids, 'group': group,
               'statecraft': {'kind': kind, 'id': lid}, 'work_row': wrow, 'source': source}
        found = problems(json.dumps(row, ensure_ascii=False))
        if found:
            errors.append(f'{fid}: holds {", ".join(found)}')
        rows.append(row)

    for group, parts in GROUP_PARTS.items():
        for tk in parts['toolkits']:
            if tk not in toolkits:
                errors.append(f'group {group}: toolkit {tk} is not in the tool catalogue')
        for pid in parts['pages']:
            if pid not in pages:
                errors.append(f'group {group}: page {pid} is not in the page registry')
        for k in parts['routine_kinds']:
            if k not in kinds:
                errors.append(f'group {group}: routine step kind {k} is not in Routines::KINDS')

    data = {
        'note': 'Made by scripts/registry/build_parity_list.py from docs/architecture/VOYAGER_INTERFACE_PLAN.md and docs/plans/ui/tools/work.json. Feature names only. Do not edit by hand.',
        'groups': GROUPS,
        'group_parts': GROUP_PARTS,
        'features': rows,
    }
    return data, errors


def render(data):
    lines = ['{']
    lines.append('  "note": ' + json.dumps(data['note'], ensure_ascii=False) + ',')
    lines.append('  "groups": ' + json.dumps(data['groups']) + ',')
    lines.append('  "group_parts": {')
    parts = list(data['group_parts'].items())
    for i, (g, p) in enumerate(parts):
        lines.append('    ' + json.dumps(g) + ': ' + json.dumps(p, ensure_ascii=False) + (',' if i < len(parts) - 1 else ''))
    lines.append('  },')
    lines.append('  "features": [')
    for i, row in enumerate(data['features']):
        lines.append('    ' + json.dumps(row, ensure_ascii=False) + (',' if i < len(data['features']) - 1 else ''))
    lines.append('  ]')
    lines.append('}')
    return '\n'.join(lines) + '\n'


def main():
    data, errors = build()
    if errors:
        for e in errors:
            print('ERROR', e, file=sys.stderr)
        sys.exit(1)
    text = render(data)
    if '--check' in sys.argv:
        current = OUT.read_text(encoding='utf-8') if OUT.exists() else ''
        if current != text:
            print('The parity list is stale. Run python3 scripts/registry/build_parity_list.py', file=sys.stderr)
            sys.exit(1)
        print('The parity list is current.')
        return
    OUT.write_text(text, encoding='utf-8', newline='\n')
    print(f'Wrote {OUT.relative_to(ROOT)}: {len(data["features"])} features.')


if __name__ == '__main__':
    main()
