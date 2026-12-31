<script setup>
/**
 * Frame/SpaceNav — the one navigation of the frame (lane F1). Five spaces: Me, Household,
 * Organizations, Community, This box. The spaces and their short page lists come from the
 * one owner file, lib/spaces.js.
 *
 * Forms (set by the root attributes, styled in cga/frame.css):
 *   • a rail on a computer screen: the spaces with the pages of the current space below it;
 *   • a bar along the bottom on a touch screen and a phone: the five spaces, and a sheet with
 *     the pages of the space that the person pressed;
 *   • a row of large buttons on a TV, with the same sheet.
 *
 * Every signed-in person sees all five spaces (a person may read every page). This box marks
 * the pages that only the owner can change; the pages say so themselves.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { SPACES, currentSpacePage, spacePages } from '@/lib/spaces.js';

const props = defineProps({
    /** The id of the current space. */
    current: { type: String, required: true },
    /** The setup is still running: the box space leads to the checklist. */
    setupIncomplete: { type: Boolean, default: false },
});

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
/* The space whose pages are open on a bar or a TV row, or null. */
const opened = ref(null), nav = ref(null);
watch(() => page.url, () => { opened.value = null; });

const spaces = computed(() => SPACES.map((s) => ({
    ...s,
    href: s.id === 'box' && props.setupIncomplete ? '/spaces/box/setup' : s.pages[0][1],
})));
const pagesOf = computed(() => Object.fromEntries(SPACES.map((s) => [s.id, spacePages(s.id)])));
const currentPage = computed(() => currentSpacePage(props.current, page.url));

/* On a bar and on a TV row a press on any space opens its pages and moves to none of them (operator, 2026-12-31):
   the focus goes to the first page in the list, so a second press goes there. On a rail the pages are in sight. */
function onSpace(space, ev) {
    const screen = typeof document !== 'undefined' ? document.documentElement.dataset.screen : 'monitor';
    if (screen !== 'touch' && screen !== 'tv') return;
    if (space.id === 'box' && props.setupIncomplete) return;
    ev.preventDefault();
    opened.value = opened.value === space.id ? null : space.id;
    if (opened.value) nextTick(() => nav.value?.querySelector('.frame-sub--open a')?.focus());
}
/* Back closes the open list and stays on the page. */
function onBack(ev) {
    if (!opened.value || !['Escape', 'BrowserBack', 'GoBack'].includes(ev.key)) return;
    ev.preventDefault();
    const button = nav.value?.querySelector('[aria-expanded="true"]');
    opened.value = null;
    button?.focus();
}
</script>

<template>
    <nav ref="nav" class="frame-spaces" @keydown="onBack" :aria-label="t('c_frame.nav_label')">
        <ul class="frame-space-list">
            <li v-for="space in spaces" :key="space.id">
                <Link :href="space.href" class="frame-space-link" :class="'sp-' + space.id"
                      :aria-current="space.id === current ? 'true' : undefined"
                      :aria-expanded="space.id === current || space.id === opened ? String(space.id === opened) : undefined"
                      @click="onSpace(space, $event)">
                    <span class="frame-mk" aria-hidden="true"><Icon :name="space.icon" size="sm" /></span>
                    <span class="frame-space-full">{{ t(space.labelKey, space.label) }}</span>
                    <span class="frame-space-short">{{ t(space.shortKey, space.label) }}</span>
                </Link>
                <ul v-if="space.id === current || space.id === opened" class="frame-sub" :class="{ 'frame-sub--open': space.id === opened }">
                    <li v-for="p in pagesOf[space.id]" :key="p.key">
                        <Link :href="p.href" :aria-current="space.id === current && p.key === currentPage ? 'page' : undefined">{{ t(p.labelKey, p.label) }}</Link>
                    </li>
                </ul>
            </li>
        </ul>
    </nav>
</template>
