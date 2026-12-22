/* W-0680 - the desk plays the calendar app of a phone. It starts from the address, the user name and
   the app password only, finds the calendars itself, reads by token and never writes over a newer item. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { PhoneApp, inner, line, rows } from '../../scripts/ops/fleet/dav_phone.mjs';

const multi = body => `<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">${body}</d:multistatus>`;
const prop = (href, p) => `<d:response><d:href>${href}</d:href><d:propstat><d:prop>${p}</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>`;

/** A small calendar server with one calendar. It keeps items and a counter as the sync token. */
async function box(run) {
    const items = new Map([['a.ics', { text: 'BEGIN:VEVENT\r\nSUMMARY:Bread &amp; tea\r\nEND:VEVENT', n: 1 }]]), gone = new Map(), asked = [];
    let n = 1;
    const server = http.createServer((q, s) => {
        let body = '';
        q.on('data', c => { body += c; }).on('end', () => {
            asked.push(`${q.method} ${q.url}`);
            const out = (code, text = '', headers = {}) => { s.writeHead(code, headers); s.end(text); };
            if (q.url === '/.well-known/caldav') return out(301, '', { Location: '/dav/' });
            if (!q.headers.authorization) return out(401, '', { 'WWW-Authenticate': 'Basic realm="box"' });
            if (q.method === 'PROPFIND' && q.url === '/dav/') return out(207, multi(prop('/dav/', '<d:current-user-principal><d:href>/dav/p/1/</d:href></d:current-user-principal>')));
            if (q.method === 'PROPFIND' && q.url === '/dav/p/1/') return out(207, multi(prop('/dav/p/1/', '<c:calendar-home-set><d:href>/dav/c/1/</d:href></c:calendar-home-set>')));
            if (q.method === 'PROPFIND') return out(207, multi(prop('/dav/c/1/', '<d:resourcetype><d:collection/></d:resourcetype>')
                + prop('/dav/c/1/home/', '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype><d:displayname>Home</d:displayname><d:current-user-privilege-set><d:privilege><d:write/></d:privilege></d:current-user-privilege-set>')));
            const name = q.url.split('/').pop(), have = items.get(name);
            if (q.method === 'REPORT' && body.includes('sync-collection')) {
                const since = Number(inner(body, 'sync-token') || 0);
                return out(207, multi([...items].filter(([, v]) => v.n > since).map(([k, v]) => prop('/dav/c/1/home/' + k, `<d:getetag>"${v.n}"</d:getetag>`)).join('')
                    + [...gone].filter(([, v]) => v > since).map(([k]) => `<d:response><d:href>/dav/c/1/home/${k}</d:href><d:status>HTTP/1.1 404 Not Found</d:status></d:response>`).join('')
                    + `<d:sync-token>${n}</d:sync-token>`));
            }
            if (q.method === 'REPORT') return out(207, multi(inner(body, 'href', true).map(h => prop(h, `<c:calendar-data>${items.get(h.split('/').pop()).text}</c:calendar-data>`)).join('')));
            if (q.headers['if-match'] && q.headers['if-match'] !== `"${have?.n}"`) return out(412);
            if (q.method === 'DELETE') { items.delete(name); gone.set(name, ++n); return out(204); }
            items.set(name, { text: body, n: ++n });
            out(have ? 204 : 201, '', { ETag: `"${n}"` });
        });
    });
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    try { await run(new PhoneApp({ address: `http://127.0.0.1:${server.address().port}`, user: 'ann', password: 'x' }), asked); } finally { server.close(); }
}

test('the phone finds the calendar from the address and reads it', () => box(async (app, asked) => {
    const [home] = await app.addAccount();
    assert.deepEqual([home.name, home.writable], ['Home', true]);
    assert.deepEqual(asked.slice(0, 2), ['PROPFIND /.well-known/caldav', 'PROPFIND /dav/']);
    const first = await app.sync(home);
    assert.equal(line(first.changed[0].text, 'SUMMARY'), 'Bread & tea');
    assert.deepEqual(await app.sync(home), { changed: [], gone: [] }, 'nothing new since the token');
}));

test('a save, a save with an old tag, and a removal', () => box(async app => {
    const [home] = await app.addAccount();
    await app.sync(home);
    const tag = await app.save(home, 'b.ics', 'SUMMARY:One');
    await app.save(home, 'b.ics', 'SUMMARY:Two', tag);
    await assert.rejects(app.save(home, 'b.ics', 'SUMMARY:Old', tag), /answered 412/);
    const [now] = (await app.sync(home)).changed;
    assert.equal(line(now.text, 'SUMMARY'), 'Two');
    await app.remove(now.href, now.tag);
    assert.deepEqual((await app.sync(home)).gone, ['/dav/c/1/home/b.ics']);
}));

test('the record of the requests holds no password, and the readers handle folded lines and statuses', () => box(async app => {
    await app.addAccount();
    assert.ok(app.log.every(l => /^[A-Z]+ \S+ \d{3}$/.test(l)));
    assert.equal(line('DTSTART;TZID=X:20270101T0\r\n 90000\r\n', 'DTSTART'), '20270101T090000');
    assert.equal(rows(multi('<d:response><d:href>/x</d:href><d:status>HTTP/1.1 507 Insufficient Storage</d:status></d:response>'))[0].status, 507);
}));
