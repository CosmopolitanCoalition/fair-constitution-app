<script setup>
/**
 * Map/BootFrontNotice — lane atlas-boot (W-0721).
 *
 * A place that waits in a subtree boot moved to the front when its page opened. This notice says
 * "starting now" and asks the server every few seconds until the place is ready. It stops asking
 * when the place is ready, when the boot needs a review, or when the page closes.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    boot: { type: Object, required: true },
    placeId: { type: String, required: true },
});
const { t } = useI18n();
const state = ref(props.boot?.state || 'none');
const POLL_MS = 5000;
let timer = null;

const text = computed(() => ({
    starting: t('c_personal.atb_boot_starting'),
    waiting: t('c_personal.atb_boot_waiting'),
    ready: t('c_personal.atb_boot_ready'),
    review: t('c_personal.atb_boot_review'),
}[state.value] || ''));

async function poll() {
    try {
        const r = await fetch(`/api/jurisdictions/${props.placeId}/boot-state`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) {
            const j = await r.json();
            const was = state.value;
            state.value = j.state || 'none';
            if (state.value === 'ready' && was !== 'ready') {
                // The place has its institutions now. The page reads them again.
                router.reload({ preserveScroll: true });
            }
        }
    } catch { /* the next poll tries again */ }
    if (state.value === 'starting' || state.value === 'waiting') timer = setTimeout(poll, POLL_MS);
}

onMounted(() => {
    if (state.value === 'starting' || state.value === 'waiting') timer = setTimeout(poll, POLL_MS);
});
onBeforeUnmount(() => { if (timer) clearTimeout(timer); });
</script>

<template>
    <p v-if="text" role="status" class="banner" :class="state === 'ready' ? 'banner--success' : state === 'review' ? 'banner--warning' : 'banner--info'">
        {{ text }}
    </p>
</template>
