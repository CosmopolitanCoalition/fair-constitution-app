<script setup>
/**
 * Lane profile-card (W-0679). The page "Profile card".
 *
 * Four parts. Whether other nodes can find the person by name. The contact details the person may
 * share in an exchange (never shown on the card). The outside links on the card, each with who
 * sees it and its proof. The contact exchanges with people on other nodes. The server decides
 * every rule. This page only sends the choices and shows the answer.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({
    ready: { type: Boolean, default: false },
    settings: { type: Object, default: () => ({}) },
    links: { type: Array, default: () => [] },
    kinds: { type: Array, default: () => [] },
    audiences: { type: Array, default: () => [] },
    groups: { type: Object, default: () => ({ households: [], organizations: [], circles: [] }) },
    card_url: { type: String, default: '' },
    profile_url: { type: String, default: '' },
    exchange: { type: Object, default: () => ({ links: [], exchanges: [], kinds: [] }) },
});
const { t } = useI18n();

const state = ref({ ...props });
const error = ref(''), notice = ref(''), busy = ref(false);
const contact = ref({
    contact_mail: props.settings.contact_mail || '',
    contact_phone: props.settings.contact_phone || '',
    contact_chat: props.settings.contact_chat || '',
});
const draft = ref({ kind: 'website', label: '', address: '', audience: 'public', audience_ref: '' });
// The kinds picked for each new request and each approval, by link or exchange id.
const picks = ref({});

const when = v => (v ? new Date(v).toLocaleDateString() : '');
const refsFor = audience => ({ household: state.value.groups.households, organization: state.value.groups.organizations, circle: state.value.groups.circles }[audience] || []);
const exchanges = computed(() => state.value.exchange?.exchanges || []);
const handleKinds = computed(() => state.value.exchange?.kinds || []);

function kindName(kind) {
    return kind.startsWith('link_') ? t('c_personal.pfc_handle_link', { kind: t(`c_personal.pfc_kind_${kind.slice(5)}`) }) : t(`c_personal.pfc_handle_${kind}`);
}
function proofText(link) {
    if (link.proof_state === 'proven') return t('c_personal.pfc_proof_proven', { date: when(link.proven_at) });
    if (link.proof_state === 'lapsed') return t('c_personal.pfc_proof_lapsed');
    if (link.proof_state === 'failed') return t('c_personal.pfc_proof_failed');
    return t('c_personal.pfc_proof_none');
}
function picked(id) {
    return picks.value[id] || [];
}
function toggle(id, kind) {
    const now = new Set(picked(id));
    now.has(kind) ? now.delete(kind) : now.add(kind);
    picks.value = { ...picks.value, [id]: [...now] };
}

async function send(url, method, body, done) {
    error.value = ''; notice.value = ''; busy.value = true;
    try {
        const r = await csrfFetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: body === null ? undefined : JSON.stringify(body),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.pfc_failed'));
        state.value = { ...state.value, ...j };
        notice.value = done;
        return true;
    } catch (e) {
        error.value = e.message;
        return false;
    } finally {
        busy.value = false;
    }
}

const setFindable = on => send('/settings/profile-card/settings', 'PUT', { findable: on }, on ? t('c_personal.pfc_findable_on_saved') : t('c_personal.pfc_findable_off_saved'));
const saveContact = () => send('/settings/profile-card/settings', 'PUT', contact.value, t('c_personal.pfc_saved'));
async function addLink() {
    const body = { ...draft.value, audience_ref: draft.value.audience_ref || null };
    if (await send('/settings/profile-card/links', 'POST', body, t('c_personal.pfc_link_added'))) {
        draft.value = { kind: 'website', label: '', address: '', audience: 'public', audience_ref: '' };
    }
}
const removeLink = link => window.confirm(t('c_personal.pfc_remove_confirm')) && send(`/settings/profile-card/links/${link.id}`, 'DELETE', null, t('c_personal.pfc_link_removed'));
const setAudience = (link, audience, ref) => send(`/settings/profile-card/links/${link.id}`, 'PATCH', { audience, audience_ref: ref || null }, t('c_personal.pfc_saved'));
const setRecheck = (link, on) => send(`/settings/profile-card/links/${link.id}`, 'PATCH', { recheck: on }, t('c_personal.pfc_saved'));
const check = link => send(`/settings/profile-card/links/${link.id}/check`, 'POST', null, t('c_personal.pfc_check_started'));
const refresh = () => send('/settings/profile-card/data', 'GET', null, '');
const ask = link => send('/settings/profile-card/exchanges', 'POST', { link_id: link.id, kinds: picked(link.id) }, t('c_personal.pfc_ex_asked'));
const approve = ex => send(`/settings/profile-card/exchanges/${ex.id}/approve`, 'POST', { kinds: picked(ex.id) }, t('c_personal.pfc_ex_approved'));
const decline = ex => send(`/settings/profile-card/exchanges/${ex.id}/decline`, 'POST', null, t('c_personal.pfc_ex_declined'));
const endExchange = ex => window.confirm(t('c_personal.pfc_ex_end_confirm')) && send(`/settings/profile-card/exchanges/${ex.id}/end`, 'POST', null, t('c_personal.pfc_ex_ended'));
</script>

<template>
    <SettingsShell current="profile-card" :title="t('c_personal.pfc_title')">
        <template #intro>{{ t('c_personal.pfc_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.pfc_not_ready') }}</p>

        <template v-else>
            <section class="app-setting-card" aria-labelledby="pfc-find">
                <h2 id="pfc-find">{{ t('c_personal.pfc_find_title') }}</h2>
                <p>{{ t('c_personal.pfc_find_body') }}</p>
                <p>
                    {{ t('c_personal.pfc_card_address') }}
                    <a :href="state.card_url" target="_blank" rel="noopener">{{ state.card_url }}</a>
                </p>
                <p>
                    <span class="settings-pill">{{ state.settings.findable ? t('c_personal.pfc_findable_on') : t('c_personal.pfc_findable_off') }}</span>
                </p>
                <div class="cluster">
                    <Btn v-if="state.settings.findable" variant="secondary" :disabled="busy" @click="setFindable(false)">{{ t('c_personal.pfc_findable_turn_off') }}</Btn>
                    <Btn v-else variant="primary" :disabled="busy" @click="setFindable(true)">{{ t('c_personal.pfc_findable_turn_on') }}</Btn>
                </div>
            </section>

            <section class="app-setting-card" aria-labelledby="pfc-contact">
                <h2 id="pfc-contact">{{ t('c_personal.pfc_contact_title') }}</h2>
                <p>{{ t('c_personal.pfc_contact_body') }}</p>
                <label class="settings-field">{{ t('c_personal.pfc_contact_mail') }}
                    <input v-model="contact.contact_mail" type="email" autocomplete="email" :placeholder="state.settings.account_mail" />
                </label>
                <label class="settings-field">{{ t('c_personal.pfc_contact_phone') }}
                    <input v-model="contact.contact_phone" type="tel" autocomplete="tel" />
                </label>
                <label class="settings-field">{{ t('c_personal.pfc_contact_chat') }}
                    <input v-model="contact.contact_chat" type="text" />
                </label>
                <div class="cluster"><Btn variant="primary" :disabled="busy" @click="saveContact">{{ t('c_personal.pfc_save') }}</Btn></div>
            </section>

            <section class="app-setting-card" aria-labelledby="pfc-links">
                <h2 id="pfc-links">{{ t('c_personal.pfc_links_title') }}</h2>
                <p>{{ t('c_personal.pfc_links_body') }}</p>
                <p v-if="state.links.length === 0" class="muted">{{ t('c_personal.pfc_links_empty') }}</p>
                <ul v-else class="settings-list">
                    <li v-for="link in state.links" :key="link.id">
                        <strong>{{ link.label }}</strong>
                        <small class="muted"> · {{ t(`c_personal.pfc_kind_${link.kind}`) }}</small>
                        <div><a :href="link.address" target="_blank" rel="noopener nofollow">{{ link.address }}</a></div>
                        <label class="settings-field">{{ t('c_personal.pfc_who_sees') }}
                            <select :value="link.audience" :disabled="busy" @change="e => setAudience(link, e.target.value, (refsFor(e.target.value)[0] || {}).id)">
                                <option v-for="a in state.audiences" :key="a" :value="a" :disabled="['household', 'organization', 'circle'].includes(a) && refsFor(a).length === 0">{{ t(`c_personal.pfc_aud_${a}`) }}</option>
                            </select>
                        </label>
                        <label v-if="refsFor(link.audience).length" class="settings-field">{{ t('c_personal.pfc_which_group') }}
                            <select :value="link.audience_ref" :disabled="busy" @change="e => setAudience(link, link.audience, e.target.value)">
                                <option v-for="g in refsFor(link.audience)" :key="g.id" :value="g.id">{{ g.name }}</option>
                            </select>
                        </label>
                        <p>
                            <span class="settings-pill">{{ proofText(link) }}</span>
                            <small v-if="link.note" class="muted"> · {{ t(`c_personal.pfc_note_${link.note}`) }}</small>
                        </p>
                        <p class="muted">{{ t('c_personal.pfc_proof_how', { code: link.code, card: state.card_url }) }}</p>
                        <div class="cluster">
                            <Btn v-if="link.https" variant="secondary" :disabled="busy" @click="check(link)">{{ t('c_personal.pfc_check') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="removeLink(link)">{{ t('c_personal.pfc_remove') }}</Btn>
                        </div>
                        <label v-if="link.proof_state === 'proven'" class="settings-check">
                            <input type="checkbox" :checked="link.recheck" :disabled="busy" @change="e => setRecheck(link, e.target.checked)" />
                            {{ t('c_personal.pfc_recheck') }}
                        </label>
                    </li>
                </ul>
                <div class="cluster"><Btn variant="secondary" :disabled="busy" @click="refresh">{{ t('c_personal.pfc_refresh') }}</Btn></div>

                <h3>{{ t('c_personal.pfc_add_title') }}</h3>
                <label class="settings-field">{{ t('c_personal.pfc_link_label') }}<input v-model="draft.label" type="text" maxlength="80" /></label>
                <label class="settings-field">{{ t('c_personal.pfc_link_address') }}<input v-model="draft.address" type="url" maxlength="500" placeholder="https://" /></label>
                <label class="settings-field">{{ t('c_personal.pfc_link_kind') }}
                    <select v-model="draft.kind"><option v-for="k in state.kinds" :key="k" :value="k">{{ t(`c_personal.pfc_kind_${k}`) }}</option></select>
                </label>
                <label class="settings-field">{{ t('c_personal.pfc_who_sees') }}
                    <select v-model="draft.audience">
                        <option v-for="a in state.audiences" :key="a" :value="a" :disabled="['household', 'organization', 'circle'].includes(a) && refsFor(a).length === 0">{{ t(`c_personal.pfc_aud_${a}`) }}</option>
                    </select>
                </label>
                <label v-if="refsFor(draft.audience).length" class="settings-field">{{ t('c_personal.pfc_which_group') }}
                    <select v-model="draft.audience_ref"><option v-for="g in refsFor(draft.audience)" :key="g.id" :value="g.id">{{ g.name }}</option></select>
                </label>
                <div class="cluster"><Btn variant="primary" :disabled="busy" @click="addLink">{{ t('c_personal.pfc_add') }}</Btn></div>
            </section>

            <section class="app-setting-card" aria-labelledby="pfc-exchange">
                <h2 id="pfc-exchange">{{ t('c_personal.pfc_ex_title') }}</h2>
                <p>{{ t('c_personal.pfc_ex_body') }}</p>
                <p v-if="(state.exchange.links || []).length === 0" class="muted">{{ t('c_personal.pfc_ex_no_links') }}</p>
                <ul v-else class="settings-list">
                    <li v-for="link in state.exchange.links" :key="link.id">
                        <strong>{{ link.person }}</strong> <small class="muted">· {{ link.node }}</small>
                        <p v-if="link.open" class="muted">{{ t('c_personal.pfc_ex_open') }}</p>
                        <template v-else>
                            <fieldset>
                                <legend>{{ t('c_personal.pfc_ex_pick') }}</legend>
                                <label v-for="k in handleKinds" :key="k" class="settings-check">
                                    <input type="checkbox" :checked="picked(link.id).includes(k)" @change="toggle(link.id, k)" /> {{ kindName(k) }}
                                </label>
                            </fieldset>
                            <Btn variant="primary" :disabled="busy || picked(link.id).length === 0" @click="ask(link)">{{ t('c_personal.pfc_ex_ask') }}</Btn>
                        </template>
                    </li>
                </ul>

                <h3>{{ t('c_personal.pfc_ex_list') }}</h3>
                <p v-if="exchanges.length === 0" class="muted">{{ t('c_personal.pfc_ex_none') }}</p>
                <ul v-else class="settings-list">
                    <li v-for="ex in exchanges" :key="ex.id">
                        <strong>{{ ex.person }}</strong> <small class="muted">· {{ ex.node }}</small>
                        <span class="settings-pill">{{ t(`c_personal.pfc_ex_status_${ex.status}`) }}</span>
                        <small v-if="ex.not_told" class="muted"> · {{ t('c_personal.pfc_ex_not_told') }}</small>
                        <template v-if="ex.status === 'waiting'">
                            <p>{{ t('c_personal.pfc_ex_they_share', { kinds: ex.their_kinds.map(kindName).join(', ') }) }}</p>
                            <fieldset>
                                <legend>{{ t('c_personal.pfc_ex_pick') }}</legend>
                                <label v-for="k in handleKinds" :key="k" class="settings-check">
                                    <input type="checkbox" :checked="picked(ex.id).includes(k)" @change="toggle(ex.id, k)" /> {{ kindName(k) }}
                                </label>
                            </fieldset>
                            <div class="cluster">
                                <Btn variant="primary" :disabled="busy || picked(ex.id).length === 0" @click="approve(ex)">{{ t('c_personal.pfc_ex_approve') }}</Btn>
                                <Btn variant="secondary" :disabled="busy" @click="decline(ex)">{{ t('c_personal.pfc_ex_decline') }}</Btn>
                            </div>
                        </template>
                        <template v-if="ex.status === 'active'">
                            <p class="muted">{{ t('c_personal.pfc_ex_you_share', { kinds: ex.my_kinds.map(kindName).join(', ') }) }}</p>
                            <p v-if="ex.received.length === 0" class="muted">{{ t('c_personal.pfc_ex_nothing_yet') }}</p>
                            <ul v-else>
                                <li v-for="(h, i) in ex.received" :key="i">{{ kindName(h.kind) }}: {{ h.value }}<small v-if="h.label" class="muted"> ({{ h.label }})</small></li>
                            </ul>
                            <p v-if="ex.contact_id" class="muted">{{ t('c_personal.pfc_ex_in_contacts') }}</p>
                        </template>
                        <div v-if="ex.status === 'asked' || ex.status === 'active'" class="cluster">
                            <Btn variant="secondary" :disabled="busy" @click="endExchange(ex)">{{ ex.status === 'asked' ? t('c_personal.pfc_ex_take_back') : t('c_personal.pfc_ex_end') }}</Btn>
                        </div>
                    </li>
                </ul>
            </section>
        </template>
    </SettingsShell>
</template>
