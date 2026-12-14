<script setup>
/**
 * The Copies page (W-0505). A person chooses which of their data is copied to which linked box.
 * The page shows each copy, whether the other box still holds all of it, and the actions on it:
 * send or repair, check, move to another box, and stop. It also shows what this box holds for
 * others, as counts and sizes only.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane copies-restore: the panel that reads a copy back, and the key file out and in.
import CopyRestorePanel from '@/Components/Personal/CopyRestorePanel.vue';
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
const when = v => (v ? new Date(v).toLocaleString() : t('c_personal.rep_never'));
function size(bytes) {
    if (bytes >= 1073741824) return t('c_personal.rep_size_gb', { n: (bytes / 1073741824).toFixed(1) });
    if (bytes >= 1048576) return t('c_personal.rep_size_mb', { n: (bytes / 1048576).toFixed(1) });
    return t('c_personal.rep_size_kb', { n: (bytes / 1024).toFixed(1) });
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
    call('/settings/copies', { owner_type: owner.value.type, owner_id: owner.value.id, store: store.value, link_id: linkId.value }, 'start', () => t('c_personal.rep_started'));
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
function stop(copy) {
    if (!window.confirm(t('c_personal.rep_stop_confirm'))) return;
    call(`/settings/copies/${copy.id}/stop`, {}, `stop:${copy.id}`, () => t('c_personal.rep_stopped'));
}
</script>

<template>
    <SettingsShell current="copies" :title="t('c_personal.rep_title')">
        <template #intro>{{ t('c_personal.rep_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="lists.ready === false" class="muted">{{ t('c_personal.rep_not_ready') }}</p>

        <section v-else class="app-setting-card" aria-labelledby="rep-start">
            <h3 id="rep-start">{{ t('c_personal.rep_start_title') }}</h3>
            <p class="muted">{{ t('c_personal.rep_start_note') }}</p>
            <p v-if="boxes.length === 0">
                {{ t('c_personal.rep_no_boxes') }}
                <Link href="/node/sharing">{{ t('c_personal.rep_no_boxes_link') }}</Link>
            </p>
            <form v-else @submit.prevent="start">
                <Field id="rep-owner" :label="t('c_personal.rep_owner_label')"><template #control="{ id }"><select :id="id" v-model="ownerKey" class="select">
                    <option v-for="o in owners" :key="`${o.type}:${o.id}`" :value="`${o.type}:${o.id}`">{{ ownerName(o) }}</option>
                </select></template></Field>
                <Field id="rep-store" :label="t('c_personal.rep_store_label')"><template #control="{ id }"><select :id="id" v-model="store" required class="select">
                    <option v-for="s in owner?.stores || []" :key="s" :value="s">{{ t(`c_personal.rep_store_${s}`) }}</option>
                </select></template></Field>
                <Field id="rep-box" :label="t('c_personal.rep_box_label')"><template #control="{ id }"><select :id="id" v-model="linkId" required class="select">
                    <option v-for="b in boxes" :key="b.link_id" :value="b.link_id">{{ boxName(b) }}</option>
                </select></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy !== '' || !store || !linkId">{{ t('c_personal.rep_start_go') }}</Btn>
            </form>
            <p class="muted">{{ t('c_personal.rep_key_note') }}</p>
        </section>

        <section v-if="lists.ready !== false" class="app-setting-card" aria-labelledby="rep-copies">
            <h3 id="rep-copies">{{ t('c_personal.rep_copies_title') }}</h3>
            <p v-if="copies.length === 0" class="muted">{{ t('c_personal.rep_copies_empty') }}</p>
            <ul class="settings-list">
                <li v-for="c in copies" :key="c.id">
                    <strong>{{ t(`c_personal.rep_store_${c.store}`) }}</strong>
                    <span v-if="c.owner_name" class="muted"> · {{ c.owner_name }}</span>
                    <span class="muted"> · {{ t('c_personal.rep_on_box', { box: c.node || t('c_personal.rep_box_unnamed') }) }}</span>
                    <span class="settings-pill">{{ t(`c_personal.rep_health_${c.health}`) }}</span>
                    <br>
                    <small class="muted">
                        {{ t('c_personal.rep_parts', { held: c.parts_held, total: c.parts_total }) }} · {{ size(c.bytes) }}
                        <template v-if="c.parts_bad > 0"> · {{ t('c_personal.rep_parts_bad', { n: c.parts_bad }) }}</template>
                        · {{ t('c_personal.rep_last_check', { when: when(c.proved_at) }) }}
                    </small>
                    <p v-if="c.problem" class="muted" role="status">{{ c.problem }}</p>
                    <div v-if="c.health !== 'stopped' && c.health !== 'stopping'" class="cluster">
                        <Btn variant="primary" :disabled="busy !== ''" @click="send(c)">{{ c.parts_bad > 0 ? t('c_personal.rep_repair') : t('c_personal.rep_send') }}</Btn>
                        <Btn variant="secondary" :disabled="busy !== '' || c.parts_held === 0" @click="check(c)">{{ t('c_personal.rep_check') }}</Btn>
                        <template v-if="otherBoxes(c).length > 0">
                            <label :for="`rep-move-${c.id}`" class="visually-hidden">{{ t('c_personal.rep_move_label') }}</label>
                            <select :id="`rep-move-${c.id}`" v-model="moveTo[c.id]" class="select">
                                <option :value="undefined" disabled>{{ t('c_personal.rep_move_label') }}</option>
                                <option v-for="b in otherBoxes(c)" :key="b.link_id" :value="b.link_id">{{ boxName(b) }}</option>
                            </select>
                            <Btn variant="secondary" :disabled="busy !== '' || !moveTo[c.id]" @click="move(c)">{{ t('c_personal.rep_move') }}</Btn>
                        </template>
                        <Btn variant="secondary" :disabled="busy !== ''" @click="stop(c)">{{ t('c_personal.rep_stop') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Lane copies-restore: read a copy back, and the key file. -->
        <CopyRestorePanel v-if="lists.ready !== false" :copies="copies" :boxes="boxes" @refresh="reloadLists" />

        <section v-if="lists.ready !== false && holdings.length > 0" class="app-setting-card" aria-labelledby="rep-held">
            <h3 id="rep-held">{{ t('c_personal.rep_held_title') }}</h3>
            <p class="muted">{{ t('c_personal.rep_held_note') }}</p>
            <ul class="settings-list">
                <li v-for="h in holdings" :key="h.id">
                    <strong>{{ h.who }}</strong>
                    <span v-if="h.node" class="muted"> · {{ h.node }}</span>
                    <br>
                    <small class="muted">{{ t('c_personal.rep_held_parts', { n: h.parts }) }} · {{ size(h.bytes) }} · {{ t('c_personal.rep_held_since', { when: when(h.since) }) }}</small>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
