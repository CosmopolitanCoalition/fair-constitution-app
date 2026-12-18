<script setup>
/*
 * Lane S1: one choice of a first-start screen. A button with role radio (or checkbox) and aria-checked,
 * so arrows and Enter work on a TV and a check mark shows the choice, never colour alone.
 * Slots: "lead" (a swatch or a sample in place of the icon), default (extra text after the title).
 */
import FsIcon from './FsIcon.vue'

const props = defineProps({
    checked: { type: Boolean, default: false },
    role: { type: String, default: 'radio' },
    icon: { type: String, default: null },
    title: { type: String, required: true },
    desc: { type: String, default: null },
    lang: { type: String, default: null },
    compact: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    tag: { type: String, default: null },
})
const emit = defineEmits(['pick'])

function pick() {
    if (!props.disabled) emit('pick')
}
</script>

<template>
    <button
        type="button"
        class="fs-opt"
        :class="{ 'fs-opt--compact': compact }"
        :role="role"
        :aria-checked="checked ? 'true' : 'false'"
        :aria-disabled="disabled ? 'true' : null"
        @click="pick"
    >
        <span v-if="icon" class="fs-opt-ic"><FsIcon :name="icon" /></span>
        <slot name="lead" />
        <span class="fs-opt-tx">
            <span class="fs-opt-t" :lang="lang">{{ title }}<span v-if="tag" class="fs-tag">{{ tag }}</span></span>
            <span v-if="desc" class="fs-opt-d">{{ desc }}</span>
        </span>
        <span class="fs-check" aria-hidden="true"><FsIcon name="check" /></span>
    </button>
</template>
