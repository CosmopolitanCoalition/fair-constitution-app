<script setup>
/**
 * The Watches page of Settings (lane watches, W-0737). A watch tells the person when something
 * happens: a measure of their monitoring service crosses a value, a device in Home Assistant changes,
 * a timer ends or an event starts. The person types the same words they would say, reads each watch
 * in one sentence and cancels one. The node reads the source. Nothing is written into the service.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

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

// Lane R1b: an ended watch as a chip, an icon and a word.
const STATUS_ICONS = { done: ['frame-chip--ok', 'check'], cancelled: ['frame-chip--muted', 'x'], expired: ['frame-chip--muted', 'clock'], gone: ['frame-chip--warn', 'alert-triangle'] };
const endChip = w => STATUS_ICONS[w.status] || STATUS_ICONS.done;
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
    <MePage settings :title="t('c_personal.wch_title')">
        <template #intro>{{ t('c_personal.wch_intro') }}</template>
        <template #actions>
            <Btn variant="ghost" size="sm" :disabled="busy" @click="refresh"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.wch_refresh') }}</Btn>
        </template>
        <p v-if="!ready" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_personal.wch_not_ready') }}</p>
        <p v-if="said" role="status" class="settings-notice">{{ said }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="wch-active">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="bell" size="sm" /></span><h2 id="wch-active">{{ t('c_personal.wch_active_title') }}</h2></div>
            <EmptyState v-if="!active.length" icon="bell" :title="t('c_personal.wch_active_none')" :body="t('c_personal.wch_new_body')">
                <a v-if="ready" href="#wch-new" class="btn btn--ghost btn--sm">{{ t('c_personal.wch_new_title') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="w in active" :key="w.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ w.said }}</span>
                        <span v-if="w.last_value !== null && w.last_value !== ''" class="frame-row-s">{{ t('c_personal.wch_last_value', { value: w.last_value }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="w.fired_count > 0" class="frame-chip frame-chip--info"><Icon name="bell" size="sm" />{{ t('c_personal.wch_fired', { n: w.fired_count }) }}</span>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="cancel(w.id)">{{ t('c_personal.wch_cancel') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="wch-new">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="wch-new">{{ t('c_personal.wch_new_title') }}</h2></div>
            <p>{{ t('c_personal.wch_new_body') }}</p>
            <form class="me-form" @submit.prevent="make">
                <Field :label="t('c_personal.wch_new_label')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="text" type="text" maxlength="300" required :placeholder="t('c_personal.wch_new_example')"></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy || !ready || !text.trim()">{{ t('c_personal.wch_new_save') }}</Btn></div>
            </form>
            <p class="frame-row-s"><Icon name="mic" size="sm" /> {{ t('c_personal.wch_new_voice') }}</p>
        </section>

        <section class="frame-card" aria-labelledby="wch-ended">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="wch-ended">{{ t('c_personal.wch_ended_title') }}</h2></div>
            <EmptyState v-if="!ended.length" icon="clock" :title="t('c_personal.wch_ended_none')" />
            <ul v-else class="frame-list">
                <li v-for="w in ended" :key="w.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ w.name }}</span>
                        <span v-if="w.ended_reason || w.ended_at" class="frame-row-s">{{ w.ended_reason }}<template v-if="w.ended_reason && w.ended_at"> · </template>{{ when(w.ended_at) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="endChip(w)[0]"><Icon :name="endChip(w)[1]" size="sm" />{{ t(STATUS_KEYS[w.status] || STATUS_KEYS.done) }}</span>
                    </span>
                </li>
            </ul>
        </section>
    </MePage>
</template>
