<script setup>
/* Lane S1: an on/off choice of a first-start screen (role switch). */
import { useI18n } from 'vue-i18n'
import FsIcon from './FsIcon.vue'

const { t } = useI18n()
defineProps({
    on: { type: Boolean, default: false },
    icon: { type: String, default: null },
    title: { type: String, required: true },
    desc: { type: String, default: null },
    disabled: { type: Boolean, default: false },
})
defineEmits(['flip'])
</script>

<template>
    <button type="button" class="fs-switch" role="switch" :aria-checked="on ? 'true' : 'false'" :aria-disabled="disabled ? 'true' : null" @click="disabled || $emit('flip')">
        <span v-if="icon" class="fs-opt-ic"><FsIcon :name="icon" /></span>
        <span class="fs-opt-tx">
            <span class="fs-opt-t">{{ title }}</span>
            <span v-if="desc" class="fs-opt-d">{{ desc }}</span>
        </span>
        <span class="fs-sw-state" aria-hidden="true">{{ on ? t('c_firststart.on') : t('c_firststart.off') }}</span>
        <span class="fs-sw-track" aria-hidden="true" />
    </button>
</template>
