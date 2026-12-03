<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { wapi } from '@/lib/workspaceApi';

const { t } = useI18n();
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
const press = k => { number.value += k; };
const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.ph_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
        <section class="app-setting-card" aria-labelledby="ph-st">
            <h2 id="ph-st">{{ t('c_personal.ph_status') }}</h2>
            <p>{{ status?.state || t('c_personal.ph_unknown') }}<span v-if="status?.peer"> · {{ status.peer }}</span></p>
            <div class="app-setting-actions">
                <button class="btn btn--secondary" :disabled="busy" @click="post('/svc/phone/answer')">{{ t('c_personal.ph_answer') }}</button>
                <button class="btn btn--secondary" :disabled="busy" @click="post('/svc/phone/hold')">{{ t('c_personal.ph_hold') }}</button>
                <button class="btn btn--secondary" :disabled="busy" @click="post('/svc/phone/resume')">{{ t('c_personal.ph_resume') }}</button>
                <button class="btn btn--secondary" :disabled="busy" @click="post('/svc/phone/mute')">{{ t('c_personal.dev_mute') }}</button>
                <button class="btn btn--secondary" :disabled="busy" @click="post('/svc/phone/unmute')">{{ t('c_personal.ph_unmute') }}</button>
                <button class="btn btn--primary" :disabled="busy" @click="post('/svc/phone/hangup')">{{ t('c_personal.ph_hangup') }}</button>
            </div>
        </section>
        <section class="app-setting-card" aria-labelledby="ph-dial">
            <h2 id="ph-dial">{{ t('c_personal.ph_dial') }}</h2>
            <label>{{ t('c_personal.tx_to') }} <input v-model="number" maxlength="16" inputmode="tel"></label>
            <div class="pad"><button v-for="k in KEYS" :key="k" class="btn btn--secondary" @click="press(k)">{{ k }}</button></div>
            <div class="app-setting-actions">
                <button class="btn btn--secondary" @click="number = number.slice(0, -1)">⌫</button>
                <button v-if="!confirming" class="btn btn--primary" :disabled="busy || number.length < 3" @click="confirming = true">{{ t('c_personal.ph_call') }}</button>
                <template v-else>
                    <span>{{ t('c_personal.ph_confirm', { n: number }) }}</span>
                    <button class="btn btn--primary" :disabled="busy" @click="post('/svc/phone/dial', { number })">{{ t('c_personal.ph_yes') }}</button>
                    <button class="btn btn--secondary" @click="confirming = false">{{ t('c_personal.ph_no') }}</button>
                </template>
            </div>
        </section>
    </PageScaffold>
</template>

<style scoped>.pad { display: grid; grid-template-columns: repeat(3, minmax(3rem, 5rem)); gap: 0.5rem; margin-block: 0.75rem; }</style>
