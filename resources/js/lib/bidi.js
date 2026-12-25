/**
 * Words a person says or gave (a name, a phrase of a command) inside a sentence of the page.
 *
 * In a sentence that runs from right to left a name of Latin letters, and in a sentence that runs from
 * left to right a name of Arabic or Hebrew letters, takes the marks beside it to the wrong side: "Say: X."
 * shows the full stop before the name. apart() puts the two signs around the words that keep them in one
 * piece (Unicode FSI and PDI). The signs have no width and are not read aloud. Text of one direction is
 * returned as it is. In markup use <bdi> or dir="auto"; this is for a value that goes into a text.
 */
const RTL = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]/;

export function apart(words, doc = typeof document === 'undefined' ? null : document) {
    const text = String(words ?? '');
    if (text === '') return text;
    const turned = doc?.documentElement?.getAttribute?.('dir') === 'rtl';
    return turned || RTL.test(text) ? `\u2068${text}\u2069` : text;
}
