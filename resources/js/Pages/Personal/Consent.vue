<script setup>
/**
 * "What I share and what is shared with me". A person shares one of their own things with the
 * other side of a link, says what the other side may do with it, and for how long. They change
 * it or withdraw it here. The other list shows what others share with them. Each row opens its
 * full history: every step is signed by the box that made it.
 * Work row W-0579: this is the one sharing page. Its second part (?part=links) holds the links of
 * this box to other boxes: connect, join requests and the resources lent under a link.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import PageParts from '@/Components/Frame/PageParts.vue';
import BoxLinks from '@/Components/Sharing/BoxLinks.vue';
import { SHARING_PARTS } from '@/lib/pageParts.js';
import { pageHref } from '@/registry/surfaces.js';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import LinkedShares from '@/Components/Sharing/LinkedShares.vue'; // lane linked-shares (W-0617): share one item with a linked node, and what linked nodes share with me
import { listText } from '@/lib/listText.js';

const props = defineProps({
    /** 'data' (what a person shares) or 'links' (the links of this box). Each part gets its own values. */
    part: { type: String, default: 'data' },
    consent: { type: Object, default: () => ({ ready: false, links: [], given: [], received: [], verbs: [] }) },
    sharing: { type: Object, default: null },
    peers: { type: Array, default: () => [] },
});
const linksHref = pageHref('node-sharing');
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
const whatName = w => (w.type === 'kind' ? t(`c_personal.cns_kind_${w.id}`) : (w.label || (ITEM_KINDS[w.type] ? t(`c_personal.lsh_kind_${ITEM_KINDS[w.type]}`) : t('c_me.cns_item'))));
const verbNames = list => listText((list || []).map(v => t(`c_personal.cns_verb_${v}`)));
// W-0503: how much a grant allows. A grant of disk or memory counts bytes; another grant counts units.
const howMuch = g => (g.what?.type === 'kind' && ['storage', 'compute'].includes(g.what.id)
    ? t('c_personal.cns_how_much_gb', { gb: Math.round((g.amount / 1073741824) * 10) / 10 })
    : t('c_personal.cns_how_much', { amount: g.amount }));
const until = g => (g.expires_at ? t('c_personal.cns_until', { day: day(g.expires_at) }) : t('c_personal.cns_until_withdrawn'));
// Lane R1b: each state is a chip with a mark and a word, never a colour alone.
const chip = s => ({ active: ['frame-chip--ok', 'check'], expired: ['frame-chip--warn', 'clock'], link_ended: ['frame-chip--warn', 'alert-triangle'] }[s] || ['frame-chip--muted', 'minus']);
const statusWord = s => (['active', 'expired', 'link_ended', 'withdrawn', 'released'].includes(s) ? t(`c_personal.cns_status_${s}`) : t('c_personal.cns_svc_unknown'));
const stepWord = s => (['grant', 'change', 'withdraw', 'release'].includes(s.action) ? t(`c_personal.cns_step_${s.action}`, { name: s.by || t('c_personal.cns_someone') }) : t('c_personal.cns_svc_unknown'));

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
    <MePage settings :title="part === 'links' ? t('c_personal.pmg_links_title') : t('c_personal.cns_title')">
        <template #tabs><PageParts :parts="SHARING_PARTS" :current="part" /></template>
        <template #intro>{{ part === 'links' ? t('c_personal.pmg_links_intro') : t('c_personal.cns_intro') }}</template>
        <template #actions>
            <a v-if="part !== 'links' && state.ready && state.links.length" href="#cns-new" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.cns_new_title') }}</a>
        </template>

        <!-- The links part: the links of this box to other boxes. -->
        <BoxLinks v-if="part === 'links'" :sharing="sharing ?? undefined" :peers="peers" />

        <!-- The data part: what a person shares under a link. -->
        <template v-else>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section v-if="!state.ready" class="frame-card" aria-labelledby="cns-wait">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="cns-wait">{{ t('c_personal.cns_nav') }}</h2></div>
            <EmptyState icon="clock" :title="t('c_me.cns_wait_title')" :body="t('c_personal.cns_not_ready')" />
        </section>

        <template v-else>
            <p class="frame-row-s">{{ t('c_personal.pmg_consent_links_note') }} <Link :href="linksHref">{{ t('c_personal.pmg_consent_links_link') }}</Link></p>

            <section v-for="list in [{ id: 'given', given: true, icon: 'arrow-up' }, { id: 'received', given: false, icon: 'arrow-down' }]" :key="list.id" class="frame-card" :aria-labelledby="`cns-${list.id}`">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon :name="list.icon" size="sm" /></span><h2 :id="`cns-${list.id}`">{{ t(`c_personal.cns_${list.id}_title`) }}</h2></div>
                <EmptyState v-if="!state[list.id].length" icon="users" :title="t(`c_personal.cns_${list.id}_none`)" :body="list.given ? t('c_personal.cns_new_note') : t('c_me.cns_received_none_body')">
                    <a v-if="list.given && state.links.length" href="#cns-new" class="btn btn--ghost btn--sm">{{ t('c_personal.cns_new_title') }}</a>
                    <Link v-else-if="list.given" :href="linksHref" class="btn btn--ghost btn--sm">{{ t('c_personal.cns_links_page') }}</Link>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="g in state[list.id]" :key="g.id" class="frame-row cns-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ whatName(g.what) }}</span>
                            <span class="frame-row-s">
                                {{ list.given ? t('c_personal.cns_with', { name: g.to }) : t('c_personal.cns_from', { name: g.from }) }}<template v-if="g.node"> · {{ t('c_personal.cns_other_box', { node: g.node }) }}</template>
                            </span>
                            <span class="frame-row-s">
                                {{ list.given ? t('c_personal.cns_they_may', { verbs: verbNames(g.verbs) }) : t('c_personal.cns_you_may', { verbs: verbNames(g.verbs) }) }}
                                <template v-if="g.amount !== null && g.amount !== undefined"> · {{ howMuch(g) }}</template>
                                · {{ until(g) }} · {{ t('c_personal.cns_since', { day: day(g.since) }) }}
                            </span>
                            <span v-if="!g.sound" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ t('c_personal.cns_not_sound') }}</span>
                            <span v-if="g.not_told" class="frame-row-s">{{ t('c_personal.cns_not_told') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="chip(g.status)[0]"><Icon :name="chip(g.status)[1]" size="sm" />{{ statusWord(g.status) }}</span>
                            <Btn v-if="g.can_change && !edit[g.id]" variant="ghost" size="sm" :disabled="busy" @click="startEdit(g)">{{ t('c_personal.cns_change') }}</Btn>
                            <Btn variant="ghost" size="sm" :aria-expanded="!!steps[g.id]" @click="history(g)">{{ steps[g.id] ? t('c_personal.cns_history_hide') : t('c_personal.cns_history') }}</Btn>
                            <Btn v-if="g.can_end" variant="secondary" size="sm" :disabled="busy" @click="end(g, list.given)">
                                {{ sure === g.id ? t('c_personal.cns_sure') : (list.given ? t('c_personal.cns_withdraw') : t('c_personal.cns_release')) }}
                            </Btn>
                        </span>

                        <form v-if="edit[g.id]" class="me-form cns-wide" @submit.prevent="save(g)">
                            <fieldset class="me-seg">
                                <legend>{{ t('c_personal.cns_verbs_legend') }}</legend>
                                <CheckboxField v-for="v in state.verbs" :key="v" :model-value="edit[g.id].verbs.includes(v)" @update:model-value="on => edit[g.id].verbs = on ? [...edit[g.id].verbs, v] : edit[g.id].verbs.filter(x => x !== v)">{{ t(`c_personal.cns_verb_${v}`) }}</CheckboxField>
                            </fieldset>
                            <Field :label="t('c_personal.cns_how_long')"><template #control="{ id }">
                                <select :id="id" v-model="edit[g.id].days" class="select">
                                    <option value="">{{ t('c_personal.cns_days_none') }}</option>
                                    <option v-for="d in DAYS" :key="d" :value="d">{{ t(`c_personal.cns_days_${d}`) }}</option>
                                </select>
                            </template></Field>
                            <div class="frame-card-foot">
                                <Btn variant="primary" size="sm" type="submit" :disabled="busy || !edit[g.id].verbs.length">{{ t('c_personal.cns_save') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="stopEdit(g)">{{ t('c_personal.cns_cancel') }}</Btn>
                            </div>
                        </form>

                        <ol v-if="steps[g.id]" class="frame-list cns-wide" :aria-label="t('c_personal.cns_history')">
                            <li v-for="s in steps[g.id]" :key="s.id" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ stepWord(s) }}</span>
                                    <span class="frame-row-s">{{ day(s.at) }}<template v-if="s.verbs.length"> · {{ verbNames(s.verbs) }}</template><template v-if="s.expires_at"> · {{ t('c_personal.cns_until', { day: day(s.expires_at) }) }}</template></span>
                                </span>
                                <span class="frame-row-end">
                                    <span v-if="s.sound" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.cns_step_sound') }}</span>
                                    <span v-else class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.cns_step_broken') }}</span>
                                </span>
                            </li>
                        </ol>
                    </li>
                </ul>
            </section>

            <section class="frame-card" aria-labelledby="cns-new">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="cns-new">{{ t('c_personal.cns_new_title') }}</h2></div>
                <EmptyState v-if="!state.links.length" icon="users" :title="t('c_me.cns_no_links_title')" :body="t('c_personal.cns_no_links')">
                    <Link :href="linksHref" class="btn btn--ghost btn--sm">{{ t('c_personal.cns_links_page') }}</Link>
                </EmptyState>
                <form v-else class="me-form" @submit.prevent="share">
                    <p class="frame-row-s">{{ t('c_personal.cns_new_note') }}</p>
                    <div class="me-form-pair">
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
                    </div>
                    <fieldset class="me-seg">
                        <legend>{{ t('c_personal.cns_verbs_legend') }}</legend>
                        <CheckboxField v-for="v in state.verbs" :key="v" :model-value="draft.verbs.includes(v)" @update:model-value="on => draft.verbs = on ? [...draft.verbs, v] : draft.verbs.filter(x => x !== v)">{{ t(`c_personal.cns_verb_${v}`) }}</CheckboxField>
                    </fieldset>
                    <Field :label="t('c_personal.cns_how_long')"><template #control="{ id }">
                        <select :id="id" v-model="draft.days" class="select">
                            <option value="">{{ t('c_personal.cns_days_none') }}</option>
                            <option v-for="d in DAYS" :key="d" :value="d">{{ t(`c_personal.cns_days_${d}`) }}</option>
                        </select>
                    </template></Field>
                    <div><Btn variant="primary" type="submit" :disabled="busy || !canShare">{{ t('c_personal.cns_share') }}</Btn></div>
                </form>
            </section>

            <!-- lane linked-shares (W-0617): one calendar, note or file shared with a person on a linked node -->
            <LinkedShares manage @shared="call('/list', 'GET')" />
        </template>
        </template>
    </MePage>
</template>

<style scoped>
/* A row of a share: its edit form and its history take the whole width under the row. */
.cns-row { flex-wrap: wrap; }
.cns-wide { flex-basis: 100%; }
</style>
