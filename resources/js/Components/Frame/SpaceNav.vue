<script setup>
/**
 * Frame/SpaceNav — the one navigation of the frame (lane F1). Five spaces: Me, Household,
 * Organizations, Community, This box. The spaces and their short page lists come from the
 * one owner file, lib/spaces.js.
 *
 * Forms (set by the root attributes, styled in cga/frame.css):
 *   • a rail on a computer screen: the spaces with the pages of the current space below it;
 *   • a bar along the bottom on a touch screen and a phone: the five spaces, and a sheet with
 *     the pages of the current space, opened from the current space;
 *   • a row of large buttons on a TV, with the same sheet.
 *
 * Every signed-in person sees all five spaces (a person may read every page). This box marks
 * the pages that only the owner can change; the pages say so themselves.
 */
import { computed, ref, watch } from 'vue';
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
const sheetOpen = ref(false);
watch(() => page.url, () => { sheetOpen.value = false; });

const spaces = computed(() => SPACES.map((s) => ({
    ...s,
    href: s.id === 'box' && props.setupIncomplete ? '/spaces/box/setup' : s.pages[0][1],
})));
const pages = computed(() => spacePages(props.current));
const currentPage = computed(() => currentSpacePage(props.current, page.url));

function onSpace(space, ev) {
    /* On a bar or a TV row the current space opens its pages. On a rail its pages are already in sight. */
    if (space.id !== props.current) return;
    const form = typeof document !== 'undefined' ? document.documentElement.dataset : {};
    const compact = form.screen === 'touch' || form.screen === 'tv' || form.device === 'phone' || form.device === 'tv';
    if (compact) {
        ev.preventDefault();
        sheetOpen.value = !sheetOpen.value;
    }
}
</script>

<template>
    <nav class="shell-menu frame-spaces" :aria-label="t('c_frame.nav_label')">
        <ul class="frame-space-list">
            <li v-for="space in spaces" :key="space.id">
                <Link :href="space.href" class="frame-space-link" :class="'sp-' + space.id"
                      :aria-current="space.id === current ? 'true' : undefined"
                      :aria-expanded="space.id === current ? String(sheetOpen) : undefined"
                      @click="onSpace(space, $event)">
                    <span class="frame-mk" aria-hidden="true"><Icon :name="space.icon" size="sm" /></span>
                    <span class="frame-space-full">{{ t(space.labelKey, space.label) }}</span>
                    <span class="frame-space-short">{{ t(space.shortKey, space.label) }}</span>
                </Link>
                <ul v-if="space.id === current" class="frame-sub" :class="{ 'frame-sub--open': sheetOpen }">
                    <li v-for="p in pages" :key="p.key">
                        <Link :href="p.href" :aria-current="p.key === currentPage ? 'page' : undefined">{{ t(p.labelKey, p.label) }}</Link>
                    </li>
                </ul>
            </li>
        </ul>
        <slot />
    </nav>
</template>
