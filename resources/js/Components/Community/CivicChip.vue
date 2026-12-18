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
const ICONS = { ok: 'check', warn: 'alert-triangle', info: 'info', bad: 'x', muted: 'minus' };
/* Names the shared icon set does not hold, drawn with the nearest glyph it does hold
   (Ui/Icon falls back to "info" for an unknown name, which would mislead). */
const ALIAS = { 'check-circle': 'check', 'x-circle': 'x', circle: 'minus', eye: 'search' };
const glyph = computed(() => {
    const name = props.icon || ICONS[props.tone] || 'minus';
    return ALIAS[name] ?? name;
});
const cls = computed(() => ({ ok: 'frame-chip--ok', warn: 'frame-chip--warn', info: 'frame-chip--info', bad: 'frame-chip--warn', muted: 'frame-chip--muted' }[props.tone] ?? 'frame-chip--muted'));
</script>

<template>
    <span class="frame-chip" :class="cls"><Icon :name="glyph" size="sm" /><slot /></span>
</template>
