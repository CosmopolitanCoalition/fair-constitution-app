<script setup>
/**
 * Personal/LockedArea — the locked area of the signed-in person (W-0607).
 *
 * The person sets up a way to unlock, opens the area for this session, sees what is locked and
 * takes a lock off. While the area is closed the server sends no title and no content, so this
 * page shows only that a locked area exists. On a shared screen the area never opens.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { passkeysSupported } from '@/lib/passkeys';
import { lockedCall, lockedState, unlockWithPasskey } from '@/lib/lockedArea';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

const props = defineProps({ state: { type: Object, required: true } });
const { t } = useI18n();
const state = ref(props.state);
const busy = ref(false), error = ref(''), notice = ref('');
const code = ref(''), pin = ref(''), newPin = ref(''), again = ref(''), current = ref(''), password = ref('');
// The first PIN needs nothing else. A change needs the PIN of now, or the account password when the PIN is forgotten.
const proof = () => (current.value ? { current: current.value } : password.value ? { password: password.value } : {});
const proven = computed(() => state.value.first_pin || current.value.length >= 6 || !!password.value);
const clear = () => { newPin.value = again.value = current.value = password.value = ''; };
const digits = (e, max) => { const v = e.target.value.replace(/\D/g, '').slice(0, max); e.target.value = v; return v; };

async function run(action, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { state.value = await action(); notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const byPasskey = () => run(unlockWithPasskey, t('c_personal.lck_opened'));
const byCode = () => run(async () => { const s = await lockedCall('/unlock', 'POST', { method: 'code', code: code.value }); code.value = ''; return s; }, t('c_personal.lck_opened'));
const byPin = () => run(async () => { const s = await lockedCall('/unlock', 'POST', { method: 'pin', code: pin.value }); pin.value = ''; return s; }, t('c_personal.lck_opened'));
const closeNow = () => run(() => lockedCall('/close'), t('c_personal.lck_closed'));
const savePin = () => run(async () => { const s = await lockedCall('/pin', 'PUT', { pin: newPin.value, again: again.value, ...proof() }); clear(); return s; }, t('c_personal.lck_pin_saved'));
const removePin = () => run(async () => { const s = await lockedCall('/pin', 'DELETE', proof()); clear(); return s; }, t('c_personal.lck_pin_removed'));
const release = item => run(() => lockedCall('/items', 'DELETE', { kind: item.kind, id: item.id }), t('c_personal.lck_released'));

// The area closes by itself after the idle time. The page asks now and then, so it shows the truth.
// Asking does not keep the area open.
let timer = null;
onMounted(() => { timer = setInterval(async () => { if (state.value.open && !busy.value) { try { state.value = await lockedState(); } catch { /* the next read asks again */ } } }, 30000); });
onBeforeUnmount(() => clearInterval(timer));
// Lane R1b: the three ways to unlock, each a row with its state in a word.
const methodRows = [{ key: 'passkey', label: 'c_personal.lck_m_passkey' }, { key: 'code', label: 'c_personal.lck_m_code' }, { key: 'pin', label: 'c_personal.lck_m_pin' }];
const minutes = () => Math.max(1, Math.round((state.value.idle_seconds || 300) / 60));
</script>

<template>
    <MePage settings :title="t('c_personal.lck_title')">
        <template #intro>{{ t('c_personal.lck_intro') }}</template>
        <template #actions>
            <Btn v-if="state.open" variant="secondary" size="sm" :disabled="busy" @click="closeNow"><Icon name="lock" size="sm" />{{ t('c_personal.lck_close_now') }}</Btn>
            <Link href="/workspace/notes" class="btn btn--ghost btn--sm"><Icon name="file-text" size="sm" />{{ t('c_personal.lck_go_notes') }}</Link>
        </template>

        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="lck-status">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="lock" size="sm" /></span><h2 id="lck-status">{{ t('c_personal.lck_status') }}</h2></div>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">
                            <template v-if="state.shared_screen">{{ t('c_me.la_state_shared') }}</template>
                            <template v-else-if="state.open">{{ t('c_me.la_state_open') }}</template>
                            <template v-else-if="state.exists">{{ t('c_me.la_state_closed') }}</template>
                            <template v-else>{{ t('c_me.la_state_empty') }}</template>
                        </span>
                        <span class="frame-row-s">
                            <template v-if="state.shared_screen">{{ t('c_personal.lck_shared_screen') }}</template>
                            <template v-else-if="state.open">{{ t('c_personal.lck_is_open', { n: minutes() }) }}</template>
                            <template v-else-if="state.exists">{{ t('c_personal.lck_is_closed') }}</template>
                            <template v-else>{{ t('c_personal.lck_empty') }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="state.shared_screen" class="frame-chip frame-chip--warn"><Icon name="monitor" size="sm" />{{ t('c_me.la_chip_shared') }}</span>
                        <span v-else-if="state.open" class="frame-chip frame-chip--info"><Icon name="key" size="sm" />{{ t('c_me.la_chip_open') }}</span>
                        <span v-else class="frame-chip frame-chip--ok"><Icon name="lock" size="sm" />{{ t('c_me.la_chip_closed') }}</span>
                    </span>
                </li>
            </ul>
        </section>

        <section v-if="!state.shared_screen && !state.open" class="frame-card" aria-labelledby="lck-unlock">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="key" size="sm" /></span><h2 id="lck-unlock">{{ t('c_personal.lck_unlock') }}</h2></div>
            <EmptyState v-if="!state.methods.passkey && !state.methods.code && !state.methods.pin" icon="key" :title="t('c_me.la_no_method_title')" :body="t('c_personal.lck_no_method')">
                <a href="#lck-methods" class="btn btn--ghost btn--sm">{{ t('c_personal.lck_pin_set') }}</a>
            </EmptyState>
            <div v-else class="me-form">
                <div v-if="state.methods.passkey && passkeysSupported()">
                    <Btn variant="primary" :disabled="busy" @click="byPasskey"><Icon name="key" size="sm" />{{ t('c_personal.lck_by_passkey') }}</Btn>
                </div>
                <form v-if="state.methods.code" class="me-form" @submit.prevent="byCode">
                    <Field :label="t('c_personal.lck_code')">
                        <template #control="{ id }"><input :id="id" :value="code" class="field-input" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code" maxlength="6" required @input="code = digits($event, 6)"></template>
                    </Field>
                    <div><Btn type="submit" variant="secondary" :disabled="busy || code.length !== 6">{{ t('c_personal.lck_by_code') }}</Btn></div>
                </form>
                <form v-if="state.methods.pin" class="me-form" @submit.prevent="byPin">
                    <Field :label="t('c_personal.lck_pin')">
                        <template #control="{ id }"><input :id="id" :value="pin" class="field-input lck-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="12" required @input="pin = digits($event, 12)"></template>
                    </Field>
                    <div><Btn type="submit" variant="secondary" :disabled="busy || pin.length < 6">{{ t('c_personal.lck_by_pin') }}</Btn></div>
                </form>
            </div>
        </section>

        <section v-if="state.open" class="frame-card" aria-labelledby="lck-items">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="lock" size="sm" /></span><h2 id="lck-items">{{ t('c_personal.lck_items') }}</h2></div>
            <EmptyState v-if="!state.items.length" icon="lock" :title="t('c_personal.lck_items_none')" :body="t('c_me.la_items_none_body')">
                <Link href="/workspace/notes" class="btn btn--ghost btn--sm">{{ t('c_personal.lck_go_notes') }}</Link>
            </EmptyState>
            <template v-else>
                <ul class="frame-list">
                    <li v-for="item in state.items" :key="item.kind + item.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ item.title || t('c_personal.lck_untitled') }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.lck_kind_${item.kind}`) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip"><Icon name="lock" size="sm" />{{ t('c_me.la_chip_locked') }}</span>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="release(item)">{{ t('c_personal.lck_release') }}</Btn>
                        </span>
                    </li>
                </ul>
                <p class="frame-row-s">{{ t('c_personal.lck_items_hint') }}</p>
            </template>
        </section>

        <section v-if="!state.shared_screen || state.first_pin" class="frame-card" aria-labelledby="lck-methods">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="shield" size="sm" /></span><h2 id="lck-methods">{{ t('c_personal.lck_methods') }}</h2></div>
            <p>{{ t('c_personal.lck_methods_body') }}</p>
            <ul class="frame-list">
                <li v-for="m in methodRows" :key="m.key" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t(m.label) }}</span></span>
                    <span class="frame-row-end">
                        <span v-if="state.methods[m.key]" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.lck_ready') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.lck_not_set') }}</span>
                        <Link v-if="m.key !== 'pin'" href="/connections/security" class="btn btn--ghost btn--sm">{{ t('c_personal.lck_go_security') }}</Link>
                    </span>
                </li>
            </ul>
            <form class="me-form" @submit.prevent="savePin">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.lck_pin_new')" :hint="t('c_personal.lck_pin_rule')">
                        <template #control="{ id }"><input :id="id" :value="newPin" class="field-input lck-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" minlength="6" maxlength="12" @input="newPin = digits($event, 12)"></template>
                    </Field>
                    <Field :label="t('c_personal.pvm_again')" :error="again.length >= newPin.length && again && again !== newPin ? t('c_personal.pvm_differ') : ''">
                        <template #control="{ id }"><input :id="id" :value="again" class="field-input lck-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="12" @input="again = digits($event, 12)"></template>
                    </Field>
                </div>
                <div v-if="!state.first_pin" class="me-form-pair">
                    <Field v-if="state.methods.pin" :label="t('c_personal.pvm_current')">
                        <template #control="{ id }"><input :id="id" :value="current" class="field-input lck-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="12" @input="current = digits($event, 12)"></template>
                    </Field>
                    <Field :label="state.methods.pin ? t('c_personal.pvm_or_password') : t('c_personal.lck_password')">
                        <template #control="{ id }"><input :id="id" v-model="password" class="field-input" type="password" autocomplete="current-password"></template>
                    </Field>
                </div>
                <div class="frame-card-foot">
                    <Btn type="submit" variant="primary" :disabled="busy || newPin.length < 6 || again !== newPin || !proven">{{ state.methods.pin ? t('c_personal.lck_pin_change') : t('c_personal.lck_pin_set') }}</Btn>
                    <Btn v-if="state.methods.pin" variant="secondary" :disabled="busy || !proven" @click="removePin">{{ t('c_personal.lck_pin_remove') }}</Btn>
                </div>
            </form>
        </section>
    </MePage>
</template>

<style scoped>
/* The PIN digits show as dots. The field stays a text field. */
.lck-pin { letter-spacing: 0.3em; -webkit-text-security: disc; }
</style>
