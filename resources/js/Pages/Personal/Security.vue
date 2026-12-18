<script setup>
/**
 * Sign-in and security (lane R1b). The person's second factor, passkeys, display PIN, look of the
 * screens, open sessions, wrong tries and linked accounts. The operator also sees the sign-in
 * services of the node and the one-use sign-in link. A key the person must copy is hidden until
 * they press Show. Every wiring call is the one the page had before the redraw.
 */
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import DisplayIdleSetting from '@/Components/Settings/DisplayIdleSetting.vue';
import ThemeChoice from '@/Components/Settings/ThemeChoice.vue';
import { csrfFetch } from '@/lib/csrf';
import { addPasskey, passkeysSupported } from '@/lib/passkeys';
import { parseTs } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import '../../../css/cga/box-space.css';

const props = defineProps({
    twoFactor: Object, passkeys: Array, sessions: Array, identities: Array, available: Array, operator: Boolean, providers: Array, secrets: Array,
    callbackBase: String, registration: String, displayPin: Object,
    // Lane sec-signin (W-0655): wrong tries on this account, and the node's latest for the operator.
    signInTries: { type: Array, default: () => [] }, nodeSignInTries: { type: Array, default: () => [] },
});
const { t, locale } = useI18n();
// Lane sec-signin (W-0655): a plain name for each place a secret is tried, and for each outcome.
const SSI_KINDS = ['password', 'operator_password', 'second_factor', 'second_factor_step', 'password_check', 'reset_link', 'passkey', 'api_key', 'app_password', 'pairing_code', 'display_pin', 'locked_area_pin', 'hook_secret', 'invite_code', 'oidc_client', 'kiosk_ticket'];
const ssiKind = k => (SSI_KINDS.includes(k) ? t(`c_personal.ssi_kind_${k}`) : t('c_me.sec_try_other'));
const ssiOutcome = o => (['wrong', 'held', 'released'].includes(o) ? t(`c_personal.ssi_outcome_${o}`) : '');
/* A date and time in the person's language. A value the browser cannot read shows nothing. */
const when = v => {
    if (!v) return '';
    const d = parseTs(v);
    return Number.isNaN(d.getTime()) ? '' : d.toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
};
const regMode = computed(() => (['open', 'invite', 'closed'].includes(props.registration) ? t(`c_setupconnect.reg_${props.registration}`) : ''));
const status = computed(() => usePage().props.flash?.status ?? null);
const busy = ref(false), error = ref(''), notice = ref('');
const password = ref(''), code = ref('');
const setup = ref(null); // { secret, uri } while the person adds the key to their app
const setupShown = ref(false);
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

const turnOn = () => run(async () => { setup.value = await call('/two-factor', 'POST', { password: password.value }); setupShown.value = false; password.value = ''; code.value = ''; });
const confirm = () => run(async () => {
    recovery.value = (await call('/two-factor/confirm', 'POST', { code: code.value })).recovery_codes;
    setup.value = null; code.value = ''; refresh();
});
const turnOff = () => run(async () => {
    await call('/two-factor/stop', 'POST', { password: password.value, code: code.value });
    password.value = ''; code.value = ''; recovery.value = []; refresh();
});
const copySetupKey = () => run(async () => { await navigator.clipboard.writeText(setup.value.secret); notice.value = t('c_personal.copied'); });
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
    <MePage :title="t('c_personal.set_nav_security')">
        <template #intro>{{ t('c_personal.sec_intro') }}</template>
        <template #actions>
            <Link href="/connections" class="btn btn--ghost btn--sm"><Icon name="key" size="sm" />{{ t('c_personal.set_nav_keys') }}</Link>
            <Link href="/settings" class="btn btn--ghost btn--sm"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
        </template>

        <p v-if="status" role="status" class="frame-chip frame-chip--info sec-status"><Icon name="info" size="sm" />{{ status }}</p>

        <div class="frame-grid">
            <!-- The second factor: on, being set up, or off. -->
            <section class="frame-card" aria-labelledby="sec-2fa">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="shield" size="sm" /></span>
                    <h2 id="sec-2fa">{{ t('c_personal.sec_2fa_title') }}</h2>
                    <span v-if="twoFactor.on" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.sec_on') }}</span>
                    <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.sec_off') }}</span>
                </div>
                <p>{{ t('c_personal.sec_2fa_body') }}</p>
                <div v-if="recovery.length" role="status" class="sec-box">
                    <h3>{{ t('c_personal.sec_recovery_title') }}</h3>
                    <p>{{ t('c_personal.sec_recovery_body') }}</p>
                    <ul class="sec-codes"><li v-for="c in recovery" :key="c"><code>{{ c }}</code></li></ul>
                </div>
                <template v-if="twoFactor.on">
                    <p class="frame-row-s">{{ t('c_personal.sec_recovery_left', { n: twoFactor.recovery_left }) }}</p>
                    <form class="me-form" @submit.prevent="turnOff">
                        <Field :label="t('c_personal.sec_password')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="password" type="password" autocomplete="current-password" required></template>
                        </Field>
                        <Field :label="t('c_personal.sec_code')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required></template>
                        </Field>
                        <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.sec_turn_off') }}</Btn></div>
                    </form>
                </template>
                <template v-else-if="setup">
                    <h3>{{ t('c_personal.sec_setup_title') }}</h3>
                    <p>{{ t('c_personal.sec_setup_body') }}</p>
                    <div class="frame-card-foot"><a class="btn btn--primary" :href="setup.uri"><Icon name="phone" size="sm" />{{ t('c_personal.sec_setup_open') }}</a></div>
                    <Field :label="t('c_personal.sec_setup_key')" :hint="t('c_me.sec_key_hidden')">
                        <template #control="{ id, describedBy }"><div class="wz-secret">
                            <input :id="id" :aria-describedby="describedBy" class="field-input" :class="{ 'is-hidden': !setupShown }" :value="setup.secret" type="text" readonly autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true">
                            <Btn variant="ghost" :pressed="setupShown" @click="setupShown = !setupShown"><Icon name="lock" size="sm" />{{ setupShown ? t('c_personal.hide') : t('c_personal.reveal') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="copySetupKey"><Icon name="copy" size="sm" />{{ t('c_personal.copy') }}</Btn>
                        </div></template>
                    </Field>
                    <form class="me-form" @submit.prevent="confirm">
                        <Field :label="t('c_personal.sec_code')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required></template>
                        </Field>
                        <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_confirm') }}</Btn></div>
                    </form>
                </template>
                <form v-else class="me-form" @submit.prevent="turnOn">
                    <Field :label="t('c_personal.sec_password')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="password" type="password" autocomplete="current-password" required></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_turn_on') }}</Btn></div>
                </form>
            </section>

            <!-- Passkeys. -->
            <section class="frame-card" aria-labelledby="sec-pk">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="key" size="sm" /></span><h2 id="sec-pk">{{ t('c_personal.sec_pk_title') }}</h2></div>
                <p>{{ t('c_personal.sec_pk_body') }}</p>
                <EmptyState v-if="!passkeys.length" icon="key" :title="t('c_personal.sec_pk_none')" :body="canPasskey ? t('c_me.sec_pk_none_body') : t('c_personal.sec_pk_unsupported')" />
                <ul v-else class="frame-list">
                    <li v-for="k in passkeys" :key="k.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ k.name || t('c_me.sec_pk_unnamed') }}</span>
                            <span class="frame-row-s">{{ t('c_personal.sec_pk_made') }}: {{ when(k.created_at) }}<template v-if="k.last_used_at"> · {{ t('c_personal.sec_last_used') }}: {{ when(k.last_used_at) }}</template></span>
                        </span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="removePasskey(k.id)">{{ t('c_personal.sec_pk_remove') }}</Btn></span>
                    </li>
                </ul>
                <form v-if="canPasskey" id="sec-pk-add" class="me-form" @submit.prevent="newPasskey">
                    <Field :label="t('c_personal.sec_pk_name')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="passkeyName" maxlength="80"></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_personal.sec_pk_add') }}</Btn></div>
                </form>
                <p v-else-if="passkeys.length" class="frame-row-s">{{ t('c_personal.sec_pk_unsupported') }}</p>
            </section>

            <!-- The display PIN for a shared household screen. -->
            <section class="frame-card" aria-labelledby="sec-pin">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                    <h2 id="sec-pin">{{ t('c_personal.gst_pin_title') }}</h2>
                    <span v-if="pinSet" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.sec_pin_set') }}</span>
                    <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.sec_pin_none') }}</span>
                </div>
                <p>{{ t('c_personal.gst_pin_body') }}</p>
                <form class="me-form" @submit.prevent="savePin">
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.gst_pin_new')">
                            <template #control="{ id }"><input :id="id" :value="pin" class="field-input sec-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" minlength="4" maxlength="8" required @input="onPin"></template>
                        </Field>
                        <Field :label="t('c_personal.sec_password')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="pinPassword" type="password" autocomplete="current-password" required></template>
                        </Field>
                    </div>
                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" :disabled="busy || pin.length < 4">{{ pinSet ? t('c_personal.gst_pin_change') : t('c_personal.gst_pin_set') }}</Btn>
                        <Btn v-if="pinSet" variant="ghost" :disabled="busy" @click="removePin">{{ t('c_personal.gst_pin_remove') }}</Btn>
                    </div>
                </form>
            </section>
        </div>

        <ThemeChoice />
        <DisplayIdleSetting />

        <!-- Where the person is signed in. -->
        <section class="frame-card" aria-labelledby="sec-sess">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="log-out" size="sm" /></span>
                <h2 id="sec-sess">{{ t('c_personal.sec_sess_title') }}</h2>
                <Btn v-if="sessions.length > 1" variant="secondary" size="sm" :disabled="busy" @click="endSession(null)">{{ t('c_personal.sec_sess_end_others') }}</Btn>
            </div>
            <p>{{ t('c_personal.sec_sess_body') }}</p>
            <ul class="frame-list">
                <li v-for="s in sessions" :key="s.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ s.device || t('c_me.sec_device_unknown') }}</span>
                        <span class="frame-row-s"><template v-if="s.ip">{{ t('c_me.sec_from_address', { address: s.ip }) }} · </template>{{ t('c_personal.sec_last_used') }}: {{ when(s.last_seen_at) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="s.current" class="frame-chip frame-chip--info"><Icon name="check" size="sm" />{{ t('c_personal.sec_sess_this') }}</span>
                        <Btn v-else variant="ghost" size="sm" :disabled="busy" @click="endSession(s.id)">{{ t('c_personal.sec_sess_end') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <!-- Lane sec-signin (W-0655): wrong tries on this account. The operator also sees the latest on the whole node. -->
        <section class="frame-card" aria-labelledby="ssi-tries">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="alert-triangle" size="sm" /></span><h2 id="ssi-tries">{{ t('c_personal.ssi_title') }}</h2></div>
            <p>{{ t('c_personal.ssi_body') }}</p>
            <EmptyState v-if="!signInTries.length" icon="check" :title="t('c_personal.ssi_none')" />
            <ul v-else class="frame-list">
                <li v-for="(x, i) in signInTries" :key="'own-' + i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ ssiKind(x.kind) }} {{ ssiOutcome(x.outcome) }}</span>
                        <span class="frame-row-s">{{ [x.device, x.ip, when(x.at)].filter(Boolean).join(' · ') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="x.outcome === 'held'" class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_me.sec_try_held') }}</span>
                    </span>
                </li>
            </ul>
            <template v-if="operator">
                <h3>{{ t('c_personal.ssi_node_title') }}</h3>
                <p>{{ t('c_personal.ssi_node_body') }}</p>
                <EmptyState v-if="!nodeSignInTries.length" icon="check" :title="t('c_personal.ssi_none')" />
                <ul v-else class="frame-list">
                    <li v-for="(x, i) in nodeSignInTries" :key="'node-' + i" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ ssiKind(x.kind) }} {{ ssiOutcome(x.outcome) }}</span>
                            <span class="frame-row-s">{{ [x.known_account ? t('c_personal.ssi_known') : t('c_personal.ssi_unknown'), x.device, x.ip, when(x.at)].filter(Boolean).join(' · ') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="x.outcome === 'held'" class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_me.sec_try_held') }}</span>
                        </span>
                    </li>
                </ul>
            </template>
        </section>

        <!-- Outside accounts linked for sign-in. -->
        <section class="frame-card" aria-labelledby="sec-linked">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="user" size="sm" /></span><h2 id="sec-linked">{{ t('c_personal.sec_linked_title') }}</h2></div>
            <p>{{ t('c_personal.sec_linked_body') }}</p>
            <EmptyState v-if="!identities.length" icon="user" :title="t('c_personal.sec_no_linked')" :body="available.length ? t('c_me.sec_linked_none_body') : t('c_personal.sec_none_offered')" />
            <ul v-else class="frame-list">
                <li v-for="i in identities" :key="i.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ i.display || i.email }}</span>
                        <span class="frame-row-s">{{ i.provider }}<template v-if="i.last_used_at"> · {{ t('c_personal.sec_last_used') }}: {{ when(i.last_used_at) }}</template></span>
                    </span>
                    <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="unlink(i.id)">{{ t('c_personal.sec_unlink') }}</Btn></span>
                </li>
            </ul>
            <div v-if="available.length" class="frame-card-foot">
                <a v-for="p in available" :key="p.slug" class="btn btn--secondary" :href="`/auth/${p.slug}/redirect`"><Icon name="plus" size="sm" />{{ t('c_personal.sec_link_with', { name: p.name }) }}</a>
            </div>
            <p v-else-if="identities.length" class="frame-row-s">{{ t('c_personal.sec_none_offered') }}</p>
        </section>

        <!-- The operator: the sign-in services of this node. -->
        <section v-if="operator" class="frame-card" aria-labelledby="sec-prov">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="sec-prov">{{ t('c_personal.sec_prov_title') }}</h2></div>
            <p>{{ t('c_personal.sec_prov_body') }}</p>
            <p v-if="regMode" class="frame-row-s">{{ t('c_setupconnect.reg_t') }}: {{ regMode }}</p>
            <EmptyState v-if="!providers.length" icon="globe" :title="t('c_personal.sec_prov_none')" :body="t('c_me.sec_prov_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="p in providers" :key="p.id" class="frame-row sec-prov-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span class="frame-row-s">{{ p.issuer }}</span>
                        <CopyValue :label="t('c_personal.sec_prov_return')" :value="`${callbackBase}/${p.slug}/callback`" />
                    </span>
                    <span class="frame-row-end">
                        <span v-if="p.enabled" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.sec_prov_offered') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.sec_prov_hidden') }}</span>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="editProvider(p)">{{ t('c_personal.sec_prov_edit') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="deleteProvider(p.id)">{{ t('c_personal.sec_prov_delete') }}</Btn>
                    </span>
                </li>
            </ul>
            <h3>{{ t('c_me.sec_prov_add') }}</h3>
            <p class="frame-row-s">{{ t('c_personal.sec_prov_presets') }}</p>
            <div class="me-seg" role="group" :aria-label="t('c_personal.sec_prov_presets')">
                <Btn v-for="ps in PRESETS" :key="ps.slug" variant="secondary" size="sm" :pressed="prov.slug === ps.slug" @click="usePreset(ps)">{{ ps.name }}</Btn>
            </div>
            <form class="me-form" @submit.prevent="saveProvider">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.sec_prov_name')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="prov.name" required maxlength="80"></template>
                    </Field>
                    <Field :label="t('c_me.sec_prov_short')" :hint="t('c_me.sec_prov_short_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="prov.slug" required maxlength="40" pattern="[a-z0-9][a-z0-9-]*" autocapitalize="off" spellcheck="false"></template>
                    </Field>
                </div>
                <Field :label="t('c_me.sec_prov_issuer')" :hint="t('c_me.sec_prov_issuer_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="prov.issuer" type="url" required maxlength="300"></template>
                </Field>
                <Field :label="t('c_me.sec_prov_client')" :hint="t('c_me.sec_prov_client_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="prov.client_id" required maxlength="300" autocomplete="off" spellcheck="false"></template>
                </Field>
                <Field :label="t('c_me.sec_prov_secret')" :hint="t('c_me.sec_prov_secret_hint')">
                    <template #control="{ id, describedBy }"><select :id="id" :aria-describedby="describedBy" class="select" v-model="prov.credential_id">
                            <option value="">{{ t('c_personal.sec_prov_no_secret') }}</option>
                            <option v-for="s in secrets" :key="s.id" :value="s.id">{{ s.name }} ({{ s.provider }})</option>
                        </select></template>
                </Field>
                <Field :label="t('c_me.sec_prov_scopes')" :hint="t('c_me.sec_prov_scopes_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="prov.scopes" maxlength="200" spellcheck="false"></template>
                </Field>
                <CheckboxField v-model="prov.enabled">{{ t('c_personal.sec_prov_enabled') }}</CheckboxField>
                <CheckboxField v-model="prov.allow_registration">{{ t('c_personal.sec_prov_register') }}</CheckboxField>
                <CopyValue v-if="prov.slug" :label="t('c_personal.sec_prov_return')" :value="`${callbackBase}/${prov.slug}/callback`" />
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_prov_save') }}</Btn></div>
            </form>
        </section>

        <!-- The operator: a one-use link for a person who cannot sign in. -->
        <section v-if="operator" class="frame-card" aria-labelledby="sec-reset">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="door" size="sm" /></span><h2 id="sec-reset">{{ t('c_personal.sec_reset_title') }}</h2></div>
            <p>{{ t('c_personal.sec_reset_body') }}</p>
            <div v-if="resetUrl" role="status" class="sec-box">
                <CopyValue :label="t('c_personal.sec_reset_made')" :value="resetUrl" />
            </div>
            <form class="me-form" @submit.prevent="makeReset">
                <Field :label="t('c_personal.sec_reset_email')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="reset.email" type="email" required maxlength="255" autocomplete="off"></template>
                </Field>
                <CheckboxField v-model="reset.clear_second_factor">{{ t('c_personal.sec_reset_clear') }}</CheckboxField>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.sec_reset_make') }}</Btn></div>
            </form>
        </section>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok sec-status"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
    </MePage>
</template>

<style scoped>
/* The PIN digits show as dots. The field stays a text field. */
.sec-pin { letter-spacing: 0.3em; -webkit-text-security: disc; }
/* A row wraps on a narrow screen, so its actions go under the text. */
.frame-row { flex-wrap: wrap; }
.sec-prov-row { align-items: flex-start; }
.sec-status { white-space: normal; justify-self: start; }
.sec-box { border: 1px solid var(--gov-border-strong); border-radius: var(--radius-lg); padding: var(--space-3); margin-block: var(--space-3); background: var(--gov-surface-2, var(--gov-surface)); }
.sec-box h3 { margin-block-start: 0; }
.sec-codes { list-style: none; padding: 0; margin: 0; display: grid; gap: var(--space-2); grid-template-columns: repeat(auto-fill, minmax(min(100%, 9rem), 1fr)); }
.sec-codes code { font-size: var(--text-base); }
</style>
