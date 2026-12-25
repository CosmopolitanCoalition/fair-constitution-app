/**
 * lib/fileSize: a size in the reader's language. The unit is a word of the language too
 * (French writes "Mo"), so number and unit are one catalogue text.
 * The caller rounds the number the way its page does; the decimal mark is set here.
 */
import { say } from './say.js';
import { formatNumberText, pageLanguage } from './textFormats.js';

const SIZES = {
    B: ['c_pagewords.size_b', '{n} B'],
    KB: ['c_pagewords.size_kb', '{n} KB'],
    MB: ['c_pagewords.size_mb', '{n} MB'],
    GB: ['c_pagewords.size_gb', '{n} GB'],
    TB: ['c_pagewords.size_tb', '{n} TB'],
};
const RATES = {
    B: ['c_pagewords.rate_b', '{n} B/s'],
    KB: ['c_pagewords.rate_kb', '{n} KB/s'],
    MB: ['c_pagewords.rate_mb', '{n} MB/s'],
    GB: ['c_pagewords.rate_gb', '{n} GB/s'],
};

const shown = (n) => formatNumberText(n, pageLanguage(), (String(n).split('.')[1] ?? '').length) ?? n;

/** sizeIn('1.4', 'GB') is "1.4 GB". */
export const sizeIn = (n, unit) => say(...SIZES[unit], { n: shown(n) });

/** rateIn('12', 'MB') is "12 MB/s". */
export const rateIn = (n, unit) => say(...RATES[unit], { n: shown(n) });
