<script setup>
/**
 * Lane light-install (W-0722). The page of the community part on a light install.
 *
 * A light install runs on a small board. Your own tools and your household run there. Hosting a
 * community is dormant: the map-data pipeline, the large queue and the chat server are not
 * started. Reading communities that other nodes host still works. The page says this and how to
 * wake the community part on a bigger computer. It shows the commands; it runs nothing.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';

const props = defineProps({
    dormant: Boolean,
    sentence: { type: String, default: '' },
    wake_gb: { type: Number, default: null },
    version: { type: String, default: null },
    steps: { type: Array, default: () => [] },
    // Lane satellite-node: the text key of the sentence, so a satellite node shows its own sentence.
    sentence_key: { type: String, default: 'lin_sentence' },
});
const { t } = useI18n();
// Lane satellite-node: a step of a satellite node has its own text key (sat_step_*).
const stepText = s => t('c_personal.' + (s.id.startsWith('sat_') ? s.id : 'lin_step_' + s.id), { gb: props.wake_gb || t('c_personal.lin_more') });
const stepLink = s => (s.id.startsWith('sat_') ? t('c_personal.sat_open_kind') : t('c_personal.lin_open_backups'));
</script>

<template>
    <NodeFrame page="node-community-dormant" :title="t('c_personal.lin_title')">
        <template #intro>{{ t('c_personal.lin_intro') }}</template>

        <section v-if="dormant" class="app-setting-card" role="status" aria-labelledby="lin-dormant">
            <h3 id="lin-dormant">{{ t('c_personal.lin_dormant_title') }}</h3>
            <p><strong>{{ t('c_personal.' + sentence_key, sentence) }}</strong></p>
            <p>{{ t('c_personal.lin_reading_open') }}</p>
            <p v-if="version" class="muted">{{ t('c_personal.lin_version', { version }) }}</p>
        </section>

        <section v-if="dormant" class="app-setting-card" aria-labelledby="lin-wake">
            <h3 id="lin-wake">{{ t('c_personal.lin_wake_title') }}</h3>
            <p v-if="wake_gb">{{ t('c_personal.lin_wake_body', { gb: wake_gb }) }}</p>
            <ol>
                <li v-for="s in steps" :key="s.id">
                    {{ stepText(s) }}
                    <code v-if="s.command">{{ s.command }}</code>
                    <Link v-if="s.href" :href="s.href">{{ stepLink(s) }}</Link>
                </li>
            </ol>
        </section>

        <section v-if="!dormant" class="app-setting-card" role="status">
            <p>{{ t('c_personal.lin_awake') }}</p>
            <p><Link href="/node">{{ t('c_personal.lin_open_node') }}</Link></p>
        </section>
    </NodeFrame>
</template>
