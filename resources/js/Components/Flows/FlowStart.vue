<script setup>
/**
 * Flows/FlowStart (operator order 2026-12-23): the first act of a page as one clear button that opens its guide.
 *
 *   <FlowStart surface="node.reach" flow="reach-box" :label="..." />
 *
 * A person who may not do the act gets the practice run of the same guide as the button (`may` false).
 * `subject` makes the run about one thing. The flow file names the place in its `launch` list.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    surface: { type: String, required: true },
    flow: { type: String, required: true },
    label: { type: String, required: true },
    subject: { type: String, default: '' },
    may: { type: Boolean, default: true },
    /** The one main act of a page is primary; the same button in a list is secondary. */
    variant: { type: String, default: 'primary' },
    practice: { type: Boolean, default: true },
});
const { t } = useI18n({ useScope: 'global' });
const href = computed(() => '/flows/' + props.flow + (props.subject ? '?subject=' + encodeURIComponent(props.subject) : ''));
const practiceHref = computed(() => '/flows/' + props.flow + '?mode=practice');
</script>

<template>
    <div class="flow-start" :data-surface="surface">
        <a v-if="may" class="btn" :class="'btn--' + variant" :href="href">{{ label }}</a>
        <a v-if="practice" class="btn" :class="may ? 'btn--ghost' : 'btn--' + variant" :href="practiceHref">{{ t('c_flow_launch.practice_first') }}</a>
    </div>
</template>

<style scoped>
.flow-start { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block: var(--space-2); }
.flow-start .btn { min-block-size: 2.75rem; white-space: normal; text-align: center; }
</style>
