/* Lane learn-text (W-0520): one set-up guide for each way to reach the assistant.

   app      the app chat, with browser speech to text
   tv       a TV or another large screen
   speaker  a room speaker or satellite with the voice program
   phone    the phone channels: the installed app, notifications, the share sheet, texts and email
   docker   install Docker before the app (setup flow, W-0770). Its document is docs/guides/setup/
            docker.md (`doc`); the longer install guide by hand is docs/guides/install/docker.md.

   Each guide has five parts, each a numbered list: what you need, the steps, how to check that
   it works, what the surface may do, and what it may not do. The text lives in the English
   catalogue c_personal.json under lrn_g_<id>_*:
     lrn_g_<id>_title, lrn_g_<id>_intro, lrn_g_<id>_<part>_<n>
   The numbers below give how many lines each part has. `pages` are registry ids. `commands` are
   commands to run on a box: they are not text to translate.

   A guide opens on the Learn page at /learn?guide=<slug>. The Learn drawer links to it from the
   pages that name it (registry/pageLearn.js). scripts/learn/write_setup_docs.mjs writes the same
   text to docs/guides/assistant/<id>.md, and tests/js/learnCoverage.test.mjs checks that the
   files match. */
import { pageById } from '../registry/surfaces.js';

/** The parts of a guide, in the order they show. */
export const SETUP_PARTS = ['need', 'steps', 'check', 'may', 'maynot'];

/** The guides. */
export const SETUP_GUIDES = [
    { id: 'app', slug: 'assistant-app', need: 3, steps: 5, check: 2, may: 3, maynot: 3, pages: ['workspace-jarvis', 'settings-tools', 'assistant-keys', 'settings-interfaces'], commands: [] },
    { id: 'tv', slug: 'assistant-tv', need: 3, steps: 5, check: 2, may: 3, maynot: 3, pages: ['device-pair', 'settings-interfaces', 'display-picker', 'workspace-security'], commands: ['sudo sh scripts/install-kiosk-display.sh my-kiosk.conf'] },
    { id: 'speaker', slug: 'assistant-speaker', need: 3, steps: 6, check: 2, may: 3, maynot: 3, pages: ['settings-interfaces', 'household', 'settings-voice-print', 'settings-sound', 'node-health'], commands: ['docker compose up -d whisper piper', 'python -m statecraft_voice.pair "Living room"'] },
    { id: 'phone', slug: 'assistant-phone', need: 3, steps: 5, check: 2, may: 3, maynot: 3, pages: ['settings-interfaces', 'settings-notifications', 'outside', 'workspace-connections', 'share-in'], commands: [] },
    // Setup flow (W-0770): install Docker before the app. The installer prints /learn?guide=docker.
    { id: 'docker', slug: 'docker', need: 3, steps: 5, check: 2, may: 2, maynot: 2, pages: ['setup-bootstrap', 'setup-wizard'], commands: ['docker info', 'docker compose version', 'bash get-started.sh'], doc: 'docs/guides/setup/docker.md' },
];

/** The text keys of the guide pages, outside the guides, without the c_personal. prefix. */
export const SETUP_PAGE_KEYS = [
    'lrn_g_need', 'lrn_g_steps', 'lrn_g_check', 'lrn_g_may', 'lrn_g_maynot', 'lrn_g_uses',
    'lrn_g_commands', 'lrn_g_back', 'lrn_g_list', 'lrn_g_open',
];

/** One guide by its slug, or null. */
export function setupGuideBySlug(slug) {
    return SETUP_GUIDES.find((g) => g.slug === slug) ?? null;
}

/** The address of one guide. */
export function setupGuideHref(guide) {
    return '/learn?guide=' + guide.slug;
}

/** The guide an Inertia address asks for, or null. */
export function setupGuideForUrl(url) {
    const query = String(url || '').split('#')[0].split('?')[1] || '';
    return setupGuideBySlug(new URLSearchParams(query).get('guide'));
}

/** The keys of the lines of one part of a guide, without the c_personal. prefix. */
export function partKeys(guide, part) {
    return Array.from({ length: guide[part] }, (_, i) => `lrn_g_${guide.id}_${part}_${i + 1}`);
}

/** Every key of one guide, without the c_personal. prefix. */
export function setupGuideKeys(guide) {
    return [`lrn_g_${guide.id}_title`, `lrn_g_${guide.id}_intro`, ...SETUP_PARTS.flatMap((part) => partKeys(guide, part))];
}

/** The pages of a guide as links: id, address, English name and its text key. */
export function setupGuidePages(guide) {
    return guide.pages.map((id) => {
        const page = pageById(id);
        return { id, href: page.href, label: page.label, labelKey: page.labelKey };
    });
}
