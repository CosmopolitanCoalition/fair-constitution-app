/* W-1117: read a key file the person chose. Only the text of one private key is taken, or the JSON file of a
   provider with a private key in it. The server checks it again (App\Services\Payments\Providers\KeyFile). `refused` is '' or the reason: 'big' or 'wrong'. */

const MOST = 8000;
const PEM = /^-----BEGIN (RSA |EC )?PRIVATE KEY-----[\s\S]+-----END (RSA |EC )?PRIVATE KEY-----$/;

/* Coinbase gives { "name": "...", "privateKey": "..." }. A key of the wrong kind goes through: the server says what to do. */
function holdsKey(text) {
    try { return typeof JSON.parse(text)?.privateKey === 'string'; } catch { return false; }
}

export async function readKeyFile(file) {
    if (file.size > MOST) return { text: '', refused: 'big' };
    let text = '';
    try { text = (await file.text()).trim(); } catch { /* the file is gone or cannot be read */ }
    return PEM.test(text) || holdsKey(text) ? { text, refused: '' } : { text: '', refused: 'wrong' };
}
