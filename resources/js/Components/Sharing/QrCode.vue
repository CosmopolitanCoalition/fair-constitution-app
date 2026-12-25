<script setup>
/**
 * A QR code of an address (lane qr-short-links, W-0702). The code is made in this page by
 * lib/qrCode.js: no outside service sees the address. The picture has a quiet zone of four modules
 * and a text alternative. Under it the address is shown as text with a copy button, unless the
 * page shows the address itself (show-text false). A code that holds a one-time link says when it
 * ends.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { encode, toSvgPath } from '@/lib/qrCode.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({
    // The address or text the code holds.
    value: { type: String, required: true },
    // When the link ends: an ISO time, a Date, or milliseconds. Empty when it does not end.
    endsAt: { type: [String, Number, Date], default: null },
    // What the code is for, read by a screen reader before the address.
    label: { type: String, default: '' },
    // Show the address as text with a copy button under the code.
    showText: { type: Boolean, default: true },
    // The width of the picture.
    size: { type: String, default: '12rem' },
    // W-1118: the value is a sign-in, not an address. No text names it, and the page says itself how to scan it.
    secret: { type: Boolean, default: false },
});

const { t } = useI18n();
const fmt = useLocaleFormat();
const copied = ref(false);
const BORDER = 4;

const code = computed(() => {
    try {
        return props.value ? encode(props.value) : null;
    } catch {
        return null; // the text is too long for a QR code
    }
});
const box = computed(() => (code.value ? code.value.size + BORDER * 2 : 0));
const path = computed(() => (code.value ? toSvgPath(code.value.modules, BORDER) : ''));
const alt = computed(() => (props.secret ? props.label || t('c_personal.qrl_alt') : [props.label || t('c_personal.qrl_alt'), props.value].join(': ')));
const ends = computed(() => {
    if (props.endsAt === null || props.endsAt === '' || props.endsAt === undefined) return '';
    const d = props.endsAt instanceof Date ? props.endsAt : new Date(props.endsAt);
    return Number.isNaN(d.getTime()) ? '' : fmt.dateTime(d);
});

async function copy() {
    try {
        await navigator.clipboard.writeText(props.value);
        copied.value = true;
        setTimeout(() => (copied.value = false), 1800);
    } catch {
        /* The clipboard is blocked. The address stays on the page as text to select. */
    }
}
</script>

<template>
    <figure class="qrl">
        <svg v-if="code" class="qrl-code" :style="{ inlineSize: size, blockSize: size }" :viewBox="`0 0 ${box} ${box}`"
            role="img" :aria-label="alt" shape-rendering="crispEdges" xmlns="http://www.w3.org/2000/svg">
            <title>{{ alt }}</title>
            <rect :width="box" :height="box" fill="#fff" />
            <path :d="path" fill="#000" />
        </svg>
        <p v-else class="qrl-note">{{ t('c_personal.qrl_too_long') }}</p>
        <figcaption>
            <p v-if="!secret" class="qrl-note">{{ t('c_personal.qrl_scan') }}</p>
            <div v-if="showText && !secret" class="qrl-text">
                <code class="qrl-address">{{ value }}</code>
                <Btn variant="secondary" size="sm" @click="copy">{{ copied ? t('c_personal.qrl_copied') : t('c_personal.qrl_copy') }}</Btn>
            </div>
            <p v-if="ends" class="qrl-note">{{ t('c_personal.qrl_ends', { when: ends }) }}</p>
        </figcaption>
    </figure>
</template>

<style scoped>
.qrl { margin: 0; display: flex; flex-direction: column; align-items: flex-start; gap: var(--space-2, 0.5rem); }
/* Black on white in every theme, so a phone camera reads it. */
.qrl-code { display: block; max-inline-size: 100%; block-size: auto; background: #fff; border-radius: 0.25rem; }
.qrl-text { display: flex; gap: var(--space-2, 0.5rem); align-items: center; flex-wrap: wrap; }
.qrl-address { overflow-wrap: anywhere; user-select: all; }
.qrl-note { margin: 0; font-size: 0.9rem; opacity: 0.85; }
</style>
