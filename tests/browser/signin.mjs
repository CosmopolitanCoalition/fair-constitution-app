// @ts-check
// signin.mjs — Playwright helper that logs the throwaway sweep resident in
// through the REAL /login form and saves a storageState the accessibility sweep
// reuses, so the sweep runs as a signed-in resident.
//
// Credentials come from the environment, never the repo:
//   CGA_SWEEP_EMAIL      (e.g. a11y-sweep@example.test, from a11y:sweep-account)
//   CGA_SWEEP_PASSWORD   (printed once by a11y:sweep-account)
//   CGA_SWEEP_PASSWORD_FILE  (a file with the password on its first line, in place of the value)
//   CGA_BROWSER_BASE_URL (default http://localhost:8080)
//   CGA_BROWSER_CHANNEL  (e.g. msedge on the host; blank uses the bundled shell)
//   CGA_A11Y_STATE       (output path; default storage/logs/a11y/state.json)
//
// Run directly:
//   node tests/browser/signin.mjs
// or as a test user of a box, read from the users file of the box over SSH, the same file and rules
// as scripts/ops/fleet/desk_walk.mjs (mode 600, made by box_test_users.sh):
//   node tests/browser/signin.mjs --as owner --ssh <box>
// or import signIn() from a runner. The saved state file is gitignored. The name and the password are
// typed into the sign-in page only. They are never printed.
import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { USERS_FILE, pickTestUser } from '../../scripts/ops/fleet/desk_walk.mjs';
import { browserOf } from './sweep/browser.mjs';
import { spawnSync } from 'node:child_process';

const DEFAULT_STATE = 'storage/logs/a11y/state.json';

/**
 * Log in through /login in a fresh browser context and save its storageState.
 * Returns the absolute path of the saved state file.
 *
 * @param {{email:string,password:string,base?:string,statePath?:string,channel?:string}} opts
 */
export async function signIn(opts) {
    const email = opts.email;
    const password = opts.password;
    if (!email || !password) {
        throw new Error('signIn needs email and password (CGA_SWEEP_EMAIL / CGA_SWEEP_PASSWORD).');
    }
    const base = opts.base || process.env.CGA_BROWSER_BASE_URL || 'http://localhost:8080';
    const statePath = path.resolve(opts.statePath || process.env.CGA_A11Y_STATE || DEFAULT_STATE);

    fs.mkdirSync(path.dirname(statePath), { recursive: true });

    const browser = await chromium.launch({
        headless: true,
        ...browserOf({ channel: opts.channel }),
        args: ['--disable-dev-shm-usage'],
    });
    try {
        const context = await browser.newContext({ baseURL: base });
        const page = await context.newPage();

        await page.goto('/login', { waitUntil: 'domcontentloaded' });
        // The Vue form paints name=email / name=password inputs and a submit button.
        await page.waitForSelector('input[name="email"]', { timeout: 30_000 });
        await page.fill('input[name="email"]', email);
        await page.fill('input[name="password"]', password);

        await Promise.all([
            page.waitForURL((url) => !/\/login\b/.test(url.pathname), { timeout: 30_000 }).catch(() => {}),
            page.click('button[type="submit"]'),
        ]);

        // Confirm the session took: a signed-in shell no longer routes to /login.
        const finalPath = new URL(page.url()).pathname;
        const signedIn = !/\/login\b/.test(finalPath);
        if (!signedIn) {
            throw new Error(`login did not leave /login (still at ${finalPath}); check credentials or that the app booted`);
        }

        await context.storageState({ path: statePath });
        return statePath;
    } finally {
        await browser.close();
    }
}

/** One test user of a box, from its users file. DESK_WALK_SSH holds a whole ssh command when the box has no alias. */
function testUserOf(kind, box) {
    const whole = (process.env.DESK_WALK_SSH || '').trim();
    if (!whole && !/^[A-Za-z0-9._@-]{1,80}$/.test(box || '')) throw new Error('--ssh is the SSH name of the box');
    const argv = whole ? whole.match(/"[^"]*"|\S+/g).map((p) => p.replace(/^"|"$/g, '')) : ['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=30', box];
    const res = spawnSync(argv[0], [...argv.slice(1), `f=${USERS_FILE}; stat -c %a "$f" 2>/dev/null || echo absent; cat "$f" 2>/dev/null`], { encoding: 'utf8' });
    if (res.status !== 0) throw new Error('the box did not give the users file (ssh failed)');
    return pickTestUser(res.stdout, kind);
}

// Run directly.
if (process.argv[1] && fileURLToPath(import.meta.url) === path.resolve(process.argv[1])) {
    const arg = (name) => (process.argv.includes('--' + name) ? process.argv[process.argv.indexOf('--' + name) + 1] : '');
    try {
        let email = process.env.CGA_SWEEP_EMAIL || '';
        let password = process.env.CGA_SWEEP_PASSWORD || '';
        if (!password && process.env.CGA_SWEEP_PASSWORD_FILE) password = fs.readFileSync(process.env.CGA_SWEEP_PASSWORD_FILE, 'utf8').split(/\r?\n/)[0];
        if (arg('as')) ({ login: email, secret: password } = testUserOf(arg('as'), arg('ssh')));
        console.log('storageState saved: ' + (await signIn({ email, password })));
    } catch (e) {
        // The text of a browser error can hold the value it typed, so only the first line without values is shown.
        console.error(String(e?.message || e).split('\n')[0].replace(/fill\(.*$/, 'fill(...)'));
        process.exit(1);
    }
}
