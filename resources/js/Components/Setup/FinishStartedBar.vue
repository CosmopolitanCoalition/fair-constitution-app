<script>
/* One answer for the whole page session: the shell mounts the bar again on each page. */
const memo = { closed: false, cached: null };
</script>

<script setup>
/**
 * Setup flow S1.5 (W-0776, design S9.3): the 'Finish getting started' bar.
 *
 * Mounted once in the signed-in shell (Layouts/AppShellV2.vue). It reads GET /api/setup/steps and
 * shows while step S1.5 (getting to know you) is neither done nor skipped. A person who registered
 * from an invite lands where the link pointed; this bar leads them to S1.5 from that page.
 * 'Not now' marks the step skipped. Once closed, the bar asks nothing again in this page session.
 */
import { onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { BAR_HREF, MARK_URL, STEPS_URL, barShows, quietPage } from '@/lib/finishStartedBar.js';

const props = defineProps({
    // The address of the page, for the pages where the bar never shows.
    url: { type: String, default: '' },
});
const { t } = useI18n();
const data = ref(null);
const busy = ref(false);
const failed = ref(false);
const shown = ref(false);

function decide() {
    shown.value = !memo.closed && barShows(data.value, props.url);
}

async function load() {
    if (memo.closed) return;
    if (quietPage(props.url)) {
        // The step may be answered on this page. The next page reads the state again.
        memo.cached = null;
        shown.value = false;
        return;
    }
    if (memo.cached) { data.value = memo.cached; decide(); return; }
    try {
        const r = await fetch(STEPS_URL, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        memo.cached = await r.json();
        data.value = memo.cached;
        if (!barShows(memo.cached, '/')) memo.closed = true;
        decide();
    } catch {
        // No bar when the address does not answer. The Finish setting up card on the home page still lists the step.
    }
}

async function notNow() {
    busy.value = true; failed.value = false;
    try {
        const r = await csrfFetch(MARK_URL, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ state: 'skipped' }) }, t);
        if (!r.ok) throw new Error('mark');
        memo.closed = true;
        shown.value = false;
    } catch {
        failed.value = true;
    } finally {
        busy.value = false;
    }
}

onMounted(load);
watch(() => props.url, load);
</script>

<template>
    <div v-if="shown" class="finish-started-bar" role="region" :aria-label="t('c_setuppersonal.bar_title')">
        <p class="finish-started-bar__text">
            <strong>{{ t('c_setuppersonal.bar_title') }}</strong>
            {{ t('c_setuppersonal.bar_body') }}
        </p>
        <div class="cluster">
            <Link :href="BAR_HREF" class="btn btn--primary">{{ t('c_setuppersonal.bar_open') }}</Link>
            <button type="button" class="btn btn--ghost" :disabled="busy" @click="notNow">{{ t('c_setuppersonal.bar_not_now') }}</button>
        </div>
        <p v-if="failed" role="alert" class="finish-started-bar__error">{{ t('c_setuppersonal.bar_failed') }}</p>
    </div>
</template>

<style scoped>
.finish-started-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2, 0.5rem);
    padding: var(--space-2, 0.5rem) var(--space-4, 1rem); border-bottom: 1px solid var(--border, currentColor); }
.finish-started-bar__text { margin: 0; }
.finish-started-bar__error { margin: 0; width: 100%; }
</style>
