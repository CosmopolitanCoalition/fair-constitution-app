<script setup>
/** One quiet line in place of the raw 502 window. The rules are in lib/boxAway.js. */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { createBoxAway } from '@/lib/boxAway.js';

const { t } = useI18n({ useScope: 'global' });
const state = ref(null);
const here = () => window.location.pathname + window.location.search;
const pathOf = (url) => { try { const u = new URL(url, window.location.href); return u.pathname + u.search; } catch { return here(); } };
const away = createBoxAway((value) => { state.value = value; }, {
    ask: async () => (await fetch('/up', { cache: 'no-store' })).ok,
    open: (url) => (url === here() ? router.reload() : router.visit(url)),
});
let stop = null;
onMounted(() => {
    stop = router.on('invalid', (event) => {
        const { status, config = {} } = event.detail.response ?? {};
        const purpose = config.headers?.get?.('Purpose') ?? config.headers?.Purpose;
        if (away.take({ status, method: config.method, url: pathOf(config.url), prefetch: purpose === 'prefetch' })) event.preventDefault();
    });
});
onBeforeUnmount(() => { stop?.(); away.close(); });
</script>

<template>
    <div v-if="state" class="box-away" role="status" aria-live="polite" data-box-away>
        <p>{{ t(`c_loading.away_${state}`) }}</p>
        <button type="button" @click="away.close()">{{ t('c_loading.dismiss') }}</button>
    </div>
</template>

<style scoped>
.box-away { position: fixed; inset-block-end: 1rem; inset-inline: 1rem; margin-inline: auto; max-inline-size: 40rem; z-index: 10001; display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; padding: .9rem 1.1rem; border: 2px solid var(--gov-border); border-radius: .75rem; background: var(--gov-surface); color: var(--gov-fg-strong); box-shadow: var(--shadow-sm); }
.box-away p { margin: 0; flex: 1; min-inline-size: 12rem; font-weight: 600; }
.box-away button { min-block-size: 2.75rem; padding: .5rem 1rem; border: 1px solid var(--gov-border); border-radius: 2rem; background: transparent; color: inherit; font: inherit; cursor: pointer; }
.box-away button:focus-visible { outline: 3px solid currentColor; outline-offset: 2px; }
</style>
