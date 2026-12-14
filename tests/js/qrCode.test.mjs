// node --test tests/js/qrCode.test.mjs
//
// QR CODE (lib/qrCode.js, lane qr-short-links, W-0702). Known values from the QR standard
// (ISO/IEC 18004): the format bits of level M for every mask, the version bits, the alignment
// centres, the byte capacities at level M, and the Reed-Solomon codewords of the worked example
// "HELLO WORLD" at version 1-M. Then a decoder written here, apart from the encoder, reads codes
// back: it finds the mask from the format bits, takes the codewords off the matrix, checks every
// block by its syndromes, and reads the bytes.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
    alignmentPositions, byteCapacity, encode, formatBits, gfMultiply, rsDivisor, rsRemainder, toSvgPath, versionBits, versionFor,
} from '../../resources/js/lib/qrCode.js';

test('format bits of level M for each mask match the table of the standard', () => {
    const table = ['101010000010010', '101000100100101', '101111001111100', '101101101001011',
        '100010111111001', '100000011001110', '100111110010111', '100101010100000'];
    table.forEach((bits, mask) => assert.equal(formatBits(mask).toString(2).padStart(15, '0'), bits, `mask ${mask}`));
});

test('version bits match the table of the standard', () => {
    assert.equal(versionBits(7).toString(2).padStart(18, '0'), '000111110010010100');
    assert.equal(versionBits(8).toString(2).padStart(18, '0'), '001000010110111100');
    assert.equal(versionBits(40).toString(2).padStart(18, '0'), '101000110001101001');
});

test('alignment pattern centres match the table of the standard', () => {
    assert.deepEqual(alignmentPositions(1), []);
    assert.deepEqual(alignmentPositions(2), [6, 18]);
    assert.deepEqual(alignmentPositions(7), [6, 22, 38]);
    assert.deepEqual(alignmentPositions(13), [6, 34, 62]);
    assert.deepEqual(alignmentPositions(32), [6, 34, 60, 86, 112, 138]);
    assert.deepEqual(alignmentPositions(40), [6, 30, 58, 86, 114, 142, 170]);
});

test('byte capacities at level M match the table of the standard', () => {
    assert.equal(byteCapacity(1), 14);
    assert.equal(byteCapacity(2), 26);
    assert.equal(byteCapacity(10), 213);
    assert.equal(byteCapacity(13), 331);
    assert.equal(byteCapacity(40), 2331);
    assert.equal(versionFor(300), 13, 'a 300 character address fits in version 13');
});

test('Reed-Solomon codewords of the HELLO WORLD example at 1-M', () => {
    const data = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
    assert.deepEqual(rsRemainder(data, rsDivisor(10)), [196, 35, 39, 119, 235, 215, 231, 226, 93, 23]);
});

// ---- A decoder for the tests, written apart from the encoder ----

const EC_M = { blocks: [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
    ecc: [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28] };

// The field by tables of powers, not by the encoder's multiply.
const EXP = new Array(512), LOG = new Array(256);
for (let i = 0, x = 1; i < 255; i++) { EXP[i] = x; LOG[x] = i; x <<= 1; if (x & 0x100) x ^= 0x11d; }
for (let i = 255; i < 512; i++) EXP[i] = EXP[i - 255];
const mul = (a, b) => (a === 0 || b === 0 ? 0 : EXP[LOG[a] + LOG[b]]);

// The alignment centres of versions 2 to 27, from Annex E of the standard.
const ALIGN = { 2: [6, 18], 3: [6, 22], 4: [6, 26], 5: [6, 30], 6: [6, 34], 7: [6, 22, 38], 8: [6, 24, 42], 9: [6, 26, 46],
    10: [6, 28, 50], 11: [6, 30, 54], 12: [6, 32, 58], 13: [6, 34, 62], 14: [6, 26, 46, 66], 15: [6, 26, 48, 70], 16: [6, 26, 50, 74],
    17: [6, 30, 54, 78], 18: [6, 30, 56, 82], 19: [6, 30, 58, 86], 20: [6, 34, 62, 90], 21: [6, 28, 50, 72, 94], 22: [6, 26, 50, 74, 98],
    23: [6, 30, 54, 78, 102], 24: [6, 28, 54, 80, 106], 25: [6, 32, 58, 84, 110], 26: [6, 30, 58, 86, 114], 27: [6, 34, 62, 90, 118] };

test('alignment centres of versions 2 to 27 match Annex E', () => {
    for (const [v, c] of Object.entries(ALIGN)) assert.deepEqual(alignmentPositions(Number(v)), c, `version ${v}`);
});

function reservedMap(size, version) {
    const r = Array.from({ length: size }, () => new Array(size).fill(false));
    const box = (x0, y0, x1, y1) => { for (let y = Math.max(0, y0); y <= Math.min(size - 1, y1); y++) for (let x = Math.max(0, x0); x <= Math.min(size - 1, x1); x++) r[y][x] = true; };
    box(0, 0, 8, 8); box(size - 8, 0, size - 1, 8); box(0, size - 8, 8, size - 1); // finders, separators, format areas
    for (let i = 0; i < size; i++) { r[6][i] = true; r[i][6] = true; }
    if (version >= 2) {
        // Alignment centres from the table of the standard.
        const c = ALIGN[version];
        if (!c) throw new Error(`the test decoder knows no alignment table for version ${version}`);
        for (const y of c) for (const x of c) {
            if ((x === 6 && y === 6) || (x === 6 && y === c[c.length - 1]) || (x === c[c.length - 1] && y === 6)) continue;
            box(x - 2, y - 2, x + 2, y + 2);
        }
    }
    if (version >= 7) { box(size - 11, 0, size - 9, 5); box(0, size - 11, 5, size - 9); }
    return r;
}

function decode(modules) {
    const size = modules.length;
    const version = (size - 17) / 4;
    assert.ok(Number.isInteger(version) && version >= 1 && version <= 40, 'size');
    // Read the 15 format bits from the copy beside the top left finder.
    const spots = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
    let read = 0;
    spots.forEach(([x, y], i) => { if (modules[y][x]) read |= 1 << i; });
    // Find the level and mask by the nearest valid format word.
    let best = null;
    for (let data = 0; data < 32; data++) {
        let rem = data << 10;
        for (let i = 14; i >= 10; i--) if (rem & (1 << i)) rem ^= 0x537 << (i - 10);
        const word = ((data << 10) | rem) ^ 0x5412;
        let d = 0; for (let v = word ^ read; v; v &= v - 1) d++;
        if (best === null || d < best.d) best = { d, data };
    }
    assert.equal(best.d, 0, 'the format bits read clean');
    assert.equal(best.data >> 3, 0, 'level M');
    const mask = best.data & 7;
    const hit = [(x, y) => (x + y) % 2 === 0, (x, y) => y % 2 === 0, x => x % 3 === 0, (x, y) => (x + y) % 3 === 0,
        (x, y) => (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0, (x, y) => ((x * y) % 2) + ((x * y) % 3) === 0,
        (x, y) => (((x * y) % 2) + ((x * y) % 3)) % 2 === 0, (x, y) => (((x + y) % 2) + ((x * y) % 3)) % 2 === 0][mask];
    // Take the bits off in the zigzag order, two columns at a time from the right.
    const reserved = reservedMap(size, version);
    const bits = [];
    let up = true;
    for (let col = size - 1; col > 0; col -= 2) {
        if (col === 6) col--;
        for (let k = 0; k < size; k++) {
            const y = up ? size - 1 - k : k;
            for (const x of [col, col - 1]) if (!reserved[y][x]) bits.push(modules[y][x] !== hit(x, y));
        }
        up = !up;
    }
    const bytes = [];
    for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(bits.slice(i, i + 8).reduce((v, b) => (v << 1) | (b ? 1 : 0), 0));
    // Undo the interleaving.
    const nb = EC_M.blocks[version], ne = EC_M.ecc[version];
    const total = bytes.length;
    const longCount = total % nb;
    const shortLen = Math.floor(total / nb);
    const blocks = Array.from({ length: nb }, (_, j) => ({ data: [], ecc: [], dataLen: shortLen - ne + (j >= nb - longCount ? 1 : 0) }));
    let p = 0;
    const maxData = shortLen - ne + (longCount ? 1 : 0);
    for (let i = 0; i < maxData; i++) for (const b of blocks) if (i < b.dataLen) b.data.push(bytes[p++]);
    for (let i = 0; i < ne; i++) for (const b of blocks) b.ecc.push(bytes[p++]);
    // Every block is a code word: all syndromes are zero.
    for (const b of blocks) {
        const word = b.data.concat(b.ecc);
        for (let s = 0; s < ne; s++) {
            let acc = 0;
            for (const c of word) acc = mul(acc, EXP[s]) ^ c;
            assert.equal(acc, 0, `syndrome ${s}`);
        }
    }
    // Read the byte segment.
    const stream = blocks.flatMap(b => b.data);
    let pos = 0;
    const take = n => { let v = 0; for (let i = 0; i < n; i++, pos++) v = (v << 1) | ((stream[pos >> 3] >> (7 - (pos & 7))) & 1); return v; };
    assert.equal(take(4), 0b0100, 'byte mode');
    const count = take(version <= 9 ? 8 : 16);
    const out = [];
    for (let i = 0; i < count; i++) out.push(take(8));
    return { version, mask, text: new TextDecoder().decode(new Uint8Array(out)) };
}

test('a short invite link reads back', () => {
    const text = 'https://node.example.test/i/k7mq2xa9';
    const code = encode(text);
    assert.equal(code.size, code.version * 4 + 17);
    assert.deepEqual(decode(code.modules), { version: code.version, mask: code.mask, text });
});

test('every mask reads back', () => {
    for (let mask = 0; mask < 8; mask++) {
        const text = `https://node.example.test/settings/interfaces?code=ABCD-EFG${mask}`;
        assert.equal(decode(encode(text, { mask }).modules).text, text);
    }
});

test('a 300 character address with text that is not English reads back at version 13', () => {
    const tail = 'zürich-' + 'a'.repeat(300);
    const text = ('https://node.example.test/civic/rooms/' + tail).slice(0, 300);
    const code = encode(text);
    assert.equal(code.version, 13);
    assert.equal(decode(code.modules).text, text);
});

test('a version with more blocks and the version bits reads back', () => {
    const text = 'x'.repeat(500);
    const code = encode(text);
    assert.equal(code.version, 17);
    assert.equal(decode(code.modules).text, text);
});

test('the fixed patterns sit where the standard puts them', () => {
    const { modules, size } = encode('HELLO');
    const finder = (x0, y0) => {
        for (let dy = 0; dy < 7; dy++) for (let dx = 0; dx < 7; dx++) {
            const ring = Math.max(Math.abs(dx - 3), Math.abs(dy - 3));
            assert.equal(modules[y0 + dy][x0 + dx], ring !== 2, `finder at ${x0},${y0}`);
        }
    };
    finder(0, 0); finder(size - 7, 0); finder(0, size - 7);
    for (let i = 8; i < size - 8; i++) { assert.equal(modules[6][i], i % 2 === 0); assert.equal(modules[i][6], i % 2 === 0); }
    assert.equal(modules[size - 8][8], true, 'the dark module');
});

test('too long a text is refused', () => {
    assert.throws(() => encode('x'.repeat(2332)), RangeError);
});

test('the SVG path keeps a quiet zone of four modules', () => {
    const { modules } = encode('HELLO');
    const path = toSvgPath(modules, 4);
    assert.match(path, /^M4 4h7v1h-7z/);
    const xs = [...path.matchAll(/M(\d+) (\d+)/g)].map(m => [Number(m[1]), Number(m[2])]);
    assert.ok(xs.every(([x, y]) => x >= 4 && y >= 4 && x < modules.length + 4 && y < modules.length + 4));
    assert.equal(gfMultiply(0x80, 2), 0x1d);
});
