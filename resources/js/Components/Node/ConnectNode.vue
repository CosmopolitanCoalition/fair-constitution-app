<script setup>
/**
 * W-0614 - Connect to another node, on the Links and peers page. The owner enters the address of
 * another node. Both pages then show the same numbers, made from the keys of both nodes. The
 * owners read the numbers to each other and each one confirms. The link starts when both
 * confirmed. The list comes from /node/connect.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
// Lane qr-short-links (W-0702): this node's address as a QR code, for the owner of another node to scan.
import QrCode from '@/Components/Sharing/QrCode.vue';

const emit = defineEmits(['connected']);
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ ready: true, enabled: false, operator: false, this_box: { address: '', name: null }, connections: [] });
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const address = ref('');
const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const tone = s => ({ pending: 'warning', approved: 'success', refused: 'danger' }[s] || 'neutral');

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    const before = state.value.connections.filter(c => c.status === 'approved').length;
    try {
        const r = await csrfFetch(`/node/connect${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (Array.isArray(j.connections)) state.value = j;
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (done) notice.value = done;
        // A new approved link changes the lists of nodes on this page.
        if (state.value.connections.filter(c => c.status === 'approved').length > before && loaded.value) emit('connected');
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
}
const allow = () => call('/allow', 'POST', null, t('c_personal.cnn_allowed_done'));
const start = () => call('', 'POST', { address: address.value }, t('c_personal.cnn_started_done')).then(() => { if (!error.value) address.value = ''; });
// own: the person says that the other box is their own, so its first start offers this person (OwnPerson).
const confirm = (c, own = false) => call(`/${c.id}/confirm`, 'POST', { own }, t(own ? 'c_personal.cnn_confirmed_own' : 'c_personal.cnn_confirmed_done'));
const refuse = (c, mismatch) => call(`/${c.id}/refuse`, 'POST', { mismatch }, t('c_personal.cnn_refused_done'));
const resend = c => call(`/${c.id}/resend`, 'POST', null, t('c_personal.cnn_resent_done'));
onMounted(() => {
    // Lane qr-short-links: an address given in the page address (?address=) fills the field.
    const given = typeof window === 'undefined' ? '' : new URLSearchParams(window.location.search).get('address');
    if (given && given.length <= 300) address.value = given.trim();
    call('', 'GET');
});
</script>

<template>
    <section id="connect" class="app-setting-card" aria-labelledby="cnn-title">
        <h2 id="cnn-title">{{ t('c_personal.cnn_title') }}</h2>
        <p>{{ t('c_personal.cnn_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="loaded && !state.ready" class="muted">{{ t('c_personal.cnn_not_ready') }}</p>

        <template v-if="state.ready">
            <p v-if="state.this_box.address" class="muted">{{ t('c_personal.cnn_this_address', { address: state.this_box.address }) }}</p>
            <details v-if="state.this_box.address" class="cnn-qr">
                <summary>{{ t('c_personal.qrl_node_summary') }}</summary>
                <QrCode :value="state.this_box.address" :label="t('c_personal.qrl_node_label')" />
            </details>

            <template v-if="loaded && !state.enabled">
                <p class="muted">{{ t('c_personal.cnn_off') }}</p>
                <Btn v-if="state.operator" variant="primary" :disabled="busy" @click="allow">{{ t('c_personal.cnn_allow') }}</Btn>
            </template>

            <form v-if="state.enabled && state.operator" @submit.prevent="start">
                <Field :label="t('c_personal.cnn_address')" :hint="t('c_personal.cnn_address_hint')">
                    <template #control="{ id }"><input :id="id" class="field-input" type="text" inputmode="url" autocapitalize="off" spellcheck="false" v-model="address" maxlength="300" autocomplete="off" data-no-i18n placeholder="https://box.example.org"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('c_personal.cnn_connect') }}</Btn>
            </form>
            <p v-if="state.enabled && !state.operator" class="muted">{{ t('c_personal.cnn_owner_only') }}</p>

            <h3>{{ t('c_personal.cnn_list_title') }}</h3>
            <p v-if="loaded && !state.connections.length" class="muted">{{ t('c_personal.cnn_list_none') }}</p>
            <ul class="settings-list">
                <li v-for="c in state.connections" :key="c.id">
                    <p>
                        <strong>{{ c.node }}</strong>
                        <span class="muted"> · {{ c.direction === 'outgoing' ? t('c_personal.cnn_you_asked') : t('c_personal.cnn_they_asked') }}</span>
                        <StatusBadge :tone="tone(c.status)">{{ t(`c_personal.cnn_status_${c.status}`) }}</StatusBadge>
                        <span class="muted"> · {{ day(c.at) }}</span>
                    </p>
                    <p v-if="c.address" class="muted">{{ c.address }}</p>
                    <template v-if="c.status === 'pending'">
                        <p>{{ t('c_personal.cnn_numbers_say') }}</p>
                        <p class="cnn-numbers"><span class="visually-hidden">{{ t('c_personal.cnn_numbers_label') }}</span> <strong>{{ c.fingerprint }}</strong></p>
                        <p class="muted">
                            {{ c.confirmed_here ? t('c_personal.cnn_here_yes') : t('c_personal.cnn_here_no') }}
                            · {{ c.confirmed_there ? t('c_personal.cnn_there_yes') : t('c_personal.cnn_there_no') }}
                        </p>
                    </template>
                    <p v-if="c.status === 'refused'" class="muted">
                        {{ c.refused_side === 'here' ? t('c_personal.cnn_ended_here') : t('c_personal.cnn_ended_there') }}
                        {{ t(`c_personal.cnn_reason_${c.reason || 'refused'}`) }}
                    </p>
                    <p v-if="c.status === 'approved'" class="muted">{{ t('c_personal.cnn_approved_note', { day: day(c.decided_at) }) }}</p>
                    <p v-if="c.not_told" class="muted">{{ t('c_personal.cnn_not_told') }}</p>
                    <div class="cluster">
                        <template v-if="c.can_confirm && c.direction === 'incoming'">
                            <Btn variant="primary" size="sm" :disabled="busy" @click="confirm(c, true)">{{ t('c_personal.cnn_match_own') }}</Btn>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="confirm(c)">{{ t('c_personal.cnn_match_other') }}</Btn>
                        </template>
                        <Btn v-else-if="c.can_confirm" variant="primary" size="sm" :disabled="busy" @click="confirm(c)">{{ t('c_personal.cnn_match') }}</Btn>
                        <Btn v-if="c.can_refuse" variant="secondary" size="sm" :disabled="busy" @click="refuse(c, true)">{{ t('c_personal.cnn_no_match') }}</Btn>
                        <Btn v-if="c.can_refuse" variant="secondary" size="sm" :disabled="busy" @click="refuse(c, false)">{{ t('c_personal.cnn_refuse') }}</Btn>
                        <Btn v-if="c.can_resend" variant="secondary" size="sm" :disabled="busy" @click="resend(c)">{{ c.not_told ? t('c_personal.cnn_send_again') : t('c_personal.cnn_check_again') }}</Btn>
                    </div>
                </li>
            </ul>
        </template>
    </section>
</template>

<style scoped>
.cnn-numbers { font-family: var(--font-mono, monospace); font-size: 1.5rem; letter-spacing: 0.08em; }
</style>
