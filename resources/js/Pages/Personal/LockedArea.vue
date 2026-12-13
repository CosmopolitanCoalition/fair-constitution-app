<script setup>
/**
 * Personal/LockedArea — the locked area of the signed-in person (W-0607).
 *
 * The person sets up a way to unlock, opens the area for this session, sees what is locked and
 * takes a lock off. While the area is closed the server sends no title and no content, so this
 * page shows only that a locked area exists. On a shared screen the area never opens.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { passkeysSupported } from '@/lib/passkeys';
import { lockedCall, lockedState, unlockWithPasskey } from '@/lib/lockedArea';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ state: { type: Object, required: true } });
const { t } = useI18n();
const state = ref(props.state);
const busy = ref(false), error = ref(''), notice = ref('');
const code = ref(''), pin = ref(''), newPin = ref(''), password = ref('');
const digits = (e, max) => { const v = e.target.value.replace(/\D/g, '').slice(0, max); e.target.value = v; return v; };

async function run(action, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { state.value = await action(); notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const byPasskey = () => run(unlockWithPasskey, t('c_personal.lck_opened'));
const byCode = () => run(async () => { const s = await lockedCall('/unlock', 'POST', { method: 'code', code: code.value }); code.value = ''; return s; }, t('c_personal.lck_opened'));
const byPin = () => run(async () => { const s = await lockedCall('/unlock', 'POST', { method: 'pin', code: pin.value }); pin.value = ''; return s; }, t('c_personal.lck_opened'));
const closeNow = () => run(() => lockedCall('/close'), t('c_personal.lck_closed'));
const savePin = () => run(async () => { const s = await lockedCall('/pin', 'PUT', { pin: newPin.value, password: password.value }); newPin.value = ''; password.value = ''; return s; }, t('c_personal.lck_pin_saved'));
const removePin = () => run(async () => { const s = await lockedCall('/pin', 'DELETE', { password: password.value }); password.value = ''; return s; }, t('c_personal.lck_pin_removed'));
const release = item => run(() => lockedCall('/items', 'DELETE', { kind: item.kind, id: item.id }), t('c_personal.lck_released'));

// The area closes by itself after the idle time. The page asks now and then, so it shows the truth.
// Asking does not keep the area open.
let timer = null;
onMounted(() => { timer = setInterval(async () => { if (state.value.open && !busy.value) { try { state.value = await lockedState(); } catch { /* the next read asks again */ } } }, 30000); });
onBeforeUnmount(() => clearInterval(timer));
const minutes = () => Math.max(1, Math.round((state.value.idle_seconds || 300) / 60));
</script>

<template>
    <SettingsShell current="locked-area" :title="t('c_personal.lck_title')">
        <template #intro>{{ t('c_personal.lck_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="lck-status">
            <h2 id="lck-status">{{ t('c_personal.lck_status') }}</h2>
            <p v-if="state.shared_screen">{{ t('c_personal.lck_shared_screen') }}</p>
            <p v-else-if="state.open">{{ t('c_personal.lck_is_open', { n: minutes() }) }}</p>
            <p v-else-if="state.exists">{{ t('c_personal.lck_is_closed') }}</p>
            <p v-else>{{ t('c_personal.lck_empty') }}</p>
            <Btn v-if="state.open" variant="secondary" :disabled="busy" @click="closeNow">{{ t('c_personal.lck_close_now') }}</Btn>
        </section>

        <section v-if="!state.shared_screen && !state.open" class="app-setting-card" aria-labelledby="lck-unlock">
            <h2 id="lck-unlock">{{ t('c_personal.lck_unlock') }}</h2>
            <p v-if="!state.methods.passkey && !state.methods.code && !state.methods.pin" class="muted">{{ t('c_personal.lck_no_method') }}</p>
            <p v-if="state.methods.passkey && passkeysSupported()">
                <Btn variant="primary" :disabled="busy" @click="byPasskey">{{ t('c_personal.lck_by_passkey') }}</Btn>
            </p>
            <form v-if="state.methods.code" @submit.prevent="byCode">
                <Field :label="t('c_personal.lck_code')">
                    <template #control="{ id }"><input :id="id" :value="code" class="field-input" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code" maxlength="6" required @input="code = digits($event, 6)"></template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy || code.length !== 6">{{ t('c_personal.lck_by_code') }}</Btn>
            </form>
            <form v-if="state.methods.pin" @submit.prevent="byPin">
                <Field :label="t('c_personal.lck_pin')">
                    <template #control="{ id }"><input :id="id" :value="pin" class="field-input lck-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="12" required @input="pin = digits($event, 12)"></template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy || pin.length < 6">{{ t('c_personal.lck_by_pin') }}</Btn>
            </form>
        </section>

        <section v-if="state.open" class="app-setting-card" aria-labelledby="lck-items">
            <h2 id="lck-items">{{ t('c_personal.lck_items') }}</h2>
            <p v-if="!state.items.length" class="muted">{{ t('c_personal.lck_items_none') }}</p>
            <ul>
                <li v-for="item in state.items" :key="item.kind + item.id">
                    <span class="settings-pill">{{ t(`c_personal.lck_kind_${item.kind}`) }}</span>
                    <span> {{ item.title || t('c_personal.lck_untitled') }} </span>
                    <Btn variant="secondary" :disabled="busy" @click="release(item)">{{ t('c_personal.lck_release') }}</Btn>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.lck_items_hint') }} <Link href="/workspace/notes">{{ t('c_personal.lck_go_notes') }}</Link></p>
        </section>

        <section v-if="!state.shared_screen" class="app-setting-card" aria-labelledby="lck-methods">
            <h2 id="lck-methods">{{ t('c_personal.lck_methods') }}</h2>
            <p>{{ t('c_personal.lck_methods_body') }}</p>
            <ul>
                <li>{{ t('c_personal.lck_m_passkey') }}: {{ state.methods.passkey ? t('c_personal.lck_ready') : t('c_personal.lck_not_set') }}</li>
                <li>{{ t('c_personal.lck_m_code') }}: {{ state.methods.code ? t('c_personal.lck_ready') : t('c_personal.lck_not_set') }}</li>
                <li>{{ t('c_personal.lck_m_pin') }}: {{ state.methods.pin ? t('c_personal.lck_ready') : t('c_personal.lck_not_set') }}</li>
            </ul>
            <p class="muted">{{ t('c_personal.lck_methods_where') }} <Link href="/connections/security">{{ t('c_personal.lck_go_security') }}</Link></p>
            <form @submit.prevent="savePin">
                <Field :label="t('c_personal.lck_pin_new')" :hint="t('c_personal.lck_pin_rule')">
                    <template #control="{ id }"><input :id="id" :value="newPin" class="field-input lck-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" minlength="6" maxlength="12" @input="newPin = digits($event, 12)"></template>
                </Field>
                <Field :label="t('c_personal.lck_password')">
                    <template #control="{ id }"><input :id="id" v-model="password" class="field-input" type="password" autocomplete="current-password" required></template>
                </Field>
                <div class="app-setting-actions">
                    <Btn type="submit" variant="primary" :disabled="busy || newPin.length < 6 || !password">{{ state.methods.pin ? t('c_personal.lck_pin_change') : t('c_personal.lck_pin_set') }}</Btn>
                    <Btn v-if="state.methods.pin" variant="secondary" :disabled="busy || !password" @click="removePin">{{ t('c_personal.lck_pin_remove') }}</Btn>
                </div>
            </form>
        </section>
    </SettingsShell>
</template>

<style scoped>
/* The PIN digits show as dots. The field stays a text field. */
.lck-pin { letter-spacing: 0.3em; -webkit-text-security: disc; }
</style>
