<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useSpoken } from '@/lib/spokenAct';
import { useI18n } from 'vue-i18n';
import { assistantItem } from '@/composables/useAssistant.js';
import { usePage } from '@inertiajs/vue3';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { isoDate, parseTs, wapi, weekStart } from '@/lib/workspaceApi';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import Btn from '@/Components/Ui/Btn.vue';
// Lane many-accounts (W-0606): the name the person gave the account an item was copied from.
import { useAccountNames } from '@/composables/useAccountNames.js';
import Field from '@/Components/Ui/Field.vue';
import { useOrgOwners } from '@/lib/orgAssetOwners.js'; // lane org-assets (W-0603): names the organization that owns a row
import LinkedShares from '@/Components/Sharing/LinkedShares.vue'; // lane linked-shares (W-0617): calendars and events shared from linked nodes

const { t, locale } = useI18n();
const { accountName } = useAccountNames(); // lane many-accounts
// The signed-in person. The "Who can see this" control shows on their own items only.
const me = usePage().props.auth?.user?.id;
const orgOwner = useOrgOwners();
// The organization that owns the calendar an event is on, when one does.
const eventOrg = e => calendars.value.find(c => c.id === e.calendar_id)?.organization_id || null;
const busy = ref(false), error = ref(''), notice = ref('');
const view = ref('week');
const anchor = ref(new Date());
const monday = computed(() => weekStart(anchor.value));
const events = ref([]);
const rules = ref([]);
const form = ref({ title: '', date: isoDate(new Date()), start: '09:00', end: '10:00', location: '', calendar_id: '' });
const calendars = ref([]);
const rule = ref({ weekday: 1, starts_at: '09:00', ends_at: '17:00' });
const addDays = (d, n) => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); x.setDate(x.getDate() + n); return x; };
const range = computed(() => {
    const a = anchor.value;
    if (view.value === 'day') { const s0 = addDays(a, 0); return { from: s0, count: 1 }; }
    if (view.value === 'month') { const first = new Date(a.getFullYear(), a.getMonth(), 1); const from = weekStart(first); const last = new Date(a.getFullYear(), a.getMonth() + 1, 0); return { from, count: Math.ceil((((last - from) / 86400000) + 1) / 7) * 7 }; }
    return { from: monday.value, count: 7 };
});
const days = computed(() => Array.from({ length: range.value.count }, (_, i) => addDays(range.value.from, i)));
const inMonth = d => d.getMonth() === anchor.value.getMonth();
const title = computed(() => view.value === 'day'
    ? anchor.value.toLocaleDateString(locale.value, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
    : view.value === 'month'
        ? anchor.value.toLocaleDateString(locale.value, { month: 'long', year: 'numeric' })
        : t('c_personal.cal_week', { date: dayLabel(days.value[0]) }));
const dayEvents = d => events.value.filter(e => e.status !== 'cancelled' && isoDate(parseTs(e.starts_at)) === isoDate(d));
const when = e => parseTs(e.starts_at).toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' });
const dayName = d => d.toLocaleDateString(locale.value, { weekday: 'long' });
const dayLabel = d => d.toLocaleDateString(locale.value, { month: 'short', day: 'numeric' });
const weekdayName = n => new Date(2024, 0, 7 + Number(n)).toLocaleDateString(locale.value, { weekday: 'long' });

async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
// Two reads can be on the way at once (a change of the shown days and a background read). The newest one wins.
let asked = 0;
async function loadEvents() {
    const n = ++asked;
    const from = range.value.from, end = addDays(from, range.value.count);
    const list = (await wapi(`/events?from=${from.toISOString()}&to=${end.toISOString()}&limit=500`)).data;
    if (n === asked) events.value = list;
}
async function load() {
    await loadEvents();
    rules.value = (await wapi('/availability')).data;
    calendars.value = (await wapi('/calendars')).data;
}
onMounted(() => run(load));
// Another screen of the same person changed an event. Read the shown days again in the background.
// The form and the buttons are not touched, so what the person is typing stays.
let stale = false;
async function refresh() {
    if (busy.value) { stale = true; return; }
    stale = false;
    try { await loadEvents(); } catch { /* the next change reads again */ }
}
watch(busy, on => { if (!on && stale) refresh(); });
useChangeFeed(['event'], refresh);
const shift = n => {
    const a = anchor.value;
    anchor.value = view.value === 'day' ? addDays(a, n) : view.value === 'month' ? new Date(a.getFullYear(), a.getMonth() + n, 1) : addDays(a, n * 7);
    run(load);
};
const today = () => { anchor.value = new Date(); run(load); };
const setView = v => { view.value = v; run(load); };
useSpoken('calendar', arg => {
    const [what, unit] = arg.split(':');
    if (what === 'view') setView(unit);
    else if (what === 'today') { view.value = 'day'; today(); }
    else { view.value = unit; shift(what === 'next' ? 1 : -1); }
});
const add = () => run(async () => {
    const f = form.value;
    const start = new Date(`${f.date}T${f.start}`), end = new Date(`${f.date}T${f.end}`);
    await wapi('/events', 'POST', { title: f.title, location: f.location || null, starts_at: start.toISOString(), ends_at: end.toISOString(), calendar_id: f.calendar_id || null });
    form.value = { ...f, title: '', location: '' };
    notice.value = t('c_personal.ws_saved');
    await load();
});
const cancel = id => run(async () => { await wapi(`/events/${id}/cancel`, 'POST'); await load(); });
const saveRules = next => run(async () => { rules.value = (await wapi('/availability', 'PUT', { rules: next.map(r => ({ weekday: r.weekday, starts_at: r.starts_at.slice(0, 5), ends_at: r.ends_at.slice(0, 5) })) })).data; });
const addRule = () => saveRules([...rules.value, { ...rule.value, weekday: Number(rule.value.weekday) }]);
const dropRule = id => saveRules(rules.value.filter(r => r.id !== id));
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.cal_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="week-title">
            <h2 id="week-title">{{ title }}</h2>
            <div class="app-setting-actions">
                <Btn variant="secondary" :disabled="busy" @click="shift(-1)">{{ t('c_personal.ws_prev') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="today">{{ t('c_personal.ws_today') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="shift(1)">{{ t('c_personal.ws_next') }}</Btn>
                <Btn v-for="v in ['day', 'week', 'month']" :key="v" :variant="view === v ? 'primary' : 'secondary'" :pressed="view === v" :disabled="busy" @click="setView(v)">{{ t(`c_personal.cal_v_${v}`) }}</Btn>
            </div>
            <div class="ws-week" :class="`ws-${view}`">
                <div v-for="d in days" :key="isoDate(d)" class="ws-day" :class="{ off: view === 'month' && !inMonth(d) }">
                    <h3>{{ dayName(d) }} <small>{{ dayLabel(d) }}</small></h3>
                    <p v-if="!dayEvents(d).length" class="muted">{{ t('c_personal.cal_free') }}</p>
                    <ul>
                        <li v-for="e in dayEvents(d)" :key="e.id" :data-assistant-item="assistantItem('event', e.id)">
                            <strong>{{ when(e) }}</strong> {{ e.title }}
                            <span v-if="e.location" class="muted"> · {{ e.location }}</span>
                            <span v-if="e.external_source && e.user_id === me" class="muted"> · {{ t('c_personal.mac_from', { account: accountName(e.external_source) }) }}</span>
                            <span v-if="eventOrg(e)" class="settings-pill">{{ t('c_personal.oas_owned_by', { name: orgOwner.name(eventOrg(e)) || t('c_personal.oas_an_org') }) }}</span>
                            <Btn v-if="!eventOrg(e)" variant="secondary" :disabled="busy" @click="cancel(e.id)">{{ t('c_personal.cal_cancel') }}</Btn>
                            <WhoCanSee v-if="e.user_id === me" kind="event" :id="e.id" />
                        </li>
                    </ul>
                </div>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="add-title">
            <h2 id="add-title">{{ t('c_personal.cal_add') }}</h2>
            <form @submit.prevent="add">
                <Field :label="t('c_personal.cal_title')"><template #control="{ id }"><input :id="id" v-model="form.title" required maxlength="200" class="field-input"></template></Field>
                <Field :label="t('c_personal.cal_date')"><template #control="{ id }"><input :id="id" v-model="form.date" type="date" required class="field-input"></template></Field>
                <Field :label="t('c_personal.cal_start')"><template #control="{ id }"><input :id="id" v-model="form.start" type="time" required class="field-input"></template></Field>
                <Field :label="t('c_personal.cal_end')"><template #control="{ id }"><input :id="id" v-model="form.end" type="time" required class="field-input"></template></Field>
                <Field :label="t('c_personal.cal_location')"><template #control="{ id }"><input :id="id" v-model="form.location" maxlength="200" class="field-input"></template></Field>
                <Field v-if="calendars.some(c => c.household_id)" :label="t('c_personal.cal_which')"><template #control="{ id }">
                    <select :id="id" v-model="form.calendar_id" class="select">
                        <option value="">{{ t('c_personal.cal_mine') }}</option>
                        <option v-for="c in calendars.filter(c => c.household_id)" :key="c.id" :value="c.id">{{ c.name }} · {{ t('c_personal.hh_shared') }}</option>
                    </select>
                </template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.cal_book') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="avail-title">
            <h2 id="avail-title">{{ t('c_personal.cal_avail') }}</h2>
            <p>{{ t('c_personal.cal_avail_body') }}</p>
            <p v-if="!rules.length" class="muted">{{ t('c_personal.cal_avail_none') }}</p>
            <ul>
                <li v-for="r in rules" :key="r.id">
                    {{ weekdayName(r.weekday) }} {{ r.starts_at.slice(0, 5) }}–{{ r.ends_at.slice(0, 5) }}
                    <Btn variant="secondary" :disabled="busy" @click="dropRule(r.id)">{{ t('c_personal.ws_remove') }}</Btn>
                </li>
            </ul>
            <form @submit.prevent="addRule">
                <Field :label="t('c_personal.cal_day')"><template #control="{ id }">
                    <select :id="id" v-model="rule.weekday" class="select"><option v-for="n in 7" :key="n" :value="n % 7">{{ weekdayName(n % 7) }}</option></select>
                </template></Field>
                <Field :label="t('c_personal.cal_start')"><template #control="{ id }"><input :id="id" v-model="rule.starts_at" type="time" required class="field-input"></template></Field>
                <Field :label="t('c_personal.cal_end')"><template #control="{ id }"><input :id="id" v-model="rule.ends_at" type="time" required class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.cal_avail_add') }}</Btn>
            </form>
        </section>

        <!-- lane linked-shares (W-0617): calendars and events shared from linked nodes, marked and read-only -->
        <LinkedShares :kinds="['calendar', 'event']" />

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.ws-week { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 0.75rem; }
.ws-day { border: 1px solid var(--line, currentColor); border-radius: 0.5rem; padding: 0.5rem 0.75rem; min-width: 0; }
.ws-month { grid-template-columns: repeat(7, minmax(0, 1fr)); }
.ws-day.off { opacity: 0.5; }
/* On a phone the month is one day per row, so no day is too narrow to read. */
[data-device='phone'] .ws-month { grid-template-columns: minmax(0, 1fr); }
.ws-day ul { list-style: none; padding: 0; margin: 0; }
.ws-day li { margin-block: 0.4rem; overflow-wrap: anywhere; }
</style>
