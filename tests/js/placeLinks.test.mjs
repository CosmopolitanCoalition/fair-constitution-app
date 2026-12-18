// node --test tests/js/placeLinks.test.mjs
//
// Lane place-links: the links from the place pages to the pages of fleets 13 and 14, and the
// contact page fix. Each check reads the page source as text, so it runs without a browser.
// The place rail and the legislature workspace links are made on the server; they are pinned in
// tests/Feature/PlaceLinksTest.php.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const js = (...parts) => path.join('resources', 'js', ...parts);

const FILES = {
    judiciary: js('Pages', 'Judiciary', 'Home.vue'),
    treasury: js('Pages', 'Economy', 'Treasury.vue'),
    legNav: js('Components', 'Legislature', 'LegislatureWorkspaceNav.vue'),
    household: js('Pages', 'Personal', 'Household.vue'),
    org: js('Pages', 'Organizations', 'OrgDetail.vue'),
    groupLink: js('Components', 'Personal', 'GroupContactLink.vue'),
    contacts: js('Pages', 'Personal', 'Contacts.vue'),
    disinter: js('Pages', 'Jurisdictions', 'Disintermediation.vue'),
};

/** The template of a page, without its script and style. */
function template(rel) {
    return parse(read(rel)).descriptor.template?.content ?? '';
}

/** The one template line that holds the needle. */
function lineWith(rel, needle) {
    const lines = template(rel).split('\n').filter((l) => l.includes(needle));
    assert.equal(lines.length, 1, `${rel} holds ${needle} on ${lines.length} lines`);
    return lines[0];
}

test('every page this lane changed compiles', () => {
    const broken = [];
    for (const rel of Object.values(FILES)) {
        const { descriptor, errors } = parse(read(rel), { filename: rel });
        if (errors.length) { broken.push(rel + ': ' + errors.map((e) => e.message).join('; ')); continue; }
        try {
            compileScript(descriptor, { id: rel });
            const scoped = descriptor.styles.some((s) => s.scoped);
            const out = compileTemplate({ source: descriptor.template.content, filename: rel, id: rel, scoped, compilerOptions: scoped ? { scopeId: 'data-v-pll' } : {} });
            if (out.errors.length) broken.push(rel + ' (template): ' + out.errors.map((e) => e.message || e).join('; '));
        } catch (e) {
            broken.push(rel + ': ' + e.message);
        }
    }
    assert.deepEqual(broken, []);
});

test('the court page links its standing rooms for every reader', () => {
    const line = lineWith(FILES.judiciary, '/rooms/institution/judiciary/');
    assert.match(line, /judiciary\.id/);
    assert.doesNotMatch(line, /v-if/, 'A role gates actions, never the link to a page that is open to read.');
});

test('the treasury page links the public finance page of the chosen place', () => {
    const line = lineWith(FILES.treasury, '/public-finance/');
    assert.match(line, /finance_scope\.place\.id/);
    assert.match(line, /v-if="finance_scope\.place"/);
    assert.doesNotMatch(line, /\bcan\b|auth/);
});

test('the legislature workspace shows the articles and standing rooms links', () => {
    const src = read(FILES.legNav);
    assert.match(src, /\['articles', 'c_personal\.pll_articles'\]/);
    assert.match(src, /\['standing_rooms', 'c_personal\.pll_standing_rooms'\]/);
    assert.match(template(FILES.legNav), /v-for="\[key, label\] in placeLinks"/);
});

test('the household page and the organization page link their contact list and their proceedings', () => {
    assert.match(template(FILES.household), /<GroupContactLink type="household" :id="h\.id" \/>/);
    assert.match(template(FILES.household), /\/household\/\$\{h\.id\}\/proceedings/);
    assert.match(template(FILES.org), /<GroupContactLink v-if="\$?page\.props\.auth\?\.user" type="organization" :id="organization\.id" \/>/);
    assert.match(template(FILES.org), /\/organizations\/\$\{organization\.id\}\/proceedings/);
    // The link opens the Contacts page on that list, and shows only when the list is one of the person's sources.
    const link = read(FILES.groupLink);
    assert.match(link, /\/workspace\/contacts\?source=/);
    assert.match(link, /\/group-contacts\/sources/);
    assert.match(read(FILES.contacts), /get\('source'\)/, 'The Contacts page opens on the list named in the address.');
});

test('the middle layer page links the closing page of a merged process', () => {
    assert.match(template(FILES.disinter), /\/jurisdictions\/disintermediation\/\$\{p\.id\}\/closing/);
});

test('the contact page hides the notes and follow-up forms of a group contact', () => {
    const tpl = template(FILES.contacts);
    const guard = tpl.indexOf('v-if="isGroupContact(open.contact)"');
    const open = tpl.indexOf('<template v-else>', guard);
    // The v-else block ends with the card: its last closing template tag sits just before the card's end.
    const cardEnd = tpl.indexOf('</section>', open);
    const close = tpl.lastIndexOf('</template>', cardEnd);
    assert.ok(guard > 0 && open > guard && close > open, 'The notes and follow-ups sit in the v-else of the group contact guard.');
    assert.equal(tpl.slice(close + '</template>'.length, cardEnd).trim(), '', 'The v-else block closes at the end of the card.');
    const inside = tpl.slice(open, close);
    for (const control of ['addFollowup', 'addNote', 'crm_followup_add', 'crm_note_add']) {
        assert.ok(inside.includes(control), `${control} is inside the guard`);
        assert.equal(tpl.split(control).length - 1, 1, `${control} appears once`);
    }
    assert.match(read(FILES.contacts), /const isGroupContact = c => Boolean\(c && \(c\.household_id \|\| c\.organization_id\)\)/);
});

test('a new contact made while a read-only group list is shown says where it went', () => {
    const src = read(FILES.contacts);
    assert.match(src, /const readOnlyGroup = \(\) => sources\.value\.find\(s => s\.key === source\.value && s\.type !== 'mine' && !s\.can_edit\)/);
    assert.match(src, /if \(readOnlyGroup\(\)\) placed\.value = t\('c_personal\.pll_added_to_own'/);
    const tpl = template(FILES.contacts);
    assert.match(tpl, /v-else-if="readOnlyGroup\(\)"[^>]*>\{\{ t\('c_personal\.pll_add_to_own'/);
    assert.match(tpl, /<p v-if="placed" role="status">/);
});

test('every text key of this lane is plain English in the catalogue', () => {
    const catalogue = JSON.parse(read(js('i18n', 'locales', 'en', 'c_personal.json')));
    const keys = ['pll_articles', 'pll_standing_rooms', 'pll_public_finance', 'pll_contact_list', 'pll_add_to_own', 'pll_added_to_own', 'pll_group_no_notes'];
    for (const key of keys) {
        assert.equal(typeof catalogue[key], 'string', key);
        assert.ok(catalogue[key].length > 0, key);
        assert.doesNotMatch(catalogue[key], /—/, `${key} has no long dash`);
    }
    const used = Object.values(FILES).map(read).join('\n');
    for (const key of keys) assert.ok(used.includes('c_personal.' + key), `${key} is used by a page`);
});
