<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useSpoken } from '@/lib/spokenAct';
import { useI18n } from 'vue-i18n';
import { assistantItem } from '@/composables/useAssistant.js';
import { usePage } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { isoDate, parseTs, wapi, weekStart } from '@/lib/workspaceApi';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
// Lane many-accounts (W-0606): the name the person gave the account an item was copied from.
import { useAccountNames } from '@/composables/useAccountNames.js';
import Field from '@/Components/Ui/Field.vue';
import { useOrgOwners } from '@/lib/orgAssetOwners.js'; // lane org-assets (W-0603): names the organization that owns a row
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF5-C: the calendar-event guide while no event shows
import LinkedShares from '@/Components/Sharing/LinkedShares.vue'; // lane linked-shares (W-0617): calendars and events shared from linked nodes
// Lane F29-W3: change and move an event with buttons and fields (touch, keys, TV remote); "Say it" in a car.
import CarSayIt from '@/Components/Ui/CarSayIt.vue';
import { useDeviceMode } from '@/lib/deviceMode';
import { EVENT_MOVES, eventDraft, eventPatch, shiftDraft } from '@/lib/rowEdit.js';

const { t, locale } = useI18n();
const { accountName } = useAccountNames(); // lane many-accounts
// The signed-in person. The "Who can see this" control shows on their own items only.
const me = usePage().props.auth?.user?.id;
const orgOwner = useOrgOwners();
// The organization that owns the calendar an event is on, when one does.
const eventOrg = e => calendars.value.find(c => c.id === e.calendar_id)?.organization_id || null;
const busy = ref(false), error = ref(''), notice = ref('');
const { mode } = useDeviceMode();
// A car shows one day: few rows, read at a glance.
const view = ref(mode.value === 'car' ? 'day' : 'week');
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
const isToday = d => isoDate(d) === isoDate(new Date());
// Lane R1: a household calendar marks its events with the household's mark and word.
const eventHousehold = e => calendars.value.find(c => c.id === e.calendar_id && c.household_id) || null;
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

/* Lane F29-W3: change or move one event in its own row. The fields and four move buttons (a day or an
   hour earlier or later) change the draft; Save sends it with PATCH /events/{id}, the change the API
   has always had. Escape, and Back on a TV remote, close the row without a change. */
const editing = ref(null), draft = ref(null);
const focusSoon = sel => nextTick(() => document.querySelector(sel)?.focus());
function openEdit(e) {
    editing.value = e.id;
    draft.value = eventDraft(e);
    notice.value = '';
    focusSoon(`[data-edit="${e.id}"] input`);
}
function closeEdit() {
    const id = editing.value;
    editing.value = null;
    draft.value = null;
    if (id) focusSoon(`[data-edit-open="${id}"]`);
}
function nudge(minutes) {
    draft.value = shiftDraft(draft.value, minutes);
    notice.value = t('c_me.cal_moved', { date: dayLabel(new Date(`${draft.value.date}T12:00`)), time: draft.value.start });
}
const saveEdit = () => run(async () => {
    const id = editing.value;
    await wapi(`/events/${id}`, 'PATCH', eventPatch(draft.value));
    editing.value = null;
    draft.value = null;
    notice.value = t('c_me.cal_changed');
    await load();
    focusSoon(`[data-edit-open="${id}"]`);
});
const saveRules = next => run(async () => { rules.value = (await wapi('/availability', 'PUT', { rules: next.map(r => ({ weekday: r.weekday, starts_at: r.starts_at.slice(0, 5), ends_at: r.ends_at.slice(0, 5) })) })).data; });
const addRule = () => saveRules([...rules.value, { ...rule.value, weekday: Number(rule.value.weekday) }]);
const dropRule = id => saveRules(rules.value.filter(r => r.id !== id));
</script>

<template>
    <MePage page="workspace-calendar">
        <template #intro>{{ t('c_personal.cal_intro') }}</template>
        <template #actions>
            <a href="#add-title" class="btn btn--primary btn--sm car-hide"><Icon name="plus" size="sm" />{{ t('c_personal.cal_add') }}</a>
        </template>
        <template #tabs>
            <div class="me-seg" role="group" :aria-label="t('c_me.cal_move')">
                <Btn variant="secondary" size="sm" :disabled="busy" @click="shift(-1)"><Icon name="chevron-left" size="sm" />{{ t('c_personal.ws_prev') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="busy" @click="today">{{ t('c_personal.ws_today') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="busy" @click="shift(1)">{{ t('c_personal.ws_next') }}<Icon name="chevron-right" size="sm" /></Btn>
            </div>
            <div class="me-seg car-hide" role="group" :aria-label="t('c_me.cal_view')">
                <Btn v-for="v in ['day', 'week', 'month']" :key="v" size="sm" :variant="view === v ? 'primary' : 'secondary'" :pressed="view === v" :disabled="busy" @click="setView(v)"><Icon v-if="view === v" name="check" size="sm" />{{ t(`c_personal.cal_v_${v}`) }}</Btn>
            </div>
        </template>

        <CarSayIt :example="t('c_me.car_ex_calendar')" />

        <section class="frame-card" aria-labelledby="week-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="week-title">{{ title }}</h2></div>
            <div class="ws-week" :class="`ws-${view}`">
                <section v-for="d in days" :key="isoDate(d)" class="ws-day" :class="{ off: view === 'month' && !inMonth(d), 'is-today': isToday(d) }" :aria-label="dayName(d) + ' ' + dayLabel(d)">
                    <h3>{{ dayName(d) }} <small>{{ dayLabel(d) }}</small><span v-if="isToday(d)" class="frame-chip frame-chip--info"><Icon name="info" size="sm" />{{ t('c_personal.ws_today') }}</span></h3>
                    <p v-if="!dayEvents(d).length" class="muted">{{ t('c_personal.cal_free') }}</p>
                    <ul v-else class="frame-list">
                        <li v-for="e in dayEvents(d)" :key="e.id" class="frame-row ws-event" :data-assistant-item="assistantItem('event', e.id)">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ when(e) }} · {{ e.title }}</span>
                                <span v-if="e.location || (e.external_source && e.user_id === me)" class="frame-row-s">
                                    <template v-if="e.location">{{ e.location }}</template><template v-if="e.location && e.external_source && e.user_id === me"> · </template><template v-if="e.external_source && e.user_id === me">{{ t('c_personal.mac_from', { account: accountName(e.external_source) }) }}</template>
                                </span>
                            </span>
                            <span class="frame-row-end">
                                <span v-if="eventOrg(e)" class="frame-owner"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span>{{ t('c_personal.oas_owned_by', { name: orgOwner.name(eventOrg(e)) || t('c_personal.oas_an_org') }) }}</span>
                                <span v-else-if="eventHousehold(e)" class="frame-owner"><span class="frame-mk sp-household" aria-hidden="true"><Icon name="home" size="sm" /></span>{{ eventHousehold(e).name }} · {{ t('c_personal.hh_shared') }}</span>
                                <WhoCanSee v-if="e.user_id === me" class="car-hide" kind="event" :id="e.id" />
                                <Btn v-if="!eventOrg(e)" variant="secondary" size="sm" class="car-hide" :data-edit-open="e.id" :aria-expanded="editing === e.id ? 'true' : 'false'"
                                    :aria-label="t('c_me.cal_edit_of', { title: e.title })" :disabled="busy" @click="editing === e.id ? closeEdit() : openEdit(e)"><Icon name="pencil" size="sm" />{{ t('c_me.row_edit') }}</Btn>
                                <Btn v-if="!eventOrg(e)" variant="ghost" size="sm" class="car-hide" :aria-label="t('c_me.cal_cancel_of', { title: e.title })" :disabled="busy" @click="cancel(e.id)">{{ t('c_personal.cal_cancel') }}</Btn>
                            </span>
                            <!-- The row editor. data-tv-layer keeps the arrows of a remote inside it; Back closes it. -->
                            <form v-if="editing === e.id && draft" class="row-edit me-form car-hide" :data-edit="e.id" data-tv-layer
                                :aria-label="t('c_me.cal_edit_of', { title: e.title })" @submit.prevent="saveEdit" @keydown.esc.stop.prevent="closeEdit">
                                <Field :label="t('c_personal.cal_title')"><template #control="{ id }"><input :id="id" v-model="draft.title" required maxlength="200" class="field-input"></template></Field>
                                <Field :label="t('c_personal.cal_date')"><template #control="{ id }"><input :id="id" v-model="draft.date" type="date" required class="field-input"></template></Field>
                                <div class="me-form-pair">
                                    <Field :label="t('c_personal.cal_start')"><template #control="{ id }"><input :id="id" v-model="draft.start" type="time" required class="field-input"></template></Field>
                                    <Field :label="t('c_personal.cal_end')"><template #control="{ id }"><input :id="id" v-model="draft.end" type="time" required class="field-input"></template></Field>
                                </div>
                                <div class="row-moves" role="group" :aria-label="t('c_me.cal_move_event')">
                                    <Btn v-for="[key, minutes] in EVENT_MOVES" :key="key" variant="secondary" size="sm" :disabled="busy" @click="nudge(minutes)">{{ t('c_me.cal_' + key) }}</Btn>
                                </div>
                                <Field :label="t('c_personal.cal_location')"><template #control="{ id }"><input :id="id" v-model="draft.location" maxlength="200" class="field-input"></template></Field>
                                <div class="row-moves">
                                    <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_me.row_save') }}</Btn>
                                    <Btn variant="ghost" :disabled="busy" @click="closeEdit">{{ t('c_me.row_close') }}</Btn>
                                </div>
                            </form>
                        </li>
                    </ul>
                </section>
            </div>
            <FlowLaunchCards v-if="!events.length" surface="me.calendar.empty" />
        </section>

        <div class="frame-grid car-hide">
            <section class="frame-card" aria-labelledby="add-title">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="add-title" tabindex="-1">{{ t('c_personal.cal_add') }}</h2></div>
                <form class="me-form" @submit.prevent="add">
                    <Field :label="t('c_personal.cal_title')"><template #control="{ id }"><input :id="id" v-model="form.title" required maxlength="200" class="field-input"></template></Field>
                    <Field :label="t('c_personal.cal_date')"><template #control="{ id }"><input :id="id" v-model="form.date" type="date" required class="field-input"></template></Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.cal_start')"><template #control="{ id }"><input :id="id" v-model="form.start" type="time" required class="field-input"></template></Field>
                        <Field :label="t('c_personal.cal_end')"><template #control="{ id }"><input :id="id" v-model="form.end" type="time" required class="field-input"></template></Field>
                    </div>
                    <Field :label="t('c_personal.cal_location')"><template #control="{ id }"><input :id="id" v-model="form.location" maxlength="200" class="field-input"></template></Field>
                    <Field v-if="calendars.some(c => c.household_id)" :label="t('c_personal.cal_which')"><template #control="{ id }">
                        <select :id="id" v-model="form.calendar_id" class="select">
                            <option value="">{{ t('c_personal.cal_mine') }}</option>
                            <option v-for="c in calendars.filter(c => c.household_id)" :key="c.id" :value="c.id">{{ c.name }} · {{ t('c_personal.hh_shared') }}</option>
                        </select>
                    </template></Field>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.cal_book') }}</Btn></div>
                </form>
            </section>

            <section class="frame-card" aria-labelledby="avail-title">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="avail-title">{{ t('c_personal.cal_avail') }}</h2></div>
                <p class="muted">{{ t('c_personal.cal_avail_body') }}</p>
                <EmptyState v-if="!rules.length" icon="clock" :title="t('c_personal.cal_avail_none')" :body="t('c_me.cal_avail_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="r in rules" :key="r.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ weekdayName(r.weekday) }}</span><span class="frame-row-s">{{ r.starts_at.slice(0, 5) }}-{{ r.ends_at.slice(0, 5) }}</span></span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="dropRule(r.id)">{{ t('c_personal.ws_remove') }}</Btn></span>
                    </li>
                </ul>
                <form class="me-form" @submit.prevent="addRule">
                    <Field :label="t('c_personal.cal_day')"><template #control="{ id }">
                        <select :id="id" v-model="rule.weekday" class="select"><option v-for="n in 7" :key="n" :value="n % 7">{{ weekdayName(n % 7) }}</option></select>
                    </template></Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.cal_start')"><template #control="{ id }"><input :id="id" v-model="rule.starts_at" type="time" required class="field-input"></template></Field>
                        <Field :label="t('c_personal.cal_end')"><template #control="{ id }"><input :id="id" v-model="rule.ends_at" type="time" required class="field-input"></template></Field>
                    </div>
                    <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.cal_avail_add') }}</Btn></div>
                </form>
            </section>
        </div>

        <!-- lane linked-shares (W-0617): calendars and events shared from linked nodes, marked and read-only -->
        <LinkedShares class="car-hide" :kinds="['calendar', 'event']" />

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.ws-week { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr)); gap: var(--space-3); }
.ws-day { border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-2) var(--space-3); min-inline-size: 0; background: var(--gov-surface-2, var(--gov-surface)); }
.ws-day.is-today { border-color: var(--gov-gold); box-shadow: inset 0 0 0 1px var(--gov-gold); }
.ws-day h3 { margin: 0 0 var(--space-2); font-size: var(--text-base); display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ws-day h3 small { color: var(--gov-fg-muted); font-weight: 400; }
.ws-day .muted { margin: 0; font-size: var(--text-sm); }
.ws-month { grid-template-columns: repeat(7, minmax(0, 1fr)); gap: var(--space-2); }
.ws-month .ws-day { padding: var(--space-2); }
.ws-month .ws-event { flex-wrap: wrap; }
.ws-day.off { opacity: 0.6; }
/* A day card holds its rows one under the other: the action goes under the title on a narrow day. */
.ws-event { flex-wrap: wrap; }
.ws-event .frame-row-end { flex-basis: 100%; justify-content: flex-start; flex-wrap: wrap; }
.ws-event .row-edit { flex-basis: 100%; }
/* On a phone, a small touch screen and a TV the month is a list of days, so no day is too narrow to read. */
@media (max-width: 64rem) { .ws-month { grid-template-columns: minmax(0, 1fr); } }
:is([data-screen="touch"], [data-screen="tv"]) .ws-month { grid-template-columns: repeat(auto-fill, minmax(min(100%, 14rem), 1fr)); }
</style>
