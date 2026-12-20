<script setup>
/**
 * W-0828: the legislature, executive and court detail page of the display-only demo
 * (/demo/legislature, /demo/executive, /demo/court; DemoInstitutionController).
 *
 * The node's own place has no standing government while the demo is on. This page shows the
 * made-up chamber (members and districts), executive (head and departments) or court (judges) of
 * that place, each band marked as made-up data. It writes nothing. The menu items Legislature,
 * Executive and Judiciary open it when the person has no real institution to see.
 */
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import DemoDisplayBands from '@/Components/Demo/DemoDisplayBands.vue';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    /** 'legislature' | 'executive' | 'court' */
    kind: { type: String, required: true },
    /** {place, demo, load_href}: DemoDisplayPages::forNodeHome */
    demo: { type: Object, required: true },
});

const { t } = useI18n();
const place = computed(() => props.demo.place);
const title = computed(() => (place.value
    ? t('c_demo.demo_detail_title_' + props.kind, { place: place.value.name })
    : t('c_demo.demo_title_home_none')));
</script>

<template>
    <Head :title="title" />
    <section class="demo-detail stack" :data-demo-detail="kind" aria-labelledby="demo-detail-h">
        <h1 id="demo-detail-h">{{ title }}</h1>
        <template v-if="!place">
            <p>{{ t('c_demo.demo_home_no_place') }}</p>
            <p><Link :href="demo.load_href">{{ t('c_demo.demo_home_load_place') }}</Link></p>
        </template>
        <template v-else>
            <p class="demo-detail-lede">{{ t('c_demo.demo_detail_lede', { place: place.name }) }}</p>
            <p v-if="place.href"><Link :href="place.href">{{ t('c_demo.demo_open_place', { place: place.name }) }}</Link></p>
            <p v-if="!demo.demo">{{ t('c_demo.demo_home_real_legislature', { place: place.name }) }}</p>
            <DemoDisplayBands v-else :demo="demo.demo" :only="kind" />
        </template>
    </section>
</template>

<style scoped>
.demo-detail { gap: var(--space-4); color: var(--gov-fg); }
.demo-detail-lede { color: var(--gov-fg-muted); margin: 0; }
</style>
