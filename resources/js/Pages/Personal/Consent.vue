<script setup>
/**
 * "What I share and what is shared with me". A person shares one of their own things with the
 * other side of a link, says what the other side may do with it, and for how long. They change
 * it or withdraw it here. The other list shows what others share with them. Each row opens its
 * full history: every step is signed by the box that made it.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import LinkedShares from '@/Components/Sharing/LinkedShares.vue'; // lane linked-shares (W-0617): share one item with a linked node, and what linked nodes share with me

const props = defineProps({ consent: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.consent);
const busy = ref(false), error = ref(''), notice = ref('');
const DAYS = [1, 7, 30, 365];
const blank = () => ({ link_id: '', what: '', verbs: ['read'], days: '' });
const draft = ref(blank());
const sure = ref(''); // the row whose end button waits for a second press
const edit = ref({}); // grant id -> { verbs, days }
const steps = ref({}); // grant id -> the history that was loaded

const link = computed(() => state.value.links.find(l => l.id === draft.value.link_id));
const whats = computed(() => link.value?.whats || []);
const canShare = computed(() => draft.value.link_id && draft.value.what && draft.value.verbs.length > 0);
const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
// lane linked-shares (W-0617): one item with no name here shows its kind, never its id
const ITEM_KINDS = { cal: 'calendar', note: 'note', file: 'file' };
const whatName = w => (w.type === 'kind' ? t(`c_personal.cns_kind_${w.id}`) : (w.label || (ITEM_KINDS[w.type] ? t(`c_personal.lsh_kind_${ITEM_KINDS[w.type]}`) : w.id)));
const verbNames = list => (list || []).map(v => t(`c_personal.cns_verb_${v}`)).join(', ');
const until = g => (g.expires_at ? t('c_personal.cns_until', { day: day(g.expires_at) }) : t('c_personal.cns_until_withdrawn'));
const tone = s => ({ active: 'success', expired: 'warning', link_ended: 'warning' }[s] || 'neutral');

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/sharing${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        steps.value = {};
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
function share() {
    const [what_type, what_id] = draft.value.what.split(':');
    call('', 'POST', { link_id: draft.value.link_id, what_type, what_id, verbs: draft.value.verbs, days: draft.value.days || null }, t('c_personal.cns_shared_done'))
        .then(() => { if (!error.value) draft.value = blank(); });
}
function startEdit(g) { edit.value = { ...edit.value, [g.id]: { verbs: [...g.verbs], days: '' } }; }
function stopEdit(g) { const next = { ...edit.value }; delete next[g.id]; edit.value = next; }
const save = g => call(`/${g.id}`, 'POST', { verbs: edit.value[g.id].verbs, days: edit.value[g.id].days || null }, t('c_personal.cns_changed_done')).then(() => { if (!error.value) stopEdit(g); });
function end(g, given) {
    if (sure.value !== g.id) { sure.value = g.id; return; }
    sure.value = '';
    call(`/${g.id}/${given ? 'withdraw' : 'release'}`, 'POST', null, given ? t('c_personal.cns_withdrawn_done') : t('c_personal.cns_released_done'));
}
async function history(g) {
    if (steps.value[g.id]) { const next = { ...steps.value }; delete next[g.id]; steps.value = next; return; }
    error.value = '';
    try {
        const r = await csrfFetch(`/settings/sharing/${g.id}/history`, { headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        steps.value = { ...steps.value, [g.id]: j.steps };
    } catch (e) { error.value = e.message; }
}
</script>

<template>
    <SettingsShell current="sharing" :title="t('c_personal.cns_title')">
        <template #intro>{{ t('c_personal.cns_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.cns_not_ready') }}</p>
        <p class="muted">{{ t('c_personal.pmg_consent_links_note') }} <Link href="/node/sharing">{{ t('c_personal.pmg_consent_links_link') }}</Link></p>

        <template v-if="state.ready">
            <section v-for="list in [{ id: 'given', given: true }, { id: 'received', given: false }]" :key="list.id" class="app-setting-card" :aria-labelledby="`cns-${list.id}`">
                <h3 :id="`cns-${list.id}`">{{ t(`c_personal.cns_${list.id}_title`) }}</h3>
                <p v-if="!state[list.id].length" class="muted">{{ t(`c_personal.cns_${list.id}_none`) }}</p>
                <ul class="settings-list">
                    <li v-for="g in state[list.id]" :key="g.id">
                        <p>
                            <strong>{{ whatName(g.what) }}</strong>
                            · {{ list.given ? t('c_personal.cns_with', { name: g.to }) : t('c_personal.cns_from', { name: g.from }) }}
                            <span v-if="g.node" class="muted"> · {{ t('c_personal.cns_other_box', { node: g.node }) }}</span>
                            <StatusBadge :tone="tone(g.status)">{{ t(`c_personal.cns_status_${g.status}`) }}</StatusBadge>
                        </p>
                        <p class="muted">
                            {{ list.given ? t('c_personal.cns_they_may', { verbs: verbNames(g.verbs) }) : t('c_personal.cns_you_may', { verbs: verbNames(g.verbs) }) }}
                            · {{ until(g) }} · {{ t('c_personal.cns_since', { day: day(g.since) }) }}
                        </p>
                        <p v-if="!g.sound" role="alert" class="settings-notice settings-notice--error">{{ t('c_personal.cns_not_sound') }}</p>
                        <p v-if="g.not_told" class="muted">{{ t('c_personal.cns_not_told') }}</p>

                        <form v-if="edit[g.id]" @submit.prevent="save(g)">
                            <fieldset>
                                <legend>{{ t('c_personal.cns_verbs_legend') }}</legend>
                                <CheckboxField v-for="v in state.verbs" :key="v" :model-value="edit[g.id].verbs.includes(v)" @update:model-value="on => edit[g.id].verbs = on ? [...edit[g.id].verbs, v] : edit[g.id].verbs.filter(x => x !== v)">{{ t(`c_personal.cns_verb_${v}`) }}</CheckboxField>
                            </fieldset>
                            <Field :label="t('c_personal.cns_how_long')"><template #control="{ id }">
                                <select :id="id" v-model="edit[g.id].days" class="select">
                                    <option value="">{{ t('c_personal.cns_days_none') }}</option>
                                    <option v-for="d in DAYS" :key="d" :value="d">{{ t(`c_personal.cns_days_${d}`) }}</option>
                                </select>
                            </template></Field>
                            <div class="cluster">
                                <Btn variant="primary" size="sm" type="submit" :disabled="busy || !edit[g.id].verbs.length">{{ t('c_personal.cns_save') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="stopEdit(g)">{{ t('c_personal.cns_cancel') }}</Btn>
                            </div>
                        </form>

                        <div class="cluster">
                            <Btn v-if="g.can_end" variant="secondary" size="sm" :disabled="busy" @click="end(g, list.given)">
                                {{ sure === g.id ? t('c_personal.cns_sure') : (list.given ? t('c_personal.cns_withdraw') : t('c_personal.cns_release')) }}
                            </Btn>
                            <Btn v-if="g.can_change && !edit[g.id]" variant="ghost" size="sm" :disabled="busy" @click="startEdit(g)">{{ t('c_personal.cns_change') }}</Btn>
                            <Btn variant="ghost" size="sm" :aria-expanded="!!steps[g.id]" @click="history(g)">{{ steps[g.id] ? t('c_personal.cns_history_hide') : t('c_personal.cns_history') }}</Btn>
                        </div>

                        <ol v-if="steps[g.id]" class="settings-list">
                            <li v-for="s in steps[g.id]" :key="s.id">
                                {{ day(s.at) }} · {{ t(`c_personal.cns_step_${s.action}`, { name: s.by || t('c_personal.cns_someone') }) }}
                                <span v-if="s.verbs.length" class="muted"> · {{ verbNames(s.verbs) }}</span>
                                <span v-if="s.expires_at" class="muted"> · {{ t('c_personal.cns_until', { day: day(s.expires_at) }) }}</span>
                                <StatusBadge :tone="s.sound ? 'success' : 'danger'">{{ s.sound ? t('c_personal.cns_step_sound') : t('c_personal.cns_step_broken') }}</StatusBadge>
                            </li>
                        </ol>
                    </li>
                </ul>
            </section>

            <section class="app-setting-card" aria-labelledby="cns-new">
                <h3 id="cns-new">{{ t('c_personal.cns_new_title') }}</h3>
                <p v-if="!state.links.length" class="muted">
                    {{ t('c_personal.cns_no_links') }}
                    <Link href="/node/sharing">{{ t('c_personal.cns_links_page') }}</Link>
                </p>
                <form v-else @submit.prevent="share">
                    <p class="muted">{{ t('c_personal.cns_new_note') }}</p>
                    <Field :label="t('c_personal.cns_who')"><template #control="{ id }">
                        <select :id="id" v-model="draft.link_id" @change="draft.what = ''" class="select">
                            <option value="" disabled>{{ t('c_personal.cns_choose') }}</option>
                            <option v-for="l in state.links" :key="l.id" :value="l.id">{{ l.with }}{{ l.node ? ` (${l.node})` : '' }}</option>
                        </select>
                    </template></Field>
                    <Field :label="t('c_personal.cns_what')"><template #control="{ id }">
                        <select :id="id" v-model="draft.what" :disabled="!whats.length" class="select">
                            <option value="" disabled>{{ t('c_personal.cns_choose') }}</option>
                            <option v-for="w in whats" :key="`${w.type}:${w.id}`" :value="`${w.type}:${w.id}`">{{ whatName(w) }}</option>
                        </select>
                    </template></Field>
                    <fieldset>
                        <legend>{{ t('c_personal.cns_verbs_legend') }}</legend>
                        <CheckboxField v-for="v in state.verbs" :key="v" :model-value="draft.verbs.includes(v)" @update:model-value="on => draft.verbs = on ? [...draft.verbs, v] : draft.verbs.filter(x => x !== v)">{{ t(`c_personal.cns_verb_${v}`) }}</CheckboxField>
                    </fieldset>
                    <Field :label="t('c_personal.cns_how_long')"><template #control="{ id }">
                        <select :id="id" v-model="draft.days" class="select">
                            <option value="">{{ t('c_personal.cns_days_none') }}</option>
                            <option v-for="d in DAYS" :key="d" :value="d">{{ t(`c_personal.cns_days_${d}`) }}</option>
                        </select>
                    </template></Field>
                    <Btn variant="primary" type="submit" :disabled="busy || !canShare">{{ t('c_personal.cns_share') }}</Btn>
                </form>
            </section>

            <!-- lane linked-shares (W-0617): one calendar, note or file shared with a person on a linked node -->
            <LinkedShares manage @shared="call('/list', 'GET')" />
        </template>
    </SettingsShell>
</template>
