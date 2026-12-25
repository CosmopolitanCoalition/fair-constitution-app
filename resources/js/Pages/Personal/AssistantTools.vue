<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * The assistant tools page (W-0525). It lists every tool the assistant has, in plain words:
 * what it does, what it reads, what it changes, and whether it asks first.
 * A person switches a tool or a whole toolkit for their own assistant. The head of a household
 * switches it for the household's shared display. The node operator forbids it for everyone.
 * The node comes first, then the household, then the person.
 * The page also says what the node allows for each tool right now, and lists the requests it refused.
 * This is the one tools page: /node/assistant and /node/assistant/tools lead here (W-0579). The model
 * that answers is chosen on the Assistant keys page, and the rights per store on the datastores page.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { pageHref } from '@/registry/surfaces.js';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { draftChip, draftPhrases, dryView } from '@/lib/toolDrafts.js'; // work row W-0525: the dry run and the drafted tools
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    toolkits: Array, tools: Array, households: Array, can_node: Boolean,
    // What the permission check says right now for the signed-in person, by tool id.
    access: { type: Object, default: () => ({}) },
    // The tool sets the person holds right now.
    held_toolkits: { type: Array, default: () => [] },
    // The newest requests the node refused for this person.
    refusals: { type: Array, default: () => [] },
    // The shared stores this person sets the policy of, as a household head or an organization officer (W-0522).
    store_policies: { type: Array, default: () => [] },
    // Work row W-0525: the drafted tools of the person, the routines a draft can start, and the most phrases of a draft.
    drafts: { type: Array, default: () => [] },
    draft_routines: { type: Array, default: () => [] },
    draft_max_phrases: { type: Number, default: 5 },
});
const { t } = useI18n();
const state = ref({ toolkits: props.toolkits, tools: props.tools, households: props.households, access: props.access, held_toolkits: props.held_toolkits, refusals: props.refusals });
const busy = ref(false), error = ref(''), notice = ref('');
// Who the switches on the page are for: "me", "node", or the id of a household this person heads.
const scope = ref('me');
const home = computed(() => state.value.households.find(h => h.id === scope.value) || null);
// Lane R1b: a tool that is not built is not listed. A kit with no built tool is not listed.
const toolsOf = kit => state.value.tools.filter(x => x.toolkit === kit.id && x.status !== 'not_built');
const kitsShown = computed(() => state.value.toolkits.filter(k => toolsOf(k).length));

// Is the toolkit switch on, for the owner chosen above?
const kitOn = kit => {
    if (scope.value === 'node') return !kit.node_off;
    if (home.value) return !home.value.toolkits_off.includes(kit.id);
    return !kit.mine_off;
};
// Is the tool switch on, for the owner chosen above?
const toolOn = x => {
    if (scope.value === 'node') return !x.node_off;
    if (home.value) return !home.value.tools_off.includes(x.id);
    return !x.mine_off;
};
// The node's limit locks the switch for everyone but the operator's own node view.
const kitLocked = kit => scope.value !== 'node' && kit.node_off;
const toolLocked = x => scope.value !== 'node' && (x.node_off || state.value.toolkits.find(k => k.id === x.toolkit)?.node_off);
// Why a tool does not run for this person right now, in one sentence. Empty when it runs.
const why = x => {
    if (x.status === 'not_built') return t('c_personal.tcs_why_not_built');
    if (!x.kit_on) return t('c_personal.tcs_why_kit');
    if (toolLocked(x) || (scope.value === 'node' && !toolOn(x))) return t('c_personal.tcs_why_node');
    if (scope.value === 'me' && !x.on) return t('c_personal.tcs_why_mine');
    return '';
};

// The server gives a refusal as a reason code. The sentence shown is the translated one.
const REASONS = ['switched-off', 'kit-off', 'role-not-held', 'not-a-member', 'guest-read-only', 'guest-not-shared', 'owner-policy-not-set', 'community-read-only', 'vault-is-never-read', 'not-built'];
// The reasons of the datastore policy (W-0522).
const POLICY_REASONS = ['not-an-org-member', 'not-a-resident', 'owner-not-shared', 'relationship-ended', 'sealed-until-released', 'former-read-only'];
const refusedWhy = reason => {
    if (POLICY_REASONS.includes(reason)) return t('c_personal.rrl_why_' + reason.replaceAll('-', '_'));
    if ((reason || '').startsWith('missing-right')) return t('c_personal.apm_why_missing_right');
    if (reason === 'node-forbids') return t('c_personal.pmg_why_node_forbids');
    if (reason === 'household-off') return t('c_personal.pmg_why_household_off');
    return t('c_personal.apm_why_' + (REASONS.includes(reason) ? reason : 'not-built').replaceAll('-', '_'));
};
// The answer of the permission check for one tool. It is shown for the person's own assistant only.
const now = x => (scope.value === 'me' ? state.value.access?.[x.id] || null : null);
const toolName = id => state.value.tools.find(x => x.id === id)?.name || id || t('c_personal.apm_no_tool');
const when = at => { const d = new Date(at); return Number.isNaN(d.getTime()) ? at : lf.dateTime(d); };
// The name of a tool set the person holds now.
const kitName = k => (k === 'legislature' ? t('c_personal.rrl_kit_legislature') : t('c_personal.apm_kit_' + k));

// The shared stores this person sets the policy of. Each row is saved on its own.
const owners = ref(props.store_policies.map(o => ({ ...o, stores: o.stores.map(s => ({ ...s })) })));
async function savePolicy(owner, s) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const body = { owner_kind: owner.kind, owner_id: owner.id, store: s.id, audience: s.audience, after: s.after, released: s.after === 'sealed' && !!s.released };
        const r = await csrfFetch('/settings/tools/store-policy', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        owners.value = (j.store_policies || []).map(o => ({ ...o, stores: o.stores.map(x => ({ ...x })) }));
        state.value = { ...state.value, refusals: j.refusals || state.value.refusals };
        notice.value = t('c_personal.tcs_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// Work row W-0525: the dry run of one tool. It shows what the tool would do now. It changes nothing and files no card.
const trying = ref(''), tryValues = ref({}), tried = ref(null);
function openTry(x) {
    tried.value = null;
    if (trying.value === x.id) { trying.value = ''; return; }
    trying.value = x.id;
    tryValues.value = Object.fromEntries((x.args || []).map(a => [a.name, a.type === 'flag' ? false : '']));
}
async function dryRun(x) {
    busy.value = true; error.value = ''; notice.value = ''; tried.value = null;
    try {
        const values = Object.fromEntries(Object.entries(tryValues.value).filter(([, v]) => v !== '' && v !== false && v !== null));
        const r = await csrfFetch('/settings/tools/dry', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ id: x.id, values }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        tried.value = dryView(j.dry);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// Work row W-0525: the drafted tools. A draft is inactive until the owner approves the request to publish it.
const drafts = ref(props.drafts);
const draftForm = ref({ name: '', does: '', routine_id: '', phrases: '' });
async function draftCall(url, method, body = null) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        drafts.value = j.drafts || [];
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function saveDraft() {
    const j = await draftCall('/settings/tools/drafts', 'POST', { ...draftForm.value, phrases: draftPhrases(draftForm.value.phrases, props.draft_max_phrases) });
    if (j) { draftForm.value = { name: '', does: '', routine_id: '', phrases: '' }; notice.value = t('c_personal.tdr_drafted'); }
}
async function askPublish(d) { if (await draftCall(`/settings/tools/drafts/${d.id}/publish`, 'POST')) notice.value = t('c_personal.tdr_asked'); }
async function withdraw(d) { if (await draftCall(`/settings/tools/drafts/${d.id}`, 'DELETE')) notice.value = t('c_personal.tcs_saved'); }

// A refused or failed switch puts the checkbox back, so the page never shows a state that was not saved.
async function flip(kind, id, on, box = null) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const body = { scope: home.value ? 'household' : scope.value, household_id: home.value?.id || null, kind, id, on };
        const r = await csrfFetch('/settings/tools/switch', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { toolkits: j.toolkits, tools: j.tools, households: j.households, access: j.access || {}, held_toolkits: j.held_toolkits || [], refusals: j.refusals || [] };
        notice.value = t('c_personal.tcs_saved');
    } catch (e) { error.value = e.message; if (box) box.checked = !on; } finally { busy.value = false; }
}
</script>

<template>
    <MePage settings :title="t('c_personal.tcs_title')">
        <template #intro>{{ t('c_personal.tcs_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="tcs-who">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="tcs-who">{{ t('c_personal.tcs_who') }}</h2></div>
            <div class="me-form">
                <Field :label="t('c_personal.tcs_who_label')"><template #control="{ id }">
                    <select :id="id" v-model="scope" :disabled="busy" class="select">
                        <option value="me">{{ t('c_personal.tcs_who_me') }}</option>
                        <option v-for="h in state.households" :key="h.id" :value="h.id">{{ t('c_personal.tcs_who_household', { name: h.name }) }}</option>
                        <option v-if="can_node" value="node">{{ t('c_personal.tcs_who_node') }}</option>
                    </select>
                </template></Field>
            </div>
            <p class="frame-row-s">{{ scope === 'node' ? t('c_personal.tcs_who_node_note') : home ? t('c_personal.tcs_who_household_note') : t('c_personal.tcs_who_me_note') }}</p>
            <p class="frame-row-s">{{ t('c_personal.tcs_order') }}</p>
            <!-- W-0579: the pages the former /node/assistant page led to. -->
            <div class="frame-card-foot">
                <Link :href="pageHref('assistant-keys')" class="btn btn--ghost btn--sm">{{ t('c_personal.tcs_go_model') }}</Link>
                <Link :href="pageHref('node-data')" class="btn btn--ghost btn--sm">{{ t('c_personal.tcs_go_rights') }}</Link>
                <Link :href="pageHref('node-assistant-start')" class="btn btn--ghost btn--sm">{{ t('c_personal.afl_start_link') }}</Link>
                <Link :href="pageHref('node-assistant-shared')" class="btn btn--ghost btn--sm">{{ t('c_personal.afl_shared_link') }}</Link>
            </div>
        </section>

        <EmptyState v-if="!kitsShown.length" icon="sparkles" :title="t('c_me.at_none')" :body="t('c_me.at_none_body')" />

        <section v-for="kit in kitsShown" :key="kit.id" class="frame-card" :aria-labelledby="`tcs-kit-${kit.id}`">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 :id="`tcs-kit-${kit.id}`">{{ kit.name }}</h2></div>
            <p class="frame-row-s">{{ kit.note }}</p>
            <div class="frame-row at-kit">
                <div class="me-row-check">
                    <CheckboxField :model-value="kitOn(kit) && !kitLocked(kit)" :disabled="busy || kitLocked(kit)" @change="flip('toolkit', kit.id, $event.target.checked, $event.target)"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.tcs_kit_switch', { name: kit.name }) }}</span></span></CheckboxField>
                </div>
                <span v-if="kitLocked(kit)" class="frame-row-end"><span class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.tcs_kit_locked') }}</span></span>
            </div>

            <ul class="frame-list">
                <li v-for="x in toolsOf(kit)" :key="x.id" class="frame-row at-tool">
                    <div class="me-row-check">
                        <CheckboxField :model-value="toolOn(x) && !toolLocked(x)" :disabled="busy || toolLocked(x)" :aria-label="t('c_personal.tcs_tool_switch', { name: x.name })" @change="flip('tool', x.id, $event.target.checked, $event.target)">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ x.name }}</span>
                                <span class="frame-row-s">{{ x.does }}</span>
                            </span>
                        </CheckboxField>
                    </div>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="x.status === 'built' ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="x.status === 'built' ? 'check' : 'alert-triangle'" size="sm" />{{ t(`c_personal.tcs_status_${x.status}`) }}</span>
                        <span v-if="x.needs_approval" class="frame-chip frame-chip--info"><Icon name="shield" size="sm" />{{ t('c_personal.tcs_asks_yes') }}</span>
                        <span v-if="now(x)" class="frame-chip" :class="now(x).allowed ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="now(x).allowed ? 'check' : 'x'" size="sm" />{{ now(x).allowed ? t('c_personal.apm_allowed') : t('c_personal.apm_refused') }}</span>
                    </span>
                    <dl class="at-facts">
                        <div><dt>{{ t('c_personal.tcs_reads') }}</dt><dd>{{ x.reads }}</dd></div>
                        <div><dt>{{ t('c_personal.tcs_writes') }}</dt><dd>{{ x.writes }}</dd></div>
                        <div v-if="!x.needs_approval"><dt>{{ t('c_personal.tcs_asks') }}</dt><dd>{{ t('c_personal.tcs_asks_no') }}</dd></div>
                    </dl>
                    <p v-if="now(x) && !now(x).allowed" class="at-why frame-row-s" role="note">{{ refusedWhy(now(x).reason) }}</p>
                    <p v-else-if="!now(x) && why(x)" class="at-why frame-row-s" role="note">{{ why(x) }}</p>
                    <!-- Work row W-0525: the dry run of this tool, for the person's own assistant. -->
                    <div v-if="scope === 'me'" class="at-try">
                        <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="trying === x.id" @click="openTry(x)">{{ t('c_personal.tdr_try', { name: x.name }) }}</Btn>
                        <form v-if="trying === x.id" class="me-form at-try-form" @submit.prevent="dryRun(x)">
                            <p class="frame-row-s">{{ t('c_personal.tdr_try_note') }}</p>
                            <template v-for="a in (x.args || [])" :key="a.name">
                                <CheckboxField v-if="a.type === 'flag'" v-model="tryValues[a.name]" :disabled="busy">{{ a.label }}</CheckboxField>
                                <Field v-else :label="a.label"><template #control="{ id }">
                                    <select v-if="a.type === 'choice'" :id="id" v-model="tryValues[a.name]" :disabled="busy" class="select">
                                        <option value="">{{ t('c_personal.tdr_no_value') }}</option>
                                        <option v-for="o in a.options" :key="o" :value="o">{{ o }}</option>
                                    </select>
                                    <input v-else :id="id" v-model="tryValues[a.name]" :type="a.type === 'integer' ? 'number' : 'text'" :min="a.min" :max="a.max" :disabled="busy" class="input" autocomplete="off">
                                </template></Field>
                            </template>
                            <Btn variant="primary" size="sm" type="submit" :disabled="busy">{{ t('c_personal.tdr_run') }}</Btn>
                            <div v-if="tried && tried.tool === x.id" class="at-tried" role="status">
                                <span class="frame-chip" :class="'frame-chip--' + tried.tone"><Icon :name="tried.icon" size="sm" />{{ t('c_personal.tdr_out_' + tried.outcome) }}</span>
                                <p v-if="tried.outcome === 'would_change'">{{ tried.asksFirst ? t('c_personal.tdr_would_ask') : t('c_personal.tdr_would_act') }}</p>
                                <p v-if="tried.said" class="at-said">{{ tried.said }}</p>
                                <p v-if="tried.values.length" class="frame-row-s">{{ t('c_personal.tdr_values', { values: listText(tried.values) }) }}</p>
                            </div>
                        </form>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Work row W-0525: the drafted tools of the person. A draft is inactive until the owner approves it. -->
        <section v-if="scope === 'me'" class="frame-card" aria-labelledby="tdr-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 id="tdr-title">{{ t('c_personal.tdr_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.tdr_intro') }}</p>
            <EmptyState v-if="!drafts.length" icon="sparkles" :title="t('c_personal.tdr_none')" />
            <ul v-else class="frame-list">
                <li v-for="d in drafts" :key="d.id" class="frame-row at-tool" :data-draft-state="d.state">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ d.name }}</span>
                        <span class="frame-row-s">{{ d.does }}</span>
                        <span class="frame-row-s">{{ d.routine ? t('c_personal.tdr_starts', { routine: d.routine }) : t('c_personal.tdr_routine_gone') }} · {{ t('c_personal.tdr_phrases', { phrases: listText(d.phrases) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="'frame-chip--' + draftChip(d.state).tone"><Icon :name="draftChip(d.state).icon" size="sm" />{{ t('c_personal.tdr_state_' + draftChip(d.state).state) }}</span>
                        <Btn v-if="d.state === 'inactive' || d.state === 'withdrawn'" variant="primary" size="sm" :disabled="busy || !d.routine" @click="askPublish(d)">{{ t('c_personal.tdr_publish', { name: d.name }) }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="withdraw(d)">{{ d.state === 'active' ? t('c_personal.tdr_withdraw', { name: d.name }) : t('c_personal.tdr_remove', { name: d.name }) }}</Btn>
                    </span>
                    <p v-if="d.state === 'waiting'" class="at-why frame-row-s" role="note">{{ t('c_personal.tdr_waiting_note') }}</p>
                </li>
            </ul>
            <h3>{{ t('c_personal.tdr_new') }}</h3>
            <p v-if="!draft_routines.length" class="frame-row-s">{{ t('c_personal.tdr_need_routine') }}</p>
            <form v-else class="me-form" @submit.prevent="saveDraft">
                <Field :label="t('c_personal.tdr_f_name')"><template #control="{ id }"><input :id="id" v-model="draftForm.name" class="input" maxlength="60" required :disabled="busy" autocomplete="off"></template></Field>
                <Field :label="t('c_personal.tdr_f_does')"><template #control="{ id }"><input :id="id" v-model="draftForm.does" class="input" maxlength="200" required :disabled="busy" autocomplete="off"></template></Field>
                <Field :label="t('c_personal.tdr_f_routine')"><template #control="{ id }">
                    <select :id="id" v-model="draftForm.routine_id" class="select" required :disabled="busy">
                        <option value="" disabled>{{ t('c_personal.tdr_f_pick') }}</option>
                        <option v-for="r in draft_routines" :key="r.id" :value="r.id">{{ r.name }}</option>
                    </select>
                </template></Field>
                <Field :label="t('c_personal.tdr_f_phrases', { n: draft_max_phrases })"><template #control="{ id }"><input :id="id" v-model="draftForm.phrases" class="input" maxlength="420" required :disabled="busy" autocomplete="off"></template></Field>
                <Btn variant="primary" size="sm" type="submit" :disabled="busy">{{ t('c_personal.tdr_save') }}</Btn>
            </form>
        </section>

        <section class="frame-card" aria-labelledby="tcs-now">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="shield" size="sm" /></span><h2 id="tcs-now">{{ t('c_personal.apm_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.apm_intro') }}</p>
            <div v-if="state.held_toolkits.length" class="at-held">
                <strong>{{ t('c_personal.apm_toolkits') }}</strong>
                <span v-for="k in state.held_toolkits" :key="k" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ kitName(k) }}</span>
            </div>
            <h3>{{ t('c_personal.apm_refusals') }}</h3>
            <EmptyState v-if="!state.refusals.length" icon="check" :title="t('c_personal.apm_refusals_none')" />
            <SortedRows v-else :rows="state.refusals" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="me-table">
                <thead><tr><SortTh :sort="tableSort" col="at" scope="col">{{ t('c_personal.apm_col_when') }}</SortTh><SortTh :sort="tableSort" col="tool" :value="(r) => (r.tool ? toolName(r.tool) : r.store)" scope="col">{{ t('c_personal.apm_col_what') }}</SortTh><SortTh :sort="tableSort" col="reason" :value="(r) => refusedWhy(r.reason)" scope="col">{{ t('c_personal.apm_col_why') }}</SortTh></tr></thead>
                <tbody>
                    <tr v-for="(r, i) in sortedRows" :key="i">
                        <td :data-label="t('c_personal.apm_col_when')">{{ when(r.at) }}</td>
                        <td :data-label="t('c_personal.apm_col_what')">{{ r.tool ? toolName(r.tool) : (r.store || t('c_personal.apm_no_tool')) }}</td>
                        <td :data-label="t('c_personal.apm_col_why')">{{ refusedWhy(r.reason) }}<template v-if="r.owner"> {{ t('c_personal.rrl_refusal_owner', { name: r.owner }) }}</template></td>
                    </tr>
                </tbody>
            </table></SortedRows>
        </section>

        <section v-if="owners.length" class="frame-card" aria-labelledby="rrl-policy">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="rrl-policy">{{ t('c_personal.rrl_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.rrl_intro') }}</p>
            <div v-for="o in owners" :key="o.kind + o.id" class="at-owner">
                <h3>{{ t('c_personal.rrl_owner_' + (['household', 'community'].includes(o.kind) ? o.kind : 'organization'), { name: o.name }) }}</h3>
                <ul class="frame-list">
                    <li v-for="s in o.stores" :key="s.id" class="frame-row at-store">
                        <span class="frame-row-main"><span class="frame-row-t">{{ s.name }}</span></span>
                        <div class="me-form-pair at-store-form">
                            <Field :label="t('c_personal.rrl_audience')"><template #control="{ id }">
                                <select :id="id" v-model="s.audience" :disabled="busy" class="select">
                                    <option value="members">{{ t('c_personal.rrl_audience_members') }}</option>
                                    <option value="officers">{{ o.kind === 'household' ? t('c_personal.rrl_audience_head') : (o.kind === 'community' ? t('c_personal.rrl_audience_representatives') : t('c_personal.rrl_audience_officers')) }}</option>
                                    <option value="nobody">{{ t('c_personal.rrl_audience_nobody') }}</option>
                                </select>
                            </template></Field>
                            <Field :label="t('c_personal.rrl_after')"><template #control="{ id }">
                                <select :id="id" v-model="s.after" :disabled="busy" class="select">
                                    <option value="drop">{{ t('c_personal.rrl_after_drop') }}</option>
                                    <option value="read_only">{{ t('c_personal.rrl_after_read_only') }}</option>
                                    <option value="sealed">{{ t('c_personal.rrl_after_sealed') }}</option>
                                </select>
                            </template></Field>
                        </div>
                        <span class="frame-row-end">
                            <CheckboxField v-if="s.after === 'sealed'" v-model="s.released" :disabled="busy">{{ t('c_personal.rrl_released') }}</CheckboxField>
                            <Btn variant="primary" size="sm" :disabled="busy" @click="savePolicy(o, s)">{{ t('c_personal.rrl_save', { name: s.name }) }}</Btn>
                        </span>
                    </li>
                </ul>
            </div>
        </section>
    </MePage>
</template>

<style scoped>
/* A tool row: the switch and its chips on one line, then what it reads and changes, then why it does not run. */
.at-tool, .at-store { flex-wrap: wrap; }
.at-facts, .at-why, .at-store-form, .at-try { flex-basis: 100%; margin: 0; }
.at-try-form { margin-block-start: var(--space-2); }
.at-tried { display: grid; gap: var(--space-1); }
.at-tried p { margin: 0; }
.at-said { overflow-wrap: anywhere; white-space: pre-line; }
.at-facts { display: grid; gap: var(--space-1) var(--space-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); font-size: var(--text-sm); }
.at-facts dt { font-weight: 600; }
.at-facts dd { margin: 0; color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.at-held { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.at-owner { display: grid; gap: var(--space-2); }
</style>
