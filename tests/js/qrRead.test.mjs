// node --test tests/js/qrRead.test.mjs
//
// A PHONE CAMERA READS THE CODES OF THE APP (W-0702). The reader of the desk (scripts/ops/fleet/qr_read.mjs)
// takes a picture, as a camera does. Here the pictures are made from the codes the app draws: an invite
// link and a pairing link, at several sizes, turned, badly lit, with noise and with a damaged part.
import assert from 'node:assert/strict';
import test from 'node:test';
import { deflateSync } from 'node:zlib';
import { encode } from '../../resources/js/lib/qrCode.js';
import { pngToGrey, readMatrix, readQrGrey, readQrPng, repairBlock } from '../../scripts/ops/fleet/qr_read.mjs';

const INVITE = 'http://box.example.org:8080/join/household/Zk3vQ9xLr2TtYpB7mNc4WdHs8uJfEa1G';
const PAIR = 'http://box.example.org:8080/settings/interfaces?code=K7QF2M';

/** A picture of a code as a camera sees it. angle in degrees, light from 0 to 1, noise in brightness steps. */
function picture(text, { px = 5, angle = 0, width = 700, height = 900, noise = 0, shade = false, damage = 0 } = {}) {
    const { modules } = encode(text), n = modules.length;
    const grey = new Uint8Array(width * height), a = (angle * Math.PI) / 180;
    let seed = 7;
    const random = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647 - 0.5; };
    for (let y = 0; y < height; y++) for (let x = 0; x < width; x++) {
        const dx = x + 0.5 - width / 2, dy = y + 0.5 - height / 2;
        const mx = Math.floor((dx * Math.cos(a) + dy * Math.sin(a)) / px + n / 2), my = Math.floor((-dx * Math.sin(a) + dy * Math.cos(a)) / px + n / 2);
        const inside = mx >= -4 && my >= -4 && mx < n + 4 && my < n + 4;
        let v = inside ? (modules[my]?.[mx] ? 0 : 255) : 60;
        if (damage && mx >= n - damage && mx < n && my >= n - damage && my < n) v = 0;
        if (shade) v = v * (0.45 + 0.55 * (x / width)) + 15;
        grey[y * width + x] = Math.max(0, Math.min(255, Math.round(v + random() * noise)));
    }
    return { width, height, grey };
}

/** The picture as a PNG file with every line filter in use. */
function png({ width, height, grey }) {
    const chunk = (name, data) => { const b = Buffer.alloc(12 + data.length); b.writeUInt32BE(data.length, 0); b.write(name, 4, 'latin1'); data.copy(b, 8); return b; };
    const head = Buffer.alloc(13); head.writeUInt32BE(width, 0); head.writeUInt32BE(height, 4); head[8] = 8; head[9] = 2;
    const line = width * 3, raw = Buffer.alloc((line + 1) * height), at = (x, y) => (x < 0 || y < 0 ? 0 : grey[y * width + Math.floor(x / 3)]);
    for (let y = 0; y < height; y++) {
        const f = y % 5;
        raw[y * (line + 1)] = f;
        for (let x = 0; x < line; x++) {
            const l = at(x - 3, y), u = at(x, y - 1), c = x < 3 ? 0 : at(x - 3, y - 1);
            const p = l + u - c, pa = Math.abs(p - l), pb = Math.abs(p - u), pc = Math.abs(p - c);
            const guess = [0, l, u, (l + u) >> 1, pa <= pb && pa <= pc ? l : pb <= pc ? u : c][f];
            raw[y * (line + 1) + 1 + x] = (at(x, y) - guess) & 255;
        }
    }
    return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', head), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}

const textOf = codes => codes.map(c => c.text);

test('an invite link and a pairing link are read from a PNG picture of a screen', () => {
    for (const link of [INVITE, PAIR]) assert.deepEqual(textOf(readQrPng(png(picture(link)))), [link]);
});

test('the PNG reader gives back each pixel', () => {
    const img = picture(PAIR, { noise: 60, width: 300, height: 300 });
    assert.deepEqual(Buffer.from(pngToGrey(png(img)).grey), Buffer.from(img.grey));
    assert.throws(() => pngToGrey(Buffer.from('not a picture at all, only text of some length')), /not a PNG/);
});

test('a code is read small and large, and with the phone held at an angle', () => {
    for (const px of [2, 3, 8, 11]) assert.deepEqual(textOf(readQrGrey(picture(INVITE, { px }))), [INVITE], `${px} pixels a module`);
    for (const angle of [5, 20, 45, 90, 137, 180, 270]) assert.deepEqual(textOf(readQrGrey(picture(INVITE, { px: 8, angle }))), [INVITE], `${angle} degrees`);
});

test('a code is read in uneven light and with camera noise', () => {
    assert.deepEqual(textOf(readQrGrey(picture(INVITE, { px: 7, angle: 8, shade: true, noise: 50 }))), [INVITE]);
});

test('a damaged part is repaired, and too much damage gives no text', () => {
    const hurt = readQrGrey(picture(INVITE, { px: 7, damage: 6 }));
    assert.deepEqual(textOf(hurt), [INVITE]);
    assert.ok(hurt[0].repaired > 0);
    assert.deepEqual(readQrGrey(picture(INVITE, { px: 7, damage: 26 })), []);
});

test('versions 1 to 25 read back, with text that is not English', () => {
    for (const n of [5, 40, 90, 160, 280, 420, 700, 900]) {
        const text = 'Zażółć 部屋 '.padEnd(n, 'abc/?&=1').slice(0, n);
        assert.equal(readMatrix(encode(text).modules).text, text, `${n} letters`);
    }
});

test('a picture with no code gives an empty list', () => {
    assert.deepEqual(readQrGrey({ width: 200, height: 200, grey: new Uint8Array(40000).fill(200) }), []);
});

test('the error correction repairs up to half of its codewords and no more', () => {
    // The codewords of HELLO WORLD at 1-M, from the worked example of the standard.
    const word = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17, 196, 35, 39, 119, 235, 215, 231, 226, 93, 23];
    const hurt = word.slice();
    [0, 3, 9, 17, 25].forEach((i, k) => { hurt[i] ^= 0x35 + k; });
    assert.equal(repairBlock(hurt, 10), 5);
    assert.deepEqual(hurt, word);
    const worse = word.slice();
    [0, 3, 5, 9, 12, 17, 25].forEach((i, k) => { worse[i] ^= 0x35 + k; });
    assert.equal(repairBlock(worse, 10), -1);
});
