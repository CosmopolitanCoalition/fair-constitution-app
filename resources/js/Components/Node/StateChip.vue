<script setup>
/**
 * Node/StateChip (lane R5b) — a state of the box as a chip: a mark and a word, never a colour alone.
 * `state` is the server's state word (it picks the mark and the tone, lib/boxPages.js stateLook);
 * the slot or `label` is the word the reader sees. `tone` overrides the tone when the page knows better.
 */
import { computed } from 'vue';
import Icon from '@/Components/Ui/Icon.vue';
import { stateLook } from '@/lib/boxPages.js';

const props = defineProps({
    state: { type: String, default: '' },
    label: { type: String, default: '' },
    tone: { type: String, default: '' },
    icon: { type: String, default: '' },
});
const look = computed(() => stateLook(props.state));
</script>

<template>
    <span class="frame-chip" :class="'frame-chip--' + (tone || look[1])">
        <Icon :name="icon || look[0]" size="sm" /><slot>{{ label }}</slot>
    </span>
</template>
