<script setup>
/**
 * Settings/SettingsShell — the page of one setting inside the one frame (lane R5).
 *
 * The frame (Layouts/AppShellV2) holds the only navigation: the spaces and their pages, and the
 * back button to the space home. This shell adds no navigation of its own. It draws the page head
 * of the design (public/design/frame): an eyebrow with the space mark that names Settings and the
 * group of this setting (each a link back to that place on the Settings page), the one h1, the
 * intro, then the page. The space follows the address (lib/spaces.js), so a box setting carries
 * the mark of This box. The Settings page itself (current "home") lists every setting in its
 * seven groups; the settings list (SettingsNav) is not repeated beside each page.
 */
import { computed, inject } from 'vue';
import { claimFrameTitle } from '@/lib/frameTitle.js';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import LearnContent from '@/Components/Surface/LearnContent.vue';
import { SETTINGS_GROUPS, SETTINGS_NAV } from '@/registry/surfaces.js';
import { spaceById, spaceOfUrl } from '@/lib/spaces.js';
import '../../../css/cga/box-space.css';

const props = defineProps({ current: { type: String, default: '' }, title: { type: String, default: null } });
const { t } = useI18n();
const page = usePage();
const injected = inject('cga:surface', null);
const frameTitle = inject('cga:page-title', null);
const pageTitle = computed(() => props.title || injected?.value?.title || (item.value ? t(item.value.labelKey, item.value.label) : '') || frameTitle?.value || '');
claimFrameTitle(() => props.title || injected?.value?.title || (item.value ? t(item.value.labelKey, item.value.label) : ''));
const item = computed(() => SETTINGS_NAV.find((i) => i.id === props.current) ?? null);
const group = computed(() => (props.current === 'home' ? null : SETTINGS_GROUPS.find((g) => g.id === item.value?.group) ?? null));
const spaceId = computed(() => {
    const s = spaceOfUrl(page.url || '/');
    return s && s !== 'none' ? s : group.value?.space ?? 'me';
});
const space = computed(() => spaceById(spaceId.value));
</script>

<template>
    <Head :title="pageTitle" />
    <div class="frame-page bx-page settings-page" :class="'sp-' + spaceId">
        <header class="frame-page-head">
            <div class="frame-ph-text">
                <p class="frame-eyebrow">
                    <span class="frame-dotmark" aria-hidden="true"></span>
                    <template v-if="current === 'home'">{{ space ? t(space.labelKey, space.label) : '' }}</template>
                    <template v-else>
                        <Link href="/settings">{{ t('c_frame.pg_settings') }}</Link>
                        <template v-if="group"><span class="bx-sep" aria-hidden="true">/</span><Link :href="'/settings?group=' + group.id">{{ t(group.labelKey, group.label) }}</Link></template>
                    </template>
                </p>
                <h1>{{ pageTitle }}</h1>
                <p v-if="$slots.intro" class="frame-intro"><ReferenceText><slot name="intro" /></ReferenceText></p>
            </div>
            <div v-if="$slots.actions" class="frame-card-foot"><slot name="actions" /></div>
        </header>
        <LearnContent v-if="$slots.about"><ReferenceText><slot name="about" /></ReferenceText></LearnContent>
        <div class="bx-body settings-body"><slot /></div>
    </div>
</template>
