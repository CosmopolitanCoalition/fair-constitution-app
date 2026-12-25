<script setup>
/**
 * The Copies page (W-0505). A person chooses which of their data is copied to which linked box.
 * The page shows each copy, whether the other box still holds all of it, and the actions on it:
 * send or repair, check, move to another box, and stop. It also shows what this box holds for
 * others, as counts and sizes only.
 * Lane R5b: redrawn in the cards of the frame; the health of a copy is a mark and a word.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
// Lane copies-restore: the panel that reads a copy back, and the key file out and in.
import CopyRestorePanel from '@/Components/Personal/CopyRestorePanel.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { fixedText } from '@/lib/numberText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language
async function reloadLists() {
    try {
        const r = await fetch('/settings/copies/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) lists.value = await r.json();
    } catch { /* The lists stay as they were. */ }
}

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t } = useI18n();
const lists = ref(props.initial || {});
const error = ref(''), notice = ref(''), busy = ref('');

const owners = computed(() => lists.value.owners || []);
const boxes = computed(() => lists.value.boxes || []);
const copies = computed(() => lists.value.copies || []);
const holdings = computed(() => lists.value.holdings || []);
// Work row W-1093: the owner's choice (closed or open), what this box keeps for others, and what it did not accept.
const sealing = ref('sealed');
const accepts = computed(() => lists.value.accepts || { sealed: true, open: false, can_set: false });
const acceptSealed = ref(lists.value.accepts?.sealed ?? true);
const acceptOpen = ref(lists.value.accepts?.open ?? false);
const refused = computed(() => lists.value.refused || []);
const theirs = (word, box) => t(`c_personal.rep_theirs_${['sealed', 'open', 'none'].includes(word) ? word : 'other'}`, { box: box || t('c_personal.rep_box_unnamed') });
const mine = word => t(`c_personal.rep_mine_${['sealed', 'open', 'none'].includes(word) ? word : 'other'}`);

// The form that starts a copy: whose data, which kind, and which box.
const ownerKey = ref('');
const store = ref('');
const linkId = ref('');
const owner = computed(() => owners.value.find(o => `${o.type}:${o.id}` === ownerKey.value) || owners.value[0] || null);
watch(owners, list => { if (!list.some(o => `${o.type}:${o.id}` === ownerKey.value)) ownerKey.value = list[0] ? `${list[0].type}:${list[0].id}` : ''; }, { immediate: true });
watch(owner, o => { if (!o || !o.stores.includes(store.value)) store.value = o?.stores[0] || ''; }, { immediate: true });
watch(boxes, list => { if (!list.some(b => b.link_id === linkId.value)) linkId.value = list[0]?.link_id || ''; }, { immediate: true });

// The box a copy is moved to, by copy id.
const moveTo = ref({});
const otherBoxes = copy => boxes.value.filter(b => b.link_id !== copy.link_id);

const ownerName = o => (o.type === 'person' ? t('c_personal.rep_owner_me') : t('c_personal.rep_owner_household', { name: o.name || '' }));
const boxName = b => (b.node ? `${b.node} (${b.target})` : b.target);
const when = v => (v ? lf.dateTime(v) : t('c_personal.rep_never'));
/* The health of a copy as a mark and a tone, never a colour alone. */
const HEALTH = { good: ['check', 'ok'], sending: ['clock', 'info'], bad: ['alert-triangle', 'warn'], failing: ['alert-triangle', 'warn'], silent: ['alert-triangle', 'warn'], stopping: ['clock', 'muted'], stopped: ['minus', 'muted'] };
const health = h => HEALTH[h] || ['minus', 'muted'];
function size(bytes) {
    if (bytes >= 1073741824) return t('c_personal.rep_size_gb', { n: fixedText(bytes / 1073741824, 1) });
    if (bytes >= 1048576) return t('c_personal.rep_size_mb', { n: fixedText(bytes / 1048576, 1) });
    return t('c_personal.rep_size_kb', { n: fixedText(bytes / 1024, 1) });
}

async function call(path, body, tag, done) {
    error.value = ''; notice.value = ''; busy.value = tag;
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.rep_failed'));
        lists.value = j;
        if (j.run?.error) error.value = j.run.error; else notice.value = done(j.run);
    } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}

function start() {
    if (!owner.value) return;
    call('/settings/copies', { owner_type: owner.value.type, owner_id: owner.value.id, store: store.value, link_id: linkId.value, sealing: sealing.value }, 'start', () => t('c_personal.rep_started'));
}
function send(copy) {
    call(`/settings/copies/${copy.id}/send`, {}, `send:${copy.id}`, run => (run?.complete ? t('c_personal.rep_sent_all', { n: run.sent }) : t('c_personal.rep_sent_some', { n: run?.sent ?? 0 })));
}
function check(copy) {
    call(`/settings/copies/${copy.id}/check`, {}, `check:${copy.id}`, run => (run?.bad > 0 ? t('c_personal.rep_checked_bad', { bad: run.bad, n: run.asked }) : t('c_personal.rep_checked_good', { n: run?.asked ?? 0 })));
}
function move(copy) {
    call(`/settings/copies/${copy.id}/move`, { link_id: moveTo.value[copy.id] }, `move:${copy.id}`, () => t('c_personal.rep_moved'));
}
function setSealing(copy, to) {
    if (to === 'sealed' && !window.confirm(t('c_personal.rep_seal_close_confirm'))) return;
    call(`/settings/copies/${copy.id}/sealing`, { sealing: to }, `seal:${copy.id}`, () => t('c_personal.rep_seal_changed'));
}
function saveAccepts() {
    call('/settings/copies/accepts', { sealed: acceptSealed.value, open: acceptOpen.value }, 'accepts', () => t('c_personal.rep_accept_saved'));
}
function stop(copy) {
    if (!window.confirm(t('c_personal.rep_stop_confirm'))) return;
    call(`/settings/copies/${copy.id}/stop`, {}, `stop:${copy.id}`, () => t('c_personal.rep_stopped'));
}
</script>

<template>
    <SettingsShell current="copies" :title="t('c_personal.rep_title')">
        <template #intro>{{ t('c_personal.rep_intro') }}</template>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="lists.ready === false" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.rep_not_ready') }}</p></div>

        <template v-else>
            <FrameCard :title="t('c_personal.rep_copies_title')" mark="copy" space="box">
                <EmptyState v-if="copies.length === 0" icon="copy" :title="t('c_personal.rep_copies_empty')" />
                <ul v-else class="frame-list">
                    <li v-for="c in copies" :key="c.id" class="frame-row bx-row-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t(`c_personal.rep_store_${c.store}`) }}<template v-if="c.owner_name"> · {{ c.owner_name }}</template></span>
                            <span class="frame-row-s">{{ t('c_personal.rep_on_box', { box: c.node || t('c_personal.rep_box_unnamed') }) }}</span>
                            <span class="frame-row-s">
                                {{ t('c_personal.rep_parts', { held: c.parts_held, total: c.parts_total }) }} · {{ size(c.bytes) }}
                                <template v-if="c.parts_bad > 0"> · {{ t('c_personal.rep_parts_bad', { n: c.parts_bad }) }}</template>
                                · {{ t('c_personal.rep_last_check', { when: when(c.proved_at) }) }}
                            </span>
                            <span v-if="lists.sealing_choice" class="frame-row-s"><Icon :name="c.sealing === 'open' ? 'unlock' : 'lock'" size="sm" /> {{ t(`c_personal.rep_seal_is_${c.sealing === 'open' ? 'open' : 'sealed'}`, { box: c.node || t('c_personal.rep_box_unnamed') }) }}</span>
                            <span v-if="c.not_accepted" class="bx-detail" role="status">{{ theirs(c.holder_accepts, c.node) }} {{ t(`c_personal.rep_not_sent_${c.sealing === 'open' ? 'open' : 'sealed'}`) }}</span>
                            <span v-else-if="c.problem" class="bx-detail" role="status">{{ c.problem }}</span>
                        </span>
                        <span class="frame-chip" :class="'frame-chip--' + health(c.health)[1]"><Icon :name="health(c.health)[0]" size="sm" />{{ t(`c_personal.rep_health_${c.health}`) }}</span>
                        <div v-if="c.health !== 'stopped' && c.health !== 'stopping'" class="wz-actions bx-row-actions">
                            <Btn size="sm" variant="primary" :disabled="busy !== ''" @click="send(c)">{{ c.parts_bad > 0 ? t('c_personal.rep_repair') : t('c_personal.rep_send') }}</Btn>
                            <Btn size="sm" variant="secondary" :disabled="busy !== '' || c.parts_held === 0" @click="check(c)">{{ t('c_personal.rep_check') }}</Btn>
                            <template v-if="otherBoxes(c).length > 0">
                                <label :for="`rep-move-${c.id}`" class="visually-hidden">{{ t('c_personal.rep_move_label') }}</label>
                                <select :id="`rep-move-${c.id}`" v-model="moveTo[c.id]" class="select">
                                    <option :value="undefined" disabled>{{ t('c_personal.rep_move_label') }}</option>
                                    <option v-for="b in otherBoxes(c)" :key="b.link_id" :value="b.link_id">{{ boxName(b) }}</option>
                                </select>
                                <Btn size="sm" variant="secondary" :disabled="busy !== '' || !moveTo[c.id]" @click="move(c)">{{ t('c_personal.rep_move') }}</Btn>
                            </template>
                            <Btn v-if="lists.sealing_choice" size="sm" variant="secondary" :disabled="busy !== ''" @click="setSealing(c, c.sealing === 'open' ? 'sealed' : 'open')">{{ c.sealing === 'open' ? t('c_personal.rep_seal_make_sealed') : t('c_personal.rep_seal_make_open') }}</Btn>
                            <Btn size="sm" variant="ghost" :disabled="busy !== ''" @click="stop(c)">{{ t('c_personal.rep_stop') }}</Btn>
                        </div>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.rep_start_title')" mark="plus" space="box">
                <p class="frame-row-s">{{ t('c_personal.rep_start_note') }}</p>
                <EmptyState v-if="boxes.length === 0" icon="globe" :title="t('c_personal.rep_no_boxes')">
                    <Link href="/settings/sharing?part=links" class="btn btn--secondary">{{ t('c_personal.rep_no_boxes_link') }}</Link>
                </EmptyState>
                <form v-else class="wz-form" @submit.prevent="start">
                    <Field id="rep-owner" :label="t('c_personal.rep_owner_label')"><template #control="{ id }"><select :id="id" v-model="ownerKey" class="select">
                        <option v-for="o in owners" :key="`${o.type}:${o.id}`" :value="`${o.type}:${o.id}`">{{ ownerName(o) }}</option>
                    </select></template></Field>
                    <Field id="rep-store" :label="t('c_personal.rep_store_label')"><template #control="{ id }"><select :id="id" v-model="store" required class="select">
                        <option v-for="s in owner?.stores || []" :key="s" :value="s">{{ t(`c_personal.rep_store_${s}`) }}</option>
                    </select></template></Field>
                    <Field id="rep-box" :label="t('c_personal.rep_box_label')"><template #control="{ id }"><select :id="id" v-model="linkId" required class="select">
                        <option v-for="b in boxes" :key="b.link_id" :value="b.link_id">{{ boxName(b) }}</option>
                    </select></template></Field>
                    <Field v-if="lists.sealing_choice" id="rep-sealing" :label="t('c_personal.rep_seal_label')"><template #control="{ id }"><select :id="id" v-model="sealing" class="select">
                        <option value="sealed">{{ t('c_personal.rep_seal_sealed') }}</option>
                        <option value="open">{{ t('c_personal.rep_seal_open') }}</option>
                    </select></template></Field>
                    <div class="wz-actions"><span class="wz-grow"></span><Btn variant="primary" type="submit" :disabled="busy !== '' || !store || !linkId">{{ t('c_personal.rep_start_go') }}</Btn></div>
                </form>
                <p class="frame-row-s"><Icon name="key" size="sm" /> {{ t('c_personal.rep_key_note') }}</p>
            </FrameCard>

            <!-- Lane copies-restore: read a copy back, and the key file. -->
            <CopyRestorePanel :copies="copies" :boxes="boxes" @refresh="reloadLists" />

            <FrameCard v-if="holdings.length > 0" :title="t('c_personal.rep_held_title')" mark="box" space="box">
                <p class="frame-row-s">{{ t('c_personal.rep_held_note') }}</p>
                <ul class="frame-list">
                    <li v-for="h in holdings" :key="h.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ h.who }}<template v-if="h.node"> · {{ h.node }}</template></span>
                            <span class="frame-row-s">{{ t('c_personal.rep_held_parts', { n: h.parts }) }} · {{ size(h.bytes) }} · {{ t('c_personal.rep_held_since', { when: when(h.since) }) }}</span>
                            <span class="frame-row-s"><Icon :name="h.sealing === 'open' ? 'unlock' : 'lock'" size="sm" /> {{ t(`c_personal.rep_held_${h.sealing === 'open' ? 'open' : 'sealed'}`) }}</span>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <!-- Work row W-1093: what this box keeps for other boxes, and the copies it did not accept. -->
            <FrameCard v-if="lists.sealing_choice" :title="t('c_personal.rep_accept_title')" mark="box" space="box">
                <p class="frame-row-s">{{ t('c_personal.rep_accept_note') }}</p>
                <form class="wz-form" @submit.prevent="saveAccepts">
                    <CheckboxField v-model="acceptSealed" :disabled="!accepts.can_set">{{ t('c_personal.rep_accept_sealed') }}</CheckboxField>
                    <CheckboxField v-model="acceptOpen" :disabled="!accepts.can_set">{{ t('c_personal.rep_accept_open') }}</CheckboxField>
                    <p class="frame-row-s">{{ t('c_personal.rep_accept_none') }}</p>
                    <p v-if="!accepts.can_set" class="frame-row-s">{{ t('c_personal.rep_accept_operator') }}</p>
                    <div v-else class="wz-actions"><span class="wz-grow"></span><Btn variant="primary" type="submit" :disabled="busy !== ''">{{ t('c_personal.rep_accept_save') }}</Btn></div>
                </form>
                <ul v-if="refused.length > 0" class="frame-list">
                    <li v-for="r in refused" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_personal.rep_refused_line', { node: r.node || t('c_personal.rep_box_unnamed') }) }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.rep_refused_${r.sealing === 'open' ? 'open' : 'sealed'}`) }} {{ mine(r.accepts) }} {{ t('c_personal.rep_nothing_kept') }}</span>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </template>
    </SettingsShell>
</template>
