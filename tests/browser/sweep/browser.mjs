// @ts-check
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/**
 * Which browser: the one asked for, else the small headless Chromium of Playwright (any build that is
 * installed; it takes the least memory), else the installed Edge or Chrome, always headless.
 */
export function browserOf(o) {
    const channel = o.channel || process.env.CGA_BROWSER_CHANNEL;
    if (channel) return { channel };
    const home = process.env.PLAYWRIGHT_BROWSERS_PATH || (process.platform === 'win32' ? path.join(process.env.LOCALAPPDATA || '', 'ms-playwright') : path.join(os.homedir(), '.cache', 'ms-playwright'));
    const builds = fs.existsSync(home) ? fs.readdirSync(home).filter((d) => d.startsWith('chromium_headless_shell-')).sort((a, b) => b.localeCompare(a, 'en', { numeric: true })) : [];
    for (const d of builds) {
        for (const sub of fs.readdirSync(path.join(home, d))) {
            for (const exe of ['chrome-headless-shell.exe', 'chrome-headless-shell', 'headless_shell']) {
                const file = path.join(home, d, sub, exe);
                if (fs.existsSync(file)) return { executablePath: file };
            }
        }
    }
    return { channel: process.platform === 'win32' ? 'msedge' : 'chrome' };
}
