<script setup>
/**
 * The mark at the top of every page while private media shows on this screen (operator, 2026-12-31).
 * One press hides the private media again. It also goes away by itself after a time with no use.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { PRIVATE_EVENT, closePrivate, readPrivate } from '@/lib/privateMedia';

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const on = computed(() => page.props.privateMedia === true);
const busy = ref(false);
let timer = null;
function gone() {
    router.reload({ only: ['privateMedia'] });
    window.dispatchEvent(new CustomEvent(PRIVATE_EVENT));
}
async function hide() {
    busy.value = true;
    try { await closePrivate(); gone(); } catch { /* the mark stays, so the person sees that it still shows */ } finally { busy.value = false; }
}
watch(on, (yes) => {
    clearInterval(timer);
    if (yes) timer = setInterval(async () => { try { if (!(await readPrivate()).open) gone(); } catch { /* the next look asks again */ } }, 60000);
}, { immediate: true });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <button v-if="on" type="button" class="frame-icon-btn pm-mark" data-private-mark :disabled="busy" :aria-label="t('c_personal.pvm_mark_hide')" :title="t('c_personal.pvm_mark_hide')" @click="hide">
        <Icon name="unlock" size="sm" /><span>{{ t('c_personal.pvm_name') }}</span>
    </button>
</template>

<style scoped>
.pm-mark { display: inline-flex; align-items: center; gap: .4rem; inline-size: auto; padding-inline: .7rem; border: 2px solid var(--status-warning); color: var(--status-warning-fg); font-weight: 600; }
</style>
