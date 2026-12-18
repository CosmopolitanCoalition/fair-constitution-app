<script setup>
/**
 * Keys and vault (lane R1b). Keys for outside tools, the stored credentials with their sharing and
 * owner, credentials offered to or shared with the person, and mail a tool asks to send. A key or a
 * stored value the person must copy sits in a hidden field until they press Show. Every wiring call
 * is the one the page had before the redraw.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
// Lane connections-scopes (W-0509): every outside service with its owner, scopes, uses, last use and stop control.
import ServiceScopes from '@/Components/Connections/ServiceScopes.vue';
import '../../../css/cga/box-space.css';

const props = defineProps({ scopes: Array, keys: Array, secrets: Array, shared: Array, incoming: Array, organizations: Array, pending: Array, twoFactorOn: Boolean, types: Array });
const { t, te, locale } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const keyForm = ref({ name: '', days: '', scopes: [] });
const secretForm = ref({ name: '', provider: '', value: '', organization_id: '', type: '', details: {} });
const secretType = computed(() => (props.types || []).find(x => x.id === secretForm.value.type) || null);
const typeName = id => (props.types || []).find(x => x.id === id)?.name || t('c_personal.cred_type_other');
const code = ref(''); // the authenticator code, asked for when the second factor is on
const sharing = ref({}); // id -> { grants, uses, pending, email, organization_id, days, to_email, to_organization_id }
const newKey = ref('');
const newKeyShown = ref(false);
const revealing = ref({}); // id -> { password, value, shown }

/* What a key may do, in words. A scope with no words keeps its own name. */
const scopeName = s => {
    const k = `c_personal.ifc_scope_${String(s).replace(':', '_')}`;
    return te(k) ? t(k) : (s === 'dav' ? t('c_me.con_scope_dav') : s);
};
/* A use and an outcome of the log, in words. */
const useName = u => (te(`c_personal.cns_svc_use_${u}`) ? t(`c_personal.cns_svc_use_${u}`) : u);
const when = v => {
    if (!v) return '';
    const d = parseTs(v);
    return Number.isNaN(d.getTime()) ? '' : d.toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
};
const toList = v => { try { return (Array.isArray(v) ? v : JSON.parse(v)).join(', '); } catch { return String(v || ''); } };

async function call(path, method, data) {
    const response = await csrfFetch(`/connections${path}`, {
        method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined,
    });
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || t('c_personal.failed'));
    return response.status === 204 ? null : response.json();
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const refresh = () => router.reload({ only: ['keys', 'secrets', 'shared', 'incoming', 'pending'] });

const createKey = () => run(async () => {
    const f = keyForm.value;
    const out = await call('/keys', 'POST', { name: f.name, scopes: f.scopes, days: f.days ? Number(f.days) : null });
    newKey.value = out.key; newKeyShown.value = false;
    keyForm.value = { name: '', days: '', scopes: [] };
    refresh();
});
const revoke = id => run(async () => { await call(`/keys/${id}`, 'DELETE'); refresh(); });
const copyKey = () => run(async () => { await navigator.clipboard.writeText(newKey.value); notice.value = t('c_personal.copied'); });
const saveSecret = () => run(async () => {
    const f = secretForm.value;
    await call('/secrets', 'POST', { name: f.name, provider: f.provider || null, value: f.value, organization_id: f.organization_id || null, type: f.type || null, details: f.type ? f.details : null });
    secretForm.value = { name: '', provider: '', value: '', organization_id: '', type: '', details: {} };
    notice.value = t('c_personal.saved');
    refresh();
});
const reveal = id => run(async () => {
    const state = revealing.value[id] || {};
    const out = await call(`/secrets/${id}/reveal`, 'POST', { password: state.password, code: code.value || null });
    revealing.value = { ...revealing.value, [id]: { value: out.value, shown: false } };
});
const toggleShown = id => { revealing.value = { ...revealing.value, [id]: { ...revealing.value[id], shown: !revealing.value[id]?.shown } }; };
const copyValue = id => run(async () => { await navigator.clipboard.writeText(revealing.value[id].value); notice.value = t('c_personal.copied'); });
const hide = id => { const { [id]: _drop, ...rest } = revealing.value; revealing.value = rest; };
const removeSecret = id => run(async () => { await call(`/secrets/${id}`, 'DELETE'); hide(id); refresh(); });
const loadAccess = async id => {
    const out = await call(`/secrets/${id}/access`, 'GET');
    // Lane connections-scopes (W-0509): "give" holds the uses a new share gives besides connect. Both start on.
    sharing.value = { ...sharing.value, [id]: { email: '', organization_id: '', days: '', to_email: '', to_organization_id: '', give: ['assistant_tools', 'routines'], ...(sharing.value[id] || {}), ...out } };
};
const toggleSharing = id => run(async () => {
    if (sharing.value[id]) { const { [id]: _drop, ...rest } = sharing.value; sharing.value = rest; return; }
    await loadAccess(id);
});
const share = id => run(async () => {
    const s = sharing.value[id];
    await call(`/secrets/${id}/grants`, 'POST', { email: s.email || null, organization_id: s.organization_id || null, days: s.days ? Number(s.days) : null, uses: ['connect', ...(s.give || [])], code: code.value || null });
    s.email = ''; s.organization_id = ''; s.days = '';
    await loadAccess(id); refresh();
});
const unshare = (id, grantId) => run(async () => { await call(`/secrets/${id}/grants/${grantId}`, 'DELETE'); await loadAccess(id); refresh(); });
const offer = id => run(async () => {
    const s = sharing.value[id];
    await call(`/secrets/${id}/transfer`, 'POST', { email: s.to_email || null, organization_id: s.to_organization_id || null, code: code.value || null });
    s.to_email = ''; s.to_organization_id = '';
    await loadAccess(id); refresh();
});
const settle = (id, verb) => run(async () => {
    await call(`/secrets/${id}/transfer/${verb}`, 'POST');
    if (sharing.value[id]) await loadAccess(id).catch(() => {});
    refresh();
});
const decide = (id, verb) => run(async () => { await call(`/drafts/${id}/${verb}`, 'POST'); refresh(); });
</script>

<template>
    <MePage :title="t('c_personal.set_nav_keys')">
        <template #intro>{{ t('c_personal.intro') }}</template>
        <template #actions>
            <a href="#add-key" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_me.con_key_add') }}</a>
            <a href="#add-secret" class="btn btn--secondary btn--sm"><Icon name="lock" size="sm" />{{ t('c_personal.save_secret') }}</a>
            <Link href="/connections/security" class="btn btn--ghost btn--sm"><Icon name="shield" size="sm" />{{ t('c_personal.sec_link') }}</Link>
            <Link href="/settings" class="btn btn--ghost btn--sm"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
        </template>

        <!-- Mail a tool asks to send waits here first. -->
        <section v-if="pending.length" class="frame-card" aria-labelledby="drafts-title">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span>
                <h2 id="drafts-title">{{ t('c_personal.drafts_title') }}</h2>
                <span class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_me.con_waiting', { n: pending.length }) }}</span>
            </div>
            <p>{{ t('c_personal.drafts_body') }}</p>
            <ul class="frame-list">
                <li v-for="d in pending" :key="d.id" class="frame-row con-draft">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ d.subject }}</span>
                        <span class="frame-row-s">{{ t('c_personal.to') }}: {{ toList(d.to_addresses) }}</span>
                        <span class="me-prose con-draft-body">{{ d.body }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Btn variant="primary" size="sm" :disabled="busy" @click="decide(d.id, 'approve')"><Icon name="check" size="sm" />{{ t('c_personal.approve') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="decide(d.id, 'reject')"><Icon name="x" size="sm" />{{ t('c_personal.reject') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <!-- Credentials offered to the person. -->
        <section v-if="incoming.length" class="frame-card" aria-labelledby="incoming-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="user-plus" size="sm" /></span><h2 id="incoming-title">{{ t('c_personal.cred_incoming_title') }}</h2></div>
            <p>{{ t('c_personal.cred_incoming_body') }}</p>
            <ul class="frame-list">
                <li v-for="c in incoming" :key="c.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ c.name }}</span>
                        <span class="frame-row-s">{{ c.provider }} · {{ t('c_personal.cred_from_to', { from: c.from, to: c.to }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Btn variant="primary" size="sm" :disabled="busy" @click="settle(c.id, 'accept')">{{ t('c_personal.cred_accept') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="settle(c.id, 'decline')">{{ t('c_personal.cred_decline') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <!-- Keys for outside tools. -->
        <section class="frame-card" aria-labelledby="keys-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="key" size="sm" /></span><h2 id="keys-title">{{ t('c_me.con_keys_title') }}</h2></div>
            <p>{{ t('c_me.con_keys_body') }}</p>
            <div v-if="newKey" role="status" class="con-box">
                <h3>{{ t('c_personal.new_key_title') }}</h3>
                <p>{{ t('c_me.con_new_key_body') }}</p>
                <Field :label="t('c_me.con_new_key')">
                    <template #control="{ id }"><div class="wz-secret">
                        <input :id="id" class="field-input" :class="{ 'is-hidden': !newKeyShown }" :value="newKey" type="text" readonly autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true">
                        <Btn variant="ghost" :pressed="newKeyShown" @click="newKeyShown = !newKeyShown"><Icon name="lock" size="sm" />{{ newKeyShown ? t('c_personal.hide') : t('c_personal.reveal') }}</Btn>
                        <Btn variant="secondary" @click="copyKey"><Icon name="copy" size="sm" />{{ t('c_personal.copy') }}</Btn>
                    </div></template>
                </Field>
            </div>
            <EmptyState v-if="!keys.length" icon="key" :title="t('c_personal.no_keys')" :body="t('c_me.con_keys_none_body')">
                <a href="#add-key" class="btn btn--ghost btn--sm">{{ t('c_me.con_key_add') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="k in keys" :key="k.id" class="frame-row" :class="{ 'is-done': k.revoked_at }">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ k.name }}</span>
                        <span class="frame-row-s">{{ (k.scopes || []).map(scopeName).join(', ') }}</span>
                        <span class="frame-row-s">{{ t('c_personal.last_used') }}: {{ k.last_used_at ? when(k.last_used_at) : t('c_personal.never_used') }}<template v-if="k.expires_at"> · {{ t('c_personal.expires') }}: {{ when(k.expires_at) }}</template></span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="k.revoked_at" class="frame-chip frame-chip--muted"><Icon name="x" size="sm" />{{ t('c_personal.revoked') }}</span>
                        <template v-else>
                            <span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.con_key_active') }}</span>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="revoke(k.id)">{{ t('c_personal.revoke') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul>
            <h3 id="add-key">{{ t('c_me.con_key_add') }}</h3>
            <form class="me-form" @submit.prevent="createKey">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.key_name')"><template #control="{ id }"><input :id="id" v-model="keyForm.name" required maxlength="80" :placeholder="t('c_me.con_key_name_hint')" class="field-input"></template></Field>
                    <Field :label="t('c_personal.key_days')"><template #control="{ id }"><input :id="id" v-model="keyForm.days" type="number" min="1" max="730" class="field-input"></template></Field>
                </div>
                <fieldset class="con-fieldset">
                    <legend>{{ t('c_personal.scopes') }}</legend>
                    <div class="con-checks">
                        <CheckboxField v-for="s in scopes" :key="s" :model-value="keyForm.scopes.includes(s)" @update:model-value="on => keyForm.scopes = on ? [...keyForm.scopes, s] : keyForm.scopes.filter(x => x !== s)">{{ scopeName(s) }}</CheckboxField>
                    </div>
                </fieldset>
                <div><Btn variant="primary" type="submit" :disabled="busy || !keyForm.scopes.length">{{ t('c_personal.create_key') }}</Btn></div>
            </form>
        </section>

        <ServiceScopes />

        <!-- Stored credentials. -->
        <section class="frame-card" aria-labelledby="secrets-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="lock" size="sm" /></span><h2 id="secrets-title">{{ t('c_personal.secrets_title') }}</h2></div>
            <p>{{ t('c_me.con_secrets_body') }}</p>
            <!-- Lane credential-homes (W-0681): the owner chooses the linked nodes that keep a copy of these credentials. -->
            <p><Link href="/connections/homes" class="frame-card-more">{{ t('c_personal.crh_link') }}</Link></p>
            <Field v-if="twoFactorOn" :label="t('c_personal.cred_code')"><template #control="{ id }"><input :id="id" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" class="field-input"></template></Field>
            <EmptyState v-if="!secrets.length" icon="lock" :title="t('c_personal.no_secrets')" :body="t('c_me.con_secrets_none_body')">
                <a href="#add-secret" class="btn btn--ghost btn--sm">{{ t('c_personal.save_secret') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="s in secrets" :key="s.id" class="frame-row con-secret">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ s.name }}</span>
                        <span class="frame-row-s">{{ s.type ? typeName(s.type) : s.provider }}<template v-if="s.hint"> · {{ t('c_me.con_ends_with', { hint: s.hint }) }}</template></span>
                        <span v-if="Object.keys(s.details || {}).length" class="frame-row-s">{{ Object.values(s.details).join(' · ') }}</span>
                        <span class="frame-row-s">{{ t('c_personal.cred_owned_by') }}: {{ s.owner_label }}<template v-if="s.grants"> · {{ t('c_personal.cred_shared_count', { n: s.grants }) }}</template></span>
                        <span v-if="s.pending" class="frame-row-s">{{ t('c_personal.cred_offered_to', { who: s.pending }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="s.grants" class="frame-chip frame-chip--info"><Icon name="users" size="sm" />{{ t('c_me.con_shared') }}</span>
                        <span v-if="s.pending" class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_me.con_offered') }}</span>
                        <Btn variant="secondary" size="sm" :disabled="busy" :aria-expanded="!!sharing[s.id]" @click="toggleSharing(s.id)"><Icon name="users" size="sm" />{{ t('c_personal.cred_sharing') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="removeSecret(s.id)">{{ t('c_personal.delete') }}</Btn>
                    </span>
                    <!-- The value: the password again, then a hidden field with Show and Copy. -->
                    <div class="con-detail">
                        <Field v-if="revealing[s.id]?.value !== undefined" :label="t('c_me.con_value')">
                            <template #control="{ id }"><div class="wz-secret">
                                <input :id="id" class="field-input" :class="{ 'is-hidden': !revealing[s.id].shown }" :value="revealing[s.id].value" type="text" readonly autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true">
                                <Btn variant="ghost" :pressed="!!revealing[s.id].shown" @click="toggleShown(s.id)"><Icon name="lock" size="sm" />{{ revealing[s.id].shown ? t('c_personal.hide') : t('c_personal.reveal') }}</Btn>
                                <Btn variant="secondary" @click="copyValue(s.id)"><Icon name="copy" size="sm" />{{ t('c_personal.copy') }}</Btn>
                                <Btn variant="ghost" @click="hide(s.id)"><Icon name="x" size="sm" />{{ t('c_me.con_value_close') }}</Btn>
                            </div></template>
                        </Field>
                        <form v-else class="con-reveal" @submit.prevent="reveal(s.id)">
                            <Field :label="t('c_me.con_reveal_password')"><template #control="{ id }"><input :id="id" type="password" autocomplete="current-password" class="field-input" :value="revealing[s.id]?.password || ''" @input="revealing = { ...revealing, [s.id]: { password: $event.target.value } }"></template></Field>
                            <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_me.con_reveal') }}</Btn>
                        </form>
                    </div>
                    <!-- Sharing, the offer to a new owner and the use log of one credential. -->
                    <div v-if="sharing[s.id]" class="con-detail con-box">
                        <h3>{{ t('c_personal.cred_who_title') }}</h3>
                        <p class="frame-row-s">{{ t('c_personal.cred_who_body') }}</p>
                        <p v-if="!sharing[s.id].grants.length" class="frame-row-s">{{ t('c_personal.cred_no_grants') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="g in sharing[s.id].grants" :key="g.id" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ g.grantee }}</span>
                                    <span class="frame-row-s">{{ g.uses.map(useName).join(', ') }}<template v-if="g.expires_at"> · {{ t('c_personal.expires') }}: {{ when(g.expires_at) }}</template></span>
                                </span>
                                <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="unshare(s.id, g.id)">{{ t('c_personal.cred_stop') }}</Btn></span>
                            </li>
                        </ul>
                        <form class="me-form" @submit.prevent="share(s.id)">
                            <div class="me-form-pair">
                                <Field :label="t('c_personal.cred_person_email')"><template #control="{ id }"><input :id="id" v-model="sharing[s.id].email" type="email" maxlength="255" autocomplete="off" class="field-input"></template></Field>
                                <Field v-if="organizations.length" :label="t('c_personal.cred_or_org')"><template #control="{ id }">
                                    <select :id="id" v-model="sharing[s.id].organization_id" class="select">
                                        <option value="">{{ t('c_personal.cred_none') }}</option>
                                        <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                    </select>
                                </template></Field>
                            </div>
                            <Field :label="t('c_personal.cred_days')"><template #control="{ id }"><input :id="id" v-model="sharing[s.id].days" type="number" min="1" max="3650" class="field-input"></template></Field>
                            <fieldset class="con-fieldset">
                                <legend>{{ t('c_personal.cns_svc_give_legend') }}</legend>
                                <CheckboxField v-for="u in ['assistant_tools', 'routines']" :key="u" :model-value="sharing[s.id].give.includes(u)" @update:model-value="on => sharing[s.id].give = on ? [...sharing[s.id].give, u] : sharing[s.id].give.filter(x => x !== u)">{{ t(`c_personal.cns_svc_use_${u}`) }}</CheckboxField>
                            </fieldset>
                            <div><Btn variant="primary" type="submit" :disabled="busy || (!sharing[s.id].email && !sharing[s.id].organization_id)">{{ t('c_personal.cred_share') }}</Btn></div>
                        </form>
                        <h3>{{ t('c_personal.cred_transfer_title') }}</h3>
                        <p class="frame-row-s">{{ t('c_personal.cred_transfer_body') }}</p>
                        <div v-if="sharing[s.id].pending" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.cred_offered_to', { who: sharing[s.id].pending }) }}</span></span>
                            <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="settle(s.id, 'decline')">{{ t('c_personal.cred_withdraw') }}</Btn></span>
                        </div>
                        <form v-else class="me-form" @submit.prevent="offer(s.id)">
                            <div class="me-form-pair">
                                <Field :label="t('c_personal.cred_person_email')"><template #control="{ id }"><input :id="id" v-model="sharing[s.id].to_email" type="email" maxlength="255" autocomplete="off" class="field-input"></template></Field>
                                <Field v-if="organizations.length" :label="t('c_personal.cred_or_org')"><template #control="{ id }">
                                    <select :id="id" v-model="sharing[s.id].to_organization_id" class="select">
                                        <option value="">{{ t('c_personal.cred_none') }}</option>
                                        <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                    </select>
                                </template></Field>
                            </div>
                            <div><Btn variant="secondary" type="submit" :disabled="busy || (!sharing[s.id].to_email && !sharing[s.id].to_organization_id)">{{ t('c_personal.cred_offer') }}</Btn></div>
                        </form>
                        <h3>{{ t('c_personal.cred_log_title') }}</h3>
                        <p v-if="!sharing[s.id].uses.length" class="frame-row-s">{{ t('c_personal.cred_no_uses') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="(u, i) in sharing[s.id].uses" :key="i" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ u.actor || t('c_personal.cred_the_node') }} · {{ useName(u.use) }}</span>
                                    <span class="frame-row-s">{{ when(u.at) }}</span>
                                </span>
                                <span class="frame-row-end">
                                    <span v-if="u.outcome === 'ok'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.con_use_ok') }}</span>
                                    <span v-else class="frame-chip frame-chip--warn"><Icon name="x" size="sm" />{{ u.detail === 'expired' ? t('c_me.con_use_expired') : t('c_me.con_use_refused') }}</span>
                                </span>
                            </li>
                        </ul>
                    </div>
                </li>
            </ul>
            <h3 id="add-secret">{{ t('c_personal.save_secret') }}</h3>
            <form class="me-form" @submit.prevent="saveSecret">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.secret_name')"><template #control="{ id }"><input :id="id" v-model="secretForm.name" required maxlength="80" class="field-input"></template></Field>
                    <Field :label="t('c_personal.cred_type')"><template #control="{ id }">
                        <select :id="id" v-model="secretForm.type" @change="secretForm.details = {}" class="select">
                            <option value="">{{ t('c_personal.cred_type_other') }}</option>
                            <option v-for="ty in types" :key="ty.id" :value="ty.id">{{ ty.name }}</option>
                        </select>
                    </template></Field>
                </div>
                <Field v-if="!secretType" :label="t('c_personal.secret_provider')"><template #control="{ id }"><input :id="id" v-model="secretForm.provider" required maxlength="40" class="field-input"></template></Field>
                <Field v-for="fd in secretType?.fields || []" :key="fd.key" :label="fd.label"><template #control="{ id }"><input :id="id" v-model="secretForm.details[fd.key]" :required="fd.required" maxlength="300" autocomplete="off" class="field-input"></template></Field>
                <Field v-if="secretType?.multiline" :label="secretType.secret" :hint="t('c_me.con_multiline_hint')"><template #control="{ id, describedBy }"><textarea :id="id" :aria-describedby="describedBy" v-model="secretForm.value" required rows="6" autocomplete="off" spellcheck="false" class="field-input con-multiline"></textarea></template></Field>
                <SecretInput v-else v-model="secretForm.value" name="vault-value" :label="secretType ? secretType.secret : t('c_personal.secret_value')" />
                <Field v-if="organizations.length" :label="t('c_personal.cred_owner')"><template #control="{ id }">
                    <select :id="id" v-model="secretForm.organization_id" class="select">
                        <option value="">{{ t('c_personal.cred_owner_me') }}</option>
                        <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                </template></Field>
                <div><Btn variant="primary" type="submit" :disabled="busy || !secretForm.value">{{ t('c_personal.save_secret') }}</Btn></div>
            </form>
        </section>

        <!-- Credentials others share with the person. -->
        <section v-if="shared.length" class="frame-card" aria-labelledby="shared-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="shared-title">{{ t('c_personal.cred_shared_title') }}</h2></div>
            <p>{{ t('c_personal.cred_shared_body') }}</p>
            <ul class="frame-list">
                <li v-for="c in shared" :key="c.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ c.name }}</span>
                        <span class="frame-row-s">{{ c.provider }} · {{ t('c_personal.cred_owned_by') }}: {{ c.owner_label }}</span>
                    </span>
                </li>
            </ul>
        </section>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok con-status"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
    </MePage>
</template>

<style scoped>
/* A row wraps on a narrow screen, so its actions go under the text. */
.frame-row { flex-wrap: wrap; }
.con-secret, .con-draft { align-items: flex-start; }
.con-detail { flex-basis: 100%; min-inline-size: 0; }
.con-reveal { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; }
.con-reveal .field { flex: 1 1 14rem; margin: 0; }
.con-box { border: 1px solid var(--gov-border-strong); border-radius: var(--radius-lg); padding: var(--space-3); margin-block: var(--space-2); background: var(--gov-surface-2, var(--gov-surface)); }
.con-box h3 { margin-block: var(--space-3) var(--space-1); }
.con-box h3:first-child { margin-block-start: 0; }
.con-fieldset { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3); margin: 0; }
.con-checks { display: grid; gap: var(--space-2); grid-template-columns: repeat(auto-fill, minmax(min(100%, 15rem), 1fr)); }
.con-draft-body { margin-block-start: var(--space-2); }
.con-multiline { font-family: var(--font-mono); }
.con-status { white-space: normal; justify-self: start; }
</style>
