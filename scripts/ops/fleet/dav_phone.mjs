/* dav_phone.mjs - the calendar and contacts apps of a phone, played by the desk (work row W-0680).
 *
 * It starts from what a person types on a phone: the node address, the user name and the app
 * password. It finds everything else itself, in the order the apps of a phone do it:
 *   1. PROPFIND /.well-known/caldav (and carddav). The answer sends it to the start address.
 *   2. PROPFIND of the start with no sign-in. The answer asks for one.
 *   3. The person (current-user-principal), the calendar home and the address book home.
 *   4. The calendars and books, with what may be written.
 *   5. A first sync, then a sync with the token of the last one. New items are read by multiget.
 *   6. PUT with If-None-Match or If-Match, and DELETE with If-Match.
 *
 * Every request crosses the network and the web server of the box. The password is never printed.
 * Needs Node 22 or newer. No package is used.
 */
import http from 'node:http';
import https from 'node:https';

const NS = 'xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:a="urn:ietf:params:xml:ns:carddav" xmlns:s="http://calendarserver.org/ns/"';
const XML = '<?xml version="1.0" encoding="utf-8"?>';
const plain = s => s.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#0?39;|&apos;/g, "'").replace(/&#13;|&#xD;/gi, '\r').replace(/&#10;|&#xA;/gi, '\n').replace(/&amp;/g, '&');

/** The first (or every) element of that local name: its inner text as XML. The prefix does not matter. */
export function inner(xml, name, all = false) {
    const found = [...xml.matchAll(new RegExp(`<(?:[\\w.-]+:)?${name}(?:\\s[^>]*)?(?:/>|>([\\s\\S]*?)</(?:[\\w.-]+:)?${name}>)`, 'g'))].map(m => m[1] ?? '');
    return all ? found : found[0] ?? null;
}

/** A multistatus answer as rows: { href, status, xml }. */
export const rows = xml => inner(xml, 'response', true).map(r => ({
    href: plain(inner(r, 'href') ?? '').trim(),
    status: Number(/HTTP\/1\.1 (\d{3})/.exec(r.replace(/<(?:[\w.-]+:)?propstat[\s\S]*?<\/(?:[\w.-]+:)?propstat>/g, ''))?.[1] ?? 200),
    xml: r,
}));

/** The value of one line of an event or a card, with folded lines joined. */
export const line = (text, name) => new RegExp(`^${name}(?:;[^:\\r\\n]*)?:(.*)$`, 'm').exec(text.replace(/\r?\n[ \t]/g, ''))?.[1]?.trim() ?? null;

export class PhoneApp {
    constructor({ address, user, password, kind = 'calendar' }) {
        this.address = address;
        this.auth = 'Basic ' + Buffer.from(`${user}:${password}`).toString('base64');
        this.kind = kind;
        this.log = []; // what was asked and the code of the answer: never a header, never a body
    }

    /** One request. No redirect is followed here: the app decides that itself. */
    ask(method, url, { body = '', headers = {}, signIn = true } = {}) {
        const target = new URL(url, this.address), data = Buffer.from(body);
        return new Promise((resolve, reject) => {
            const req = (target.protocol === 'https:' ? https : http).request(target, { method, timeout: 60000, headers: {
                'User-Agent': 'phone-calendar-check/1', 'Content-Type': 'application/xml; charset=utf-8', 'Content-Length': data.length,
                ...(signIn ? { Authorization: this.auth } : {}), ...headers } }, res => {
                const parts = [];
                res.on('data', c => parts.push(c));
                res.on('end', () => {
                    this.log.push(`${method} ${target.pathname.replace(/[0-9a-f]{8}-[0-9a-f-]{27}/g, '…')} ${res.statusCode}`);
                    resolve({ status: res.statusCode, headers: res.headers, text: Buffer.concat(parts).toString('utf8') });
                });
            });
            req.on('timeout', () => req.destroy(new Error('no answer in time')));
            req.on('error', reject);
            req.end(data);
        });
    }

    async must(status, method, url, options) {
        const r = await this.ask(method, url, options);
        if (r.status !== status) throw new Error(`${method} answered ${r.status}, not ${status}: ${r.text.slice(0, 200)}`);
        return r;
    }

    find(url, props, depth = 0) {
        return this.must(207, 'PROPFIND', url, { headers: { Depth: String(depth) }, body: `${XML}<d:propfind ${NS}><d:prop>${props}</d:prop></d:propfind>` });
    }

    /** Steps 1 to 4. Gives the calendars or the books: { href, name, writable, token }. */
    async addAccount() {
        const calendar = this.kind === 'calendar';
        const known = await this.ask('PROPFIND', `/.well-known/${calendar ? 'caldav' : 'carddav'}`, { signIn: false, headers: { Depth: '0' } });
        if (![301, 302, 307, 308].includes(known.status)) throw new Error(`the discovery address answered ${known.status}`);
        const start = new URL(known.headers.location, this.address);
        if (start.host !== new URL(this.address).host) throw new Error(`the discovery address leads to another box: ${start.host}`);
        const guest = await this.ask('PROPFIND', start, { signIn: false, headers: { Depth: '0' } });
        if (guest.status !== 401 || !/^Basic /i.test(guest.headers['www-authenticate'] ?? '')) throw new Error('the box did not ask for a sign-in');
        const person = inner(inner((await this.find(start, '<d:current-user-principal/>')).text, 'current-user-principal'), 'href');
        const set = calendar ? 'calendar-home-set' : 'addressbook-home-set';
        const home = inner(inner((await this.find(person, `<d:displayname/><${calendar ? 'c' : 'a'}:${set}/>`)).text, set), 'href');
        const list = await this.find(home, '<d:resourcetype/><d:displayname/><d:current-user-privilege-set/><d:sync-token/><s:getctag/><c:supported-calendar-component-set/>', 1);
        const type = new RegExp(`<(?:[\\w.-]+:)?${calendar ? 'calendar' : 'addressbook'}\\s*/>`);
        this.places = rows(list.text).filter(r => type.test(inner(r.xml, 'resourcetype') ?? '')).map(r => ({
            href: r.href, name: plain(inner(r.xml, 'displayname') ?? ''), writable: /<(?:[\w.-]+:)?write(?:-content)?\s*\/>/.test(r.xml), token: '' }));
        return this.places;
    }

    /** One sync of a calendar or a book. The first one gives everything. Gives { changed: [{href, tag, text}], gone: [href] }. */
    async sync(place) {
        const changed = [], gone = [];
        for (let more = true; more;) {
            const r = await this.must(207, 'REPORT', place.href, { headers: { Depth: '1' },
                body: `${XML}<d:sync-collection ${NS}><d:sync-token>${place.token}</d:sync-token><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>` });
            more = false;
            for (const row of rows(r.text)) {
                if (row.status === 507) more = true;
                else if (row.status === 404) gone.push(row.href);
                else changed.push({ href: row.href, tag: plain(inner(row.xml, 'getetag') ?? '') });
            }
            place.token = inner(r.text, 'sync-token').trim();
        }
        for (let i = 0; i < changed.length; i += 50) {
            const part = changed.slice(i, i + 50), calendar = this.kind === 'calendar';
            const [open, data] = calendar ? ['c:calendar-multiget', 'calendar-data'] : ['a:addressbook-multiget', 'address-data'];
            const r = await this.must(207, 'REPORT', place.href, { headers: { Depth: '1' },
                body: `${XML}<${open} ${NS}><d:prop><d:getetag/><${open[0]}:${data}/></d:prop>${part.map(c => `<d:href>${c.href}</d:href>`).join('')}</${open}>` });
            for (const row of rows(r.text)) { const c = part.find(p => p.href === row.href); if (c) c.text = plain(inner(row.xml, data) ?? ''); }
        }
        return { changed, gone };
    }

    /** Saves a new item, or an item the phone read before (with its tag). Gives the new tag. */
    async save(place, name, text, tag = null) {
        const r = await this.must(tag ? 204 : 201, 'PUT', place.href + name, { body: text, headers: {
            'Content-Type': this.kind === 'calendar' ? 'text/calendar; charset=utf-8' : 'text/vcard; charset=utf-8', ...(tag ? { 'If-Match': tag } : { 'If-None-Match': '*' }) } });
        return r.headers.etag;
    }

    remove(href, tag) { return this.must(204, 'DELETE', href, { headers: { 'If-Match': tag } }); }
}
