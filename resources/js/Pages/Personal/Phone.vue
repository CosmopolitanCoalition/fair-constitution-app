<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';
import { pressTalk, useCarMotion } from '@/lib/carMotion.js';

const { t } = useI18n();
/* Work row W-0925: while the car moves the number field and the pad are not shown. The driver says who to call. */
const { moving } = useCarMotion();
const busy = ref(false), error = ref('');
const status = ref(null);
const number = ref('');
const confirming = ref(false);
let timer = null;
async function load() {
    try { status.value = await wapi('/svc/phone/status'); error.value = ''; } catch (e) { error.value = e.message; }
}
onMounted(() => { load(); timer = setInterval(load, 4000); });
onBeforeUnmount(() => clearInterval(timer));
async function post(path, data) {
    busy.value = true; error.value = '';
    try { await wapi(path, 'POST', data); await load(); } catch (e) { error.value = e.message; } finally { busy.value = false; confirming.value = false; }
}
/* Lane R1: the line state in the person's language, with a mark (the service answers in English words). */
const STATE_LOOK = { 'ready': ['ok', 'check', 'ph_state_ready'], 'in a call': ['info', 'users', 'ph_state_call'], 'on hold': ['warn', 'clock', 'ph_state_hold'], 'not registered': ['warn', 'alert-triangle', 'ph_state_off'] };
const look = st => { const [tone, icon, key] = STATE_LOOK[st] || ['muted', 'info', 'ph_state_unknown']; return { tone, icon, word: t('c_me.' + key) }; };
const press = k => { number.value += k; };
const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];
</script>

<template>
    <MePage page="workspace-phone">
        <template #intro>{{ t('c_personal.ph_intro') }}</template>
        <EmptyState v-if="error" icon="alert-triangle" :title="error" :body="t('c_me.ph_error_body')">
            <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
        </EmptyState>
        <div class="frame-grid">
            <section class="frame-card" aria-labelledby="ph-st">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="phone" size="sm" /></span><h2 id="ph-st">{{ t('c_personal.ph_status') }}</h2></div>
                <p class="ph-state">
                    <span class="frame-chip" :class="'frame-chip--' + look(status?.state).tone"><Icon :name="look(status?.state).icon" size="sm" />{{ status ? look(status.state).word : t('c_personal.ph_unknown') }}</span>
                    <span v-if="status?.peer" class="ph-peer">{{ status.peer }}</span>
                    <span v-if="status?.muted" class="frame-chip"><Icon name="minus" size="sm" />{{ t('c_me.ph_muted') }}</span>
                </p>
                <div class="me-seg">
                    <Btn variant="secondary" :disabled="busy" @click="post('/svc/phone/answer')">{{ t('c_personal.ph_answer') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="post('/svc/phone/hold')">{{ t('c_personal.ph_hold') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="post('/svc/phone/resume')">{{ t('c_personal.ph_resume') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" :pressed="!!status?.muted" @click="post('/svc/phone/mute')">{{ status?.muted ? t('c_personal.ph_unmute') : t('c_personal.dev_mute') }}</Btn>
                    <Btn variant="danger" :disabled="busy" @click="post('/svc/phone/hangup')">{{ t('c_personal.ph_hangup') }}</Btn>
                </div>
            </section>
            <section class="frame-card" aria-labelledby="ph-dial">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="phone" size="sm" /></span><h2 id="ph-dial">{{ t('c_personal.ph_dial') }}</h2></div>
                <div v-if="moving" data-car-moving-voice>
                    <p role="status">{{ t('c_personal.drv_dial_voice') }}</p>
                    <Btn variant="primary" @click="pressTalk">{{ t('c_personal.dvs_car_voice') }}</Btn>
                </div>
                <template v-else>
                <Field :label="t('c_personal.tx_to')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="number" maxlength="16" inputmode="tel"></template>
                </Field>
                <div class="pad"><Btn v-for="k in KEYS" :key="k" variant="secondary" @click="press(k)">{{ k }}</Btn></div>
                <div class="me-seg">
                    <Btn variant="secondary" :aria-label="t('c_personal.psb_erase')" @click="number = number.slice(0, -1)"><span aria-hidden="true">⌫</span></Btn>
                    <Btn v-if="!confirming" variant="primary" :disabled="busy || number.length < 3" @click="confirming = true">{{ t('c_personal.ph_call') }}</Btn>
                    <template v-else>
                        <span role="status">{{ t('c_personal.ph_confirm', { n: number }) }}</span>
                        <Btn variant="primary" :disabled="busy" @click="post('/svc/phone/dial', { number })">{{ t('c_personal.ph_yes') }}</Btn>
                        <Btn variant="secondary" @click="confirming = false">{{ t('c_personal.ph_no') }}</Btn>
                    </template>
                </div>
                </template>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.pad { display: grid; grid-template-columns: repeat(3, minmax(var(--frame-target, 3rem), 5rem)); gap: var(--space-2); margin-block: var(--space-3); }
.pad .btn { min-block-size: var(--frame-target, 3rem); font-size: var(--text-xl); }
.ph-state { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ph-peer { font-weight: 600; overflow-wrap: anywhere; }
</style>
