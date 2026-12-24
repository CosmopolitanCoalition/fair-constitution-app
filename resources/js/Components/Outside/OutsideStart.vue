<script setup>
/**
 * Writes to or calls someone who has no node, by email or by telephone (W-0547, W-0548).
 * The messages page and the page People outside the mesh both show it. The first message is held:
 * nothing is sent until the person presses Send in the conversation. A call is placed at once,
 * after the person pressed "Yes, call".
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { focusNext } from '@/lib/focusNext.js';
import { outsideKind } from '@/lib/outsideAddress.js';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({
    /** The address the person typed before: a mail address or a telephone number. */
    address: { type: String, default: '' },
    /** Changes when the ways to reach people changed on the page, so they are read again. */
    version: { type: Number, default: 0 },
});
const emit = defineEmits(['started', 'ready']);
const { t } = useI18n();
const ways = ref(null); // { email, telephone, call, senders }
const busy = ref(false), error = ref(''), confirming = ref(false);
const form = ref({ kind: 'email', address: '', body: '', from: '' });
const isPhone = computed(() => form.value.kind === 'telephone');
const canWrite = computed(() => !!ways.value && (isPhone.value ? ways.value.telephone : ways.value.senders.length > 0));

async function api(path, data = null) {
    error.value = '';
    busy.value = true;
    try {
        const r = await csrfFetch(`/outside${path}`, { method: data ? 'POST' : 'GET', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function read() {
    const j = await api('/ways');
    if (!j) return;
    ways.value = j;
    if (!form.value.from) form.value.from = j.senders[0]?.account || '';
    if (!form.value.address && !j.senders.length && (j.telephone || j.call)) form.value.kind = 'telephone';
    emit('ready', j);
}
function fill(address) {
    const kind = outsideKind(address);
    if (kind) form.value = { ...form.value, kind, address: address.trim() };
}
async function begin() {
    const f = form.value;
    const j = await api('/threads', { kind: f.kind, address: f.address, body: f.body, from: isPhone.value ? null : f.from || null });
    if (j) done(j);
}
async function call() {
    const j = await api('/call', { number: form.value.address });
    confirming.value = false;
    if (j) done(j);
}
function done(j) {
    form.value = { ...form.value, address: '', body: '' };
    emit('started', j);
}
watch(() => props.address, fill);
watch(() => props.version, read);
watch(() => [form.value.kind, form.value.address], () => { confirming.value = false; });
onMounted(() => { fill(props.address); read(); });
</script>

<template>
    <form class="me-form" @submit.prevent="begin">
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <Field :label="t('c_personal.olc_new_kind')">
            <template #control="{ id }"><select :id="id" v-model="form.kind" class="select"><option value="email">{{ t('c_personal.olc_kind_email') }}</option><option value="telephone">{{ t('c_personal.olc_kind_telephone') }}</option></select></template>
        </Field>
        <Field v-if="!isPhone && ways?.senders.length" :label="t('c_personal.mbx_from')">
            <template #control="{ id }"><select :id="id" v-model="form.from" class="select"><option v-for="s in ways.senders" :key="s.account" :value="s.account">{{ s.address }}</option></select></template>
        </Field>
        <p v-else-if="!isPhone && ways" class="muted">{{ t('c_personal.olc_no_sender') }} <a href="/workspace/inbox#mbx-h">{{ t('c_personal.mbx_add') }}</a></p>
        <p v-if="isPhone && ways && !ways.telephone" class="muted">{{ t('c_personal.olc_no_texts') }} <a href="/outside#olc-channels">{{ t('c_personal.olc_channels') }}</a></p>
        <Field :label="t(isPhone ? 'c_personal.olc_new_number' : 'c_personal.olc_new_mail')" :hint="isPhone ? t('c_personal.olc_new_number_hint') : ''">
            <template #control="{ id, describedBy }"><input :id="id" v-model="form.address" class="field-input" :type="isPhone ? 'tel' : 'email'" required maxlength="255" autocomplete="off" :placeholder="isPhone ? '+15555550100' : 'name@example.org'" :aria-describedby="describedBy"></template>
        </Field>
        <Field v-if="canWrite" :label="t('c_personal.olc_new_body')" :hint="t('c_personal.olc_new_note')">
            <template #control="{ id, describedBy }"><textarea :id="id" v-model="form.body" class="field-input" required maxlength="5000" rows="3" :aria-describedby="describedBy"></textarea></template>
        </Field>
        <div class="me-seg">
            <Btn v-if="canWrite" type="submit" variant="primary" :disabled="busy">{{ t('c_personal.olc_new_hold') }}</Btn>
            <template v-if="isPhone && ways?.call">
                <Btn v-if="!confirming" variant="secondary" :disabled="busy || form.address.trim().length < 4" @click="confirming = true; focusNext('ols-yes')"><Icon name="phone" size="sm" />{{ t('c_personal.olc_call') }}</Btn>
                <template v-else>
                    <span role="status">{{ t('c_personal.ph_confirm', { n: form.address }) }}</span>
                    <Btn id="ols-yes" variant="primary" :disabled="busy" @click="call">{{ t('c_personal.ph_yes') }}</Btn>
                    <Btn variant="secondary" @click="confirming = false">{{ t('c_personal.ph_no') }}</Btn>
                </template>
            </template>
        </div>
    </form>
</template>

<style scoped>
.muted { color: var(--gov-fg-muted); }
</style>
