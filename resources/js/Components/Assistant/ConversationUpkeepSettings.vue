<script setup>
/**
 * W-0631 - the person's settings for a long conversation, on the Memory page.
 * The person picks the share of the model's context size the conversation may fill before
 * older turns are folded into a summary, and the guide note the assistant reads first on every
 * turn. The page shows the size cap of that note and whether the note is cut to it.
 */
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const { t } = useI18n();
const fmt = useLocaleFormat();
const state = ref(null);
const form = ref({ percent: '', note: '' });
const busy = ref(false), error = ref(''), notice = ref('');

function take(j) {
    state.value = j;
    form.value = { percent: j.settings.percent ?? '', note: j.settings.always_first_note_id ?? '' };
}
async function call(method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(method === 'GET' ? '/assistant-conversation/upkeep' : '/assistant-conversation/upkeep/settings',
            { method, headers: { 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.cvu_problem'));
        take(j);
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(() => call('GET'));
function save() {
    const p = form.value.percent === '' || form.value.percent === null ? null : Number(form.value.percent);
    call('POST', { percent: p, always_first_note_id: form.value.note || null }, t('c_personal.cvu_saved'));
}
</script>

<template>
    <section id="cvu-settings" class="app-setting-card" aria-labelledby="cvu-title">
        <h3 id="cvu-title">{{ t('c_personal.cvu_title') }}</h3>
        <p class="muted">{{ t('c_personal.cvu_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <form v-if="state" class="cluster" @submit.prevent="save">
            <Field :label="t('c_personal.cvu_percent')" :hint="t('c_personal.cvu_percent_hint', { node: state.settings.node_percent, context: fmt.number(state.meter.context_tokens), count: fmt.number(state.meter.context_tokens), limit: fmt.number(state.meter.limit_tokens) })">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="form.percent" type="number" min="10" max="90" step="5" inputmode="numeric" :placeholder="String(state.settings.node_percent)"></template>
            </Field>
            <Field :label="t('c_personal.cvu_first')" :hint="t('c_personal.cvu_first_hint', { cap: fmt.number(state.settings.first_cap) })">
                <template #control="{ id }">
                    <select :id="id" class="select" v-model="form.note">
                        <option value="">{{ t('c_personal.cvu_first_none') }}</option>
                        <option v-for="n in state.guide_notes" :key="n.id" :value="n.id">{{ n.title }} ({{ t('c_personal.cvu_chars', { n: fmt.number(n.chars) }) }})</option>
                    </select>
                </template>
            </Field>
            <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.cvu_save') }}</Btn>
        </form>
        <p v-if="state && !state.guide_notes.length" class="muted">{{ t('c_personal.cvu_no_guide') }} <Link href="/workspace/notes">{{ t('c_personal.cvu_notes_link') }}</Link></p>
        <p v-if="state?.first" :class="state.first.cut ? 'field-error' : 'muted'">
            {{ state.first.cut ? t('c_personal.cvu_first_cut', { chars: fmt.number(state.first.chars), count: fmt.number(state.first.chars), cap: fmt.number(state.first.cap) }) : t('c_personal.cvu_first_fits', { chars: fmt.number(state.first.chars), count: fmt.number(state.first.chars), cap: fmt.number(state.first.cap) }) }}
        </p>
    </section>
</template>
