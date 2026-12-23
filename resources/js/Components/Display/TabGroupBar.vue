<script setup>
/* The person's tab groups in the header of a shared display (W-0555, W-0740). With no group the row
   takes no room; it then only keeps the place of the person. A group is a named set of pages the person
   put together on this display. Pick a group to see its tabs. The page in view can be added to
   the group with one touch. Names, order and closing are on the display home page. */
import { computed, onMounted, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useDisplayShell } from '@/composables/useDisplayShell';
import { groupOfPath } from '@/lib/displayShell';
import DisplayPlaceKeeper from '@/Components/Display/DisplayPlaceKeeper.vue'; // Lane people-at-screen (W-0538)

const { t } = useI18n();
const page = usePage();
const shell = useDisplayShell(t('c_personal.failed'));
const picked = ref(null);
const path = computed(() => page.url.split('#')[0]);
const group = computed(() => shell.groups.value.find(g => g.id === (picked.value ?? groupOfPath(shell.groups.value, path.value))) ?? null);
const here = href => href.split(/[?#]/)[0] === path.value.split('?')[0];
const inGroup = computed(() => !!group.value?.tabs.some(tab => tab.href === path.value));
watch(path, () => { picked.value = null; });
onMounted(() => shell.load());

/* The label of a new tab is the title of the page, without the name of the node after the dash. */
function addHere() {
    if (!group.value) return;
    const label = (document.title || '').split(/ [-–|·] /)[0].trim() || path.value;
    shell.addTab(group.value, { label, href: path.value });
}
</script>

<template>
    <div v-if="shell.loaded.value && !shell.guest.value" v-show="shell.groups.value.length" class="tgb" role="group" :aria-label="t('c_personal.scp_groups_label')">
        <a class="tgb-btn tgb-launch" href="/workspace?part=display">{{ t('c_personal.scp_launcher_open') }}</a>
        <button v-for="g in shell.groups.value" :key="g.id" type="button" class="tgb-btn" :class="{ on: g.id === group?.id }" :aria-pressed="g.id === group?.id" @click="picked = g.id">{{ g.name }}</button>
        <template v-if="group">
            <span class="tgb-sep" aria-hidden="true">›</span>
            <!-- Lane display-box (W-0740): each tab is an open app; a long press or the menu key gives Close. -->
            <Link v-for="tab in group.tabs" :key="tab.href" :href="tab.href" :data-open-app="tab.href" :data-open-app-group="group.id" draggable="false" class="tgb-btn tgb-tab" :class="{ on: here(tab.href) }" :aria-current="here(tab.href) ? 'page' : undefined">{{ tab.label }}</Link>
            <button v-if="!inGroup" type="button" class="tgb-btn" @click="addHere">{{ t('c_personal.scp_tab_add_here') }}</button>
            <button v-else type="button" class="tgb-btn" @click="shell.removeTab(group, path)">{{ t('c_personal.scp_tab_remove_here') }}</button>
        </template>
        <span v-if="shell.error.value" role="alert" class="tgb-err">{{ shell.error.value }}</span>
        <!-- Lane people-at-screen (W-0538): keeps this person's page and open group on this display, and opens the group again. -->
        <DisplayPlaceKeeper :path="path" :group-id="group?.id ?? null" @restore="id => { picked = id; }" />
    </div>
</template>

<style scoped>
.tgb { display: flex; flex-wrap: wrap; align-items: center; gap: 0.35rem; flex: 0 0 auto; padding: 0 var(--space-3) var(--space-2); }
.tgb-btn { display: inline-flex; align-items: center; min-height: 2.75rem; padding: 0.4rem 0.9rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor);
    background: transparent; color: inherit; font: inherit; text-decoration: none; white-space: nowrap; cursor: pointer; }
.tgb-btn.on { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.tgb-btn:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
.tgb-launch { font-weight: 700; }
.tgb-sep { opacity: 0.6; }
.tgb-err { font-size: 0.95rem; }
</style>
