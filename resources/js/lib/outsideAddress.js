/**
 * W-0547: is the text a person typed a mail address or a telephone number of someone who has no node?
 * The answer is "email", "telephone" or null. A number needs its country code: a plus, or two zeros.
 * An address of this mesh can look like a mail address, so the messages page asks the mesh first and
 * offers email only when nobody there has that address.
 */
export function outsideKind(text) {
    const s = String(text || '').trim();
    if (/^[^\s@]+@[^\s@]+\.[^\s@.]{2,}$/.test(s)) return 'email';
    const n = s.replace(/[\s().-]/g, '').replace(/^00/, '+');
    return /^\+[1-9]\d{6,14}$/.test(n) ? 'telephone' : null;
}
