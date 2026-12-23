// node --experimental-vm-modules --test tests/js/mailboxList.test.mjs
//
// W-0568, W-0547: the mailboxes on the mail page. The component is mounted with a stub of the network.
//   - it fills the usual server names from the address, and keeps a name the person changed;
//   - it sends the password once and forgets it after the mailbox is connected;
//   - a refused sign-in names the part (reading or sending) and keeps the form;
//   - it gives the page the accounts a mail can go out from;
//   - remove asks first and says what happens to the copied mail.
import assert from 'node:assert/strict';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

// Vue's text field binding reads the field in use from the host's document.
globalThis.document ??= { activeElement: null };

const BOX = { id: 'b1', account: 'mailbox.b1', name: 'Work', address: 'ann@mail.example.org', sends: true, enabled: true, status: 'ok', message: '2 new messages copied.', checked_at: '2027-01-01 08:00:00' };

const words = n => (n.type === 'text' ? n.text : n.children.map(words).join('')).trim();

async function page(answer) {
    const calls = [];
    const seen = { senders: [], changed: 0 };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf': { csrfFetch: async (url, o = {}) => {
                const call = { method: o.method || 'GET', url, body: o.body ? JSON.parse(o.body) : null };
                calls.push(call);
                const [status, body] = answer(call);
                return { ok: status < 400, status, json: async () => body };
            } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
            '../../../css/cga/secret-field.css': {},
            '@/lib/workspaceApi': { parseTs: v => new Date(v.replace(' ', 'T') + 'Z') },
        },
        // The page looks again every few seconds while a copy runs. The test does not wait for that.
        globals: { setTimeout: () => 0, window: { addEventListener() {}, removeEventListener() {} }, document: { getElementById: () => null } },
    });
    const m = mount(await loader.load('resources/js/Components/Mail/MailboxList.vue'), { onSenders: s => seen.senders.push(s), onChanged: () => { seen.changed++; } });
    await settle();
    const field = (tag, holder) => m.find(n => n.tag === tag && (n.props.placeholder === holder || n.props.id === holder))[0];
    const type = async (el, value) => { el.props['onUpdate:modelValue'](value); await settle(2); };
    const press = async label => {
        const b = m.find(n => n.tag === 'button' && words(n) === label)[0];
        assert.ok(b, 'a button says ' + label);
        await b.props.onClick({});
        await settle();
    };
    const submit = async () => { await m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} }); await settle(); };
    return { m, calls, seen, field, type, press, submit };
}
const state = (data, senders = []) => ({ data, senders, credentials: { imap: [], smtp: [] } });

test('a mailbox is connected with an address and a password, and the password is forgotten', async () => {
    let list = [];
    const p = await page(c => {
        if (c.method === 'POST') { list = [BOX]; return [201, state(list, [{ account: BOX.account, address: BOX.address }])]; }
        return [200, state(list)];
    });
    assert.match(p.m.text(), /No mailbox is connected/);
    const address = p.field('input', 'name@example.org');
    await p.type(address, 'ann@mail.example.org');
    address.props.onChange({});
    await settle(2);
    await p.type(p.field('input', 'smtp.example.org'), 'out.example.org');
    address.props.onChange({});
    await p.type(p.m.find(n => n.tag === 'input' && String(n.props.class).includes('settings-secret'))[0], 'app-password');
    await p.submit();
    const sent = p.calls.find(c => c.method === 'POST');
    assert.equal(sent.url, '/connections/mailboxes');
    assert.deepEqual({ ...sent.body }, { address: 'ann@mail.example.org', name: null, password: 'app-password', username: null, imap_host: 'imap.mail.example.org', imap_port: null, smtp_host: 'out.example.org', smtp_port: null });
    assert.match(p.m.text(), /The mailbox is connected/);
    assert.match(p.m.text(), /Work .*ann@mail\.example\.org/);
    assert.equal(p.seen.senders.at(-1)[0].address, BOX.address);
    assert.equal(p.seen.changed, 1);
    await p.submit();
    assert.equal(p.calls.filter(c => c.method === 'POST').at(-1).body.password, '', 'The form holds no password after the mailbox is connected.');
    assert.equal(p.m.find(n => n.tag === 'input' && n.props.type === 'password').length, 0);
    assert.deepEqual(p.m.errors, []);
    p.m.unmount();
});

test('a refused sign-in names the part and keeps the form', async () => {
    const p = await page(c => (c.method === 'POST' ? [422, { part: 'smtp', message: 'The mail server refused the user name or the password.' }] : [200, state([])]));
    await p.type(p.field('input', 'name@example.org'), 'ann@mail.example.org');
    await p.submit();
    assert.match(p.m.text(), /Sending: The mail server refused the user name or the password\./);
    await p.submit();
    assert.equal(p.calls.filter(c => c.method === 'POST').at(-1).body.address, 'ann@mail.example.org');
    p.m.unmount();
});

test('copy, stop and remove act on one mailbox, and remove asks first', async () => {
    const p = await page(() => [200, state([BOX])]);
    await p.press('Copy now');
    await p.press('Stop');
    await p.press('Remove');
    assert.equal(p.calls.some(c => c.method === 'DELETE'), false);
    assert.match(p.m.text(), /Remove Work\? .*Mail at the provider stays\./);
    await p.press('Remove this mailbox');
    assert.deepEqual(p.calls.filter(c => c.method !== 'GET').map(c => [c.method, c.url, c.body && { ...c.body }]), [
        ['POST', '/connections/mailboxes/b1/copy', null], ['PATCH', '/connections/mailboxes/b1', { enabled: false }], ['DELETE', '/connections/mailboxes/b1', { with_mail: false }]]);
    p.m.unmount();
});
