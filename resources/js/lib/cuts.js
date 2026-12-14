/**
 * Lane cuts-formats (W-0636). Small helpers of the cut page. The server checks the same rules
 * again (App\Services\Media\Cuts\CutRange); these only let the page say a problem at once.
 */

/** The shapes a person picks, and the job kind of each. */
export const CUT_SHAPES = [
    { shape: 'clip', kind: 'cut_clip', crops: false },
    { shape: 'vertical', kind: 'cut_vertical', crops: true },
    { shape: 'square', kind: 'cut_square', crops: true },
    { shape: 'short', kind: 'cut_short', crops: true },
];

/** The frames a short may take. */
export const SHORT_FRAMES = ['vertical', 'square', 'original'];

/** The crop positions with a name. A number from 0 to 100 is the other choice. */
export const CROP_WORDS = ['left', 'centre', 'right'];

/**
 * A typed time as seconds, or null. "83.5", "1:23.5" and "1:02:03" are read. A comma may stand
 * for the decimal point.
 */
export function cutParseTime(text) {
    if (typeof text === 'number') return Number.isFinite(text) && text >= 0 ? Math.round(text * 1000) / 1000 : null;
    const s = String(text ?? '').trim().replace(',', '.');
    const m = /^(?:(\d{1,3}):)?(?:(\d{1,2}):)?(\d{1,6}(?:\.\d{1,3})?)$/.exec(s);
    if (!m) return null;
    const sec = Number(m[3]);
    if (m[1] === undefined && m[2] === undefined) return Math.round(sec * 1000) / 1000;
    if (sec >= 60) return null;
    if (m[2] === undefined) return Math.round((Number(m[1]) * 60 + sec) * 1000) / 1000;
    if (Number(m[2]) >= 60) return null;
    return Math.round((Number(m[1]) * 3600 + Number(m[2]) * 60 + sec) * 1000) / 1000;
}

/** Seconds as a time to read and to type again: "1:05", "1:05.5", "1:02:03". */
export function cutFormatTime(seconds) {
    if (seconds === null || seconds === undefined || !Number.isFinite(Number(seconds))) return '';
    const ms = Math.round(Math.max(0, Number(seconds)) * 1000);
    const h = Math.floor(ms / 3600000);
    const m = Math.floor((ms % 3600000) / 60000);
    const rest = (ms % 60000) / 1000;
    const whole = Math.floor(rest);
    let sec = String(whole).padStart(2, '0');
    const frac = Math.round((rest - whole) * 1000);
    if (frac > 0) sec += '.' + String(frac).padStart(3, '0').replace(/0+$/, '');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`;
}

/** The job kind of a shape. */
export function cutKindFor(shape) {
    return (CUT_SHAPES.find(s => s.shape === shape) || CUT_SHAPES[0]).kind;
}

/**
 * The key of the first problem of a range, or null when it can be cut.
 * `length` is the length of the master in seconds, when it is known.
 */
export function cutRangeProblem(start, end, shape, length = null, limits = { short_max: 60, min: 0.5 }) {
    if (start === null || end === null) return 'cut_bad_time';
    if (end - start < limits.min) return 'cut_too_short';
    if (length !== null && length !== undefined && end > Number(length) + 0.05) return 'cut_outside';
    if (shape === 'short' && end - start > limits.short_max + 0.0005) return 'cut_short_too_long';
    return null;
}

/** The crop position as the server takes it: a word, or a number from 0 to 100. Null when it is neither. */
export function cutCropValue(word, number) {
    if (CROP_WORDS.includes(word)) return word;
    const n = Number(number);
    return String(number ?? '').trim() !== '' && Number.isFinite(n) && n >= 0 && n <= 100 ? n : null;
}
