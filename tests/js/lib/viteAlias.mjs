/* Resolve hooks that mirror the Vite alias for tests that import application modules
   natively: '@/x' is resources/js/x, and an extensionless file import tries '.js'.
   Register before the dynamic import:  registerViteAlias(); await import('…/lib/money.js'). */
import { existsSync } from 'node:fs';
import { register } from 'node:module';
import { fileURLToPath } from 'node:url';

const root = new URL('../../../resources/js/', import.meta.url).href;

export async function resolve(specifier, context, next) {
    let target = specifier.startsWith('@/') ? root + specifier.slice(2) : null;
    if (!target && specifier.startsWith('.') && context.parentURL?.startsWith(root)) target = new URL(specifier, context.parentURL).href;
    if (target && !/\.[a-z]+$/i.test(target) && existsSync(fileURLToPath(target + '.js'))) target += '.js';
    return next(target ?? specifier, context);
}

let registered = false;
export function registerViteAlias() {
    if (!registered) register(import.meta.url);
    registered = true;
}
