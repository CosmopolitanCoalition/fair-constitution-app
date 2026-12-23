/* W-0616 - the guide for a new node owner.

   The guide is one list of numbered steps. Each step has a title, a few short lines, and the
   pages it uses. A page is named by its id in the page registry (registry/surfaces.js), so the
   link and the page name always come from the registry row. The text lives in the English
   catalogue under c_personal.ogd_*.

   The guide opens on the Learn page at OWNER_GUIDE_HREF. The first-run page links to it too.
   tests/js/ownerGuide.test.mjs checks that every page id has a registry row with an address and
   that every text key exists. */
import { pageById } from '../registry/surfaces.js';

/** The value of ?guide= that opens this guide on the Learn page. */
export const OWNER_GUIDE_SLUG = 'new-owner';

/** The address of the guide. The path is the Learn page row of the registry. */
export const OWNER_GUIDE_HREF = '/learn?guide=' + OWNER_GUIDE_SLUG;

/* The install commands, for each kind of computer. These are commands, not text to translate.
   Each line is the same as a line in the header of get-started.sh or get-started.ps1: download the
   installer, read it, then run it. Nothing from the network is piped into a shell (W-0661). */
export const OWNER_GUIDE_COMMANDS = [
    {
        id: 'unix',
        command: [
            'curl -fsSL -o get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh || wget -O get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh',
            'less get-started.sh',
            'bash get-started.sh',
        ].join('\n'),
    },
    {
        id: 'windows',
        command: [
            'irm https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.ps1 -OutFile get-started.ps1',
            'notepad get-started.ps1',
            'powershell -ExecutionPolicy Bypass -File .\\get-started.ps1',
        ].join('\n'),
    },
];

/* The steps, in order. `lines` is the number of numbered lines under the title
   (keys ogd_<id>_1 to ogd_<id>_<lines>). `pages` are registry ids. `note` marks a step
   that has an extra plain note (key ogd_<id>_note). `commands` shows the install commands. */
export const OWNER_GUIDE_STEPS = [
    { id: 'need', lines: 4, pages: ['setup-personal'] },
    { id: 'install', lines: 7, pages: ['setup-personal'], commands: true, note: true },
    { id: 'signin', lines: 4, pages: ['setup-personal', 'sign-in'] },
    { id: 'name', lines: 5, pages: ['setup-personal', 'node-zone'] },
    { id: 'outside', lines: 5, pages: ['node-reach'], note: true },
    { id: 'connect', lines: 6, pages: ['node-sharing', 'settings-sharing'], note: true },
    { id: 'household', lines: 4, pages: ['node-people', 'household', 'settings-audience'] },
    { id: 'help', lines: 4, pages: ['node-health', 'support-report', 'learn'] },
];

/** The text keys of the guide page itself, outside the steps. */
export const OWNER_GUIDE_PAGE_KEYS = [
    'ogd_title', 'ogd_intro', 'ogd_open', 'ogd_open_hint', 'ogd_back', 'ogd_steps_label',
    'ogd_uses', 'ogd_command_unix', 'ogd_command_windows', 'ogd_copy', 'ogd_copied',
    'ogd_first_run_link', 'ogd_first_run_hint',
];

/** Every key of one step, without the c_personal. prefix. */
export function stepKeys(step) {
    const keys = ['ogd_' + step.id + '_title'];
    for (let i = 1; i <= step.lines; i++) keys.push('ogd_' + step.id + '_' + i);
    if (step.note) keys.push('ogd_' + step.id + '_note');
    return keys;
}

/** Every key the guide uses, without the c_personal. prefix. */
export function ownerGuideKeys() {
    return [...OWNER_GUIDE_PAGE_KEYS, ...OWNER_GUIDE_STEPS.flatMap(stepKeys)];
}

/** The pages of one step as links: id, address, English name and its text key. */
export function stepPages(step) {
    return step.pages.map((id) => {
        const page = pageById(id);
        return { id, href: page.href, label: page.label, labelKey: page.labelKey };
    });
}

/** True when an Inertia page address is the guide. */
export function isOwnerGuideUrl(url) {
    const query = String(url || '').split('#')[0].split('?')[1] || '';
    return new URLSearchParams(query).get('guide') === OWNER_GUIDE_SLUG;
}
