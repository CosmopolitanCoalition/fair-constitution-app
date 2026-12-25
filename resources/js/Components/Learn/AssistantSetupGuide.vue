<script setup>
/*
 * Lane learn-text (W-0520): one set-up guide of the assistant, shown on the Learn page at
 * /learn?guide=<slug>. The guide, its parts, its pages and its commands come from
 * lib/assistantSetup.js. The text is in c_personal.json under lrn_g_*. Each page link takes its
 * address and its name from the page registry.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Card from '@/Components/Ui/Card.vue';
import { SETUP_GUIDES, SETUP_PARTS, partKeys, setupGuideHref, setupGuidePages } from '@/lib/assistantSetup.js';
import { jointText } from '@/lib/listText.js';

const props = defineProps({
    guide: { type: Object, required: true },
});

const { t } = useI18n({ useScope: 'global' });

const parts = computed(() => SETUP_PARTS.map((part) => ({
    part,
    lines: partKeys(props.guide, part).map((key) => 'c_personal.' + key),
})));
const links = computed(() => setupGuidePages(props.guide));
const others = computed(() => SETUP_GUIDES.filter((g) => g.id !== props.guide.id));
</script>

<template>
    <section class="stack lrn-guide" :aria-labelledby="`lrn-g-${guide.id}`">
        <h2 :id="`lrn-g-${guide.id}`">{{ t(`c_personal.lrn_g_${guide.id}_title`) }}</h2>
        <p>{{ t(`c_personal.lrn_g_${guide.id}_intro`) }}</p>

        <Card v-for="p in parts" :key="p.part">
            <h3>{{ t(`c_personal.lrn_g_${p.part}`) }}</h3>
            <ol class="lrn-lines">
                <li v-for="key in p.lines" :key="key">{{ t(key) }}</li>
            </ol>
            <div v-if="p.part === 'steps' && guide.commands.length" class="lrn-commands">
                <span>{{ t('c_personal.lrn_g_commands') }}</span>
                <code v-for="cmd in guide.commands" :key="cmd">{{ cmd }}</code>
            </div>
        </Card>

        <p class="lrn-uses">
            <span>{{ t('c_personal.lrn_g_uses') }}</span>
            <template v-for="(page, i) in links" :key="page.id">
                <span v-if="i > 0">{{ jointText(i, links.length) }}</span>
                <Link :href="page.href">{{ t(page.labelKey, page.label) }}</Link>
            </template>
        </p>

        <nav :aria-label="t('c_personal.lrn_g_list')">
            <span>{{ t('c_personal.lrn_g_list') }}:</span>
            <Link v-for="g in others" :key="g.id" class="form-chip" :href="setupGuideHref(g)">{{ t(`c_personal.lrn_g_${g.id}_title`) }}</Link>
        </nav>
    </section>
</template>

<style scoped>
.lrn-lines { padding-inline-start: 1.5rem; display: grid; gap: .35rem; }
.lrn-lines > li { list-style: decimal; }
.lrn-commands { display: grid; gap: .5rem; margin-top: .75rem; }
.lrn-commands code { display: block; padding: .5rem .75rem; overflow-x: auto; white-space: pre; border-radius: .375rem; background: var(--surface-sunken); }
.lrn-uses > span:first-child { margin-inline-end: .35rem; }
nav { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
</style>
