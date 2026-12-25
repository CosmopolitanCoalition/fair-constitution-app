<script setup>
/**
 * Lane profile-card (W-0679). The page "Profile card".
 *
 * Four parts. Whether other nodes can find the person by name. The contact details the person may
 * share in an exchange (never shown on the card). The outside links on the card, each with who
 * sees it and its proof. The contact exchanges with people on other nodes. The server decides
 * every rule. This page only sends the choices and shows the answer.
 *
 * Lane R1b: the page in the Me pattern. Cards with a mark and a title, links and swaps as rows with
 * their state as a chip (icon and word) and the actions at the row end, forms in the Me form look.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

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

const when = v => (v ? lf.date(v) : '');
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
/* The proof as a chip: an icon and a tone beside the words. */
const PROOF_LOOK = { proven: ['check', 'ok'], lapsed: ['alert-triangle', 'warn'], failed: ['alert-triangle', 'warn'] };
const proofLook = link => PROOF_LOOK[link.proof_state] || ['minus', 'muted'];
/* A swap's state as a chip: an icon and a tone beside the words. */
const SWAP_LOOK = { asked: ['clock', 'info'], waiting: ['bell', 'warn'], active: ['check', 'ok'], declined: ['x', 'muted'], ended: ['minus', 'muted'] };
const swapLook = ex => SWAP_LOOK[ex.status] || ['minus', 'muted'];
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
// Wave W (W-1103): the picture of the account. The box keeps a small square copy.
const pictureFile = ref(null);
async function setPicture() {
    if (!pictureFile.value) return;
    error.value = ''; notice.value = ''; busy.value = true;
    try {
        const fd = new FormData();
        fd.append('file', pictureFile.value);
        const r = await csrfFetch('/settings/profile-card/picture', { method: 'POST', headers: { Accept: 'application/json' }, body: fd });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.pfc_failed'));
        state.value = { ...state.value, picture: j.picture };
        notice.value = t('c_orgspace.acp_saved');
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
async function removePicture() {
    await send('/settings/profile-card/picture', 'DELETE', null, t('c_orgspace.acp_removed'));
}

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
const groupAudience = a => ['household', 'organization', 'circle'].includes(a);
</script>

<template>
    <MePage settings :title="t('c_personal.pfc_title')">
        <template #intro>{{ t('c_personal.pfc_intro') }}</template>
        <template v-if="state.ready" #actions>
            <a href="#pfc-add" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.pfc_add_title') }}</a>
            <Btn variant="ghost" size="sm" :disabled="busy" @click="refresh"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.pfc_refresh') }}</Btn>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>

        <FrameCard :title="t('c_orgspace.acp_title')" mark="user" space="me" data-section="account-picture">
            <p class="muted">{{ t('c_orgspace.acp_hint') }}</p>
            <img v-if="state.picture" :src="state.picture" :alt="t('c_orgspace.acp_yours')" class="acp-face" width="96" height="96">
            <Field id="acp-file" :label="t('c_orgspace.acp_file')">
                <template #control="{ id }"><input :id="id" class="field-input" type="file" accept="image/jpeg,image/png" @change="pictureFile = $event.target.files[0]"></template>
            </Field>
            <Btn variant="primary" size="sm" :disabled="busy || !pictureFile" @click="setPicture">{{ t('c_orgspace.acp_set') }}</Btn>
            <Btn v-if="state.picture" variant="ghost" size="sm" :disabled="busy" @click="removePicture">{{ t('c_orgspace.acp_remove') }}</Btn>
        </FrameCard>

        <EmptyState v-if="!state.ready" icon="info" :title="t('c_personal.pfc_not_ready')" />

        <template v-else>
            <FrameCard :title="t('c_personal.pfc_find_title')" mark="globe" space="me">
                <p>{{ t('c_personal.pfc_find_body') }}</p>
                <ul class="frame-list">
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_personal.pfc_card_address') }}</span>
                            <span class="frame-row-s"><a :href="state.card_url" target="_blank" rel="noopener">{{ state.card_url }}</a></span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="state.settings.findable" class="frame-chip frame-chip--ok"><Icon name="search" size="sm" />{{ t('c_personal.pfc_findable_on') }}</span>
                            <span v-else class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.pfc_findable_off') }}</span>
                            <Btn v-if="state.settings.findable" variant="secondary" size="sm" :disabled="busy" @click="setFindable(false)">{{ t('c_personal.pfc_findable_turn_off') }}</Btn>
                            <Btn v-else variant="primary" size="sm" :disabled="busy" @click="setFindable(true)">{{ t('c_personal.pfc_findable_turn_on') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.pfc_contact_title')" mark="phone" space="me">
                <p>{{ t('c_personal.pfc_contact_body') }}</p>
                <form class="me-form" @submit.prevent="saveContact">
                    <Field :label="t('c_personal.pfc_contact_mail')">
                        <template #control="{ id }"><input :id="id" v-model="contact.contact_mail" class="field-input" type="email" autocomplete="email" :placeholder="state.settings.account_mail"></template>
                    </Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.pfc_contact_phone')">
                            <template #control="{ id }"><input :id="id" v-model="contact.contact_phone" class="field-input" type="tel" autocomplete="tel"></template>
                        </Field>
                        <Field :label="t('c_personal.pfc_contact_chat')">
                            <template #control="{ id }"><input :id="id" v-model="contact.contact_chat" class="field-input" type="text"></template>
                        </Field>
                    </div>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfc_save') }}</Btn></div>
                </form>
            </FrameCard>

            <FrameCard :title="t('c_personal.pfc_links_title')" mark="external-link" space="me">
                <p>{{ t('c_personal.pfc_links_body') }}</p>
                <EmptyState v-if="state.links.length === 0" icon="external-link" :title="t('c_personal.pfc_links_empty')" :body="t('c_me.pc_links_empty_body')">
                    <a href="#pfc-add" class="btn btn--ghost btn--sm">{{ t('c_personal.pfc_add_title') }}</a>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="link in state.links" :key="link.id" class="frame-row pc-link">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ link.label }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.pfc_kind_${link.kind}`) }} · <a :href="link.address" target="_blank" rel="noopener nofollow">{{ link.address }}</a></span>
                            <span v-if="link.note" class="frame-row-s">{{ t(`c_personal.pfc_note_${link.note}`) }}</span>
                            <span v-if="link.proof_state !== 'proven'" class="frame-row-s">{{ t('c_personal.pfc_proof_how', { code: link.code, card: state.card_url }) }}</span>
                            <span class="me-form-pair pc-who">
                                <Field :label="t('c_personal.pfc_who_sees')">
                                    <template #control="{ id }"><select :id="id" class="select" :value="link.audience" :disabled="busy" @change="e => setAudience(link, e.target.value, (refsFor(e.target.value)[0] || {}).id)">
                                        <option v-for="a in state.audiences" :key="a" :value="a" :disabled="groupAudience(a) && refsFor(a).length === 0">{{ t(`c_personal.pfc_aud_${a}`) }}</option>
                                    </select></template>
                                </Field>
                                <Field v-if="refsFor(link.audience).length" :label="t('c_personal.pfc_which_group')">
                                    <template #control="{ id }"><select :id="id" class="select" :value="link.audience_ref" :disabled="busy" @change="e => setAudience(link, link.audience, e.target.value)">
                                        <option v-for="g in refsFor(link.audience)" :key="g.id" :value="g.id">{{ g.name }}</option>
                                    </select></template>
                                </Field>
                            </span>
                            <CheckboxField v-if="link.proof_state === 'proven'" :model-value="!!link.recheck" :disabled="busy" @update:model-value="v => setRecheck(link, v)">{{ t('c_personal.pfc_recheck') }}</CheckboxField>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="'frame-chip--' + proofLook(link)[1]"><Icon :name="proofLook(link)[0]" size="sm" />{{ proofText(link) }}</span>
                            <Btn v-if="link.https" variant="secondary" size="sm" :disabled="busy" @click="check(link)">{{ t('c_personal.pfc_check') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="removeLink(link)">{{ t('c_personal.pfc_remove') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <section class="frame-card" aria-labelledby="pfc-add">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="pfc-add">{{ t('c_personal.pfc_add_title') }}</h2></div>
                <form class="me-form" @submit.prevent="addLink">
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.pfc_link_label')">
                            <template #control="{ id }"><input :id="id" v-model="draft.label" class="field-input" type="text" maxlength="80"></template>
                        </Field>
                        <Field :label="t('c_personal.pfc_link_kind')">
                            <template #control="{ id }"><select :id="id" v-model="draft.kind" class="select"><option v-for="k in state.kinds" :key="k" :value="k">{{ t(`c_personal.pfc_kind_${k}`) }}</option></select></template>
                        </Field>
                    </div>
                    <Field :label="t('c_personal.pfc_link_address')">
                        <template #control="{ id }"><input :id="id" v-model="draft.address" class="field-input" type="url" maxlength="500" data-no-i18n placeholder="https://"></template>
                    </Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.pfc_who_sees')">
                            <template #control="{ id }"><select :id="id" v-model="draft.audience" class="select">
                                <option v-for="a in state.audiences" :key="a" :value="a" :disabled="groupAudience(a) && refsFor(a).length === 0">{{ t(`c_personal.pfc_aud_${a}`) }}</option>
                            </select></template>
                        </Field>
                        <Field v-if="refsFor(draft.audience).length" :label="t('c_personal.pfc_which_group')">
                            <template #control="{ id }"><select :id="id" v-model="draft.audience_ref" class="select"><option v-for="g in refsFor(draft.audience)" :key="g.id" :value="g.id">{{ g.name }}</option></select></template>
                        </Field>
                    </div>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfc_add') }}</Btn></div>
                </form>
            </section>

            <FrameCard :title="t('c_personal.pfc_ex_title')" mark="users" space="me">
                <p>{{ t('c_personal.pfc_ex_body') }}</p>
                <EmptyState v-if="(state.exchange.links || []).length === 0" icon="users" :title="t('c_personal.pfc_ex_no_links')">
                    <Link href="/settings/sharing" class="btn btn--ghost btn--sm">{{ t('c_me.pc_open_sharing') }}</Link>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="link in state.exchange.links" :key="link.id" class="frame-row pc-link">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ link.person }}</span>
                            <span class="frame-row-s">{{ link.node }}</span>
                            <fieldset v-if="!link.open" class="pc-kinds">
                                <legend>{{ t('c_personal.pfc_ex_pick') }}</legend>
                                <div class="me-seg">
                                    <CheckboxField v-for="k in handleKinds" :key="k" :model-value="picked(link.id).includes(k)" @update:model-value="toggle(link.id, k)">{{ kindName(k) }}</CheckboxField>
                                </div>
                            </fieldset>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="link.open" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.pfc_ex_open') }}</span>
                            <Btn v-else variant="primary" size="sm" :disabled="busy || picked(link.id).length === 0" @click="ask(link)">{{ t('c_personal.pfc_ex_ask') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.pfc_ex_list')" mark="list-checks" space="me">
                <EmptyState v-if="exchanges.length === 0" icon="users" :title="t('c_personal.pfc_ex_none')" :body="t('c_me.pc_swaps_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="ex in exchanges" :key="ex.id" class="frame-row pc-link">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ ex.person }}</span>
                            <span class="frame-row-s">{{ ex.node }}<template v-if="ex.not_told"> · {{ t('c_personal.pfc_ex_not_told') }}</template></span>
                            <template v-if="ex.status === 'waiting'">
                                <span class="frame-row-s">{{ t('c_personal.pfc_ex_they_share', { kinds: listText(ex.their_kinds.map(kindName)) }) }}</span>
                                <fieldset class="pc-kinds">
                                    <legend>{{ t('c_personal.pfc_ex_pick') }}</legend>
                                    <div class="me-seg">
                                        <CheckboxField v-for="k in handleKinds" :key="k" :model-value="picked(ex.id).includes(k)" @update:model-value="toggle(ex.id, k)">{{ kindName(k) }}</CheckboxField>
                                    </div>
                                </fieldset>
                            </template>
                            <template v-if="ex.status === 'active'">
                                <span class="frame-row-s">{{ t('c_personal.pfc_ex_you_share', { kinds: listText(ex.my_kinds.map(kindName)) }) }}</span>
                                <span v-if="ex.received.length === 0" class="frame-row-s">{{ t('c_personal.pfc_ex_nothing_yet') }}</span>
                                <ul v-else class="pc-got">
                                    <li v-for="(h, i) in ex.received" :key="i">{{ kindName(h.kind) }}: {{ h.value }}<template v-if="h.label"> ({{ h.label }})</template></li>
                                </ul>
                                <span v-if="ex.contact_id" class="frame-row-s"><Link href="/workspace/contacts">{{ t('c_personal.pfc_ex_in_contacts') }}</Link></span>
                            </template>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="'frame-chip--' + swapLook(ex)[1]"><Icon :name="swapLook(ex)[0]" size="sm" />{{ t(`c_personal.pfc_ex_status_${ex.status}`) }}</span>
                            <template v-if="ex.status === 'waiting'">
                                <Btn variant="primary" size="sm" :disabled="busy || picked(ex.id).length === 0" @click="approve(ex)">{{ t('c_personal.pfc_ex_approve') }}</Btn>
                                <Btn variant="secondary" size="sm" :disabled="busy" @click="decline(ex)">{{ t('c_personal.pfc_ex_decline') }}</Btn>
                            </template>
                            <Btn v-if="ex.status === 'asked' || ex.status === 'active'" variant="ghost" size="sm" :disabled="busy" @click="endExchange(ex)">{{ ex.status === 'asked' ? t('c_personal.pfc_ex_take_back') : t('c_personal.pfc_ex_end') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </template>
    </MePage>
</template>

<style scoped>
.acp-face { inline-size: 6rem; block-size: 6rem; border-radius: 50%; object-fit: cover; display: block; margin-block: 0.5rem; }
.pc-link { flex-wrap: wrap; align-items: flex-start; }
.pc-who { margin-block-start: var(--space-2); max-inline-size: 32rem; }
.pc-kinds { border: 0; margin: var(--space-2) 0 0; padding: 0; }
.pc-kinds legend { font-weight: 600; margin-block-end: var(--space-1); }
.pc-got { margin: 0; padding-inline-start: var(--space-4); }
</style>
