<script setup>
/**
 * Payments/CryptoHandle (W-1117): the public address of a wallet, as text to copy.
 *
 * The server keeps "Bitcoin: bc1q...": the coin, then the address (CryptoAddress.php). The button copies
 * only the address. The box never uses it. A long address breaks over lines and reads left to right.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ text: { type: String, required: true }, label: { type: String, default: '' } });
const { t } = useI18n();
const at = computed(() => props.text.indexOf(': '));
const coin = computed(() => props.text.slice(0, Math.max(0, at.value)));
const address = computed(() => (at.value < 0 ? props.text : props.text.slice(at.value + 2)));
const copied = ref(false);
async function copy() {
    try { await navigator.clipboard.writeText(address.value); copied.value = true; } catch { copied.value = false; }
}
</script>

<template>
    <span>
        <strong>{{ coin }}</strong> <bdi dir="ltr" class="crypto-address">{{ address }}</bdi>
        <Btn variant="ghost" :aria-label="t('c_personal.pay_copy_address', { name: label })" @click="copy">{{ copied ? t('c_personal.pay_copied') : t('c_personal.pay_copy') }}</Btn>
        <span class="visually-hidden" role="status">{{ copied ? t('c_personal.pay_copied') : '' }}</span>
        <span class="muted crypto-check">{{ t('c_personal.pay_crypto_check', { coin }) }}</span>
    </span>
</template>

<style scoped>
.crypto-address { overflow-wrap: anywhere; font-family: var(--font-mono, monospace); }
.crypto-check { display: block; }
</style>
