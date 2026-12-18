<script setup>
/**
 * Community/CivicChip — a state chip of a community page (lane R4): an icon and a word in one
 * of five tones, drawn with the frame's chip (cga/frame.css .frame-chip). The icon follows the
 * tone unless one is given, so the state never rests on colour alone.
 */
import { computed } from 'vue';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({
    /** ok | warn | info | bad | muted */
    tone: { type: String, default: 'muted' },
    icon: { type: String, default: null },
});
const ICONS = { ok: 'check-circle', warn: 'alert-triangle', info: 'info', bad: 'x-circle', muted: 'circle' };
const cls = computed(() => ({ ok: 'frame-chip--ok', warn: 'frame-chip--warn', info: 'frame-chip--info', bad: 'frame-chip--warn', muted: 'frame-chip--muted' }[props.tone] ?? 'frame-chip--muted'));
</script>

<template>
    <span class="frame-chip" :class="cls"><Icon :name="icon || ICONS[tone] || 'circle'" size="sm" /><slot /></span>
</template>
