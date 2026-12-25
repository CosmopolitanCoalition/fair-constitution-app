<script setup>
/**
 * Wave W (W-1095 to W-1101): what one person does with their membership of one organization, on
 * the page "My organizations".
 *
 * A member: opens the membership card and prints it, holds seats for other people (gives a seat
 * to an email address, takes it back), and leaves with a reason in their own words.
 * An officer: makes a level and moves a member to another one, locks a level, writes its cost text, picks its badge, reads the report of the
 * months, and reads the reasons of the members who left.
 *
 * Each part loads when the person opens it.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import LevelDues from '@/Components/Organizations/LevelDues.vue'; // W-1104
import LevelMembers from '@/Components/Organizations/LevelMembers.vue'; // W-1104
import LevelPrices from '@/Components/Organizations/LevelPrices.vue'; // W-1104
import MemberInviteLink from '@/Components/Organizations/MemberInviteLink.vue'; // W-1105
import DataTable from '@/Components/Ui/DataTable.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organization: { type: Object, required: true } });
const emit = defineEmits(['left']);
const { t } = useI18n();
const BADGES = ['award', 'shield', 'flag', 'key', 'sparkles', 'globe', 'book-open', 'scale'];
const base = `/organizations/${props.organization.id}`;
const message = ref('');
const failed = ref(false);
// W-1104, W-1105: these parts load when the person opens them the first time.
const opened = ref({ dues: false, prices: false, link: false, members: false });
const open = (e, part) => { if (e.target.open) opened.value[part] = true; };

async function call(url, method = 'GET', body = undefined) {
    message.value = ''; failed.value = false;
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
            body: body !== undefined ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { failed.value = true; message.value = j.message || t('c_orgspace.mem_failed'); return null; }
        return j;
    } catch { failed.value = true; message.value = t('c_orgspace.mem_failed'); return null; }
}

// W-1096: the card.
const card = ref(null);
const noCard = ref(false);
async function openCard(e) {
    if (!e.target.open || card.value) return;
    const j = await call(`${base}/card`);
    card.value = j ? j.card : null;
    noCard.value = !j;
    if (!j) { message.value = ''; failed.value = false; }
}
function printCard() { window.print(); }

// W-1095: the seats.
const group = ref(null);
const seatsLoaded = ref(false);
const seatCount = ref(1);
const seatMail = ref('');
async function openSeats(e) {
    if (!e.target.open || seatsLoaded.value) return;
    const j = await call(`${base}/seats`);
    if (j) { group.value = j.group; seatCount.value = j.group ? j.group.seats : 1; seatsLoaded.value = true; }
}
async function saveSeats() {
    const j = await call(`${base}/seats`, 'POST', { seats: Number(seatCount.value) });
    if (j) { group.value = j.group; message.value = t('c_orgspace.mem_seats_saved'); }
}
async function giveSeat() {
    const j = await call(`${base}/seats/give`, 'POST', { email: seatMail.value });
    if (j) { group.value = j.group; seatMail.value = ''; message.value = t('c_orgspace.mem_seat_given'); }
}
async function takeSeat(seat) {
    const j = await call(`${base}/seats/${seat.id}`, 'DELETE');
    if (j) { group.value = j.group; message.value = t('c_orgspace.mem_seat_taken'); }
}

// W-1101: leave with a reason.
const note = ref('');
async function leave() {
    const j = await call(`${base}/leave`, 'POST', { note: note.value || null });
    if (j) { message.value = t('c_orgspace.mem_left'); emit('left', props.organization.id); }
}

// W-1097 to W-1099: the levels, for an officer.
const levels = ref(null);
async function openLevels(e) {
    if (e.target.open && !levels.value) await readLevels();
}
async function readLevels() {
    const j = await call(`${base}/join-levels`);
    if (j) levels.value = j.levels.map((l) => ({ ...l, cost_text: l.cost_text || '', badge: l.badge || '' }));
}
// A level was made: each part that shows the levels and was opened before is read again.
const round = ref(0);
function levelsChanged() { round.value += 1; if (levels.value) readLevels(); }
async function saveLevel(l) {
    const j = await call(`${base}/levels/${l.id}`, 'PUT', { locked: Boolean(l.locked), cost_text: l.cost_text || null, badge: l.badge || null });
    if (j) message.value = t('c_orgspace.mem_level_saved', { name: l.name });
}

// W-1100: the report.
const report = ref(null);
async function openReport(e) {
    if (!e.target.open || report.value) return;
    report.value = await call(`${base}/member-report`);
}
function levelName(key) {
    return key === 'none' ? t('c_orgspace.mem_no_level') : (report.value.levels[key] || key);
}
// The shared table: one row for the whole month, then one row for each level of that month.
const reportColumns = computed(() => [
    { key: 'month', label: t('c_orgspace.mem_report_month'), mono: true },
    { key: 'level', label: t('c_orgspace.mem_report_level') },
    { key: 'joined', label: t('c_orgspace.mem_report_joined'), align: 'end' },
    { key: 'left', label: t('c_orgspace.mem_report_left'), align: 'end' },
    { key: 'present', label: t('c_orgspace.mem_report_present'), align: 'end' },
]);
const reportRows = computed(() => (report.value?.months || []).flatMap((m) => [
    { key: m.month, month: m.month, level: t('c_orgspace.mem_report_all'), joined: m.joined, left: m.left, present: m.present },
    ...(m.levels || []).map((l) => ({ key: m.month + ':' + l.level, month: m.month, level: levelName(l.level), joined: l.joined, left: l.left, present: l.present })),
]));

// W-1101: the reasons, for an officer.
const notes = ref(null);
async function openNotes(e) {
    if (!e.target.open || notes.value) return;
    const j = await call(`${base}/leave-notes`);
    if (j) notes.value = j.notes;
}
</script>

<template>
    <div class="mem-tools" data-section="membership-tools">
        <p v-if="message" :role="failed ? 'alert' : 'status'" :class="failed ? 'field-error' : 'muted'">{{ message }}</p>

        <details @toggle="openCard">
            <summary>{{ t('c_orgspace.mem_card') }}</summary>
            <p v-if="noCard" class="muted">{{ t('c_orgspace.mem_card_none') }}</p>
            <div v-if="card" class="mem-card">
                <p class="mem-card-org">{{ card.organization }}</p>
                <p class="mem-card-name">{{ card.name }}</p>
                <p v-if="card.level"><Icon v-if="card.badge" :name="card.badge" size="sm" /> {{ t('c_orgspace.mem_card_level', { level: card.level }) }}</p>
                <p v-if="card.since">{{ t('c_orgspace.mem_card_since', { date: card.since }) }}</p>
                <p class="muted">{{ t('c_orgspace.mem_card_read', { date: card.read_on }) }}</p>
                <p v-if="card.on_seat" class="muted">{{ t('c_orgspace.mem_card_seat') }}</p>
                <button type="button" class="btn btn--ghost btn--sm mem-noprint" @click="printCard">{{ t('c_orgspace.mem_card_print') }}</button>
            </div>
        </details>

        <details @toggle="open($event, 'dues')">
            <summary>{{ t('c_orgspace.mem_dues') }}</summary>
            <LevelDues v-if="opened.dues" :organization-id="organization.id" />
        </details>

        <details @toggle="open($event, 'link')">
            <summary>{{ t('c_orgspace.mem_ref') }}</summary>
            <MemberInviteLink v-if="opened.link" :organization-id="organization.id" :officer="Boolean(organization.officer)" />
        </details>

        <details @toggle="openSeats">
            <summary>{{ t('c_orgspace.mem_seats') }}</summary>
            <p class="muted">{{ t('c_orgspace.mem_seats_hint') }}</p>
            <template v-if="seatsLoaded">
                <label :for="`mem-seats-${organization.id}`">{{ t('c_orgspace.mem_seats_count') }}</label>
                <input :id="`mem-seats-${organization.id}`" v-model="seatCount" class="field-input" type="number" min="1" max="50" inputmode="numeric">
                <button type="button" class="btn btn--ghost btn--sm" @click="saveSeats">{{ t('c_orgspace.mem_seats_save') }}</button>
                <template v-if="group">
                    <p>{{ t('c_orgspace.mem_seats_used', { used: group.used, seats: group.seats, count: group.seats }) }}</p>
                    <ul class="frame-list">
                        <li v-for="s in group.given" :key="s.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ s.name || t('c_orgspace.mem_seat_waiting') }}</span>
                                <span class="frame-row-s">{{ s.state === 'member' ? t('c_orgspace.mem_seat_member') : t('c_orgspace.mem_seat_offered') }}</span></span>
                            <button type="button" class="btn btn--ghost btn--sm" @click="takeSeat(s)">{{ t('c_orgspace.mem_seat_take') }}</button>
                        </li>
                    </ul>
                    <label :for="`mem-seat-mail-${organization.id}`">{{ t('c_orgspace.mem_seat_mail') }}</label>
                    <input :id="`mem-seat-mail-${organization.id}`" v-model="seatMail" class="field-input" type="email" autocomplete="off">
                    <button type="button" class="btn btn--primary btn--sm" :disabled="!seatMail" @click="giveSeat">{{ t('c_orgspace.mem_seat_give') }}</button>
                </template>
            </template>
        </details>

        <template v-if="organization.officer">
            <details @toggle="open($event, 'members')">
                <summary>{{ t('c_zq_connect.lm_title') }}</summary>
                <LevelMembers v-if="opened.members" :organization-id="organization.id" @levels="levelsChanged" />
            </details>

            <details @toggle="openLevels">
                <summary>{{ t('c_orgspace.mem_levels_edit') }}</summary>
                <p v-if="levels && !levels.length" class="muted">{{ t('c_orgspace.mem_levels_none') }}</p>
                <fieldset v-for="l in levels || []" :key="l.id" class="mem-level">
                    <legend>{{ l.name }}</legend>
                    <label><input v-model="l.locked" type="checkbox"> {{ t('c_orgspace.mem_level_lock') }}</label>
                    <label :for="`mem-cost-${l.id}`">{{ t('c_orgspace.mem_level_cost') }}</label>
                    <textarea :id="`mem-cost-${l.id}`" v-model="l.cost_text" class="field-input" rows="2" maxlength="300" />
                    <label :for="`mem-badge-${l.id}`">{{ t('c_orgspace.mem_level_badge') }}</label>
                    <select :id="`mem-badge-${l.id}`" v-model="l.badge" class="select">
                        <option value="">{{ t('c_orgspace.mem_badge_none') }}</option>
                        <option v-for="b in BADGES" :key="b" :value="b">{{ t(`c_orgspace.mem_badge_${b.replace('-', '_')}`) }}</option>
                    </select>
                    <button type="button" class="btn btn--ghost btn--sm" @click="saveLevel(l)">{{ t('c_orgspace.mem_level_save') }}</button>
                </fieldset>
            </details>

            <details @toggle="open($event, 'prices')">
                <summary>{{ t('c_orgspace.mem_prices') }}</summary>
                <LevelPrices v-if="opened.prices" :key="round" :organization-id="organization.id" />
            </details>

            <details @toggle="openReport">
                <summary>{{ t('c_orgspace.mem_report') }}</summary>
                <template v-if="report">
                    <p class="muted">{{ t('c_orgspace.mem_report_hint') }}</p>
                    <DataTable :columns="reportColumns" :rows="reportRows" row-key="key" :caption="t('c_orgspace.mem_report')" />
                </template>
            </details>

            <details @toggle="openNotes">
                <summary>{{ t('c_orgspace.mem_notes') }}</summary>
                <p v-if="notes && !notes.length" class="muted">{{ t('c_orgspace.mem_notes_none') }}</p>
                <ul v-if="notes" class="frame-list">
                    <li v-for="(n, i) in notes" :key="i" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ n.name }}</span><span class="frame-row-s">{{ n.note }}</span></span>
                    </li>
                </ul>
            </details>
        </template>

        <details v-if="!organization.officer">
            <summary>{{ t('c_orgspace.mem_leave') }}</summary>
            <label :for="`mem-note-${organization.id}`">{{ t('c_orgspace.mem_leave_note') }}</label>
            <textarea :id="`mem-note-${organization.id}`" v-model="note" class="field-input" rows="3" maxlength="500" />
            <p class="muted">{{ t('c_orgspace.mem_leave_hint') }}</p>
            <button type="button" class="btn btn--ghost btn--sm" @click="leave">{{ t('c_orgspace.mem_leave_go') }}</button>
        </details>
    </div>
</template>

<style scoped>
.mem-tools { display: grid; gap: var(--space-2, 0.5rem); padding: var(--space-2, 0.5rem) var(--space-3, 0.75rem); }
.mem-tools summary { min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; cursor: pointer; }
.mem-card { border: 1px solid var(--gov-border, currentColor); border-radius: 8px; padding: var(--space-3, 0.75rem); max-inline-size: 24rem; }
.mem-card-org { font-weight: 700; margin: 0; }
.mem-card-name { font-size: 1.25rem; margin: 0.25rem 0; overflow-wrap: anywhere; }
.mem-level { display: grid; gap: var(--space-2, 0.5rem); margin-block: var(--space-2, 0.5rem); }
.btn, .field-input, .select { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible, summary:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
@media print { .mem-noprint { display: none; } }
</style>
