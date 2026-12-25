/* W-1117: read a key file the person chose. Only the text of one private key is taken. The server checks it
   again (App\Services\Payments\Providers\KeyFile). `refused` is '' or the reason: 'big' or 'wrong'. */

const MOST = 8000;

export async function readKeyFile(file) {
    if (file.size > MOST) return { text: '', refused: 'big' };
    let text = '';
    try { text = (await file.text()).trim(); } catch { /* the file is gone or cannot be read */ }
    return /^-----BEGIN (RSA |EC )?PRIVATE KEY-----[\s\S]+-----END (RSA |EC )?PRIVATE KEY-----$/.test(text) ? { text, refused: '' } : { text: '', refused: 'wrong' };
}
