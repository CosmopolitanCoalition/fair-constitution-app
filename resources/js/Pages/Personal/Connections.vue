<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane connections-scopes (W-0509): every outside service with its owner, scopes, uses, last use and stop control.
import ServiceScopes from '@/Components/Connections/ServiceScopes.vue';

const props = defineProps({ scopes: Array, keys: Array, secrets: Array, shared: Array, incoming: Array, organizations: Array, pending: Array, twoFactorOn: Boolean, types: Array });
const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const keyForm = ref({ name: '', days: '', scopes: [] });
const secretForm = ref({ name: '', provider: '', value: '', organization_id: '', type: '', details: {} });
const secretType = computed(() => (props.types || []).find(x => x.id === secretForm.value.type) || null);
const typeName = id => (props.types || []).find(x => x.id === id)?.name || id;
const code = ref(''); // the authenticator code, asked for when the second factor is on
const sharing = ref({}); // id -> { grants, uses, pending, email, organization_id, days, to_email, to_organization_id }
const newKey = ref('');
const revealing = ref({}); // id -> { password, value }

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
    newKey.value = out.key;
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
    revealing.value = { ...revealing.value, [id]: { value: out.value } };
});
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
    <SettingsShell current="keys" :title="t('c_personal.set_nav_keys')">
        <template #intro>{{ t('c_personal.intro') }}</template>

        <section class="app-setting-card" aria-labelledby="keys-title">
            <h2 id="keys-title">{{ t('c_personal.keys_title') }}</h2>
            <p>{{ t('c_personal.keys_body') }}</p>
            <div v-if="newKey" role="status" class="app-setting-card">
                <strong>{{ t('c_personal.new_key_title') }}</strong>
                <p>{{ t('c_personal.new_key_body') }}</p>
                <code>{{ newKey }}</code>
                <Btn variant="secondary" @click="copyKey">{{ t('c_personal.copy') }}</Btn>
            </div>
            <form @submit.prevent="createKey">
                <Field :label="t('c_personal.key_name')"><template #control="{ id }"><input :id="id" v-model="keyForm.name" required maxlength="80" :placeholder="t('c_personal.key_name_hint')" class="field-input"></template></Field>
                <Field :label="t('c_personal.key_days')"><template #control="{ id }"><input :id="id" v-model="keyForm.days" type="number" min="1" max="730" class="field-input"></template></Field>
                <fieldset>
                    <legend>{{ t('c_personal.scopes') }}</legend>
                    <CheckboxField v-for="s in scopes" :key="s" :model-value="keyForm.scopes.includes(s)" @update:model-value="on => keyForm.scopes = on ? [...keyForm.scopes, s] : keyForm.scopes.filter(x => x !== s)">{{ s }}</CheckboxField>
                </fieldset>
                <Btn variant="primary" type="submit" :disabled="busy || !keyForm.scopes.length">{{ t('c_personal.create_key') }}</Btn>
            </form>
            <p v-if="!keys.length" class="muted">{{ t('c_personal.no_keys') }}</p>
            <ul>
                <li v-for="k in keys" :key="k.id">
                    <strong>{{ k.name }}</strong> <code>{{ k.key_prefix }}…</code> {{ k.scopes.join(', ') }}
                    <span class="muted"> {{ t('c_personal.last_used') }}: {{ k.last_used_at || t('c_personal.never_used') }}</span>
                    <span v-if="k.expires_at" class="muted"> {{ t('c_personal.expires') }}: {{ k.expires_at }}</span>
                    <span v-if="k.revoked_at"> {{ t('c_personal.revoked') }}</span>
                    <Btn v-else variant="secondary" :disabled="busy" @click="revoke(k.id)">{{ t('c_personal.revoke') }}</Btn>
                </li>
            </ul>
        </section>

        <ServiceScopes />

        <section class="app-setting-card" aria-labelledby="secrets-title">
            <h2 id="secrets-title">{{ t('c_personal.secrets_title') }}</h2>
            <p>{{ t('c_personal.secrets_body') }} <a href="/connections/security">{{ t('c_personal.sec_link') }}</a></p>
            <!-- Lane credential-homes (W-0681): the owner chooses the linked nodes that keep a copy of these credentials. -->
            <p><a href="/connections/homes">{{ t('c_personal.crh_link') }}</a></p>
            <Field v-if="twoFactorOn" :label="t('c_personal.cred_code')"><template #control="{ id }"><input :id="id" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" class="field-input"></template></Field>
            <form @submit.prevent="saveSecret">
                <Field :label="t('c_personal.secret_name')"><template #control="{ id }"><input :id="id" v-model="secretForm.name" required maxlength="80" class="field-input"></template></Field>
                <Field :label="t('c_personal.cred_type')"><template #control="{ id }">
                    <select :id="id" v-model="secretForm.type" @change="secretForm.details = {}" class="select">
                        <option value="">{{ t('c_personal.cred_type_other') }}</option>
                        <option v-for="ty in types" :key="ty.id" :value="ty.id">{{ ty.name }}</option>
                    </select>
                </template></Field>
                <Field v-if="!secretType" :label="t('c_personal.secret_provider')"><template #control="{ id }"><input :id="id" v-model="secretForm.provider" required maxlength="40" class="field-input"></template></Field>
                <Field v-for="fd in secretType?.fields || []" :key="fd.key" :label="fd.label"><template #control="{ id }"><input :id="id" v-model="secretForm.details[fd.key]" :required="fd.required" maxlength="300" autocomplete="off" class="field-input"></template></Field>
                <Field v-if="secretType?.multiline" :label="secretType.secret"><template #control="{ id }"><textarea :id="id" v-model="secretForm.value" required rows="6" autocomplete="off" spellcheck="false" class="field-input"></textarea></template></Field>
                <Field v-else :label="secretType ? secretType.secret : t('c_personal.secret_value')"><template #control="{ id }"><input :id="id" v-model="secretForm.value" type="text" class="field-input settings-secret" data-1p-ignore data-lpignore="true" name="vault-value" required autocomplete="off"></template></Field>
                <Field v-if="organizations.length" :label="t('c_personal.cred_owner')"><template #control="{ id }">
                    <select :id="id" v-model="secretForm.organization_id" class="select">
                        <option value="">{{ t('c_personal.cred_owner_me') }}</option>
                        <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                </template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.save_secret') }}</Btn>
            </form>
            <p v-if="!secrets.length" class="muted">{{ t('c_personal.no_secrets') }}</p>
            <ul>
                <li v-for="s in secrets" :key="s.id">
                    <strong>{{ s.name }}</strong> {{ s.type ? typeName(s.type) : s.provider }} <code>{{ s.hint }}</code>
                    <span v-if="Object.keys(s.details || {}).length" class="muted"> {{ Object.values(s.details).join(' · ') }}</span>
                    <template v-if="revealing[s.id]?.value !== undefined">
                        <code>{{ revealing[s.id].value }}</code>
                        <Btn variant="secondary" @click="hide(s.id)">{{ t('c_personal.hide') }}</Btn>
                    </template>
                    <template v-else>
                        <Field :label="t('c_personal.confirm_password')"><template #control="{ id }"><input :id="id" type="password" autocomplete="current-password" class="field-input" :value="revealing[s.id]?.password || ''" @input="revealing = { ...revealing, [s.id]: { password: $event.target.value } }"></template></Field>
                        <Btn variant="secondary" :disabled="busy" @click="reveal(s.id)">{{ t('c_personal.reveal') }}</Btn>
                    </template>
                    <Btn variant="secondary" :disabled="busy" @click="removeSecret(s.id)">{{ t('c_personal.delete') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" :aria-expanded="!!sharing[s.id]" @click="toggleSharing(s.id)">{{ t('c_personal.cred_sharing') }}</Btn>
                    <span class="muted"> {{ t('c_personal.cred_owned_by') }}: {{ s.owner_label }}</span>
                    <span v-if="s.grants" class="muted"> · {{ t('c_personal.cred_shared_count', { n: s.grants }) }}</span>
                    <span v-if="s.pending" class="muted"> · {{ t('c_personal.cred_offered_to', { who: s.pending }) }}</span>
                    <div v-if="sharing[s.id]" class="app-setting-card">
                        <h3>{{ t('c_personal.cred_who_title') }}</h3>
                        <p class="muted">{{ t('c_personal.cred_who_body') }}</p>
                        <p v-if="!sharing[s.id].grants.length" class="muted">{{ t('c_personal.cred_no_grants') }}</p>
                        <ul>
                            <li v-for="g in sharing[s.id].grants" :key="g.id">
                                <strong>{{ g.grantee }}</strong>
                                <span class="muted"> · {{ g.uses.map(u => t(`c_personal.cns_svc_use_${u}`)).join(', ') }}</span>
                                <span v-if="g.expires_at" class="muted"> {{ t('c_personal.expires') }}: {{ g.expires_at }}</span>
                                <Btn variant="secondary" :disabled="busy" @click="unshare(s.id, g.id)">{{ t('c_personal.cred_stop') }}</Btn>
                            </li>
                        </ul>
                        <form @submit.prevent="share(s.id)">
                            <Field :label="t('c_personal.cred_person_email')"><template #control="{ id }"><input :id="id" v-model="sharing[s.id].email" type="email" maxlength="255" autocomplete="off" class="field-input"></template></Field>
                            <Field v-if="organizations.length" :label="t('c_personal.cred_or_org')"><template #control="{ id }">
                                <select :id="id" v-model="sharing[s.id].organization_id" class="select">
                                    <option value="">{{ t('c_personal.cred_none') }}</option>
                                    <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                </select>
                            </template></Field>
                            <Field :label="t('c_personal.cred_days')"><template #control="{ id }"><input :id="id" v-model="sharing[s.id].days" type="number" min="1" max="3650" class="field-input"></template></Field>
                            <fieldset>
                                <legend>{{ t('c_personal.cns_svc_give_legend') }}</legend>
                                <CheckboxField v-for="u in ['assistant_tools', 'routines']" :key="u" :model-value="sharing[s.id].give.includes(u)" @update:model-value="on => sharing[s.id].give = on ? [...sharing[s.id].give, u] : sharing[s.id].give.filter(x => x !== u)">{{ t(`c_personal.cns_svc_use_${u}`) }}</CheckboxField>
                            </fieldset>
                            <Btn variant="primary" type="submit" :disabled="busy || (!sharing[s.id].email && !sharing[s.id].organization_id)">{{ t('c_personal.cred_share') }}</Btn>
                        </form>
                        <h3>{{ t('c_personal.cred_transfer_title') }}</h3>
                        <p class="muted">{{ t('c_personal.cred_transfer_body') }}</p>
                        <p v-if="sharing[s.id].pending">
                            {{ t('c_personal.cred_offered_to', { who: sharing[s.id].pending }) }}
                            <Btn variant="secondary" :disabled="busy" @click="settle(s.id, 'decline')">{{ t('c_personal.cred_withdraw') }}</Btn>
                        </p>
                        <form v-else @submit.prevent="offer(s.id)">
                            <Field :label="t('c_personal.cred_person_email')"><template #control="{ id }"><input :id="id" v-model="sharing[s.id].to_email" type="email" maxlength="255" autocomplete="off" class="field-input"></template></Field>
                            <Field v-if="organizations.length" :label="t('c_personal.cred_or_org')"><template #control="{ id }">
                                <select :id="id" v-model="sharing[s.id].to_organization_id" class="select">
                                    <option value="">{{ t('c_personal.cred_none') }}</option>
                                    <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                </select>
                            </template></Field>
                            <Btn variant="secondary" type="submit" :disabled="busy || (!sharing[s.id].to_email && !sharing[s.id].to_organization_id)">{{ t('c_personal.cred_offer') }}</Btn>
                        </form>
                        <h3>{{ t('c_personal.cred_log_title') }}</h3>
                        <p v-if="!sharing[s.id].uses.length" class="muted">{{ t('c_personal.cred_no_uses') }}</p>
                        <ul>
                            <li v-for="(u, i) in sharing[s.id].uses" :key="i">
                                {{ u.at }} · {{ u.actor || t('c_personal.cred_the_node') }} · {{ u.use }} · {{ u.outcome }}<span v-if="u.detail"> · {{ u.detail }}</span>
                            </li>
                        </ul>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="incoming.length" class="app-setting-card" aria-labelledby="incoming-title">
            <h2 id="incoming-title">{{ t('c_personal.cred_incoming_title') }}</h2>
            <p>{{ t('c_personal.cred_incoming_body') }}</p>
            <ul>
                <li v-for="c in incoming" :key="c.id">
                    <strong>{{ c.name }}</strong> {{ c.provider }} <span class="muted">{{ t('c_personal.cred_from_to', { from: c.from, to: c.to }) }}</span>
                    <Btn variant="primary" :disabled="busy" @click="settle(c.id, 'accept')">{{ t('c_personal.cred_accept') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="settle(c.id, 'decline')">{{ t('c_personal.cred_decline') }}</Btn>
                </li>
            </ul>
        </section>

        <section v-if="shared.length" class="app-setting-card" aria-labelledby="shared-title">
            <h2 id="shared-title">{{ t('c_personal.cred_shared_title') }}</h2>
            <p>{{ t('c_personal.cred_shared_body') }}</p>
            <ul>
                <li v-for="c in shared" :key="c.id"><strong>{{ c.name }}</strong> {{ c.provider }} <span class="muted">{{ t('c_personal.cred_owned_by') }}: {{ c.owner_label }}</span></li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="drafts-title">
            <h2 id="drafts-title">{{ t('c_personal.drafts_title') }}</h2>
            <p>{{ t('c_personal.drafts_body') }}</p>
            <p v-if="!pending.length" class="muted">{{ t('c_personal.no_drafts') }}</p>
            <article v-for="d in pending" :key="d.id">
                <h3>{{ d.subject }}</h3>
                <p>{{ t('c_personal.to') }}: {{ JSON.parse(d.to_addresses).join(', ') }}</p>
                <pre class="psa-pre">{{ d.body }}</pre>
                <Btn variant="primary" :disabled="busy" @click="decide(d.id, 'approve')">{{ t('c_personal.approve') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="decide(d.id, 'reject')">{{ t('c_personal.reject') }}</Btn>
            </article>
        </section>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </SettingsShell>
</template>
