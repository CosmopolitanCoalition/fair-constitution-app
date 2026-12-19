<script setup>
/* Lane GF5-C: a part of the home flow screens (HomePairWhere, HomeInviteLink), not a step screen.
 * An address as a QR code and as text, with a copy button. The same QR encoder as the shared
 * Sharing/QrCode component (lib/qrCode.js), with the words from the flow's own catalogue so the
 * flow page needs nothing more. A text too long for a QR code shows as text only. */
import { computed, ref } from 'vue'
import { encode, toSvgPath } from '@/lib/qrCode.js'

const props = defineProps({
    value: { type: String, required: true },
    label: { type: String, default: '' },
    copyText: { type: String, default: '' },
    copiedText: { type: String, default: '' },
})
const BORDER = 4
const code = computed(() => { try { return props.value ? encode(props.value) : null } catch { return null } })
const box = computed(() => (code.value ? code.value.size + BORDER * 2 : 0))
const path = computed(() => (code.value ? toSvgPath(code.value.modules, BORDER) : ''))
const copied = ref(false)

async function copy() {
    try {
        await navigator.clipboard.writeText(props.value)
        copied.value = true
        setTimeout(() => (copied.value = false), 1800)
    } catch {
        /* The clipboard is blocked. The address stays on the screen as text to select. */
    }
}
</script>

<template>
    <figure class="home-qr">
        <svg v-if="code" class="home-qr-code" :viewBox="`0 0 ${box} ${box}`" role="img" :aria-label="label + ': ' + value"
             shape-rendering="crispEdges" xmlns="http://www.w3.org/2000/svg">
            <title>{{ label }}</title>
            <rect :width="box" :height="box" fill="#fff" />
            <path :d="path" fill="#000" />
        </svg>
        <figcaption class="home-qr-text">
            <code class="home-qr-address">{{ value }}</code>
            <button v-if="copyText" type="button" class="fs-btn fs-btn--ghost" @click="copy">{{ copied ? copiedText : copyText }}</button>
        </figcaption>
    </figure>
</template>

<style scoped>
.home-qr { display: grid; gap: var(--space-2); justify-items: start; margin: 0; }
.home-qr-code { inline-size: min(40vh, 14rem); block-size: min(40vh, 14rem); }
.home-qr-text { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.home-qr-address { overflow-wrap: anywhere; font-size: var(--text-lg); }
</style>
