<script setup>
/**
 * Flows/FlowGuideRow — one guide in a short list (lane GF13): its name, one line on what it
 * teaches, and two links, "Do it now" and "Practice". The finder's results and the Learn menu's
 * "Guides for this page" use it.
 *
 * `card` is a result of GET /api/flows/find (Find\FlowFind::result) or a launch card
 * (FlowLaunch::card). A launch card that says the act is not open now (may_act false) shows only
 * Practice. The links are plain links: touch, the keyboard and a TV remote reach them the same way.
 * Arrow keys move between rows (the parent handles `move`).
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { tvFocusOn } from '@/lib/tvFocus.js';

const props = defineProps({
    card: { type: Object, required: true },
    /** Show the line on what the guide teaches. */
    learn: { type: Boolean, default: true },
});
const emit = defineEmits(['move']);

const { t } = useI18n({ useScope: 'global' });
const own = (key) => (key ? t(props.card.catalogue + '.' + key) : '');
const now = computed(() => Boolean(props.card.real && props.card.may_act !== false));
const nowHref = computed(() => props.card.href || '/flows/' + props.card.id);
const practiceHref = computed(() => props.card.practice_href || '/flows/' + props.card.id + '?mode=practice');

function onKey(ev) {
    // On a television the remote engine moves the focus: past the last row too, and Back goes back.
    if (tvFocusOn()) return;
    if (['ArrowDown', 'ArrowUp', 'Home', 'End', 'Escape'].includes(ev.key)) {
        ev.preventDefault?.();
        emit('move', ev.key);
    }
}
</script>

<template>
    <li class="flow-guide-row" :data-flow="card.id" @keydown="onKey">
        <span class="flow-guide-name">{{ own(card.title) }}</span>
        <span v-if="learn && card.learn" class="flow-guide-learn">{{ own(card.learn) }}</span>
        <span class="flow-guide-links">
            <a v-if="now" :href="nowHref" class="btn btn--primary btn--sm flow-guide-now">{{ t('c_flow_launch.do_now') }}</a>
            <a v-if="card.practice" :href="practiceHref" class="btn btn--secondary btn--sm flow-guide-practice">{{ t('c_flow_launch.practice') }}</a>
        </span>
    </li>
</template>

<style scoped>
.flow-guide-row { display: grid; gap: 2px; padding-block: var(--space-2); border-block-end: 1px solid var(--gov-border); min-width: 0; }
.flow-guide-row:last-child { border-block-end: 0; }
.flow-guide-name { font-weight: 600; color: var(--gov-fg); overflow-wrap: anywhere; }
.flow-guide-learn { font-size: var(--text-sm, .875rem); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.flow-guide-links { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-1); }
/* Touch and TV: a large target. */
.flow-guide-links .btn { min-block-size: 2.75rem; white-space: normal; }
:root[data-screen='tv'] .flow-guide-links .btn { min-block-size: 3.5rem; font-size: 1.25rem; }
</style>
