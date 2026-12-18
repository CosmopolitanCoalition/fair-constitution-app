/**
 * Lane S7: the order of the "Pick your language" screen. First the languages of this device
 * (navigator.languages), then the most widely spoken ones as in the design, then "All N languages".
 * Pure functions, so tests/js/firstStartLanguages.test.mjs checks them without a browser.
 */

/** The most widely spoken languages, in the order of the design. Codes of config/locales.php. */
export const WIDELY_SPOKEN = Object.freeze(['en', 'es', 'fr', 'de', 'pt', 'ar', 'zh-Hans', 'hi', 'sw', 'pl', 'ja', 'tr'])

/** The Chinese tags that mean the traditional script. */
const TRADITIONAL = ['zh-hant', 'zh-tw', 'zh-hk', 'zh-mo']

/**
 * The code of the box that fits one language tag of the device, or null.
 * Exact first (case does not matter), then Chinese by script, then the base language.
 */
export function matchCode(tag, codes) {
    if (!tag || typeof tag !== 'string') return null
    const want = tag.trim().toLowerCase().replace('_', '-')
    const byLower = new Map(codes.map((c) => [String(c).toLowerCase(), c]))
    if (byLower.has(want)) return byLower.get(want)
    const base = want.split('-')[0]
    if (base === 'zh') {
        const trad = TRADITIONAL.some((p) => want === p || want.startsWith(p + '-'))
        const pick = trad ? (byLower.get('zh-hant') || byLower.get('zh-hans')) : (byLower.get('zh-hans') || byLower.get('zh-hant'))
        if (pick) return pick
    }
    if (base === 'nb' || base === 'nn') return byLower.get('no') || null
    if (base === 'tl') return byLower.get('fil') || null
    return byLower.get(base) || null
}

/**
 * The short list: the chosen language, the device's languages, then the widely spoken ones.
 * Each once, only languages this box has, in that order.
 *
 * @param {Array<{code: string, name: string}>} locales  every language of the box
 * @param {string[]} deviceTags  navigator.languages (or [navigator.language])
 * @param {string|null} current  the chosen code
 */
export function shortList(locales, deviceTags = [], current = null) {
    const codes = locales.map((l) => l.code)
    const byCode = new Map(locales.map((l) => [l.code, l]))
    const order = []
    const add = (code) => { if (code && byCode.has(code) && !order.includes(code)) order.push(code) }
    add(current)
    for (const tag of deviceTags || []) add(matchCode(tag, codes))
    for (const code of WIDELY_SPOKEN) add(code)
    return order.map((c) => byCode.get(c))
}

/** The device's language tags, or [] outside a browser. */
export function deviceLanguages() {
    if (typeof navigator === 'undefined') return []
    const list = Array.isArray(navigator.languages) && navigator.languages.length ? navigator.languages : [navigator.language]
    return list.filter(Boolean)
}
