/**
 * Work row W-0936: a photo or a file with evidence or a brief, on the device of the advocate and
 * on the docket of the case. Pure (tests/js/filingFiles.test.mjs). The server holds every rule
 * (App\Services\Judiciary\FilingAttachments); this file lets the page say a problem before the
 * upload starts, and gives the words of a size.
 */

/** The forms that take a file: evidence and a brief. */
export const FILE_FORMS = ['F-ADV-003', 'F-ADV-004'];

/** What the file field offers: a picture, a PDF or plain text. */
export const FILE_ACCEPT = 'image/*,application/pdf,text/plain';

/** What the camera field offers. With `capture` a phone opens its camera. */
export const PHOTO_ACCEPT = 'image/*';

/** True when a filing of this form may carry a file. */
export function takesFile(formId) {
    return FILE_FORMS.includes(formId);
}

/** The size of a file in parts for the catalogue: { key, n }. Keys: size_kb, size_mb. */
export function sizeParts(bytes) {
    const b = Math.max(0, Number(bytes) || 0);
    if (b < 1048576) return { key: 'size_kb', n: Math.max(1, Math.round(b / 1024)) };
    return { key: 'size_mb', n: Math.round((b / 1048576) * 10) / 10 };
}

/**
 * The problem of a chosen file, before it is sent: 'empty', 'large', 'kind', or null when it may be sent.
 * The server checks again from the bytes of the file.
 */
export function fileProblem(file, maxBytes) {
    if (!file) return null;
    if (!(file.size > 0)) return 'empty';
    if (maxBytes > 0 && file.size > maxBytes) return 'large';
    const type = String(file.type || '').toLowerCase();
    // A phone gives some pictures no type (HEIC on an older browser): the server reads the bytes.
    if (type !== '' && !type.startsWith('image/') && type !== 'application/pdf' && type !== 'text/plain') return 'kind';
    return null;
}

/** The body of the filing request. A file makes the request a form with parts (Inertia does that by itself). */
export function filingBody(formId, title, body, file) {
    const out = { form_id: formId, title, body };
    if (file && takesFile(formId)) out.attachment = file;
    return out;
}
