<script setup>
/**
 * Resource offers, on the Sharing page. The node owner offers part of the box: storage, backup
 * space, a shared model or a relay. A person with an approved link asks for part of an offer.
 * The chart shows the links of this node as lines. The lists come from /node/offers.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const emit = defineEmits(['links-changed']);
const { t } = useI18n();
const state = ref({ ready: true, owner: false, resources: [], audience_kinds: [], measured_at: null, spare: {}, offers: [], available: [], uses: [], pools: [], allotments: [], members: [], audiences: { households: [], organizations: [], links: [] }, chart: { center: null, nodes: [] } });
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const blank = () => ({ resource: 'storage', amount: '', audience_kind: 'community', audience_id: '', link_ids: [], on: true });
const draft = ref(blank());
// One value is put into a list of ticked values, or taken out of it.
const tick = (list, value, on) => { const i = list.indexOf(value); if (on && i < 0) list.push(value); else if (!on && i >= 0) list.splice(i, 1); };
const edits = ref({}); // offer id -> the amount typed for it
const asks = ref({}); // offer id and link id -> the amount typed for it
const shares = ref({}); // resource and link id -> the amount typed for it
const picked = ref(''); // the link chosen in the chart
const ending = ref(''); // the link whose end button waits for a second press

// Disk is entered in GB and memory in MB. The node keeps bytes.
const STEP = { disk: 1073741824, memory: 1048576 };
const baseOf = id => state.value.resources.find(r => r.id === id)?.base || 'disk';
const unit = base => t(base === 'memory' ? 'c_personal.rso_unit_mb' : 'c_personal.rso_unit_gb');
const toBytes = (value, base) => Math.round(Number(value) * STEP[base]);
const fromBytes = (bytes, base) => Math.round((Number(bytes) / STEP[base]) * 10) / 10;
const size = (bytes, base) => `${fromBytes(bytes, base)} ${unit(base)}`;
const tone = s => ({ asked: 'warning', accepted: 'success', refused: 'danger' }[s] || 'neutral');
const scopeNames = list => (list || []).map(s => t(`c_personal.jrq_scope_${s}`)).join(', ');

const draftBase = computed(() => baseOf(draft.value.resource));
const canOffer = computed(() => Number(draft.value.amount) > 0
    && (draft.value.audience_kind === 'community'
        || (draft.value.audience_kind === 'links' ? draft.value.link_ids.length > 0 : draft.value.audience_id !== '')));
const audienceList = computed(() => draft.value.audience_kind === 'household' ? state.value.audiences.households : state.value.audiences.organizations);
const audienceText = o => o.audience_kind === 'links'
    ? t('c_personal.rso_for_links', { n: o.audience_links })
    : t(`c_personal.rso_for_${o.audience_kind}`, { name: o.audience_label || '' });
const shareOf = (resource, linkId) => state.value.allotments.find(a => a.resource === resource && a.link_id === linkId)?.amount || 0;
const pooled = computed(() => state.value.pools.filter(p => p.pool > 0));

// The chart: this node in the middle, one circle per link around it.
const W = 640, H = 380, CX = W / 2, CY = H / 2;
const nodes = computed(() => {
    const list = state.value.chart.nodes || [];
    return list.map((n, i) => {
        const angle = (2 * Math.PI * i) / Math.max(1, list.length) - Math.PI / 2;
        const x = CX + Math.cos(angle) * 230, y = CY + Math.sin(angle) * 135;
        return { ...n, x, y, mx: (CX + x) / 2, my: (CY + y) / 2 };
    });
});
const chosen = computed(() => nodes.value.find(n => n.id === picked.value) || null);
const short = text => { const s = String(text || ''); return s.length > 22 ? `${s.slice(0, 21)}…` : s; };
const lineText = n => t(`c_personal.rso_line_${n.kind}`);
const sentence = n => t(`c_personal.rso_rel_${n.kind}_${n.my_side}`, { who: n.who, target: n.target });

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/offers${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
}
const offer = () => call('', 'POST', {
    resource: draft.value.resource, amount: toBytes(draft.value.amount, draftBase.value), audience_kind: draft.value.audience_kind,
    audience_id: ['household', 'organization'].includes(draft.value.audience_kind) ? draft.value.audience_id : null,
    link_ids: draft.value.audience_kind === 'links' ? draft.value.link_ids : [], on: draft.value.on,
}, t('c_personal.rso_saved')).then(() => { if (!error.value) draft.value = blank(); });
const flip = o => call(`/${o.id}`, 'POST', { on: !o.on }, o.on ? t('c_personal.rso_switched_off') : t('c_personal.rso_switched_on'));
const resize = o => call(`/${o.id}`, 'POST', { amount: toBytes(edits.value[o.id], o.base) }, t('c_personal.rso_saved')).then(() => { if (!error.value) delete edits.value[o.id]; });
const answer = (u, accept) => call(`/uses/${u.id}/decide`, 'POST', { accept }, accept ? t('c_personal.rso_accepted_done') : t('c_personal.rso_refused_done'));
const stop = u => call(`/uses/${u.id}/end`, 'POST', null, t('c_personal.rso_use_ended_done'));
const ask = a => call(`/${a.offer_id}/ask`, 'POST', { link_id: a.link_id, amount: toBytes(asks.value[`${a.offer_id} ${a.link_id}`], a.base) }, t('c_personal.rso_asked_done'))
    .then(() => { if (!error.value) delete asks.value[`${a.offer_id} ${a.link_id}`]; });
const allot = (p, m) => call('/allotments', 'POST', { resource: p.resource, link_id: m.link_id, amount: toBytes(shares.value[`${p.resource} ${m.link_id}`] || 0, p.base) }, t('c_personal.rso_saved'));

// Ending a link from the chart uses the same action as the links list.
async function endLink(n) {
    if (ending.value !== n.id) { ending.value = n.id; return; }
    ending.value = ''; busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/links/${n.id}/end`, { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        picked.value = '';
        emit('links-changed');
    } catch (e) { error.value = e.message; busy.value = false; return; }
    await call('', 'GET', null, t('c_personal.jrq_ended_done'));
}
function pick(n) { picked.value = picked.value === n.id ? '' : n.id; ending.value = ''; }
onMounted(() => call('', 'GET'));
</script>

<template>
    <section class="app-setting-card" aria-labelledby="rso-offers">
        <h2 id="rso-offers">{{ t('c_personal.rso_offers_title') }}</h2>
        <p>{{ t('c_personal.rso_offers_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="loaded && !state.ready" class="muted">{{ t('c_personal.rso_not_ready') }}</p>

        <template v-if="state.ready && loaded">
            <p v-if="!state.measured_at" class="muted">{{ t('c_personal.rso_not_measured') }}</p>
            <ul v-else class="settings-list">
                <li v-for="base in ['disk', 'memory']" :key="base">
                    <strong>{{ t(`c_personal.rso_base_${base}`) }}</strong>
                    <span v-if="state.spare[base] && state.spare[base].spare !== null">
                        {{ t('c_personal.rso_spare_line', { spare: size(state.spare[base].spare, base), offered: size(state.spare[base].offered, base), left: size(state.spare[base].left, base) }) }}
                    </span>
                    <span v-else class="muted"> {{ t('c_personal.rso_spare_unknown') }}</span>
                </li>
            </ul>

            <p v-if="!state.offers.length" class="muted">{{ t('c_personal.rso_offers_none') }}</p>
            <ul class="settings-list">
                <li v-for="o in state.offers" :key="o.id">
                    <p>
                        <strong>{{ t(`c_personal.rso_res_${o.resource}`) }}</strong> · {{ size(o.amount, o.base) }} · {{ audienceText(o) }}
                        <StatusBadge :tone="o.on ? 'success' : 'neutral'">{{ o.on ? t('c_personal.rso_on') : t('c_personal.rso_off') }}</StatusBadge>
                    </p>
                    <p class="muted">{{ t('c_personal.rso_used_line', { used: size(o.used, o.base), left: size(o.left, o.base) }) }}</p>
                    <div v-if="state.owner" class="cluster">
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="flip(o)">{{ o.on ? t('c_personal.rso_switch_off') : t('c_personal.rso_switch_on') }}</Btn>
                        <Field :label="t('c_personal.rso_new_amount', { unit: unit(o.base) })">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="edits[o.id]" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                        </Field>
                        <Btn variant="secondary" size="sm" :disabled="busy || !(Number(edits[o.id]) > 0)" @click="resize(o)">{{ t('c_personal.rso_save_amount') }}</Btn>
                    </div>
                    <ul v-if="o.requests.length" class="settings-list">
                        <li v-for="u in o.requests" :key="u.id">
                            <strong>{{ u.who }}</strong> · {{ size(u.amount, o.base) }}
                            <StatusBadge :tone="tone(u.status)">{{ t(`c_personal.rso_use_${u.status}`) }}</StatusBadge>
                            <span class="cluster">
                                <Btn variant="primary" size="sm" v-if="u.status === 'asked'" :disabled="busy" @click="answer(u, true)">{{ t('c_personal.rso_accept') }}</Btn>
                                <Btn variant="secondary" size="sm" v-if="u.status === 'asked'" :disabled="busy" @click="answer(u, false)">{{ t('c_personal.rso_refuse') }}</Btn>
                                <Btn variant="secondary" size="sm" v-if="u.status === 'accepted'" :disabled="busy" @click="stop(u)">{{ t('c_personal.rso_end_use') }}</Btn>
                            </span>
                        </li>
                    </ul>
                </li>
            </ul>

            <form v-if="state.owner" @submit.prevent="offer">
                <h3>{{ t('c_personal.rso_new_title') }}</h3>
                <p class="muted">{{ t('c_personal.rso_new_note') }}</p>
                <Field :label="t('c_personal.rso_what')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="draft.resource">
                        <option v-for="r in state.resources" :key="r.id" :value="r.id">{{ t(`c_personal.rso_res_${r.id}`) }}</option>
                    </select></template>
                </Field>
                <p class="muted">{{ t(`c_personal.rso_res_${draft.resource}_note`) }}</p>
                <Field :label="t('c_personal.rso_amount', { unit: unit(draftBase) })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="draft.amount" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.rso_who')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="draft.audience_kind">
                        <option v-for="k in state.audience_kinds" :key="k" :value="k">{{ t(`c_personal.rso_aud_${k}`) }}</option>
                    </select></template>
                </Field>
                <template v-if="['household', 'organization'].includes(draft.audience_kind)">
                    <Field v-if="audienceList.length" :label="t(`c_personal.rso_pick_${draft.audience_kind}`)">
                        <template #control="{ id }"><select :id="id" class="select" v-model="draft.audience_id">
                            <option value="">{{ t('c_personal.rso_pick_one') }}</option>
                            <option v-for="a in audienceList" :key="a.id" :value="a.id">{{ a.label }}</option>
                        </select></template>
                    </Field>
                    <p v-else class="muted">{{ t('c_personal.rso_no_audience') }}</p>
                </template>
                <fieldset v-if="draft.audience_kind === 'links'">
                    <legend>{{ t('c_personal.rso_pick_links') }}</legend>
                    <p v-if="!state.audiences.links.length" class="muted">{{ t('c_personal.rso_no_audience') }}</p>
                    <CheckboxField v-for="l in state.audiences.links" :key="l.id" :model-value="draft.link_ids.includes(l.id)" :value="l.id" @update:model-value="tick(draft.link_ids, l.id, $event)">{{ l.label }}</CheckboxField>
                </fieldset>
                <CheckboxField v-model="draft.on">{{ t('c_personal.rso_start_on') }}</CheckboxField>
                <Btn type="submit" variant="primary" :disabled="busy || !canOffer">{{ t('c_personal.rso_offer') }}</Btn>
            </form>
        </template>
    </section>

    <section v-if="state.ready && loaded && state.owner && pooled.length" class="app-setting-card" aria-labelledby="rso-pool">
        <h2 id="rso-pool">{{ t('c_personal.rso_pool_title') }}</h2>
        <p>{{ t('c_personal.rso_pool_intro') }}</p>
        <div v-for="p in pooled" :key="p.resource">
            <h3>{{ t(`c_personal.rso_res_${p.resource}`) }}</h3>
            <p class="muted">{{ t('c_personal.rso_pool_line', { pool: size(p.pool, p.base), allotted: size(p.allotted, p.base), left: size(p.left, p.base) }) }}</p>
            <p v-if="!state.members.length" class="muted">{{ t('c_personal.rso_no_members') }}</p>
            <ul class="settings-list">
                <li v-for="m in state.members" :key="m.link_id" class="cluster">
                    <strong>{{ m.who }}</strong>
                    <span class="muted">{{ shareOf(p.resource, m.link_id) ? t('c_personal.rso_share_now', { amount: size(shareOf(p.resource, m.link_id), p.base) }) : t('c_personal.rso_share_none') }}</span>
                    <Field :label="t('c_personal.rso_share', { unit: unit(p.base) })">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="shares[`${p.resource} ${m.link_id}`]" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                    </Field>
                    <Btn variant="secondary" size="sm" :disabled="busy" @click="allot(p, m)">{{ t('c_personal.rso_set_share') }}</Btn>
                </li>
            </ul>
        </div>
    </section>

    <section v-if="state.ready && loaded" class="app-setting-card" aria-labelledby="rso-uses">
        <h2 id="rso-uses">{{ t('c_personal.rso_uses_title') }}</h2>
        <p>{{ t('c_personal.rso_uses_intro') }}</p>
        <p v-if="!state.uses.length" class="muted">{{ t('c_personal.rso_uses_none') }}</p>
        <ul class="settings-list">
            <li v-for="u in state.uses" :key="u.id">
                <strong>{{ t(`c_personal.rso_res_${u.resource}`) }}</strong> · {{ size(u.amount, u.base) }}
                <span v-if="u.through" class="muted"> · {{ t('c_personal.rso_through', { name: u.through }) }}</span>
                <StatusBadge :tone="tone(u.status)">{{ t(`c_personal.rso_use_${u.status}`) }}</StatusBadge>
                <Btn variant="secondary" size="sm" v-if="u.can_end" :disabled="busy" @click="stop(u)">
                    {{ u.status === 'asked' ? t('c_personal.rso_take_back') : t('c_personal.rso_end_use') }}
                </Btn>
            </li>
        </ul>

        <h3>{{ t('c_personal.rso_available_title') }}</h3>
        <p v-if="!state.available.length" class="muted">{{ t('c_personal.rso_available_none') }}</p>
        <ul class="settings-list">
            <li v-for="a in state.available" :key="`${a.offer_id} ${a.link_id}`" class="cluster">
                <span><strong>{{ t(`c_personal.rso_res_${a.resource}`) }}</strong> · {{ t('c_personal.rso_left', { left: size(a.left, a.base) }) }} · {{ t('c_personal.rso_through', { name: a.through }) }}</span>
                <Field :label="t('c_personal.rso_amount', { unit: unit(a.base) })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="asks[`${a.offer_id} ${a.link_id}`]" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                </Field>
                <Btn variant="primary" size="sm" :disabled="busy || !(Number(asks[`${a.offer_id} ${a.link_id}`]) > 0)" @click="ask(a)">{{ t('c_personal.rso_ask') }}</Btn>
            </li>
        </ul>
    </section>

    <section v-if="state.ready && loaded" class="app-setting-card" aria-labelledby="rso-chart">
        <h2 id="rso-chart">{{ t('c_personal.rso_chart_title') }}</h2>
        <p>{{ t('c_personal.rso_chart_intro') }}</p>
        <p v-if="!nodes.length" class="muted">{{ t('c_personal.rso_chart_none') }}</p>
        <svg v-else class="rso-chart" :viewBox="`0 0 ${W} ${H}`" role="group" :aria-label="t('c_personal.rso_chart_title')">
            <g v-for="n in nodes" :key="n.id" class="rso-line" :class="{ picked: picked === n.id }" role="button" tabindex="0"
               :aria-pressed="picked === n.id" :aria-label="sentence(n)" @click="pick(n)" @keydown.enter.prevent="pick(n)" @keydown.space.prevent="pick(n)">
                <line :x1="CX" :y1="CY" :x2="n.x" :y2="n.y" />
                <!-- A wide line that cannot be seen, so the line is easy to press. -->
                <line class="hit" :x1="CX" :y1="CY" :x2="n.x" :y2="n.y" />
                <text class="edge" :x="n.mx" :y="n.my - 6" text-anchor="middle">{{ lineText(n) }}</text>
                <ellipse :cx="n.x" :cy="n.y" rx="78" ry="24" />
                <text :x="n.x" :y="n.y + 5" text-anchor="middle">{{ short(n.label) }}</text>
            </g>
            <ellipse class="center" :cx="CX" :cy="CY" rx="84" ry="28" />
            <text class="center-text" :x="CX" :y="CY + 5" text-anchor="middle">{{ short(state.chart.center || t('c_personal.rso_this_node')) }}</text>
        </svg>
        <ul v-if="nodes.length" class="settings-list">
            <li v-for="n in nodes" :key="n.id">{{ sentence(n) }}</li>
        </ul>
        <div v-if="chosen" class="rso-detail" role="region" :aria-label="t('c_personal.rso_detail_title')">
            <h3>{{ t('c_personal.rso_detail_title') }}</h3>
            <p>{{ sentence(chosen) }}</p>
            <p v-if="chosen.node" class="muted">{{ t('c_personal.jrq_other_node', { node: chosen.node }) }}</p>
            <p>{{ t('c_personal.jrq_allows', { scopes: scopeNames(chosen.scopes) }) }}</p>
            <p v-if="!chosen.uses.length" class="muted">{{ t('c_personal.rso_detail_no_use') }}</p>
            <ul v-else>
                <li v-for="u in chosen.uses" :key="u.resource">{{ t('c_personal.rso_detail_use', { what: t(`c_personal.rso_res_${u.resource}`), amount: size(u.amount, u.base) }) }}</li>
            </ul>
            <Btn variant="secondary" size="sm" v-if="chosen.can_end" :disabled="busy" @click="endLink(chosen)">
                {{ ending === chosen.id ? t('c_personal.jrq_end_sure') : t('c_personal.jrq_end') }}
            </Btn>
        </div>
    </section>
</template>

<style scoped>
.rso-chart { inline-size: 100%; max-inline-size: 44rem; block-size: auto; }
.rso-chart text { fill: var(--gov-fg); font-size: var(--text-sm); }
.rso-chart text.edge { font-size: var(--text-xs); }
.rso-chart ellipse { fill: var(--gov-surface-2); stroke: var(--gov-border); stroke-width: 1.5; }
.rso-chart ellipse.center { stroke: var(--gov-primary); stroke-width: 2; }
.rso-chart text.center-text { font-weight: var(--weight-semibold); }
.rso-line { cursor: pointer; }
.rso-line line { stroke: var(--gov-border); stroke-width: 2; }
.rso-line line.hit { stroke: transparent; stroke-width: 18; }
.rso-line.picked line:not(.hit), .rso-line.picked ellipse { stroke: var(--gov-primary); stroke-width: 3; }
.rso-line:focus-visible { outline: 2px solid var(--gov-primary); outline-offset: 2px; }
.rso-detail { border-block-start: 1px solid var(--gov-border); margin-block-start: .75rem; padding-block-start: .5rem; }
</style>
