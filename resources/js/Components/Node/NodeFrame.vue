<script setup>
/**
 * Node/NodeFrame — the page of every address under /node inside the one frame (lane R5).
 *
 * The frame (Layouts/AppShellV2) holds the only navigation: the five spaces, the pages of This
 * box, and the back button to the Box home, where "All pages in this space" lists every page of
 * the box. This frame adds no menu of its own (the former node menu, NodeNav, is not drawn). It
 * draws the page head of the design: the This box eyebrow (a link to the Box home), the one h1
 * and the intro, then the page. A page gives its id in the page registry as `page`.
 */
import { computed, inject } from 'vue';
import { claimFrameTitle } from '@/lib/frameTitle.js';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import LearnContent from '@/Components/Surface/LearnContent.vue';
import { pageById } from '@/registry/surfaces.js';
import { spaceById } from '@/lib/spaces.js';
import '../../../css/cga/box-space.css';

const props = defineProps({
    /** The id of this page in the page registry, for example 'node-backups'. Empty marks no page. */
    page: { type: String, default: '' },
    /** The heading. Left out, the heading comes from the page's surface record, then from the registry. */
    title: { type: String, default: null },
});
const { t } = useI18n();
const injected = inject('cga:surface', null);
const registry = computed(() => { try { return props.page ? pageById(props.page) : null; } catch { return null; } });
const frameTitle = inject('cga:page-title', null);
const pageTitle = computed(() => props.title || injected?.value?.title || (registry.value ? t(registry.value.labelKey, registry.value.label) : '') || frameTitle?.value || '');
claimFrameTitle(() => props.title || injected?.value?.title || (registry.value ? t(registry.value.labelKey, registry.value.label) : ''));
const box = spaceById('box');
</script>

<template>
    <Head :title="pageTitle" />
    <div class="frame-page bx-page node-frame sp-box">
        <header class="frame-page-head">
            <div class="frame-ph-text">
                <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span><Link href="/spaces/box">{{ t(box.labelKey, box.label) }}</Link></p>
                <h1>{{ pageTitle }}</h1>
                <p v-if="$slots.intro" class="frame-intro"><ReferenceText><slot name="intro" /></ReferenceText></p>
            </div>
            <div v-if="$slots.actions" class="frame-card-foot"><slot name="actions" /></div>
        </header>
        <LearnContent v-if="$slots.about"><ReferenceText><slot name="about" /></ReferenceText></LearnContent>
        <div class="bx-body settings-body"><slot /></div>
    </div>
</template>
