/**
 * A QR code encoder written in this repository (lane qr-short-links, W-0702). No outside library
 * and no outside service: the address never leaves the page.
 *
 * What it makes: byte mode (UTF-8 text), error correction level M (about 15 percent of the code
 * can be damaged and it still reads), the smallest version from 1 to 40 that holds the text.
 * Version 13 holds 331 bytes, so a 300 character address fits. The mask with the lowest penalty
 * of the four standard rules is chosen.
 *
 * encode(text) returns { version, size, mask, modules } where modules[y][x] is true for a dark
 * module. toSvgPath(modules, border) gives one SVG path for the dark modules with a quiet zone.
 * The pieces (Reed-Solomon, format bits, version bits, alignment positions) are exported for the
 * tests in tests/js/qrCode.test.mjs.
 */

/** Error correction codewords per block at level M, by version (index 0 is not used). */
const ECC_PER_BLOCK_M = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
/** Error correction blocks at level M, by version (index 0 is not used). */
const BLOCKS_M = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49];
/** The two format bits of level M. */
const FORMAT_BITS_M = 0;

export const MIN_VERSION = 1;
export const MAX_VERSION = 40;

/** Bytes of UTF-8 for a text. */
export function utf8Bytes(text) {
    return Array.from(new TextEncoder().encode(String(text ?? '')));
}

/** All modules of a version that are not function patterns, in bits. */
export function rawDataModules(version) {
    let result = (16 * version + 128) * version + 64;
    if (version >= 2) {
        const align = Math.floor(version / 7) + 2;
        result -= (25 * align - 10) * align - 55;
        if (version >= 7) result -= 36;
    }
    return result;
}

/** Data codewords of a version at level M. */
export function dataCodewords(version) {
    return Math.floor(rawDataModules(version) / 8) - ECC_PER_BLOCK_M[version] * BLOCKS_M[version];
}

/** The most bytes a version holds in byte mode at level M. */
export function byteCapacity(version) {
    const countBits = version <= 9 ? 8 : 16;
    return Math.floor((dataCodewords(version) * 8 - 4 - countBits) / 8);
}

/** The centres of the alignment patterns of a version, on each axis. */
export function alignmentPositions(version) {
    if (version === 1) return [];
    const count = Math.floor(version / 7) + 2;
    const step = Math.floor((version * 8 + count * 3 + 5) / (count * 4 - 4)) * 2;
    const result = [6];
    for (let pos = version * 4 + 17 - 7; result.length < count; pos -= step) result.splice(1, 0, pos);
    return result;
}

// ---- Reed-Solomon over GF(256) with the polynomial 0x11D ----

/** The product of two field elements. */
export function gfMultiply(x, y) {
    let z = 0;
    for (let i = 7; i >= 0; i--) {
        z = (z << 1) ^ ((z >>> 7) * 0x11d);
        z ^= ((y >>> i) & 1) * x;
    }
    return z & 0xff;
}

/** The generator polynomial of a degree, highest term left out, as coefficients. */
export function rsDivisor(degree) {
    const result = new Array(degree).fill(0);
    result[degree - 1] = 1;
    let root = 1;
    for (let i = 0; i < degree; i++) {
        for (let j = 0; j < result.length; j++) {
            result[j] = gfMultiply(result[j], root);
            if (j + 1 < result.length) result[j] ^= result[j + 1];
        }
        root = gfMultiply(root, 0x02);
    }
    return result;
}

/** The error correction codewords of a block of data. */
export function rsRemainder(data, divisor) {
    const result = new Array(divisor.length).fill(0);
    for (const b of data) {
        const factor = b ^ result.shift();
        result.push(0);
        divisor.forEach((coef, i) => { result[i] ^= gfMultiply(coef, factor); });
    }
    return result;
}

// ---- Format and version information ----

/** The 15 format bits for level M and a mask, with the fixed XOR applied. */
export function formatBits(mask) {
    const data = (FORMAT_BITS_M << 3) | mask;
    let rem = data;
    for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
    return ((data << 10) | rem) ^ 0x5412;
}

/** The 18 version bits of a version from 7 up. */
export function versionBits(version) {
    let rem = version;
    for (let i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
    return (version << 12) | rem;
}

const bit = (value, i) => ((value >>> i) & 1) !== 0;

// ---- The data bits ----

/** The data codewords for the bytes at a version: mode, count, bytes, end mark and padding. */
export function dataCodewordsFor(bytes, version) {
    const bits = [];
    const put = (value, length) => { for (let i = length - 1; i >= 0; i--) bits.push((value >>> i) & 1); };
    put(0b0100, 4);
    put(bytes.length, version <= 9 ? 8 : 16);
    bytes.forEach(b => put(b, 8));
    const capacity = dataCodewords(version) * 8;
    put(0, Math.min(4, capacity - bits.length));
    put(0, (8 - (bits.length % 8)) % 8);
    for (let pad = 0xec; bits.length < capacity; pad ^= 0xec ^ 0x11) put(pad, 8);
    const out = [];
    for (let i = 0; i < bits.length; i += 8) {
        let v = 0;
        for (let j = 0; j < 8; j++) v = (v << 1) | bits[i + j];
        out.push(v);
    }
    return out;
}

/** The data split into blocks, each with its error correction, interleaved in the order they are placed. */
export function interleave(data, version) {
    const blocks = BLOCKS_M[version];
    const eccLen = ECC_PER_BLOCK_M[version];
    const raw = Math.floor(rawDataModules(version) / 8);
    const shortBlocks = blocks - (raw % blocks);
    const shortLen = Math.floor(raw / blocks);
    const divisor = rsDivisor(eccLen);
    const parts = [];
    for (let i = 0, k = 0; i < blocks; i++) {
        const dat = data.slice(k, k + shortLen - eccLen + (i < shortBlocks ? 0 : 1));
        k += dat.length;
        const ecc = rsRemainder(dat, divisor);
        if (i < shortBlocks) dat.push(0);
        parts.push(dat.concat(ecc));
    }
    const result = [];
    for (let i = 0; i < parts[0].length; i++) {
        parts.forEach((part, j) => {
            // The filler byte of a short block is not placed.
            if (i !== shortLen - eccLen || j >= shortBlocks) result.push(part[i]);
        });
    }
    return result;
}

// ---- The matrix ----

function blankMatrix(size) {
    return {
        modules: Array.from({ length: size }, () => new Array(size).fill(false)),
        fixed: Array.from({ length: size }, () => new Array(size).fill(false)),
    };
}

function drawFunctionPatterns(m, version, size) {
    const set = (x, y, dark) => { m.modules[y][x] = dark; m.fixed[y][x] = true; };
    // Timing lines.
    for (let i = 0; i < size; i++) { set(6, i, i % 2 === 0); set(i, 6, i % 2 === 0); }
    // Finder patterns with their light separators.
    for (const [cx, cy] of [[3, 3], [size - 4, 3], [3, size - 4]]) {
        for (let dy = -4; dy <= 4; dy++) {
            for (let dx = -4; dx <= 4; dx++) {
                const x = cx + dx, y = cy + dy;
                if (x < 0 || x >= size || y < 0 || y >= size) continue;
                const d = Math.max(Math.abs(dx), Math.abs(dy));
                set(x, y, d !== 2 && d !== 4);
            }
        }
    }
    // Alignment patterns, except where they would cover a finder.
    const pos = alignmentPositions(version);
    const n = pos.length;
    for (let i = 0; i < n; i++) {
        for (let j = 0; j < n; j++) {
            if ((i === 0 && j === 0) || (i === 0 && j === n - 1) || (i === n - 1 && j === 0)) continue;
            for (let dy = -2; dy <= 2; dy++) {
                for (let dx = -2; dx <= 2; dx++) set(pos[i] + dx, pos[j] + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
            }
        }
    }
    drawFormat(m, size, 0);
    if (version >= 7) {
        const bits = versionBits(version);
        for (let i = 0; i < 18; i++) {
            const a = size - 11 + (i % 3), b = Math.floor(i / 3);
            set(a, b, bit(bits, i));
            set(b, a, bit(bits, i));
        }
    }
}

function drawFormat(m, size, mask) {
    const set = (x, y, dark) => { m.modules[y][x] = dark; m.fixed[y][x] = true; };
    const bits = formatBits(mask);
    // The copy beside the top left finder.
    for (let i = 0; i <= 5; i++) set(8, i, bit(bits, i));
    set(8, 7, bit(bits, 6));
    set(8, 8, bit(bits, 7));
    set(7, 8, bit(bits, 8));
    for (let i = 9; i < 15; i++) set(14 - i, 8, bit(bits, i));
    // The copy split between the other two finders.
    for (let i = 0; i < 8; i++) set(size - 1 - i, 8, bit(bits, i));
    for (let i = 8; i < 15; i++) set(8, size - 15 + i, bit(bits, i));
    // The module that is always dark.
    set(8, size - 8, true);
}

function drawCodewords(m, size, codewords) {
    let i = 0;
    const total = codewords.length * 8;
    for (let right = size - 1; right >= 1; right -= 2) {
        if (right === 6) right = 5;
        const upward = ((right + 1) & 2) === 0;
        for (let vert = 0; vert < size; vert++) {
            for (let j = 0; j < 2; j++) {
                const x = right - j;
                const y = upward ? size - 1 - vert : vert;
                if (!m.fixed[y][x] && i < total) {
                    m.modules[y][x] = bit(codewords[i >>> 3], 7 - (i & 7));
                    i++;
                }
            }
        }
    }
}

/** Whether a mask turns over the module at x, y. */
export function maskHits(mask, x, y) {
    switch (mask) {
        case 0: return (x + y) % 2 === 0;
        case 1: return y % 2 === 0;
        case 2: return x % 3 === 0;
        case 3: return (x + y) % 3 === 0;
        case 4: return (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0;
        case 5: return ((x * y) % 2) + ((x * y) % 3) === 0;
        case 6: return (((x * y) % 2) + ((x * y) % 3)) % 2 === 0;
        case 7: return (((x + y) % 2) + ((x * y) % 3)) % 2 === 0;
        default: throw new RangeError('mask');
    }
}

function applyMask(m, size, mask) {
    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            if (!m.fixed[y][x] && maskHits(mask, x, y)) m.modules[y][x] = !m.modules[y][x];
        }
    }
}

/** The penalty of a finished matrix by the four rules of the standard. Lower is better. */
export function penalty(modules) {
    const size = modules.length;
    let score = 0;
    const lines = [];
    for (let y = 0; y < size; y++) lines.push(modules[y]);
    for (let x = 0; x < size; x++) lines.push(modules.map(row => row[x]));
    const finderLike = [true, false, true, true, true, false, true];
    for (const line of lines) {
        // Rule 1: five or more of the same colour in a row.
        let run = 1;
        for (let i = 1; i <= size; i++) {
            if (i < size && line[i] === line[i - 1]) { run++; continue; }
            if (run >= 5) score += 3 + (run - 5);
            run = 1;
        }
        // Rule 3: a finder-like pattern with four light modules on one side. Outside the code counts as light.
        const padded = [false, false, false, false, ...line, false, false, false, false];
        for (let i = 0; i + 7 <= padded.length; i++) {
            if (!finderLike.every((v, k) => padded[i + k] === v)) continue;
            const before = i >= 4 && [1, 2, 3, 4].every(k => !padded[i - k]);
            const after = i + 11 <= padded.length && [0, 1, 2, 3].every(k => !padded[i + 7 + k]);
            if (before || after) score += 40;
        }
    }
    // Rule 2: blocks of two by two of one colour.
    for (let y = 0; y + 1 < size; y++) {
        for (let x = 0; x + 1 < size; x++) {
            const c = modules[y][x];
            if (c === modules[y][x + 1] && c === modules[y + 1][x] && c === modules[y + 1][x + 1]) score += 3;
        }
    }
    // Rule 4: the share of dark modules far from one half.
    let dark = 0;
    modules.forEach(row => row.forEach(v => { if (v) dark++; }));
    const total = size * size;
    const k = Math.ceil(Math.abs(dark * 20 - total * 10) / total) - 1;
    score += Math.max(0, k) * 10;
    return score;
}

/** The smallest version that holds the bytes, or null when even version 40 is too small. */
export function versionFor(byteLength) {
    for (let v = MIN_VERSION; v <= MAX_VERSION; v++) if (byteCapacity(v) >= byteLength) return v;
    return null;
}

/**
 * Encodes a text. Returns { version, size, mask, modules }. A fixed mask (0 to 7) may be given,
 * for the tests. Throws a RangeError when the text is too long for any version.
 */
export function encode(text, { mask: fixedMask = null } = {}) {
    const bytes = utf8Bytes(text);
    const version = versionFor(bytes.length);
    if (version === null) throw new RangeError('The text is too long for a QR code.');
    const size = version * 4 + 17;
    const codewords = interleave(dataCodewordsFor(bytes, version), version);

    const base = blankMatrix(size);
    drawFunctionPatterns(base, version, size);
    drawCodewords(base, size, codewords);

    let best = null;
    const masks = fixedMask === null ? [0, 1, 2, 3, 4, 5, 6, 7] : [fixedMask];
    for (const mask of masks) {
        const m = { modules: base.modules.map(r => r.slice()), fixed: base.fixed };
        applyMask(m, size, mask);
        drawFormat(m, size, mask);
        const score = masks.length === 1 ? 0 : penalty(m.modules);
        if (best === null || score < best.score) best = { score, mask, modules: m.modules };
    }
    return { version, size, mask: best.mask, modules: best.modules };
}

/**
 * One SVG path for the dark modules, with a quiet zone of `border` light modules on each side.
 * The view box is (size + 2 * border) square, one unit per module.
 */
export function toSvgPath(modules, border = 4) {
    const parts = [];
    modules.forEach((row, y) => {
        let x = 0;
        while (x < row.length) {
            if (!row[x]) { x++; continue; }
            let end = x;
            while (end < row.length && row[end]) end++;
            parts.push(`M${x + border} ${y + border}h${end - x}v1h-${end - x}z`);
            x = end;
        }
    });
    return parts.join('');
}
