<script>
/* One answer per signed-in person for the page session: the shell mounts the bar again on each
 * page. Sign-in and sign-out are page visits, so the memo carries the person it belongs to and
 * starts again when another person signs in (a shared family screen). */
const memo = { person: null, closed: false, cached: null };
</script>

<script setup>
/**
 * Setup flow S1.5 (W-0776, design S9.3): the 'Finish getting started' bar.
 *
 * Mounted once in the signed-in shell (Layouts/AppShellV2.vue). It reads GET /api/setup/steps and
 * shows while step S1.5 (getting to know you) is neither done nor skipped. A person who registered
 * from an invite lands where the link pointed; this bar leads them to S1.5 from that page.
 * 'Not now' marks the step skipped. Once closed, the bar asks nothing again in this page session
 * for the same person. Another signed-in person starts with no memo.
 */
import { onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { BAR_HREF, MARK_URL, STEPS_URL, barShows, quietPage } from '@/lib/finishStartedBar.js';

const props = defineProps({
    // The address of the page, for the pages where the bar never shows.
    url: { type: String, default: '' },
    // The id of the signed-in person. The memo of another person is never used.
    person: { type: String, default: '' },
});
const { t } = useI18n();
const data = ref(null);
const busy = ref(false);
const failed = ref(false);
const shown = ref(false);

function decide() {
    shown.value = !memo.closed && barShows(data.value, props.url);
}

/** Starts the memo again when the signed-in person is not the person it belongs to. */
function ownMemo() {
    if (memo.person !== props.person) {
        memo.person = props.person;
        memo.closed = false;
        memo.cached = null;
        data.value = null;
        shown.value = false;
    }
}

async function load() {
    ownMemo();
    if (memo.closed) { shown.value = false; return; }
    if (quietPage(props.url)) {
        // The step may be answered on this page. The next page reads the state again.
        memo.cached = null;
        shown.value = false;
        return;
    }
    if (memo.cached) { data.value = memo.cached; decide(); return; }
    const person = props.person;
    try {
        const r = await fetch(STEPS_URL, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        const answer = await r.json();
        // The person changed while the address answered: this answer is not theirs.
        if (person !== props.person || memo.person !== person) return;
        memo.cached = answer;
        data.value = memo.cached;
        if (!barShows(memo.cached, '/')) memo.closed = true;
        decide();
    } catch {
        // No bar when the address does not answer. The Finish setting up card on the home page still lists the step.
    }
}

async function notNow() {
    // The bar shows the state of the person it was read for. Another person reads it again first.
    if (memo.person !== props.person) { load(); return; }
    busy.value = true; failed.value = false;
    const person = props.person;
    try {
        const r = await csrfFetch(MARK_URL, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ state: 'skipped' }) }, t);
        if (!r.ok) throw new Error('mark');
        if (memo.person === person) memo.closed = true;
        shown.value = false;
    } catch {
        failed.value = true;
    } finally {
        busy.value = false;
    }
}

onMounted(load);
watch(() => [props.url, props.person], load);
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
