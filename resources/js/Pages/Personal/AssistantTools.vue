<script setup>
/**
 * The assistant tools page (W-0525). It lists every tool the assistant has, in plain words:
 * what it does, what it reads, what it changes, and whether it asks first.
 * A person switches a tool or a whole toolkit for their own assistant. The head of a household
 * switches it for the household's shared display. The node operator forbids it for everyone.
 * The node comes first, then the household, then the person.
 * The page also says what the node allows for each tool right now, and lists the requests it refused.
 * This is the one tools page: /node/assistant/tools leads here.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Btn from '@/Components/Ui/Btn.vue';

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
});
const { t } = useI18n();
const state = ref({ toolkits: props.toolkits, tools: props.tools, households: props.households, access: props.access, held_toolkits: props.held_toolkits, refusals: props.refusals });
const busy = ref(false), error = ref(''), notice = ref('');
// Who the switches on the page are for: "me", "node", or the id of a household this person heads.
const scope = ref('me');
const home = computed(() => state.value.households.find(h => h.id === scope.value) || null);
const toolsOf = kit => state.value.tools.filter(x => x.toolkit === kit.id);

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
const POLICY_REASONS = ['not-an-org-member', 'owner-not-shared', 'relationship-ended', 'sealed-until-released', 'former-read-only'];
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
const when = at => { const d = new Date(at); return Number.isNaN(d.getTime()) ? at : d.toLocaleString(); };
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

        <section class="app-setting-card" aria-labelledby="tcs-who">
            <h3 id="tcs-who">{{ t('c_personal.tcs_who') }}</h3>
            <Field :label="t('c_personal.tcs_who_label')"><template #control="{ id }">
                <select :id="id" v-model="scope" :disabled="busy" class="select">
                    <option value="me">{{ t('c_personal.tcs_who_me') }}</option>
                    <option v-for="h in state.households" :key="h.id" :value="h.id">{{ t('c_personal.tcs_who_household', { name: h.name }) }}</option>
                    <option v-if="can_node" value="node">{{ t('c_personal.tcs_who_node') }}</option>
                </select>
            </template></Field>
            <p class="muted">{{ scope === 'node' ? t('c_personal.tcs_who_node_note') : home ? t('c_personal.tcs_who_household_note') : t('c_personal.tcs_who_me_note') }}</p>
            <p class="muted">{{ t('c_personal.tcs_order') }}</p>
        </section>

        <section v-for="kit in state.toolkits" :key="kit.id" class="app-setting-card" :aria-labelledby="`tcs-kit-${kit.id}`">
            <h3 :id="`tcs-kit-${kit.id}`">{{ kit.name }}</h3>
            <p class="muted">{{ kit.note }}</p>
            <CheckboxField :model-value="kitOn(kit) && !kitLocked(kit)" :disabled="busy || kitLocked(kit)" @change="flip('toolkit', kit.id, $event.target.checked, $event.target)">{{ t('c_personal.tcs_kit_switch', { name: kit.name }) }}</CheckboxField>
            <p v-if="kitLocked(kit)" class="muted">{{ t('c_personal.tcs_kit_locked') }}</p>

            <ul class="tcs-tools">
                <li v-for="x in toolsOf(kit)" :key="x.id">
                    <h4>{{ x.name }} <span class="settings-pill" :class="{ 'settings-pill--ok': x.status === 'built' }">{{ t(`c_personal.tcs_status_${x.status}`) }}</span></h4>
                    <p>{{ x.does }}</p>
                    <dl>
                        <dt>{{ t('c_personal.tcs_reads') }}</dt><dd>{{ x.reads }}</dd>
                        <dt>{{ t('c_personal.tcs_writes') }}</dt><dd>{{ x.writes }}</dd>
                        <dt>{{ t('c_personal.tcs_asks') }}</dt><dd>{{ x.needs_approval ? t('c_personal.tcs_asks_yes') : t('c_personal.tcs_asks_no') }}</dd>
                        <template v-if="now(x)">
                            <dt>{{ t('c_personal.apm_now') }}</dt>
                            <dd>
                                <StatusBadge :tone="now(x).allowed ? 'success' : 'neutral'">{{ now(x).allowed ? t('c_personal.apm_allowed') : t('c_personal.apm_refused') }}</StatusBadge>
                                <span v-if="!now(x).allowed"> {{ refusedWhy(now(x).reason) }}</span>
                            </dd>
                        </template>
                    </dl>
                    <CheckboxField :model-value="toolOn(x) && !toolLocked(x)" :disabled="busy || toolLocked(x)" @change="flip('tool', x.id, $event.target.checked, $event.target)">{{ t('c_personal.tcs_tool_switch', { name: x.name }) }}</CheckboxField>
                    <p v-if="!now(x) && why(x)" class="muted" role="note">{{ why(x) }}</p>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="tcs-now">
            <h3 id="tcs-now">{{ t('c_personal.apm_title') }}</h3>
            <p class="muted">{{ t('c_personal.apm_intro') }}</p>
            <p v-if="state.held_toolkits.length"><strong>{{ t('c_personal.apm_toolkits') }}</strong>
                <StatusBadge v-for="k in state.held_toolkits" :key="k" tone="success">{{ kitName(k) }}</StatusBadge>
            </p>
            <h4>{{ t('c_personal.apm_refusals') }}</h4>
            <p v-if="!state.refusals.length" class="muted">{{ t('c_personal.apm_refusals_none') }}</p>
            <div v-else class="tcs-scroll">
                <table class="psa-table me-table">
                    <thead><tr><th scope="col">{{ t('c_personal.apm_col_when') }}</th><th scope="col">{{ t('c_personal.apm_col_what') }}</th><th scope="col">{{ t('c_personal.apm_col_why') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="(r, i) in state.refusals" :key="i">
                            <td :data-label="t('c_personal.apm_col_when')">{{ when(r.at) }}</td>
                            <td :data-label="t('c_personal.apm_col_what')">{{ r.tool ? toolName(r.tool) : (r.store || t('c_personal.apm_no_tool')) }}</td>
                            <td :data-label="t('c_personal.apm_col_why')">{{ refusedWhy(r.reason) }}<template v-if="r.owner"> {{ t('c_personal.rrl_refusal_owner', { name: r.owner }) }}</template></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="owners.length" class="app-setting-card" aria-labelledby="rrl-policy">
            <h3 id="rrl-policy">{{ t('c_personal.rrl_title') }}</h3>
            <p class="muted">{{ t('c_personal.rrl_intro') }}</p>
            <div v-for="o in owners" :key="o.kind + o.id" class="rrl-owner">
                <h4>{{ o.kind === 'household' ? t('c_personal.rrl_owner_household', { name: o.name }) : t('c_personal.rrl_owner_organization', { name: o.name }) }}</h4>
                <ul class="tcs-tools">
                    <li v-for="s in o.stores" :key="s.id">
                        <p><strong>{{ s.name }}</strong></p>
                        <Field :label="t('c_personal.rrl_audience')"><template #control="{ id }">
                            <select :id="id" v-model="s.audience" :disabled="busy" class="select">
                                <option value="members">{{ t('c_personal.rrl_audience_members') }}</option>
                                <option value="officers">{{ o.kind === 'household' ? t('c_personal.rrl_audience_head') : t('c_personal.rrl_audience_officers') }}</option>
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
                        <CheckboxField v-if="s.after === 'sealed'" v-model="s.released" :disabled="busy">{{ t('c_personal.rrl_released') }}</CheckboxField>
                        <p><Btn variant="primary" :disabled="busy" @click="savePolicy(o, s)">{{ t('c_personal.rrl_save', { name: s.name }) }}</Btn></p>
                    </li>
                </ul>
            </div>
        </section>
    </MePage>
</template>

<style scoped>
.tcs-tools { padding: 0; list-style: none; }
.tcs-tools > li { margin-block: 1rem; padding-block-end: 1rem; border-block-end: 1px solid var(--gov-border); overflow-wrap: anywhere; }
.tcs-tools > li:last-child { border-block-end: 0; }
.tcs-tools dt { font-weight: 600; }
.tcs-tools dd { margin-inline-start: 0; margin-block-end: 0.5rem; }
.tcs-scroll { overflow-x: auto; }
</style>
