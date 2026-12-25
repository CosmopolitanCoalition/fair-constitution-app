<script setup>
/**
 * One document out for signature (row W-1115): who signed, the own signing link, the document, the signed PDF
 * and the audit trail. The signature is made in DocuSeal in a new tab. When the person comes back to this tab,
 * the card asks once how it stands. The confirmation in the app is the act that counts.
 * Emits `changed` with the new state of the request and the sentence about the act.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    request: { type: Object, required: true },
    /** The page of the document shows its name already. */
    named: { type: Boolean, default: true },
});
const emit = defineEmits(['changed']);
const { t } = useI18n({ useScope: 'global' });
const lf = useLocaleFormat();
const busy = ref(''), said = ref(''), error = ref('');
const asking = ref(false), keep = ref(null);
let away = false;

async function act(what, quiet = false) {
    if (busy.value) return;
    busy.value = what; error.value = '';
    if (!quiet) said.value = '';
    try {
        const r = await csrfFetch('/signatures/' + props.request.id + '/' + what, { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        const words = quiet ? '' : j.said || t('c_personal.sgn_checked');
        if (j.request) emit('changed', j.request, words);
        if (!quiet) said.value = words;
        asking.value = false;
    } catch (e) { if (!quiet) error.value = e.message; } finally { busy.value = ''; }
}
function back() {
    if (!away || document.visibilityState === 'hidden') return;
    away = false;
    act('check', true);
}
async function ask() { asking.value = true; await nextTick(); keep.value?.focus?.(); }
onMounted(() => window.addEventListener('focus', back));
onBeforeUnmount(() => window.removeEventListener('focus', back));

/* A state is a mark and words, never a colour alone. */
const TONE = { completed: ['check', 'ok'], open: ['clock', 'warn'], preparing: ['clock', 'warn'], declined: ['x', 'muted'], cancelled: ['x', 'muted'] };
const chip = computed(() => TONE[props.request.status] ?? ['minus', 'muted']);
const mark = (s) => (s.status === 'signed' ? (s.needs_confirm ? ['clock', 'warn'] : ['check', 'ok']) : s.status === 'declined' ? ['x', 'muted'] : ['clock', 'warn']);
const guests = computed(() => props.request.signers.filter((s) => s.guest && s.page && !s.me));
const FILES = [['signed', 'c_personal.sgn_get_signed'], ['audit', 'c_personal.sgn_get_audit']];
const kept = computed(() => FILES.filter(([k]) => props.request.files[k]));
const prints = computed(() => [['document', 'c_personal.sgn_print_document'], ['signed', 'c_personal.sgn_print_signed'], ['audit', 'c_personal.sgn_print_audit']]
    .filter(([k]) => props.request.files[k]).map(([k, label]) => ({ k, label: t(label), value: props.request.files[k].sha256 })));
</script>

<template>
    <article class="sgn-card" :aria-label="request.title">
        <div class="sgn-head">
            <h3 v-if="named"><a v-if="request.subject.href" :href="request.subject.href">{{ request.title }}</a><template v-else>{{ request.title }}</template></h3>
            <span class="frame-chip" :class="'frame-chip--' + chip[1]"><Icon :name="chip[0]" size="sm" />{{ request.words }}</span>
        </div>
        <p v-if="request.sent_at" class="muted">{{ t('c_personal.sgn_sent', { when: lf.dateTime(request.sent_at) }) }}</p>
        <p v-if="request.problem" class="settings-notice">{{ request.problem }}</p>

        <ul class="frame-list" :aria-label="t('c_personal.sgn_signers')">
            <li v-for="(s, i) in request.signers" :key="i" class="frame-row">
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ s.me ? t('c_personal.sgn_you', { name: s.name }) : s.name }}</span>
                    <span v-if="s.guest" class="frame-row-s">{{ t('c_personal.sgn_guest') }}</span>
                    <span v-if="s.signed_at" class="frame-row-s">{{ lf.dateTime(s.signed_at) }}</span>
                </span>
                <span class="frame-chip" :class="'frame-chip--' + mark(s)[1]"><Icon :name="mark(s)[0]" size="sm" />{{ s.words }}</span>
            </li>
        </ul>

        <template v-if="request.my.link">
            <p>{{ request.whole ? t('c_personal.sgn_how_whole') : t('c_personal.sgn_how_sheet') }}</p>
        </template>
        <p v-if="request.my.needs_confirm">{{ t('c_personal.sgn_confirm_note') }}</p>
        <div class="sgn-row">
            <a v-if="request.files.document" class="btn btn--secondary" :href="request.files.document.href" target="_blank" rel="noopener"><Icon name="file-text" size="sm" />{{ t('c_personal.sgn_read') }}<span class="sr-only"> {{ t('c_personal.sgn_new_tab') }}</span></a>
            <a v-if="request.my.link" class="btn btn--primary" :href="request.my.link" target="_blank" rel="noopener noreferrer" @click="away = true"><Icon name="external-link" size="sm" />{{ t('c_personal.sgn_sign') }}<span class="sr-only"> {{ t('c_personal.sgn_new_tab') }}</span></a>
            <Btn v-if="request.my.needs_confirm" variant="primary" :disabled="!!busy" @click="act('confirm')"><Icon name="check" size="sm" />{{ t('c_personal.sgn_confirm') }}</Btn>
            <a v-for="[k, label] in kept" :key="k" class="btn btn--secondary" :href="request.files[k].href" download><Icon name="download" size="sm" />{{ t(label) }}</a>
            <Btn v-if="request.status === 'open'" variant="ghost" :disabled="!!busy" @click="act('check')"><Icon name="refresh-cw" size="sm" />{{ busy === 'check' ? t('c_personal.sgn_checking') : t('c_personal.sgn_check') }}</Btn>
            <Btn v-if="request.can_cancel && !asking" variant="ghost" :disabled="!!busy" @click="ask">{{ t('c_personal.sgn_cancel') }}</Btn>
        </div>
        <div v-if="asking && request.can_cancel" class="sgn-ask" role="group" :aria-label="t('c_personal.sgn_cancel')">
            <p>{{ t('c_personal.sgn_cancel_note') }}</p>
            <div class="sgn-row">
                <button ref="keep" type="button" class="btn btn--secondary" @click="asking = false">{{ t('c_personal.sgn_cancel_no') }}</button>
                <Btn variant="danger" :disabled="!!busy" @click="act('cancel')">{{ t('c_personal.sgn_cancel_yes') }}</Btn>
            </div>
        </div>
        <div aria-live="polite"><p v-if="said" class="settings-notice">{{ said }}</p></div>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <details v-for="(g, i) in guests" :key="'g' + i">
            <summary>{{ t('c_personal.sgn_guest_link', { name: g.name }) }}</summary>
            <p class="muted">{{ t('c_personal.sgn_guest_link_note', { name: g.name }) }}</p>
            <CopyValue :label="t('c_personal.sgn_guest_link_label')" :value="g.page" />
            <QrCode :value="g.page" :label="t('c_personal.sgn_guest_link', { name: g.name })" :show-text="false" />
        </details>
        <details v-if="prints.length">
            <summary>{{ t('c_personal.sgn_prints') }}</summary>
            <p class="muted">{{ t('c_personal.sgn_prints_note') }}</p>
            <CopyValue v-for="p in prints" :key="p.k" :label="p.label" :value="p.value" />
        </details>
    </article>
</template>

<style scoped>
.sgn-card { display: grid; gap: var(--space-2); min-inline-size: 0; }
.sgn-card p { margin: 0; overflow-wrap: anywhere; }
.sgn-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); }
.sgn-head h3 { margin: 0; font-size: var(--text-base); overflow-wrap: anywhere; }
.sgn-row { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-3); }
.sgn-row > * { min-block-size: 2.75rem; white-space: normal; }
.sgn-ask { display: grid; gap: var(--space-2); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); }
.sgn-card summary { cursor: pointer; display: flex; align-items: center; min-block-size: 2.75rem; font-weight: 600; }
</style>
