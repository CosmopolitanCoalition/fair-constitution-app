<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';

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
    sharing.value = { ...sharing.value, [id]: { email: '', organization_id: '', days: '', to_email: '', to_organization_id: '', ...(sharing.value[id] || {}), ...out } };
};
const toggleSharing = id => run(async () => {
    if (sharing.value[id]) { const { [id]: _drop, ...rest } = sharing.value; sharing.value = rest; return; }
    await loadAccess(id);
});
const share = id => run(async () => {
    const s = sharing.value[id];
    await call(`/secrets/${id}/grants`, 'POST', { email: s.email || null, organization_id: s.organization_id || null, days: s.days ? Number(s.days) : null, code: code.value || null });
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
                <button class="btn btn--secondary" @click="copyKey">{{ t('c_personal.copy') }}</button>
            </div>
            <form @submit.prevent="createKey">
                <label>{{ t('c_personal.key_name') }} <input v-model="keyForm.name" required maxlength="80" :placeholder="t('c_personal.key_name_hint')"></label>
                <label>{{ t('c_personal.key_days') }} <input v-model="keyForm.days" type="number" min="1" max="730"></label>
                <fieldset>
                    <legend>{{ t('c_personal.scopes') }}</legend>
                    <label v-for="s in scopes" :key="s"><input type="checkbox" :value="s" v-model="keyForm.scopes"> {{ s }}</label>
                </fieldset>
                <button class="btn btn--primary" :disabled="busy || !keyForm.scopes.length">{{ t('c_personal.create_key') }}</button>
            </form>
            <p v-if="!keys.length" class="muted">{{ t('c_personal.no_keys') }}</p>
            <ul>
                <li v-for="k in keys" :key="k.id">
                    <strong>{{ k.name }}</strong> <code>{{ k.key_prefix }}…</code> {{ k.scopes.join(', ') }}
                    <span class="muted"> {{ t('c_personal.last_used') }}: {{ k.last_used_at || t('c_personal.never_used') }}</span>
                    <span v-if="k.expires_at" class="muted"> {{ t('c_personal.expires') }}: {{ k.expires_at }}</span>
                    <span v-if="k.revoked_at"> {{ t('c_personal.revoked') }}</span>
                    <button v-else class="btn btn--secondary" :disabled="busy" @click="revoke(k.id)">{{ t('c_personal.revoke') }}</button>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="secrets-title">
            <h2 id="secrets-title">{{ t('c_personal.secrets_title') }}</h2>
            <p>{{ t('c_personal.secrets_body') }} <a href="/connections/security">{{ t('c_personal.sec_link') }}</a></p>
            <label v-if="twoFactorOn">{{ t('c_personal.cred_code') }} <input v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20"></label>
            <form @submit.prevent="saveSecret">
                <label>{{ t('c_personal.secret_name') }} <input v-model="secretForm.name" required maxlength="80"></label>
                <label>{{ t('c_personal.cred_type') }}
                    <select v-model="secretForm.type" @change="secretForm.details = {}">
                        <option value="">{{ t('c_personal.cred_type_other') }}</option>
                        <option v-for="ty in types" :key="ty.id" :value="ty.id">{{ ty.name }}</option>
                    </select>
                </label>
                <label v-if="!secretType">{{ t('c_personal.secret_provider') }} <input v-model="secretForm.provider" required maxlength="40"></label>
                <label v-for="fd in secretType?.fields || []" :key="fd.key">{{ fd.label }} <input v-model="secretForm.details[fd.key]" :required="fd.required" maxlength="300" autocomplete="off"></label>
                <label v-if="secretType?.multiline">{{ secretType.secret }} <textarea v-model="secretForm.value" required rows="6" autocomplete="off" spellcheck="false"></textarea></label>
                <label v-else>{{ secretType ? secretType.secret : t('c_personal.secret_value') }} <input v-model="secretForm.value" type="text" class="settings-secret" data-1p-ignore data-lpignore="true" name="vault-value" required autocomplete="off"></label>
                <label v-if="organizations.length">{{ t('c_personal.cred_owner') }}
                    <select v-model="secretForm.organization_id">
                        <option value="">{{ t('c_personal.cred_owner_me') }}</option>
                        <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                </label>
                <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.save_secret') }}</button>
            </form>
            <p v-if="!secrets.length" class="muted">{{ t('c_personal.no_secrets') }}</p>
            <ul>
                <li v-for="s in secrets" :key="s.id">
                    <strong>{{ s.name }}</strong> {{ s.type ? typeName(s.type) : s.provider }} <code>{{ s.hint }}</code>
                    <span v-if="Object.keys(s.details || {}).length" class="muted"> {{ Object.values(s.details).join(' · ') }}</span>
                    <template v-if="revealing[s.id]?.value !== undefined">
                        <code>{{ revealing[s.id].value }}</code>
                        <button class="btn btn--secondary" @click="hide(s.id)">{{ t('c_personal.hide') }}</button>
                    </template>
                    <template v-else>
                        <input type="password" autocomplete="current-password" :aria-label="t('c_personal.confirm_password')" :placeholder="t('c_personal.confirm_password')"
                               :value="revealing[s.id]?.password || ''" @input="revealing = { ...revealing, [s.id]: { password: $event.target.value } }">
                        <button class="btn btn--secondary" :disabled="busy" @click="reveal(s.id)">{{ t('c_personal.reveal') }}</button>
                    </template>
                    <button class="btn btn--secondary" :disabled="busy" @click="removeSecret(s.id)">{{ t('c_personal.delete') }}</button>
                    <button class="btn btn--secondary" :disabled="busy" :aria-expanded="!!sharing[s.id]" @click="toggleSharing(s.id)">{{ t('c_personal.cred_sharing') }}</button>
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
                                <span v-if="g.expires_at" class="muted"> {{ t('c_personal.expires') }}: {{ g.expires_at }}</span>
                                <button class="btn btn--secondary" :disabled="busy" @click="unshare(s.id, g.id)">{{ t('c_personal.cred_stop') }}</button>
                            </li>
                        </ul>
                        <form @submit.prevent="share(s.id)">
                            <label>{{ t('c_personal.cred_person_email') }} <input v-model="sharing[s.id].email" type="email" maxlength="255" autocomplete="off"></label>
                            <label v-if="organizations.length">{{ t('c_personal.cred_or_org') }}
                                <select v-model="sharing[s.id].organization_id">
                                    <option value="">{{ t('c_personal.cred_none') }}</option>
                                    <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                </select>
                            </label>
                            <label>{{ t('c_personal.cred_days') }} <input v-model="sharing[s.id].days" type="number" min="1" max="3650"></label>
                            <button class="btn btn--primary" :disabled="busy || (!sharing[s.id].email && !sharing[s.id].organization_id)">{{ t('c_personal.cred_share') }}</button>
                        </form>
                        <h3>{{ t('c_personal.cred_transfer_title') }}</h3>
                        <p class="muted">{{ t('c_personal.cred_transfer_body') }}</p>
                        <p v-if="sharing[s.id].pending">
                            {{ t('c_personal.cred_offered_to', { who: sharing[s.id].pending }) }}
                            <button class="btn btn--secondary" :disabled="busy" @click="settle(s.id, 'decline')">{{ t('c_personal.cred_withdraw') }}</button>
                        </p>
                        <form v-else @submit.prevent="offer(s.id)">
                            <label>{{ t('c_personal.cred_person_email') }} <input v-model="sharing[s.id].to_email" type="email" maxlength="255" autocomplete="off"></label>
                            <label v-if="organizations.length">{{ t('c_personal.cred_or_org') }}
                                <select v-model="sharing[s.id].to_organization_id">
                                    <option value="">{{ t('c_personal.cred_none') }}</option>
                                    <option v-for="o in organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                </select>
                            </label>
                            <button class="btn btn--secondary" :disabled="busy || (!sharing[s.id].to_email && !sharing[s.id].to_organization_id)">{{ t('c_personal.cred_offer') }}</button>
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
                    <button class="btn btn--primary" :disabled="busy" @click="settle(c.id, 'accept')">{{ t('c_personal.cred_accept') }}</button>
                    <button class="btn btn--secondary" :disabled="busy" @click="settle(c.id, 'decline')">{{ t('c_personal.cred_decline') }}</button>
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
                <pre>{{ d.body }}</pre>
                <button class="btn btn--primary" :disabled="busy" @click="decide(d.id, 'approve')">{{ t('c_personal.approve') }}</button>
                <button class="btn btn--secondary" :disabled="busy" @click="decide(d.id, 'reject')">{{ t('c_personal.reject') }}</button>
            </article>
        </section>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </SettingsShell>
</template>
