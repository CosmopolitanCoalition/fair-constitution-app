<script setup>
/**
 * Pairing one Bluetooth device on the display box (W-0741, lane box-files).
 *
 * The box's pairing agent asks what the device asks: the same digits on both sides (yes or no),
 * digits to type on the device, a fixed PIN to type here, or leave to use a service (yes or no).
 * This panel shows it in large text, sends the answer back, and shows the end: paired, refused,
 * failed or out of time. A device that needs nothing pairs with no question.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ device: { type: Object, required: true } }); // { address, name }
const emit = defineEmits(['done']);
const { t } = useI18n();

const state = ref({ state: 'starting', pin: null, question: false, seconds_left: 0 });
const session = ref('');
const typed = ref('');
const error = ref('');
const sending = ref(false);
const firstBtn = ref(null);
let timer = null;

const ended = computed(() => ['done', 'failed', 'refused', 'timeout', 'stopped'].includes(state.value.state));

async function call(url, method = 'GET', body = null) {
    const r = method === 'GET'
        ? await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        : await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body ?? {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}

function show(j) {
    const before = state.value.state;
    state.value = j;
    if (j.state !== before) nextTick(() => firstBtn.value?.$el?.focus?.());
    clearTimeout(timer);
    if (ended.value) { emit('done', j.state); return; }
    timer = setTimeout(poll, 1000);
}
async function poll() {
    try { show(await call(`/display/box/bluetooth/pin?session=${encodeURIComponent(session.value)}`)); } catch (e) { error.value = e.message; state.value = { ...state.value, state: 'failed' }; emit('done', 'failed'); }
}
async function answer(value) {
    error.value = ''; sending.value = true;
    try { show(await call('/display/box/bluetooth/pin/answer', 'POST', { session: session.value, answer: value })); } catch (e) { error.value = e.message; } finally { sending.value = false; }
}
function sendPin() {
    const v = typed.value.trim();
    if (!/^[0-9]{1,16}$/.test(v)) { error.value = t('c_personal.bxf_pin_digits'); return; }
    answer(v);
}
async function stop() {
    clearTimeout(timer);
    if (!session.value || ended.value) { emit('done', state.value.state); return; }
    try { show(await call('/display/box/bluetooth/pin/stop', 'POST', { session: session.value })); } catch (e) { error.value = e.message; emit('done', 'stopped'); }
}

onMounted(async () => {
    try {
        const j = await call('/display/box/bluetooth/pin', 'POST', { address: props.device.address });
        session.value = j.session;
        show(j);
    } catch (e) { error.value = e.message; state.value = { state: 'failed' }; emit('done', 'failed'); }
});
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="bxp" role="dialog" aria-modal="false" :aria-label="t('c_personal.bxf_pin_title', { name: device.name })">
        <h3>{{ t('c_personal.bxf_pin_title', { name: device.name }) }}</h3>
        <p v-if="state.state === 'starting' || state.state === 'waiting'" role="status">{{ t('c_personal.bxf_pin_wait') }}</p>
        <template v-else-if="state.state === 'confirm'">
            <p>{{ t('c_personal.bxf_pin_confirm') }}</p>
            <p class="bxp-pin" aria-live="assertive">{{ state.pin }}</p>
            <div class="bxp-line">
                <Btn ref="firstBtn" variant="primary" :disabled="sending" @click="answer('yes')">{{ t('c_personal.bxf_pin_yes') }}</Btn>
                <Btn variant="secondary" :disabled="sending" @click="answer('no')">{{ t('c_personal.bxf_pin_no') }}</Btn>
            </div>
        </template>
        <template v-else-if="state.state === 'show'">
            <p>{{ t('c_personal.bxf_pin_show') }}</p>
            <p class="bxp-pin" aria-live="assertive">{{ state.pin }}</p>
        </template>
        <form v-else-if="state.state === 'enter'" class="bxp-line" @submit.prevent="sendPin">
            <label for="bxp-typed">{{ t('c_personal.bxf_pin_enter') }}</label>
            <input id="bxp-typed" v-model="typed" type="text" inputmode="numeric" autocomplete="off" maxlength="16" class="field-input bxp-input">
            <Btn ref="firstBtn" variant="primary" type="submit" :disabled="sending">{{ t('c_personal.bxf_pin_send') }}</Btn>
        </form>
        <template v-else-if="state.state === 'authorize'">
            <p>{{ t('c_personal.bxf_pin_authorize') }}</p>
            <div class="bxp-line">
                <Btn ref="firstBtn" variant="primary" :disabled="sending" @click="answer('yes')">{{ t('c_personal.bxf_pin_yes') }}</Btn>
                <Btn variant="secondary" :disabled="sending" @click="answer('no')">{{ t('c_personal.bxf_pin_no') }}</Btn>
            </div>
        </template>
        <p v-else role="status">{{ t(`c_personal.bxf_pin_end_${state.state}`, { name: device.name }) }}</p>
        <p v-if="!ended && state.seconds_left" class="muted">{{ t('c_personal.bxf_pin_left', { n: state.seconds_left }) }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <Btn v-if="!ended" variant="ghost" @click="stop">{{ t('c_personal.bxf_pin_stop') }}</Btn>
    </div>
</template>

<style scoped>
.bxp { display: grid; gap: 0.5rem; margin-block: 0.8rem; padding: 0.8rem 1rem; border: 2px solid var(--gov-focus, Highlight); border-radius: 0.75rem; }
.bxp-pin { font-size: 2.6rem; font-weight: 700; letter-spacing: 0.3em; font-variant-numeric: tabular-nums; margin: 0; }
.bxp-line { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; }
.bxp-line :deep(.btn) { min-block-size: 3rem; }
.bxp-input { max-inline-size: 12rem; font-size: 1.4rem; }
</style>
