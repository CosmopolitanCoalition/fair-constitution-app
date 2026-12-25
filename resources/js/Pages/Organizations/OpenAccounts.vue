<script setup>
/**
 * W-1120: the open accounts of an organization at /organizations/{id}/open-accounts. Everybody reads
 * what the organization received and paid, with the donation button beside it. No payer is named.
 * A person who manages the organization opens the accounts, writes a line by hand, takes one back and
 * reads the costs of the connected services on the same page.
 */
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ books: { type: Object, required: true } });
const { t, locale } = useI18n();
const books = ref(props.books);
watch(() => props.books, (b) => { books.value = b; });
const base = computed(() => `/organizations/${books.value.organization.id}/open-accounts`);
const shown = computed(() => books.value.costs !== null);

const day = (text) => new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(text + 'T00:00:00Z'));
const visit = (more) => router.get(base.value, { year: books.value.year, receipts: books.value.receipts.page, costs: books.value.costs.page, ...more }, { preserveState: true, preserveScroll: true });
const pickYear = (event) => router.get(base.value, { year: event.target.value }, { preserveState: true, preserveScroll: true });

const busy = ref(false), said = ref([]), failed = ref(false);
const settings = ref({ open: props.books.open, intro: props.books.intro, button_id: props.books.settings?.button_id || '' });
const blank = () => ({ kind: 'cost', title: '', amount: '', currency: books.value.sums[0]?.currency || 'USD', day: books.value.today, note: '' });
const line = ref(blank());

async function act(path, method, body, done) {
    busy.value = true; said.value = []; failed.value = false;
    try {
        const r = await csrfFetch(`${base.value}${path}?year=${books.value.year}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body === undefined ? undefined : JSON.stringify(body) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_orgspace.obk_failed'));
        if (j.books) books.value = j.books;
        said.value = j.said?.length ? j.said.map((s) => s.message) : [done];
        failed.value = Boolean(j.said?.some((s) => !s.ok));
        return true;
    } catch (e) { said.value = [e.message || t('c_orgspace.obk_failed')]; failed.value = true; return false; } finally { busy.value = false; }
}
const save = () => act('', 'PUT', { ...settings.value, button_id: settings.value.button_id || null }, t('c_orgspace.obk_saved'));
const add = async () => { if (await act('/lines', 'POST', line.value, t('c_orgspace.obk_added'))) line.value = blank(); };
const takeBack = (l) => act(`/lines/${l.id}`, 'DELETE', undefined, t('c_orgspace.obk_taken_back'));
const read = () => act('/read', 'POST', undefined, t('c_orgspace.obk_no_account'));
const lists = computed(() => [
    { key: 'receipts', title: t('c_orgspace.obk_receipts'), none: t('c_orgspace.obk_no_receipt'), list: books.value.receipts },
    { key: 'costs', title: t('c_orgspace.obk_costs'), none: t('c_orgspace.obk_no_cost'), list: books.value.costs },
]);
</script>

<template>
    <div class="frame-page">
        <OrganizationNav :organization="books.organization" current="books" :intro="t('c_orgspace.obk_intro')" />
        <div v-if="said.length" :role="failed ? 'alert' : 'status'"><p v-for="(s, i) in said" :key="i" :class="failed ? 'field-error' : 'muted'">{{ s }}</p></div>

        <EmptyState v-if="!books.open && !books.can_manage" icon="info" :title="t('c_orgspace.obk_closed_t')" :body="t('c_orgspace.obk_closed_b')" />
        <p v-if="!books.open && books.can_manage" class="obk-note">{{ t('c_orgspace.obk_only_you') }}</p>

        <template v-if="shown">
            <FrameCard :title="t('c_orgspace.obk_year_title', { year: String(books.year) })">
                <p v-if="books.intro" class="obk-intro">{{ books.intro }}</p>
                <Field v-if="books.years.length > 1" :label="t('c_orgspace.obk_year')"><template #control="{ id }">
                    <select :id="id" class="select" :value="books.year" @change="pickYear"><option v-for="y in books.years" :key="y" :value="y">{{ y }}</option></select>
                </template></Field>
                <p v-if="!books.sums.length" class="muted">{{ t('c_orgspace.obk_nothing') }}</p>
                <dl v-for="s in books.sums" :key="s.currency" class="obk-sums">
                    <div><dt>{{ t('c_orgspace.obk_received') }}</dt><dd>{{ s.received }}</dd></div>
                    <div><dt>{{ t('c_orgspace.obk_paid') }}</dt><dd>{{ s.paid }}</dd></div>
                    <div><dt>{{ s.short ? t('c_orgspace.obk_short') : t('c_orgspace.obk_left') }}</dt><dd><bdi>{{ s.left }}</bdi></dd></div>
                </dl>
                <p class="muted">{{ t('c_orgspace.obk_no_names') }}</p>
                <div v-if="books.donate" class="frame-card-foot"><Btn as="a" variant="primary" :href="books.donate.href">{{ books.donate.name || t('c_orgspace.obk_give') }}</Btn></div>
            </FrameCard>

            <FrameCard v-if="books.by_service.length" :title="t('c_orgspace.obk_for_what')">
                <ul class="frame-list"><li v-for="(b, i) in books.by_service" :key="i" class="frame-row obk-row"><span class="frame-row-main"><span class="frame-row-t">{{ b.title }}</span></span><span>{{ b.amount }}</span></li></ul>
            </FrameCard>

            <FrameCard v-for="l in lists" :key="l.key" :title="l.title">
                <p v-if="!l.list.lines.length" class="muted">{{ l.none }}</p>
                <ul v-else class="frame-list">
                    <li v-for="e in l.list.lines" :key="e.id" class="frame-row obk-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ e.title }}</span>
                            <span class="frame-row-s"><time :datetime="e.day">{{ day(e.day) }}</time> · {{ t(`c_orgspace.obk_source_${e.source}`) }}</span>
                            <span v-if="e.note" class="frame-row-s">{{ e.note }}</span>
                            <strong v-if="e.taken_back">{{ t('c_orgspace.obk_is_taken_back') }}</strong>
                        </span>
                        <span>{{ e.amount }}</span>
                        <Btn v-if="books.can_manage && e.source === 'hand' && !e.taken_back" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_orgspace.obk_take_back_of', { title: e.title, amount: e.amount })" @click="takeBack(e)">{{ t('c_orgspace.obk_take_back') }}</Btn>
                    </li>
                </ul>
                <nav v-if="l.list.page > 1 || l.list.more" class="obk-pages" :aria-label="l.title">
                    <Btn v-if="l.list.page > 1" variant="secondary" size="sm" @click="visit({ [l.key]: l.list.page - 1 })">{{ t('c_orgspace.obk_newer') }}</Btn>
                    <Btn v-if="l.list.more" variant="secondary" size="sm" @click="visit({ [l.key]: l.list.page + 1 })">{{ t('c_orgspace.obk_older') }}</Btn>
                </nav>
            </FrameCard>
        </template>

        <FrameCard v-if="shown && (books.log.length || books.can_manage)" :title="t('c_orgspace.obk_log')">
            <ul v-if="books.log.length" class="frame-list">
                <li v-for="a in books.log" :key="a.href" class="frame-row"><span class="frame-row-main">
                    <Link class="frame-row-t" :href="a.href">{{ a.title }}</Link>
                    <span class="frame-row-s"><time v-if="a.day" :datetime="a.day">{{ day(a.day) }}</time></span>
                    <span v-if="a.summary" class="frame-row-s">{{ a.summary }}</span>
                </span></li>
            </ul>
            <p v-else class="muted">{{ t('c_orgspace.obk_log_none') }}</p>
            <div v-if="books.can_manage" class="frame-card-foot"><Btn :as="Link" variant="secondary" href="/settings/articles">{{ t('c_orgspace.obk_log_write') }}</Btn></div>
        </FrameCard>

        <template v-if="books.settings">
            <FlowStart surface="organizations.open-accounts" flow="open-accounts" variant="secondary" :label="t('c_flow_keys.ob_launch')" />
            <FrameCard :title="t('c_orgspace.obk_add_title')">
                <form class="obk-form" @submit.prevent="add">
                    <Field :label="t('c_orgspace.obk_kind')"><template #control="{ id }"><select :id="id" v-model="line.kind" class="select">
                        <option value="cost">{{ t('c_orgspace.obk_kind_cost') }}</option><option value="receipt">{{ t('c_orgspace.obk_kind_receipt') }}</option>
                    </select></template></Field>
                    <Field :label="t('c_orgspace.obk_what')" :hint="t('c_orgspace.obk_what_hint')"><template #control="{ id }"><input :id="id" v-model="line.title" class="field-input" required maxlength="120" autocomplete="off"></template></Field>
                    <Field :label="t('c_orgspace.obk_amount')"><template #control="{ id }"><input :id="id" v-model="line.amount" class="field-input" required inputmode="decimal" maxlength="10" autocomplete="off"></template></Field>
                    <Field :label="t('c_orgspace.mem_price_currency')"><template #control="{ id }"><select :id="id" v-model="line.currency" class="select"><option v-for="c in books.settings.currencies" :key="c" :value="c">{{ c }}</option></select></template></Field>
                    <Field :label="t('c_orgspace.obk_day')"><template #control="{ id }"><input :id="id" v-model="line.day" class="field-input" type="date" required :max="books.today"></template></Field>
                    <Field :label="t('c_orgspace.obk_note')"><template #control="{ id }"><input :id="id" v-model="line.note" class="field-input" maxlength="300" autocomplete="off"></template></Field>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_orgspace.obk_add') }}</Btn>
                </form>
            </FrameCard>

            <FrameCard :title="t('c_orgspace.obk_read_title')">
                <p>{{ t('c_orgspace.obk_read_body') }}</p>
                <ul v-if="books.settings.accounts.length" class="frame-list">
                    <li v-for="a in books.settings.accounts" :key="a.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ a.name }}</span>
                        <span class="frame-row-s">{{ a.service }} · {{ a.read_at ? t('c_orgspace.obk_read_at', { day: day(a.read_at.slice(0, 10)) }) : t('c_orgspace.obk_not_read') }}</span>
                        <span v-if="a.ok === false" class="field-error">{{ t('c_orgspace.obk_read_failed') }}</span></span></li>
                </ul>
                <div class="frame-card-foot">
                    <Btn v-if="books.settings.accounts.length" variant="primary" :disabled="busy" @click="read">{{ t('c_orgspace.obk_read_now') }}</Btn>
                    <Btn v-for="c in books.settings.connect" :key="c.href" :as="Link" variant="secondary" :href="c.href">{{ t('c_orgspace.obk_connect', { name: c.name }) }}</Btn>
                </div>
            </FrameCard>

            <FrameCard :title="t('c_orgspace.obk_settings')">
                <form class="obk-form" @submit.prevent="save">
                    <CheckboxField v-model="settings.open">{{ t('c_orgspace.obk_open') }}</CheckboxField>
                    <p class="muted">{{ t('c_orgspace.obk_open_hint') }}</p>
                    <Field :label="t('c_orgspace.obk_words')"><template #control="{ id }"><textarea :id="id" v-model="settings.intro" class="field-input" rows="3" maxlength="500" /></template></Field>
                    <Field v-if="books.settings.buttons.length" :label="t('c_orgspace.obk_button')"><template #control="{ id }"><select :id="id" v-model="settings.button_id" class="select">
                        <option value="">{{ t('c_orgspace.obk_button_none') }}</option><option v-for="b in books.settings.buttons" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select></template></Field>
                    <p v-else><Link :href="`/connections/payments?owner_type=organization&owner_id=${books.organization.id}`">{{ t('c_orgspace.obk_make_button') }}</Link></p>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_orgspace.obk_save') }}</Btn>
                </form>
            </FrameCard>
        </template>
    </div>
</template>

<style scoped>
.obk-sums { display: flex; flex-wrap: wrap; gap: var(--space-3) var(--space-6, 2rem); margin: 0 0 var(--space-3); }
.obk-sums > div { min-inline-size: 7rem; }
.obk-sums dt { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.obk-sums dd { margin: 0; font-size: var(--text-xl); font-weight: 700; overflow-wrap: anywhere; }
.obk-intro { white-space: pre-line; }
.obk-row { flex-wrap: wrap; }
.obk-note { padding: var(--space-3); border-inline-start: 4px solid var(--gov-gold); background: var(--gov-surface-2, var(--gov-surface)); }
.obk-form { display: grid; gap: var(--space-3); justify-items: start; max-inline-size: 34rem; }
.obk-form > :deep(.field) { inline-size: 100%; }
.obk-pages { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-3); }
</style>
