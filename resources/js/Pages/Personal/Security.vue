<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import DisplayIdleSetting from '@/Components/Settings/DisplayIdleSetting.vue';
import ThemeChoice from '@/Components/Settings/ThemeChoice.vue';
import { csrfFetch } from '@/lib/csrf';
import { addPasskey, passkeysSupported } from '@/lib/passkeys';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({
    twoFactor: Object, passkeys: Array, sessions: Array, identities: Array, available: Array, operator: Boolean, providers: Array, secrets: Array,
    callbackBase: String, registration: String, displayPin: Object,
    // Lane sec-signin (W-0655): wrong tries on this account, and the node's latest for the operator.
    signInTries: { type: Array, default: () => [] }, nodeSignInTries: { type: Array, default: () => [] },
});
// Lane sec-signin (W-0655): a plain name for each place a secret is tried, and for each outcome.
const SSI_KINDS = ['password', 'operator_password', 'second_factor', 'second_factor_step', 'password_check', 'reset_link', 'passkey', 'api_key', 'app_password', 'pairing_code', 'display_pin', 'locked_area_pin', 'hook_secret', 'invite_code', 'oidc_client', 'kiosk_ticket'];
const ssiKind = k => (SSI_KINDS.includes(k) ? t(`c_personal.ssi_kind_${k}`) : k);
const ssiOutcome = o => (['wrong', 'held', 'released'].includes(o) ? t(`c_personal.ssi_outcome_${o}`) : o);
const { t } = useI18n();
const status = computed(() => usePage().props.flash?.status ?? null);
const busy = ref(false), error = ref(''), notice = ref('');
const password = ref(''), code = ref('');
const setup = ref(null); // { secret, uri } while the person adds the key to their app
const recovery = ref([]);
const blank = () => ({ slug: '', name: '', issuer: '', client_id: '', credential_id: '', scopes: 'openid email profile', enabled: true, allow_registration: false });
const prov = ref(blank());

async function call(path, method, data) {
    const response = await csrfFetch(`/connections/security${path}`, {
        method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined,
    });
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || t('c_personal.failed'));
    return response.status === 204 ? null : response.json();
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const refresh = () => router.reload({ only: ['twoFactor', 'sessions', 'passkeys', 'identities', 'providers', 'available'] });
const canPasskey = passkeysSupported();
const passkeyName = ref('');
const reset = ref({ email: '', clear_second_factor: false });
const resetUrl = ref('');
const newPasskey = () => run(async () => { await addPasskey(passkeyName.value); passkeyName.value = ''; notice.value = t('c_personal.sec_pk_added'); refresh(); });
const endSession = id => run(async () => { await call(id ? `/sessions/${id}` : '/sessions', 'DELETE'); refresh(); });
const removePasskey = id => run(async () => { await call(`/passkeys/${id}`, 'DELETE'); refresh(); });
const makeReset = () => run(async () => { resetUrl.value = (await call('/reset-links', 'POST', reset.value)).url; reset.value = { email: '', clear_second_factor: false }; });

const turnOn = () => run(async () => { setup.value = await call('/two-factor', 'POST', { password: password.value }); password.value = ''; code.value = ''; });
const confirm = () => run(async () => {
    recovery.value = (await call('/two-factor/confirm', 'POST', { code: code.value })).recovery_codes;
    setup.value = null; code.value = ''; refresh();
});
const turnOff = () => run(async () => {
    await call('/two-factor/stop', 'POST', { password: password.value, code: code.value });
    password.value = ''; code.value = ''; recovery.value = []; refresh();
});
/* The display PIN: digits only, kept in a plain numeric field with masked digits. */
const pin = ref(''), pinPassword = ref('');
const pinSet = ref(!!props.displayPin?.set);
const onPin = e => { pin.value = e.target.value.replace(/\D/g, '').slice(0, 8); e.target.value = pin.value; };
async function pinCall(method, data) {
    const response = await csrfFetch('/display/pin', { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(j.message || t('c_personal.failed'));
    pinSet.value = !!j.set;
}
const savePin = () => run(async () => { await pinCall('PUT', { pin: pin.value, password: pinPassword.value }); pin.value = ''; pinPassword.value = ''; notice.value = t('c_personal.gst_pin_saved'); });
const removePin = () => run(async () => { await pinCall('DELETE'); notice.value = t('c_personal.gst_pin_removed'); });
const unlink = id => run(async () => { await call(`/identities/${id}`, 'DELETE'); refresh(); });
/* Sign-in services that publish OpenID Connect settings at a fixed address. A button fills the form.
   The client ID and secret come from the app the operator registers at that service. */
const PRESETS = [
    { slug: 'microsoft', name: 'Microsoft', issuer: 'https://login.microsoftonline.com/common/v2.0' },
    { slug: 'google', name: 'Google', issuer: 'https://accounts.google.com' },
    { slug: 'twitch', name: 'Twitch', issuer: 'https://id.twitch.tv/oauth2' },
    { slug: 'linkedin', name: 'LinkedIn', issuer: 'https://www.linkedin.com/oauth' },
    { slug: 'gitlab', name: 'GitLab', issuer: 'https://gitlab.com' },
    { slug: 'slack', name: 'Slack', issuer: 'https://slack.com' },
    { slug: 'yahoo', name: 'Yahoo', issuer: 'https://api.login.yahoo.com' },
];
const usePreset = ps => { prov.value = { ...prov.value, slug: ps.slug, name: ps.name, issuer: ps.issuer, scopes: prov.value.scopes || 'openid email profile', enabled: true }; };
const saveProvider = () => run(async () => {
    await call('/providers', 'PUT', { ...prov.value, credential_id: prov.value.credential_id || null });
    prov.value = blank(); notice.value = t('c_personal.saved'); refresh();
});
const editProvider = p => { prov.value = { ...p, credential_id: p.credential_id || '', enabled: !!p.enabled, allow_registration: !!p.allow_registration }; };
const deleteProvider = id => run(async () => { await call(`/providers/${id}`, 'DELETE'); refresh(); });
</script>

<template>
    <SettingsShell current="security" :title="t('c_personal.set_nav_security')">
        <template #intro>{{ t('c_personal.sec_intro') }}</template>
        <p v-if="status" role="status">{{ status }}</p>

        <section class="app-setting-card" aria-labelledby="sec-2fa">
            <h2 id="sec-2fa">{{ t('c_personal.sec_2fa_title') }}</h2>
            <p>{{ t('c_personal.sec_2fa_body') }}</p>
            <div v-if="recovery.length" role="status" class="app-setting-card">
                <strong>{{ t('c_personal.sec_recovery_title') }}</strong>
                <p>{{ t('c_personal.sec_recovery_body') }}</p>
                <ul><li v-for="c in recovery" :key="c"><code>{{ c }}</code></li></ul>
            </div>
            <template v-if="twoFactor.on">
                <p><strong>{{ t('c_personal.sec_2fa_on') }}</strong> <span class="muted">{{ t('c_personal.sec_recovery_left', { n: twoFactor.recovery_left }) }}</span></p>
                <form @submit.prevent="turnOff">
                    <Field :label="t('c_personal.sec_password')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="password" type="password" autocomplete="current-password" required></template>
                    </Field>
                    <Field :label="t('c_personal.sec_code')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.sec_turn_off') }}</Btn>
                </form>
            </template>
            <template v-else-if="setup">
                <h3>{{ t('c_personal.sec_setup_title') }}</h3>
                <p>{{ t('c_personal.sec_setup_body') }}</p>
                <p>{{ t('c_personal.sec_setup_key') }}: <code>{{ setup.secret }}</code></p>
                <p><a :href="setup.uri">{{ t('c_personal.sec_setup_open') }}</a></p>
                <form @submit.prevent="confirm">
                    <Field :label="t('c_personal.sec_code')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required></template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_confirm') }}</Btn>
                </form>
            </template>
            <template v-else>
                <p class="muted">{{ t('c_personal.sec_2fa_off') }}</p>
                <form @submit.prevent="turnOn">
                    <Field :label="t('c_personal.sec_password')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="password" type="password" autocomplete="current-password" required></template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_turn_on') }}</Btn>
                </form>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="sec-pk">
            <h2 id="sec-pk">{{ t('c_personal.sec_pk_title') }}</h2>
            <p>{{ t('c_personal.sec_pk_body') }}</p>
            <p v-if="!passkeys.length" class="muted">{{ t('c_personal.sec_pk_none') }}</p>
            <ul>
                <li v-for="k in passkeys" :key="k.id">
                    <strong>{{ k.name }}</strong> <span class="muted">{{ t('c_personal.sec_pk_made') }}: {{ k.created_at }}</span>
                    <span v-if="k.last_used_at" class="muted"> {{ t('c_personal.sec_last_used') }}: {{ k.last_used_at }}</span>
                    <Btn variant="secondary" :disabled="busy" @click="removePasskey(k.id)">{{ t('c_personal.sec_pk_remove') }}</Btn>
                </li>
            </ul>
            <form v-if="canPasskey" @submit.prevent="newPasskey">
                <Field :label="t('c_personal.sec_pk_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="passkeyName" maxlength="80"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_pk_add') }}</Btn>
            </form>
            <p v-else class="muted">{{ t('c_personal.sec_pk_unsupported') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="sec-pin">
            <h2 id="sec-pin">{{ t('c_personal.gst_pin_title') }}</h2>
            <p>{{ t('c_personal.gst_pin_body') }}</p>
            <p class="muted">{{ pinSet ? t('c_personal.gst_pin_on') : t('c_personal.gst_pin_off') }}</p>
            <form @submit.prevent="savePin">
                <Field :label="t('c_personal.gst_pin_new')">
                    <template #control="{ id }"><input :id="id" :value="pin" class="field-input sec-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" minlength="4" maxlength="8" required @input="onPin"></template>
                </Field>
                <Field :label="t('c_personal.sec_password')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="pinPassword" type="password" autocomplete="current-password" required></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy || pin.length < 4">{{ pinSet ? t('c_personal.gst_pin_change') : t('c_personal.gst_pin_set') }}</Btn>
                <Btn v-if="pinSet" variant="secondary" :disabled="busy" @click="removePin">{{ t('c_personal.gst_pin_remove') }}</Btn>
            </form>
        </section>

        <ThemeChoice />
        <DisplayIdleSetting />

        <section class="app-setting-card" aria-labelledby="sec-sess">
            <h2 id="sec-sess">{{ t('c_personal.sec_sess_title') }}</h2>
            <p>{{ t('c_personal.sec_sess_body') }}</p>
            <ul>
                <li v-for="s in sessions" :key="s.id">
                    <strong>{{ s.device }}</strong> <span class="muted">{{ s.ip }} · {{ t('c_personal.sec_last_used') }}: {{ s.last_seen_at }}</span>
                    <span v-if="s.current" class="muted"> · {{ t('c_personal.sec_sess_this') }}</span>
                    <Btn v-else variant="secondary" :disabled="busy" @click="endSession(s.id)">{{ t('c_personal.sec_sess_end') }}</Btn>
                </li>
            </ul>
            <Btn v-if="sessions.length > 1" variant="secondary" :disabled="busy" @click="endSession(null)">{{ t('c_personal.sec_sess_end_others') }}</Btn>
        </section>

        <!-- Lane sec-signin (W-0655): wrong tries on this account. The operator also sees the latest on the whole node. -->
        <section class="app-setting-card" aria-labelledby="ssi-tries">
            <h2 id="ssi-tries">{{ t('c_personal.ssi_title') }}</h2>
            <p>{{ t('c_personal.ssi_body') }}</p>
            <p v-if="!signInTries.length" class="muted">{{ t('c_personal.ssi_none') }}</p>
            <ul>
                <li v-for="(x, i) in signInTries" :key="'own-' + i">
                    <strong>{{ ssiKind(x.kind) }}</strong> {{ ssiOutcome(x.outcome) }}
                    <span class="muted">{{ x.device }} · {{ x.ip }} · {{ x.at }}</span>
                </li>
            </ul>
            <template v-if="operator">
                <h3>{{ t('c_personal.ssi_node_title') }}</h3>
                <p>{{ t('c_personal.ssi_node_body') }}</p>
                <p v-if="!nodeSignInTries.length" class="muted">{{ t('c_personal.ssi_none') }}</p>
                <ul>
                    <li v-for="(x, i) in nodeSignInTries" :key="'node-' + i">
                        <strong>{{ ssiKind(x.kind) }}</strong> {{ ssiOutcome(x.outcome) }}
                        <span class="muted">{{ x.known_account ? t('c_personal.ssi_known') : t('c_personal.ssi_unknown') }} · {{ x.device }} · {{ x.ip }} · {{ x.at }}</span>
                    </li>
                </ul>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="sec-linked">
            <h2 id="sec-linked">{{ t('c_personal.sec_linked_title') }}</h2>
            <p>{{ t('c_personal.sec_linked_body') }}</p>
            <p v-if="!identities.length" class="muted">{{ t('c_personal.sec_no_linked') }}</p>
            <ul>
                <li v-for="i in identities" :key="i.id">
                    <strong>{{ i.provider }}</strong> {{ i.display || i.email }}
                    <span v-if="i.last_used_at" class="muted"> {{ t('c_personal.sec_last_used') }}: {{ i.last_used_at }}</span>
                    <Btn variant="secondary" :disabled="busy" @click="unlink(i.id)">{{ t('c_personal.sec_unlink') }}</Btn>
                </li>
            </ul>
            <p v-if="!available.length" class="muted">{{ t('c_personal.sec_none_offered') }}</p>
            <p v-for="p in available" :key="p.slug">
                <a class="btn btn--secondary" :href="`/auth/${p.slug}/redirect`">{{ t('c_personal.sec_link_with', { name: p.name }) }}</a>
            </p>
        </section>

        <section v-if="operator" class="app-setting-card" aria-labelledby="sec-prov">
            <h2 id="sec-prov">{{ t('c_personal.sec_prov_title') }}</h2>
            <p>{{ t('c_personal.sec_prov_body') }}</p>
            <p class="muted">{{ t('c_personal.sec_registration', { mode: registration }) }}</p>
            <p v-if="!providers.length" class="muted">{{ t('c_personal.sec_prov_none') }}</p>
            <ul>
                <li v-for="p in providers" :key="p.id">
                    <strong>{{ p.name }}</strong> <code>{{ p.slug }}</code> {{ p.issuer }}
                    <span class="muted"> {{ t('c_personal.sec_prov_return') }}: <code>{{ callbackBase }}/{{ p.slug }}/callback</code></span>
                    <Btn variant="secondary" :disabled="busy" @click="editProvider(p)">{{ t('c_personal.sec_prov_edit') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="deleteProvider(p.id)">{{ t('c_personal.sec_prov_delete') }}</Btn>
                </li>
            </ul>
            <p>{{ t('c_personal.sec_prov_presets') }}
                <Btn v-for="ps in PRESETS" :key="ps.slug" variant="secondary" @click="usePreset(ps)">{{ ps.name }}</Btn>
            </p>
            <form @submit.prevent="saveProvider">
                <Field :label="t('c_personal.sec_prov_slug')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="prov.slug" required maxlength="40" pattern="[a-z0-9][a-z0-9-]*"></template>
                </Field>
                <Field :label="t('c_personal.sec_prov_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="prov.name" required maxlength="80"></template>
                </Field>
                <Field :label="t('c_personal.sec_prov_issuer')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="prov.issuer" type="url" required maxlength="300"></template>
                </Field>
                <Field :label="t('c_personal.sec_prov_client')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="prov.client_id" required maxlength="300" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.sec_prov_secret')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="prov.credential_id">
                            <option value="">{{ t('c_personal.sec_prov_no_secret') }}</option>
                            <option v-for="s in secrets" :key="s.id" :value="s.id">{{ s.name }} ({{ s.provider }})</option>
                        </select></template>
                </Field>
                <Field :label="t('c_personal.sec_prov_scopes')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="prov.scopes" maxlength="200"></template>
                </Field>
                <CheckboxField v-model="prov.enabled">{{ t('c_personal.sec_prov_enabled') }}</CheckboxField>
                <CheckboxField v-model="prov.allow_registration">{{ t('c_personal.sec_prov_register') }}</CheckboxField>
                <p v-if="prov.slug" class="muted">{{ t('c_personal.sec_prov_return') }}: <code>{{ callbackBase }}/{{ prov.slug }}/callback</code></p>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_prov_save') }}</Btn>
            </form>
        </section>

        <section v-if="operator" class="app-setting-card" aria-labelledby="sec-reset">
            <h2 id="sec-reset">{{ t('c_personal.sec_reset_title') }}</h2>
            <p>{{ t('c_personal.sec_reset_body') }}</p>
            <div v-if="resetUrl" role="status" class="app-setting-card">
                <strong>{{ t('c_personal.sec_reset_made') }}</strong>
                <p><code>{{ resetUrl }}</code></p>
            </div>
            <form @submit.prevent="makeReset">
                <Field :label="t('c_personal.sec_reset_email')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="reset.email" type="email" required maxlength="255" autocomplete="off"></template>
                </Field>
                <CheckboxField v-model="reset.clear_second_factor">{{ t('c_personal.sec_reset_clear') }}</CheckboxField>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_reset_make') }}</Btn>
            </form>
        </section>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </SettingsShell>
</template>

<style scoped>
/* The PIN digits show as dots. The field stays a text field. */
.sec-pin { letter-spacing: 0.3em; -webkit-text-security: disc; }
</style>
