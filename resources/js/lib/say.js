/**
 * lib/say: a text of the catalogue for code that is not a component.
 *
 * A component reads its words with useI18n(). A plain module (a request helper, a shared state)
 * has no component, so it calls say(). app.js gives this file the translation call of the app once,
 * at the start. This file imports nothing, so a module that uses it still loads on its own.
 *
 *   say('c_pagewords.request_failed', 'Request failed ({status})', { status: 500 })
 *   say(key, '{n} thing | {n} things', { n }, n)       a plural
 *
 * The key must be in the English catalogue (resources/js/i18n/locales/en). The English text here is
 * the default when the catalogue is not loaded.
 */
let translate = null;

/** app.js: the global t() of the i18n instance. It reads the active language at each call. */
export function setTranslator(fn) {
    translate = typeof fn === 'function' ? fn : null;
}

const fill = (text, values) => String(text).replace(/\{(\w+)\}/g, (all, name) => (values && name in values ? String(values[name]) : all));

/**
 * @param {string} key      catalogue key
 * @param {string} english  the English text of that key
 * @param {object} [values] the {name} values
 * @param {number} [count]  the number a plural follows
 */
export function say(key, english, values = {}, count = null) {
    if (translate) {
        const text = count === null ? translate(key, values) : translate(key, values, count);
        if (typeof text === 'string' && text && text !== key) return text;
    }
    const forms = count === null ? [english] : String(english).split(' | ');
    return fill(forms[count === 1 ? 0 : forms.length - 1], values);
}
