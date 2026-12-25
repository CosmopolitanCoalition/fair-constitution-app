<script setup>
import { sizeIn } from '@/lib/fileSize.js';
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * Lane node-watch-copies (W-0742, W-0668): the "Watch and copies" page.
 *
 * Watches: a linked node checks that this node is up and tells the owner by phone when it is down,
 * and again when it is back. The page lists who watches this node and what this node watches.
 * Copies: sealed copies of this node's backup go to a linked node the owner chose. The page shows
 * each copy with its date, its size and whether the copy home confirmed its checksum, and runs a
 * restore drill of one item. Everyone signed in reads the page. Only the node operator acts.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useAnswerInView } from '@/composables/useAnswerInView.js';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ care: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.care || {});
const busy = ref(false), error = ref(''), notice = ref('');
const answers = useAnswerInView([error, notice]); // W-0548: seen on a phone, also when the button is far below

const operator = computed(() => !!state.value.operator);
const watches = computed(() => state.value.watches || { watched_by: [], watching: [], links: [] });
const copies = computed(() => state.value.copies || { homes: [] });
const storageLinks = computed(() => (watches.value.links || []).filter(l => l.storage));

const ask = ref({ link_id: '', contact: '', every_minutes: null, misses: null });
const quiet = ref({ minutes: 30, reason: '' });
// The kinds of backup a copy home gets. Every kind is on until the owner takes one off.
const home = ref({ link_id: '', every_hours: null, kinds: [...(props.care?.copies?.kinds || ['people'])] });
const tickKind = (k, on) => { home.value.kinds = on ? [...new Set([...home.value.kinds, k])] : home.value.kinds.filter(x => x !== k); };
const notifyFor = ref({});
const hold = ref({ space_mb: null, keep: null });
const drill = ref({ copy_id: '', key: '', kind: 'person', table: 'personal_notes', person: '' });
const drillResult = ref(null);

const when = iso => (iso ? localeFmt.dateTime(new Date(iso)) : t('c_personal.nwc_never'));
const size = b => (b >= 1048576 ? sizeIn((b / 1048576).toFixed(1), 'MB') : sizeIn(Math.max(1, Math.round(b / 1024)), 'KB'));
const stateTone = s => ({ up: 'success', down: 'danger' }[s] || 'neutral');
const allCopies = computed(() => copies.value.homes.flatMap(h => h.copies.filter(c => c.confirmed).map(c => ({ ...c, node: h.node }))));
const drillCopy = computed(() => allCopies.value.find(c => c.id === drill.value.copy_id));
const drillTables = computed(() => drillCopy.value?.tables || []);
// A copy of people holds tables, a copy of files holds files, a copy of the chat holds dumped files.
const drillKinds = computed(() => ({ files: ['file'], matrix: ['part'] }[drillCopy.value?.kind] || ['person', 'table']));
watch(() => drill.value.copy_id, () => {
    if (drillKinds.value.includes(drill.value.kind)) return;
    drill.value.kind = drillKinds.value[0];
    drill.value.table = drill.value.kind === 'person' ? 'personal_notes' : (drillTables.value[0] || '');
});

async function post(path, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { ...state.value, ...j };
        if (done) done(j);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const askWatch = () => post('/settings/node-care/watches', ask.value, () => { notice.value = t('c_personal.nwc_ask_sent'); });
const decide = (w, approve) => post(`/settings/node-care/watches/${w.id}/decide`, { approve, notify: notifyFor.value[w.id] || null });
const endWatch = w => post(`/settings/node-care/watches/${w.id}/end`);
const goQuiet = () => post('/settings/node-care/quiet', quiet.value, j => { notice.value = t('c_personal.nwc_quiet_done', { n: j.quiet?.told ?? 0, m: j.quiet?.failed ?? 0 }); });
const chooseHome = () => post('/settings/node-care/homes', home.value, () => { notice.value = t('c_personal.nwc_home_saved'); });
const stopHome = h => post(`/settings/node-care/homes/${h.id}/stop`);
const sendNow = () => post('/settings/node-care/send', {}, j => { notice.value = t('c_personal.nwc_send_done', { n: j.run?.sent_chunks ?? 0 }); });
const removeCopy = c => post(`/settings/node-care/copies/${c.id}/remove`);
const saveHold = () => post('/settings/node-care/hold', hold.value, () => { notice.value = t('c_personal.nwc_hold_saved'); });
function runDrill() {
    drillResult.value = null;
    const { copy_id, ...body } = drill.value;
    post(`/settings/node-care/copies/${copy_id}/drill`, body, j => { drillResult.value = j.drill; drill.value.key = ''; });
}
</script>

<template>
    <SettingsShell current="node-care" :title="t('c_personal.nwc_title')">
        <template #intro>{{ t('c_personal.nwc_intro') }}</template>
        <div ref="answers" class="page-answers">
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        </div>
        <p v-if="!watches.ready" role="status" class="settings-notice">{{ t('c_personal.nwc_not_ready') }}</p>
        <p v-if="!operator" class="muted">{{ t('c_personal.nwc_operator_only') }}</p>

        <!-- Who watches this node. -->
        <section class="app-setting-card" aria-labelledby="nwc-watched">
            <h3 id="nwc-watched">{{ t('c_personal.nwc_watched_title') }}</h3>
            <p class="muted">{{ t('c_personal.nwc_watched_intro') }}</p>
            <p v-if="!watches.watched_by.length" class="muted">{{ t('c_personal.nwc_watched_none') }}</p>
            <ul v-else class="nwc-list">
                <li v-for="w in watches.watched_by" :key="w.id">
                    <strong>{{ w.node }}</strong>
                    <span class="settings-pill">{{ t(`c_personal.nwc_status_${w.status}`) }}</span>
                    <span class="muted"> · {{ t('c_personal.nwc_every', { n: w.every_minutes, m: w.misses_allowed }) }}</span>
                    <span v-if="w.quiet_until" class="muted"> · {{ t('c_personal.nwc_quiet_until', { at: when(w.quiet_until) }) }}</span>
                    <Btn v-if="w.can_end" variant="secondary" :disabled="busy" @click="endWatch(w)">{{ t('c_personal.nwc_end') }}</Btn>
                </li>
            </ul>
            <form v-if="operator" class="nwc-form" @submit.prevent="askWatch">
                <h4>{{ t('c_personal.nwc_ask_title') }}</h4>
                <p v-if="!watches.links.length" class="muted">
                    {{ t('c_personal.nwc_no_links') }} <Link href="/settings/sharing?part=links">{{ t('c_personal.nwc_no_links_go') }}</Link>
                </p>
                <template v-else>
                    <Field id="nwc-ask-link" :label="t('c_personal.nwc_node_label')"><template #control="{ id }"><select :id="id" v-model="ask.link_id" required class="select">
                        <option v-for="l in watches.links" :key="l.id" :value="l.id">{{ l.node }} ({{ l.target }})</option>
                    </select></template></Field>
                    <Field id="nwc-ask-contact" :label="t('c_personal.nwc_contact_label')" :hint="t('c_personal.nwc_contact_hint')">
                        <template #control="{ id }"><input :id="id" v-model="ask.contact" type="email" required class="field-input" autocomplete="email"></template>
                    </Field>
                    <Field id="nwc-ask-every" :label="t('c_personal.nwc_every_label')">
                        <template #control="{ id }"><input :id="id" v-model.number="ask.every_minutes" type="number" min="1" max="1440" class="field-input" :placeholder="String(watches.defaults?.every_minutes || 5)"></template>
                    </Field>
                    <Field id="nwc-ask-misses" :label="t('c_personal.nwc_misses_label')">
                        <template #control="{ id }"><input :id="id" v-model.number="ask.misses" type="number" min="1" max="20" class="field-input" :placeholder="String(watches.defaults?.misses || 3)"></template>
                    </Field>
                    <Btn variant="primary" type="submit" :disabled="busy || !ask.link_id || !ask.contact">{{ t('c_personal.nwc_ask_go') }}</Btn>
                </template>
            </form>
            <form v-if="operator && watches.watched_by.some(w => w.status === 'active')" class="nwc-form" @submit.prevent="goQuiet">
                <h4>{{ t('c_personal.nwc_quiet_title') }}</h4>
                <p class="muted">{{ t('c_personal.nwc_quiet_intro') }}</p>
                <Field id="nwc-quiet-minutes" :label="t('c_personal.nwc_quiet_minutes')">
                    <template #control="{ id }"><input :id="id" v-model.number="quiet.minutes" type="number" min="1" max="1440" class="field-input"></template>
                </Field>
                <Field id="nwc-quiet-reason" :label="t('c_personal.nwc_quiet_reason')">
                    <template #control="{ id }"><input :id="id" v-model="quiet.reason" type="text" maxlength="200" class="field-input"></template>
                </Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.nwc_quiet_go') }}</Btn>
            </form>
            <p class="muted">{{ t('c_personal.nwc_router_note') }}</p>
        </section>

        <!-- What this node watches. -->
        <section class="app-setting-card" aria-labelledby="nwc-watching">
            <h3 id="nwc-watching">{{ t('c_personal.nwc_watching_title') }}</h3>
            <p v-if="!watches.watching.length" class="muted">{{ t('c_personal.nwc_watching_none') }}</p>
            <div v-for="w in watches.watching" :key="w.id" class="nwc-item">
                <p class="cluster">
                    <strong>{{ w.node }}</strong>
                    <StatusBadge :tone="stateTone(w.state)">{{ t(`c_personal.nwc_state_${w.state}`) }}</StatusBadge>
                    <span class="settings-pill">{{ t(`c_personal.nwc_status_${w.status}`) }}</span>
                </p>
                <p class="muted">
                    {{ t('c_personal.nwc_owner', { name: w.owner || '?' }) }}
                    · {{ t('c_personal.nwc_last_ok', { at: when(w.last_ok_at) }) }}
                    <template v-if="w.down_since"> · {{ t('c_personal.nwc_down_since', { at: when(w.down_since) }) }}</template>
                    <template v-if="w.quiet_until"> · {{ t('c_personal.nwc_quiet_until', { at: when(w.quiet_until) }) }}</template>
                    <template v-if="w.told"> · {{ t('c_personal.nwc_told', { name: w.told }) }}</template>
                </p>
                <template v-if="w.can_decide">
                    <Field :id="`nwc-notify-${w.id}`" :label="t('c_personal.nwc_notify_label')" :hint="t('c_personal.nwc_notify_hint', { address: w.contact || '' })">
                        <template #control="{ id }"><input :id="id" v-model="notifyFor[w.id]" type="email" class="field-input" :placeholder="w.contact || ''"></template>
                    </Field>
                    <Btn variant="primary" :disabled="busy" @click="decide(w, true)">{{ t('c_personal.nwc_approve') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="decide(w, false)">{{ t('c_personal.nwc_refuse') }}</Btn>
                </template>
                <Btn v-else-if="w.can_end" variant="secondary" :disabled="busy" @click="endWatch(w)">{{ t('c_personal.nwc_end') }}</Btn>
            </div>
        </section>

        <!-- Copies of this node on a copy home. -->
        <section class="app-setting-card" aria-labelledby="nwc-copies">
            <h3 id="nwc-copies">{{ t('c_personal.nwc_copies_title') }}</h3>
            <p class="muted">{{ t('c_personal.nwc_copies_intro') }}</p>
            <p class="settings-notice">{{ t('c_personal.nwc_key_where') }}</p>
            <form v-if="operator" class="nwc-form" @submit.prevent="chooseHome">
                <p v-if="!storageLinks.length" class="muted">
                    {{ t('c_personal.nwc_no_storage') }} <Link href="/settings/sharing?part=links">{{ t('c_personal.nwc_no_links_go') }}</Link>
                </p>
                <template v-else>
                    <Field id="nwc-home-link" :label="t('c_personal.nwc_home_label')"><template #control="{ id }"><select :id="id" v-model="home.link_id" required class="select">
                        <option v-for="l in storageLinks" :key="l.id" :value="l.id">{{ l.node }} ({{ l.target }})</option>
                    </select></template></Field>
                    <Field id="nwc-home-every" :label="t('c_personal.nwc_home_every')">
                        <template #control="{ id }"><input :id="id" v-model.number="home.every_hours" type="number" min="1" max="720" class="field-input" :placeholder="String(copies.defaults?.every_hours || 24)"></template>
                    </Field>
                    <fieldset v-if="(copies.kinds || []).length > 1" class="nwc-kinds">
                        <legend>{{ t('c_personal.nwc_kinds_label') }}</legend>
                        <CheckboxField v-for="k in copies.kinds" :key="k" :model-value="home.kinds.includes(k)" @update:model-value="tickKind(k, $event)">{{ t(`c_personal.nwc_kind_${k}`) }}</CheckboxField>
                    </fieldset>
                    <Btn variant="primary" type="submit" :disabled="busy || !home.link_id || !home.kinds.length">{{ t('c_personal.nwc_home_go') }}</Btn>
                </template>
            </form>
            <p v-if="!copies.homes.length" class="muted">{{ t('c_personal.nwc_homes_none') }}</p>
            <div v-for="h in copies.homes" :key="h.id" class="nwc-item">
                <p class="cluster">
                    <strong>{{ h.node }}</strong>
                    <span class="settings-pill">{{ t(`c_personal.nwc_home_${h.status}`) }}</span>
                    <span class="muted">{{ t('c_personal.nwc_home_next', { n: h.every_hours, at: when(h.next_run_at) }) }}</span>
                </p>
                <p class="muted">{{ t('c_personal.nwc_home_kinds', { list: listText((h.kinds || ['people']).map(k => t(`c_personal.nwc_kind_${k}`))) }) }}</p>
                <p v-if="!h.link_stands" class="settings-notice settings-notice--error">{{ t('c_personal.nwc_home_link_gone') }}</p>
                <SortedRows v-if="h.copies.length" :rows="h.copies" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="nwc-table">
                    <thead><tr>
                        <SortTh :sort="tableSort" col="made_at" scope="col">{{ t('c_personal.nwc_col_date') }}</SortTh><SortTh :sort="tableSort" col="kind" scope="col">{{ t('c_personal.nwc_col_kind') }}</SortTh><SortTh :sort="tableSort" col="bytes" scope="col">{{ t('c_personal.nwc_col_size') }}</SortTh>
                        <SortTh :sort="tableSort" col="status" scope="col">{{ t('c_personal.nwc_col_state') }}</SortTh><th scope="col"><span class="visually-hidden">{{ t('c_personal.nwc_col_actions') }}</span></th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="c in sortedRows" :key="c.id">
                            <td>{{ when(c.made_at) }}</td>
                            <td>{{ t(`c_personal.nwc_kind_${c.kind || 'people'}`) }}</td>
                            <td>{{ size(c.bytes) }}</td>
                            <td>
                                <StatusBadge :tone="c.confirmed ? 'success' : (c.status === 'failed' ? 'danger' : 'neutral')">{{ t(`c_personal.nwc_copy_${c.status}`) }}</StatusBadge>
                                <span v-if="c.status === 'sending'" class="muted"> {{ t('c_personal.nwc_chunks', { n: c.acked, m: c.chunks, count: c.chunks }) }}</span>
                                <span v-if="c.error" class="muted"> {{ c.error }}</span>
                            </td>
                            <td><Btn v-if="operator" variant="secondary" :disabled="busy" @click="removeCopy(c)">{{ t('c_personal.nwc_remove') }}</Btn></td>
                        </tr>
                    </tbody>
                </table></SortedRows>
                <Btn v-if="operator && h.status === 'active'" variant="secondary" :disabled="busy" @click="stopHome(h)">{{ t('c_personal.nwc_home_stop') }}</Btn>
            </div>
            <Btn v-if="operator && copies.homes.length" variant="secondary" :disabled="busy" @click="sendNow">{{ t('c_personal.nwc_send_now') }}</Btn>
        </section>

        <!-- The restore drill. -->
        <section v-if="operator && allCopies.length" class="app-setting-card" aria-labelledby="nwc-drill">
            <h3 id="nwc-drill">{{ t('c_personal.nwc_drill_title') }}</h3>
            <p class="muted">{{ t('c_personal.nwc_drill_intro') }}</p>
            <form class="nwc-form" @submit.prevent="runDrill">
                <Field id="nwc-drill-copy" :label="t('c_personal.nwc_drill_copy')"><template #control="{ id }"><select :id="id" v-model="drill.copy_id" required class="select">
                    <option v-for="c in allCopies" :key="c.id" :value="c.id">{{ c.node }} · {{ t(`c_personal.nwc_kind_${c.kind || 'people'}`) }} · {{ when(c.made_at) }}</option>
                </select></template></Field>
                <Field id="nwc-drill-kind" :label="t('c_personal.nwc_drill_kind')"><template #control="{ id }"><select :id="id" v-model="drill.kind" class="select">
                    <option v-for="k in drillKinds" :key="k" :value="k">{{ t(`c_personal.nwc_drill_kind_${k}`) }}</option>
                </select></template></Field>
                <Field v-if="drill.kind === 'file'" id="nwc-drill-file" :label="t('c_personal.nwc_drill_file')" :hint="t('c_personal.nwc_drill_file_hint')">
                    <template #control="{ id }"><input :id="id" v-model="drill.table" type="text" maxlength="500" class="field-input" autocomplete="off" spellcheck="false"></template>
                </Field>
                <Field v-else id="nwc-drill-table" :label="t(drill.kind === 'part' ? 'c_personal.nwc_drill_part' : 'c_personal.nwc_drill_table')"><template #control="{ id }"><select :id="id" v-model="drill.table" required class="select">
                    <option v-for="tb in drillTables" :key="tb" :value="tb">{{ tb }}</option>
                </select></template></Field>
                <Field v-if="drill.kind === 'person'" id="nwc-drill-person" :label="t('c_personal.nwc_drill_person')">
                    <template #control="{ id }"><input :id="id" v-model="drill.person" type="email" class="field-input"></template>
                </Field>
                <Field id="nwc-drill-key" :label="t('c_personal.nwc_drill_key')" :hint="t('c_personal.nwc_drill_key_hint')">
                    <template #control="{ id }"><input :id="id" v-model="drill.key" type="text" required class="field-input" autocomplete="off" spellcheck="false"></template>
                </Field>
                <Btn variant="primary" type="submit" :disabled="busy || !drill.copy_id || !drill.key">{{ t('c_personal.nwc_drill_go') }}</Btn>
            </form>
            <div v-if="drillResult" role="status" class="nwc-result">
                <p v-if="drillResult.result?.item">
                    <StatusBadge :tone="drillResult.status === 'matches' ? 'success' : 'neutral'">{{ t(drillResult.status === 'matches' ? 'c_personal.nwc_drill_matches' : 'c_personal.nwc_drill_differs') }}</StatusBadge>
                    {{ t(`c_personal.nwc_drill_file_${drillResult.result.original}`, { name: drillResult.result.item, size: size(drillResult.result.bytes) }) }}
                </p>
                <p v-else-if="drillResult.status === 'matches'"><StatusBadge tone="success">{{ t('c_personal.nwc_drill_matches') }}</StatusBadge>
                    {{ t('c_personal.nwc_drill_rows', { n: drillResult.result.copy_rows }) }}</p>
                <template v-else-if="drillResult.status === 'differs'">
                    <p><StatusBadge tone="danger">{{ t('c_personal.nwc_drill_differs') }}</StatusBadge></p>
                    <ul class="nwc-list">
                        <li>{{ t('c_personal.nwc_drill_only_copy', { n: drillResult.result.only_in_copy }) }}</li>
                        <li>{{ t('c_personal.nwc_drill_only_live', { n: drillResult.result.only_live }) }}</li>
                        <li>{{ t('c_personal.nwc_drill_changed', { n: drillResult.result.changed, cols: listText(drillResult.result.changed_columns) }) }}</li>
                    </ul>
                </template>
                <p v-else class="settings-notice settings-notice--error">{{ drillResult.error }}</p>
            </div>
            <p class="muted">{{ t('c_personal.nwc_full_restore') }}</p>
        </section>

        <!-- Copies this node keeps for other nodes. -->
        <section class="app-setting-card" aria-labelledby="nwc-held">
            <h3 id="nwc-held">{{ t('c_personal.nwc_held_title') }}</h3>
            <p class="muted">{{ t('c_personal.nwc_held_intro', { space: size(state.hold_settings?.space_bytes || 0), keep: state.hold_settings?.keep || 0, count: state.hold_settings?.keep || 0 }) }}</p>
            <p v-if="!(state.held || []).length" class="muted">{{ t('c_personal.nwc_held_none') }}</p>
            <ul v-else class="nwc-list">
                <li v-for="h in state.held" :key="h.id">
                    <strong>{{ h.node }}</strong> · {{ t(`c_personal.nwc_kind_${h.kind || 'people'}`) }} · {{ when(h.made_at) }} · {{ size(h.bytes) }}
                    · {{ t(`c_personal.nwc_held_${h.status}`) }}
                </li>
            </ul>
            <form v-if="operator" class="nwc-form" @submit.prevent="saveHold">
                <Field id="nwc-hold-space" :label="t('c_personal.nwc_hold_space')">
                    <template #control="{ id }"><input :id="id" v-model.number="hold.space_mb" type="number" min="1" class="field-input"></template>
                </Field>
                <Field id="nwc-hold-keep" :label="t('c_personal.nwc_hold_keep')">
                    <template #control="{ id }"><input :id="id" v-model.number="hold.keep" type="number" min="1" max="100" class="field-input"></template>
                </Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.nwc_hold_go') }}</Btn>
            </form>
        </section>
    </SettingsShell>
</template>

<style scoped>
.nwc-list { margin: 0 0 0.75rem; padding-inline-start: 1.25rem; }
.nwc-form { margin-block: 0.75rem; }
.nwc-kinds { border: 0; padding: 0; margin: 0 0 0.75rem; }
.nwc-item { border-block-start: 1px solid var(--gov-border); padding-block: 0.5rem; }
.nwc-table { width: 100%; border-collapse: collapse; margin-block: 0.5rem; }
.nwc-table th, .nwc-table td { text-align: start; padding: 0.25rem 0.5rem; overflow-wrap: anywhere; }
.nwc-result { margin-block: 0.75rem; }
</style>
