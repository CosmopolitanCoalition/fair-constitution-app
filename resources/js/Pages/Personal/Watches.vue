<script setup>
/**
 * The Watches page of Settings (lane watches, W-0737). A watch tells the person when something
 * happens: a measure of their monitoring service crosses a value, a device in Home Assistant changes,
 * a timer ends or an event starts. The person types the same words they would say, reads each watch
 * in one sentence and cancels one. The node reads the source. Nothing is written into the service.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ active: Array, ended: Array, ready: Boolean });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const active = ref(props.active || []);
const ended = ref(props.ended || []);
const text = ref('');
const said = ref('');
const busy = ref(false), error = ref('');

const STATUS_KEYS = {
    done: 'c_personal.wch_status_done', cancelled: 'c_personal.wch_status_cancelled',
    expired: 'c_personal.wch_status_expired', gone: 'c_personal.wch_status_gone',
};

function take(j) {
    active.value = j.active || [];
    ended.value = j.ended || [];
}
async function request(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn) {
    busy.value = true; error.value = '';
    try { await fn(); } catch (e) { error.value = e.message || t('c_personal.failed'); } finally { busy.value = false; }
}
const make = () => act(async () => {
    const j = await request('/settings/watches', 'POST', { text: text.value });
    said.value = j.said || '';
    take(j);
    text.value = '';
});
const cancel = id => act(async () => take(await request(`/settings/watches/${id}`, 'DELETE')));
const refresh = () => act(async () => take(await request('/settings/watches/data', 'GET')));
function when(value) {
    if (!value) return '';
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? String(value) : localeFmt.dateTime(d);
}
</script>

<template>
    <SettingsShell current="watches" :title="t('c_personal.wch_title')">
        <template #intro>{{ t('c_personal.wch_intro') }}</template>
        <p v-if="!ready" class="settings-notice">{{ t('c_personal.wch_not_ready') }}</p>
        <p v-if="said" role="status" class="settings-notice">{{ said }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <form class="app-setting-card" aria-labelledby="wch-new" @submit.prevent="make">
            <h2 id="wch-new">{{ t('c_personal.wch_new_title') }}</h2>
            <p>{{ t('c_personal.wch_new_body') }}</p>
            <Field :label="t('c_personal.wch_new_label')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="text" type="text" maxlength="300" required :placeholder="t('c_personal.wch_new_example')"></template>
            </Field>
            <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy || !ready || !text.trim()">{{ t('c_personal.wch_new_save') }}</Btn></div>
            <p class="muted">{{ t('c_personal.wch_new_voice') }}</p>
        </form>

        <section class="app-setting-card" aria-labelledby="wch-active">
            <h2 id="wch-active">{{ t('c_personal.wch_active_title') }}</h2>
            <div class="cluster"><Btn variant="secondary" :disabled="busy" @click="refresh">{{ t('c_personal.wch_refresh') }}</Btn></div>
            <p v-if="!active.length" class="muted">{{ t('c_personal.wch_active_none') }}</p>
            <ul class="settings-list">
                <li v-for="w in active" :key="w.id">
                    <span>{{ w.said }}</span>
                    <span v-if="w.last_value !== null && w.last_value !== ''" class="muted"> · {{ t('c_personal.wch_last_value', { value: w.last_value }) }}</span>
                    <span v-if="w.fired_count > 0" class="settings-pill">{{ t('c_personal.wch_fired', { n: w.fired_count }) }}</span>
                    <div class="cluster"><Btn variant="secondary" :disabled="busy" @click="cancel(w.id)">{{ t('c_personal.wch_cancel') }}</Btn></div>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="wch-ended">
            <h2 id="wch-ended">{{ t('c_personal.wch_ended_title') }}</h2>
            <p v-if="!ended.length" class="muted">{{ t('c_personal.wch_ended_none') }}</p>
            <ul class="settings-list">
                <li v-for="w in ended" :key="w.id">
                    <strong>{{ w.name }}</strong>
                    <span class="settings-pill">{{ t(STATUS_KEYS[w.status] || STATUS_KEYS.done) }}</span>
                    <br>
                    <span v-if="w.ended_reason">{{ w.ended_reason }}</span>
                    <span v-if="w.ended_at" class="muted"> · {{ when(w.ended_at) }}</span>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
