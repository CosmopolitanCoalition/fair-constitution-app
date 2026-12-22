/* qr_read.mjs - reads a QR code from a picture, the way the camera of a phone does (work row W-0702).
 *
 * The desk uses it to prove that a code on a screen of the app can be scanned: take a picture of the
 * screen (kiosk_drive.mjs shot, phone_drive.mjs), give the bytes to readQrPng, and open the text.
 *
 * It does not use the encoder of the app (resources/js/lib/qrCode.js), so an error in the encoder is
 * not repeated here. It finds the three corner marks by their 1:1:3:1:1 pattern, so the place, the
 * size and the angle of the code in the picture do not matter. It repairs damaged codewords with the
 * error correction of the code. It reads levels L, M, Q and H and byte, number and letter segments, up to
 * version 40.
 *
 * No package is used. Pictures: PNG, 8 bits for each channel, not interlaced (what a browser gives).
 */
import { inflateSync } from 'node:zlib';

/* ------------------------------------------------------------------ the picture */

/** A PNG file as { width, height, grey } with one brightness byte for each pixel. */
export function pngToGrey(buffer) {
    const b = Buffer.from(buffer);
    if (b.length < 33 || b.readUInt32BE(0) !== 0x89504e47) throw new Error('not a PNG file');
    let at = 8, width = 0, height = 0, type = 0, palette = null;
    const parts = [];
    while (at + 8 <= b.length) {
        const size = b.readUInt32BE(at), name = b.toString('latin1', at + 4, at + 8), data = b.subarray(at + 8, at + 8 + size);
        if (name === 'IHDR') {
            width = data.readUInt32BE(0); height = data.readUInt32BE(4); type = data[9];
            if (data[8] !== 8 || data[12] !== 0) throw new Error('only an 8 bit PNG that is not interlaced is read');
        } else if (name === 'PLTE') palette = data;
        else if (name === 'IDAT') parts.push(data);
        else if (name === 'IEND') break;
        at += 12 + size;
    }
    const channels = { 0: 1, 2: 3, 3: 1, 4: 2, 6: 4 }[type];
    if (!channels || !width || !height) throw new Error('this kind of PNG is not read');
    const raw = inflateSync(Buffer.concat(parts));
    const line = width * channels;
    const px = Buffer.alloc(line * height);
    for (let y = 0; y < height; y++) {
        const filter = raw[y * (line + 1)];
        for (let x = 0; x < line; x++) {
            const left = x >= channels ? px[y * line + x - channels] : 0;
            const up = y > 0 ? px[(y - 1) * line + x] : 0;
            const corner = x >= channels && y > 0 ? px[(y - 1) * line + x - channels] : 0;
            let add = 0;
            if (filter === 1) add = left;
            else if (filter === 2) add = up;
            else if (filter === 3) add = (left + up) >> 1;
            else if (filter === 4) {
                const p = left + up - corner, a = Math.abs(p - left), c = Math.abs(p - up), d = Math.abs(p - corner);
                add = a <= c && a <= d ? left : c <= d ? up : corner;
            }
            px[y * line + x] = (raw[y * (line + 1) + 1 + x] + add) & 255;
        }
    }
    const grey = new Uint8Array(width * height);
    for (let i = 0; i < grey.length; i++) {
        const o = i * channels;
        if (channels <= 2 && type !== 3) { grey[i] = px[o]; continue; }
        const [r, g, bl] = type === 3 ? [palette[px[o] * 3], palette[px[o] * 3 + 1], palette[px[o] * 3 + 2]] : [px[o], px[o + 1], px[o + 2]];
        grey[i] = Math.round(0.299 * r + 0.587 * g + 0.114 * bl);
    }
    return { width, height, grey };
}

/* ------------------------------------------------------------------ the three corner marks */

const near = (runs, unit) => [1, 1, 3, 1, 1].every((n, i) => Math.abs(runs[i] - n * unit) <= Math.max(1, n * unit * 0.5));

/* Walk from the centre of a mark both ways along one line. Gives the centre and the width of the mark on it, or null. */
function crossCheck(dark, x, y, dx, dy, limit) {
    const half = s => {
        const runs = [0, 0, 0];
        let cx = x, cy = y, want = true, i = 0;
        while (i < 3) {
            const d = dark(cx, cy);
            if (d === null) { if (i === 2) break; return null; }
            if (d !== want) { i++; want = !want; if (i === 3) break; }
            if (++runs[i] > limit) return null;
            cx += dx * s; cy += dy * s;
        }
        return runs;
    };
    const a = half(-1), b = half(1);
    if (!a || !b) return null;
    const runs = [a[2], a[1], a[0] + b[0] - 1, b[1], b[2]];
    const total = runs.reduce((s, v) => s + v, 0);
    if (total < 7 || !near(runs, total / 7)) return null;
    return { shift: (b[0] - a[0]) / 2, total };
}

function findMarks(img, dark) {
    const found = [];
    for (let y = 0; y < img.height; y++) {
        let runs = [], start = 0, colour = dark(0, y);
        const ends = [];
        for (let x = 1; x <= img.width; x++) {
            const d = x < img.width ? dark(x, y) : null;
            if (d === colour) continue;
            runs.push(x - start); ends.push(x);
            const n = runs.length;
            if (colour === true && n >= 5) {
                const five = runs.slice(n - 5), total = five.reduce((s, v) => s + v, 0);
                if (total >= 7 && near(five, total / 7)) {
                    const cx = Math.floor(ends[n - 3] - five[2] / 2);
                    const v = crossCheck(dark, cx, y, 0, 1, total);
                    if (v) {
                        const cy = Math.round(y + v.shift);
                        const h = crossCheck(dark, cx, cy, 1, 0, total * 2);
                        if (h && Math.abs(h.total - v.total) <= 0.5 * Math.max(h.total, v.total)) {
                            const at = { x: cx + h.shift + 0.5, y: y + v.shift + 0.5, unit: (h.total + v.total) / 14, votes: 1 };
                            const same = found.find(f => Math.hypot(f.x - at.x, f.y - at.y) < 3 * f.unit);
                            if (same) {
                                for (const k of ['x', 'y', 'unit']) same[k] = (same[k] * same.votes + at[k]) / (same.votes + 1);
                                same.votes++;
                            } else found.push(at);
                        }
                    }
                }
            }
            start = x; colour = d;
        }
    }
    return found.filter(f => f.votes >= 2).sort((a, b) => b.votes - a.votes).slice(0, 24);
}

/* ------------------------------------------------------------------ the tables of the standard (ISO/IEC 18004) */

const LEVELS = ['M', 'L', 'H', 'Q']; // by the two level bits
const ECC = {
    L: [7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    M: [10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
    Q: [13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    H: [17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
};
const BLOCKS = {
    L: [1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
    M: [1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
    Q: [1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
    H: [1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
};

function alignment(version) {
    if (version === 1) return [];
    const n = Math.floor(version / 7) + 2, last = version * 4 + 10;
    const step = version === 32 ? 26 : Math.ceil((last - 6) / (2 * n - 2)) * 2;
    const out = [6];
    for (let i = n - 2; i >= 0; i--) out.push(last - i * step);
    return out;
}

const HIT = [(x, y) => (x + y) % 2 === 0, (x, y) => y % 2 === 0, x => x % 3 === 0, (x, y) => (x + y) % 3 === 0,
    (x, y) => (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0, (x, y) => ((x * y) % 2) + ((x * y) % 3) === 0,
    (x, y) => (((x * y) % 2) + ((x * y) % 3)) % 2 === 0, (x, y) => (((x + y) % 2) + ((x * y) % 3)) % 2 === 0];

/* ------------------------------------------------------------------ error correction */

const EXP = new Uint8Array(512), LOG = new Uint8Array(256);
for (let i = 0, v = 1; i < 255; i++) { EXP[i] = EXP[i + 255] = v; LOG[v] = i; v = v & 0x80 ? (v << 1) ^ 0x11d : v << 1; }
const mul = (a, b) => (a && b ? EXP[LOG[a] + LOG[b]] : 0);
const div = (a, b) => (a ? EXP[(LOG[a] + 255 - LOG[b]) % 255] : 0);

/** Repairs one block in place. Gives the number of repaired codewords, or -1 when it cannot be read. */
export function repairBlock(word, ecc) {
    const syndromes = w => Array.from({ length: ecc }, (_, s) => w.reduce((acc, c) => mul(acc, EXP[s]) ^ c, 0));
    const syn = syndromes(word);
    if (syn.every(s => s === 0)) return 0;
    // Berlekamp and Massey: the shortest register that gives the syndromes. Its roots name the places.
    let loc = [1], prev = [1], len = 0, gap = 1, last = 1;
    for (let n = 0; n < ecc; n++) {
        let d = syn[n];
        for (let i = 1; i <= len; i++) d ^= mul(loc[i] ?? 0, syn[n - i]);
        if (d === 0) { gap++; continue; }
        const next = loc.slice(), f = div(d, last);
        prev.forEach((c, i) => { next[i + gap] = (next[i + gap] ?? 0) ^ mul(f, c); });
        for (let i = 0; i < next.length; i++) next[i] ??= 0;
        if (2 * len <= n) { prev = loc; len = n + 1 - len; last = d; gap = 1; } else gap++;
        loc = next;
    }
    if (len * 2 > ecc) return -1;
    const places = [];
    for (let i = 0; i < word.length; i++) {
        const inverse = EXP[(255 - i) % 255];
        if (loc.reduceRight((acc, c) => mul(acc, inverse) ^ c, 0) === 0) places.push(i);
    }
    if (places.length !== len) return -1;
    // The size of each error: solve the syndrome equations for the places.
    const rows = places.map((_, r) => places.map(p => EXP[(p * r) % 255]).concat(syn[r]));
    for (let c = 0; c < len; c++) {
        const p = rows.findIndex((row, r) => r >= c && row[c] !== 0);
        if (p < 0) return -1;
        [rows[c], rows[p]] = [rows[p], rows[c]];
        const by = rows[c][c];
        rows[c] = rows[c].map(v => div(v, by));
        rows.forEach((row, r) => { if (r !== c && row[c]) { const f = row[c]; rows[r] = row.map((v, i) => v ^ mul(f, rows[c][i])); } });
    }
    places.forEach((p, i) => { word[word.length - 1 - p] ^= rows[i][len]; });
    return syndromes(word).every(s => s === 0) ? len : -1;
}

/* ------------------------------------------------------------------ the matrix */

/** The text of a matrix of modules (true = dark), with its version, level and number of repairs. */
export function readMatrix(modules) {
    const size = modules.length, version = (size - 17) / 4;
    if (!Number.isInteger(version) || version < 1 || version > 40) throw new Error('not the size of a QR code');
    const word = spots => spots.reduce((v, [x, y], i) => (modules[y][x] ? v | (1 << i) : v), 0);
    const first = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
    const second = Array.from({ length: 15 }, (_, i) => (i < 8 ? [size - 1 - i, 8] : [8, size - 15 + i]));
    let best = { off: 99 };
    for (const read of [word(first), word(second)]) {
        for (let data = 0; data < 32; data++) {
            let rem = data << 10;
            for (let i = 14; i >= 10; i--) if (rem & (1 << i)) rem ^= 0x537 << (i - 10);
            let off = 0;
            for (let v = (((data << 10) | rem) ^ 0x5412) ^ read; v; v &= v - 1) off++;
            if (off < best.off) best = { off, data };
        }
    }
    if (best.off > 3) throw new Error('the format of the code cannot be read');
    const level = LEVELS[best.data >> 3], hit = HIT[best.data & 7];

    const fixed = Array.from({ length: size }, () => new Uint8Array(size));
    const box = (x0, y0, x1, y1) => { for (let y = y0; y <= y1; y++) for (let x = x0; x <= x1; x++) fixed[y][x] = 1; };
    box(0, 0, 8, 8); box(size - 8, 0, size - 1, 8); box(0, size - 8, 8, size - 1); box(0, 6, size - 1, 6); box(6, 0, 6, size - 1);
    const centres = alignment(version), end = size - 7;
    for (const y of centres) for (const x of centres) if (!((x === 6 && y === 6) || (x === 6 && y === end) || (x === end && y === 6))) box(x - 2, y - 2, x + 2, y + 2);
    if (version >= 7) { box(size - 11, 0, size - 9, 5); box(0, size - 11, 5, size - 9); }

    const codewords = [];
    let byte = 0, bits = 0, up = true;
    for (let col = size - 1; col > 0; col -= 2, up = !up) {
        if (col === 6) col--;
        for (let k = 0; k < size; k++) {
            const y = up ? size - 1 - k : k;
            for (const x of [col, col - 1]) {
                if (fixed[y][x]) continue;
                byte = (byte << 1) | (Boolean(modules[y][x]) !== hit(x, y) ? 1 : 0);
                if (++bits === 8) { codewords.push(byte); byte = 0; bits = 0; }
            }
        }
    }
    const ecc = ECC[level][version - 1], count = BLOCKS[level][version - 1];
    const short = Math.floor(codewords.length / count), longs = codewords.length % count;
    const blocks = Array.from({ length: count }, (_, i) => ({ data: [], ecc: [], n: short - ecc + (i >= count - longs ? 1 : 0) }));
    let p = 0;
    for (let i = 0; i <= short - ecc; i++) for (const b of blocks) if (i < b.n) b.data.push(codewords[p++]);
    for (let i = 0; i < ecc; i++) for (const b of blocks) b.ecc.push(codewords[p++]);
    let repaired = 0;
    const stream = [];
    for (const b of blocks) {
        const whole = b.data.concat(b.ecc), n = repairBlock(whole, ecc);
        if (n < 0) throw new Error('the code is too damaged to read');
        repaired += n;
        stream.push(...whole.slice(0, b.n));
    }
    return { text: readSegments(stream, version), version, level, repaired };
}

const LETTERS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

function readSegments(stream, version) {
    let pos = 0;
    const total = stream.length * 8, band = version < 10 ? 0 : version < 27 ? 1 : 2;
    const take = n => { let v = 0; for (let i = 0; i < n; i++, pos++) v = v * 2 + ((stream[pos >> 3] >> (7 - (pos & 7))) & 1); return v; };
    const bytes = [], ascii = s => bytes.push(...Buffer.from(s, 'latin1'));
    while (total - pos >= 4) {
        const mode = take(4);
        if (mode === 0) break;
        if (mode === 4) { const n = take([8, 16, 16][band]); for (let i = 0; i < n; i++) bytes.push(take(8)); }
        else if (mode === 1) { let n = take([10, 12, 14][band]); for (; n > 0; n -= 3) { const d = Math.min(3, n); ascii(String(take([0, 4, 7, 10][d])).padStart(d, '0')); } }
        else if (mode === 2) { let n = take([9, 11, 13][band]); for (; n > 1; n -= 2) { const v = take(11); ascii(LETTERS[Math.floor(v / 45)] + LETTERS[v % 45]); } if (n) ascii(LETTERS[take(6)]); }
        else if (mode === 7) { const lead = take(8); if (lead & 0x80) take(lead & 0x40 ? 16 : 8); }
        else throw new Error('the code holds a kind of text that is not read');
    }
    return Buffer.from(bytes).toString('utf8');
}

/* ------------------------------------------------------------------ from the picture to the text */

/** Every QR code in a picture, each as { text, version, level, repaired, x, y, width } in pixels of the picture. */
export function readQrGrey(img) {
    // The brightness that parts dark from light: the middle of the darkest and the lightest pixel of the area round each place.
    const cell = Math.max(24, Math.round(Math.min(img.width, img.height) / 12));
    const cols = Math.ceil(img.width / cell), rows = Math.ceil(img.height / cell);
    const low = new Uint8Array(cols * rows).fill(255), high = new Uint8Array(cols * rows);
    for (let y = 0; y < img.height; y++) for (let x = 0; x < img.width; x++) {
        const c = Math.floor(y / cell) * cols + Math.floor(x / cell), v = img.grey[y * img.width + x];
        if (v < low[c]) low[c] = v;
        if (v > high[c]) high[c] = v;
    }
    const cut = new Float32Array(cols * rows);
    for (let r = 0; r < rows; r++) for (let c = 0; c < cols; c++) {
        let lo = 255, hi = 0;
        for (let y = Math.max(0, r - 1); y <= Math.min(rows - 1, r + 1); y++) for (let x = Math.max(0, c - 1); x <= Math.min(cols - 1, c + 1); x++) {
            lo = Math.min(lo, low[y * cols + x]); hi = Math.max(hi, high[y * cols + x]);
        }
        cut[r * cols + c] = hi - lo < 40 ? -1 : (hi + lo) / 2; // an area of one colour has no code in it
    }
    const dark = (x, y) => (x < 0 || y < 0 || x >= img.width || y >= img.height ? null
        : img.grey[y * img.width + x] < cut[Math.floor(y / cell) * cols + Math.floor(x / cell)]);

    const marks = findMarks(img, dark), out = [], used = new Set();
    const tries = [];
    for (let i = 0; i < marks.length; i++) for (let j = 0; j < marks.length; j++) for (let k = j + 1; k < marks.length; k++) {
        if (i === j || i === k) continue;
        const a = marks[i], units = [a.unit, marks[j].unit, marks[k].unit];
        if (Math.max(...units) > 1.6 * Math.min(...units)) continue;
        const ux = marks[j].x - a.x, uy = marks[j].y - a.y, vx = marks[k].x - a.x, vy = marks[k].y - a.y;
        const u = Math.hypot(ux, uy), v = Math.hypot(vx, vy), cos = Math.abs(ux * vx + uy * vy) / (u * v);
        if (cos > 0.2 || Math.max(u, v) > 1.25 * Math.min(u, v)) continue;
        // The mark at the corner first, then the one to its right, then the one below it.
        tries.push({ score: cos + Math.abs(u - v) / Math.max(u, v), set: ux * vy - uy * vx > 0 ? [i, j, k] : [i, k, j] });
    }
    tries.sort((a, b) => a.score - b.score);
    for (const { set } of tries) {
        if (set.some(i => used.has(i))) continue;
        const [a, right, below] = set.map(i => marks[i]);
        // The marks of a turned code look wider along the lines of the picture: the angle takes that out.
        const angle = Math.atan2(right.y - a.y, right.x - a.x);
        const unit = ((a.unit + right.unit + below.unit) / 3) * Math.max(Math.abs(Math.cos(angle)), Math.abs(Math.sin(angle)));
        const across = (Math.hypot(right.x - a.x, right.y - a.y) + Math.hypot(below.x - a.x, below.y - a.y)) / 2 / unit + 7;
        const guess = Math.round((across - 17) / 4);
        for (const version of [guess, guess - 1, guess + 1, guess + 2, guess - 2]) {
            if (version < 1 || version > 40) continue;
            const size = version * 4 + 17, span = size - 7;
            const modules = Array.from({ length: size }, (_, my) => Array.from({ length: size }, (_, mx) => {
                const s = (mx - 3) / span, t = (my - 3) / span;
                return dark(Math.floor(a.x + s * (right.x - a.x) + t * (below.x - a.x)), Math.floor(a.y + s * (right.y - a.y) + t * (below.y - a.y))) === true;
            }));
            try {
                const read = readMatrix(modules);
                out.push({ ...read, x: Math.round(a.x), y: Math.round(a.y), width: Math.round((across * unit)) });
                set.forEach(i => used.add(i));
                break;
            } catch { /* another version or another set of marks */ }
        }
    }
    return out;
}

/** Every QR code in a PNG file. */
export const readQrPng = buffer => readQrGrey(pngToGrey(buffer));
