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
 *
 * Lane F2: the bar is the 'About you' notice of the frame's notice slot. It is small, shows in the
 * Me home only, and 'Not now' keeps it away for that person on this device as well as on the node.
 */
import { onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { BAR_HREF, MARK_URL, NOTICE_SPACE, STEPS_URL, barShows, dismissed, noticeShows, onNoticeHome, quietPage, rememberDismissed } from '@/lib/finishStartedBar.js';

const props = defineProps({
    // The address of the page, for the pages where the bar never shows.
    url: { type: String, default: '' },
    // The id of the signed-in person. The memo of another person is never used.
    person: { type: String, default: '' },
    // The space of the page (lib/spaces.js). The notice shows in the Me space only.
    space: { type: String, default: NOTICE_SPACE },
});
const { t } = useI18n();
const data = ref(null);
const busy = ref(false);
const failed = ref(false);
const shown = ref(false);

function decide() {
    shown.value = !memo.closed && noticeShows(data.value, props.url, props.space, dismissed(props.person));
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
    if (memo.closed || dismissed(props.person)) { shown.value = false; return; }
    // The notice shows on the Me home only; every other page reads nothing.
    if (props.space !== NOTICE_SPACE || !onNoticeHome(props.url)) { shown.value = false; return; }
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
    // The notice goes away at once and stays away for this person on this device.
    rememberDismissed(person);
    if (memo.person === person) memo.closed = true;
    shown.value = false;
    try {
        const r = await csrfFetch(MARK_URL, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ state: 'skipped' }) }, t);
        if (!r.ok) throw new Error('mark');
    } catch {
        // The node did not save the mark. The device keeps 'Not now', so the notice stays away.
        failed.value = true;
    } finally {
        busy.value = false;
    }
}

onMounted(load);
watch(() => [props.url, props.person, props.space], load);
</script>

<template>
    <div v-if="shown" class="frame-notice frame-notice--small" role="region" :aria-label="t('c_frame.setup_you_name')">
        <p>
            <strong>{{ t('c_frame.setup_you_name') }}.</strong>
            {{ t('c_setuppersonal.bar_body') }}
        </p>
        <Link :href="BAR_HREF" class="btn btn--primary btn--sm">{{ t('c_setuppersonal.bar_open') }}</Link>
        <button type="button" class="btn btn--ghost btn--sm" :disabled="busy" @click="notNow">{{ t('c_setuppersonal.bar_not_now') }}</button>
    </div>
</template>
