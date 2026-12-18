<script setup>
/**
 * Shell/DemoDisplayBanner - the one notice that a community page shows made-up data (W-0828).
 *
 * The node sends `demoDisplay.banner`. It is true when the display-only demo is active and the
 * open page is a community page. The demo stops when a real government stands, so the node then
 * sends false and this component renders nothing. A node operator also gets a link to the switch.
 *
 * One compact line, once per session per device: the notice shows on the first community page of a
 * browser session and stays on that page. On the next page it is left out, and "Hide" leaves it out
 * at once. The words in full and the switch stay on the box settings (/node#node-community-demo).
 */
import { computed, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Banner from '@/Components/Ui/Banner.vue';

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const SEEN_KEY = 'cga:demo-display-seen';
const HIDDEN = '#hidden';
function readSeen() {
    try { return globalThis.sessionStorage?.getItem(SEEN_KEY) ?? null; } catch { return null; }
}
function writeSeen(value) {
    try { globalThis.sessionStorage?.setItem(SEEN_KEY, value); } catch { /* a private window keeps it for this page only */ }
}
/* The address of the page where the notice was first seen in this session, or HIDDEN. */
const seenAt = ref(readSeen());
const here = computed(() => String(page.url ?? ''));
const wanted = computed(() => page.props.demoDisplay?.banner === true);
const show = computed(() => wanted.value && (seenAt.value === null || seenAt.value === here.value));
watch(show, (on) => {
    if (on && seenAt.value === null) { seenAt.value = here.value; writeSeen(here.value); }
}, { immediate: true });
function hide() { seenAt.value = HIDDEN; writeSeen(HIDDEN); }
const operator = computed(() => page.props.auth?.user?.is_operator === true);
const switchHref = '/node#node-community-demo';
</script>

<template>
    <Banner v-if="show" tone="demo" class="banner--line" data-demo-display-banner>
        <span class="banner-line">
            <strong :title="t('c_personal.demo_display_banner_body')">{{ t('c_personal.demo_display_banner_title') }}</strong>
            <Link v-if="operator" :href="switchHref">{{ t('c_personal.demo_display_banner_switch') }}</Link>
            <button type="button" class="btn btn--ghost btn--sm" @click="hide">{{ t('c_personal.demo_display_banner_hide') }}</button>
        </span>
    </Banner>
</template>

<style>
/* One compact line: the words, the link to the switch for an operator, and Hide. */
.banner.banner--line { padding-block: var(--space-1); align-items: center; }
.banner--line .banner-line { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-1) var(--space-3); }
.banner--line .btn { margin-inline-start: auto; }
</style>
