// Setup flow wave V1 (W-0769, design R8): one picture of every setup step, per variant and layout.
//
// Usage:
//   node tests/browser/setupRehearsal.mjs <base address> <signed-in browser profile folder> [output folder]
//        [--variants=owner_full,satellite] [--devices=phone,desktop] [--channel=msedge]
//
// The profile folder is a browser profile where the box owner is already signed in (sign in by
// hand once; this script holds no password and types none). The script opens the rehearsal
// (/setup/rehearsal) with freeze=1, so the clock stops and the caret hides.
//
// One bounded unit per picture: each picture has its own time limit, a failure is recorded and
// the next picture runs. It resumes from the last saved file: a picture whose file exists is not
// taken again. At the end it writes index.html, a contact sheet in flow order, per variant and
// layout. Picture names: <step id>__<variant>__<layout>.png. The rehearsal saves nothing, so
// the script changes nothing on the box.
import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const VARIANTS = ['owner_full', 'satellite', 'light', 'large_host', 'offline', 'invited', 'household_adult',
    'child', 'house_guest', 'org_member', 'resident_public', 'call_guest', 'other_box'];
const VIEWPORTS = {
    phone: { width: 390, height: 844 },
    tablet: { width: 820, height: 1180 },
    desktop: { width: 1440, height: 900 },
    tv: { width: 1920, height: 1080 },
    car: { width: 1280, height: 720 },
};
const UNIT_MS = 60000;

function parseArgs(argv) {
    const positional = [];
    const options = {};
    for (const arg of argv) {
        const m = /^--([a-z]+)=(.*)$/.exec(arg);
        if (m) options[m[1]] = m[2];
        else positional.push(arg);
    }
    return { positional, options };
}

const { positional, options } = parseArgs(process.argv.slice(2));
if (positional.length < 2) {
    console.error('Usage: node tests/browser/setupRehearsal.mjs <base address> <signed-in browser profile folder> [output folder]');
    process.exit(2);
}
const base = positional[0].replace(/\/+$/, '');
const profile = positional[1];
const out = path.resolve(positional[2] ?? 'storage/framework/testing/setup-rehearsal-pictures');
const variants = options.variants ? options.variants.split(',') : VARIANTS;
const devices = options.devices ? options.devices.split(',') : Object.keys(VIEWPORTS);
fs.mkdirSync(out, { recursive: true });

const file = (id, variant, device) => `${id}__${variant}__${device}.png`;
const address = (id, variant, device) => `${base}/setup/rehearsal/${id ?? ''}?variant=${encodeURIComponent(variant)}&device=${encodeURIComponent(device)}&freeze=1`;

/** The rehearsal props of the page that is open (the Inertia page object). */
async function rehearsalProps(page) {
    return page.evaluate(() => {
        const node = document.getElementById('app');
        const raw = node?.dataset?.page ?? document.querySelector('script[data-page]')?.textContent ?? null;
        return raw ? JSON.parse(raw).props?.rehearsal ?? null : null;
    });
}

function withTimeout(promise, ms, what) {
    let timer;
    return Promise.race([
        promise.finally(() => clearTimeout(timer)),
        new Promise((_, reject) => { timer = setTimeout(() => reject(new Error(`${what}: no answer in ${ms} ms`)), ms); }),
    ]);
}

const context = await chromium.launchPersistentContext(profile, {
    headless: true,
    channel: options.channel || process.env.CGA_BROWSER_CHANNEL || undefined,
});
const sheet = [];
const failures = [];
let taken = 0;
let kept = 0;
const started = Date.now();
try {
    const page = await context.newPage();
    for (const variant of variants) {
        for (const device of devices) {
            await page.setViewportSize(VIEWPORTS[device] ?? VIEWPORTS.desktop);
            let steps = [];
            try {
                await withTimeout(page.goto(address(null, variant, device), { waitUntil: 'networkidle' }), UNIT_MS, 'step list');
                const props = await rehearsalProps(page);
                if (!props) throw new Error('the rehearsal did not open; is the profile signed in as the owner?');
                steps = props.steps.filter((s) => s.visible).map((s) => s.id);
            } catch (e) {
                failures.push({ variant, device, step: null, error: e.message });
                console.log(`FAIL list ${variant} ${device}: ${e.message}`);
                continue;
            }
            const group = { variant, device, pictures: [] };
            sheet.push(group);
            for (const id of steps) {
                const name = file(id, variant, device);
                const target = path.join(out, name);
                group.pictures.push({ id, name });
                if (fs.existsSync(target) && fs.statSync(target).size > 0) {
                    kept++;
                    continue;
                }
                const t0 = Date.now();
                try {
                    await withTimeout((async () => {
                        await page.goto(address(id, variant, device), { waitUntil: 'networkidle' });
                        await page.locator(`[data-rehearsal-step="${id}"]`).waitFor();
                        const temp = target + '.part';
                        await page.screenshot({ path: temp, fullPage: true });
                        fs.renameSync(temp, target);
                    })(), UNIT_MS, name);
                    taken++;
                    const done = taken + kept;
                    const elapsed = (Date.now() - started) / 1000;
                    console.log(`ok ${name} ${((Date.now() - t0) / 1000).toFixed(1)}s (taken ${taken}, kept ${kept}, total ${done}, elapsed ${elapsed.toFixed(0)}s)`);
                } catch (e) {
                    failures.push({ variant, device, step: id, error: e.message });
                    console.log(`FAIL ${name}: ${e.message}`);
                }
            }
        }
    }
} finally {
    await context.close();
}

const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const html = ['<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Setup rehearsal pictures</title>',
    '<style>body{font-family:sans-serif;background:#111;color:#eee}figure{display:inline-block;margin:6px;width:220px;vertical-align:top}img{width:100%;border:1px solid #444}figcaption{font-size:12px}</style></head><body>',
    '<h1>Setup rehearsal pictures</h1>'];
for (const group of sheet) {
    html.push(`<h2>${esc(group.variant)} on ${esc(group.device)}</h2>`);
    for (const p of group.pictures) {
        const present = fs.existsSync(path.join(out, p.name));
        html.push(`<figure>${present ? `<a href="${esc(p.name)}"><img src="${esc(p.name)}" alt="${esc(p.id)}"></a>` : '<p>No picture</p>'}<figcaption>${esc(p.id)}</figcaption></figure>`);
    }
}
html.push('</body></html>');
fs.writeFileSync(path.join(out, 'index.html'), html.join('\n'));
console.log(`Done. Taken ${taken}, kept from an earlier run ${kept}, failed ${failures.length}. Contact sheet: ${path.join(out, 'index.html')}`);
if (failures.length) {
    fs.writeFileSync(path.join(out, 'failures.json'), JSON.stringify(failures, null, 2));
    process.exitCode = 1;
}
