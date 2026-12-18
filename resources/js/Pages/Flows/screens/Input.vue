<script setup>
/* Lane GF1: the built-in screen of an input step: a small form. The values are a draft until Next,
 * which saves them (flow.setDraft). Enter in a one-line field goes on. */
import { reactive, watch } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const values = reactive(Object.fromEntries((s().fields || []).map((f) => [f.name, props.flow.mine?.[f.name] ?? ''])))

watch(values, () => props.flow.setDraft({ ...values }), { deep: true })

function enter(e, f) {
    if (f.type === 'textarea') return
    e.preventDefault()
    props.flow.next()
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <form @submit.prevent="flow.next()">
        <label v-for="f in s().fields" :key="f.name" class="fs-field">
            <span class="fs-h2">{{ flow.t(f.label) }}<span v-if="f.required" class="fs-tag">{{ flow.t('required') }}</span></span>
            <textarea v-if="f.type === 'textarea'" v-model="values[f.name]" class="fs-inp" rows="4" :maxlength="f.max || null" :required="f.required || null" />
            <input v-else v-model="values[f.name]" class="fs-inp" :type="f.type === 'number' ? 'number' : f.type === 'date' ? 'date' : 'text'"
                   :maxlength="f.max || null" :required="f.required || null" autocomplete="off" @keydown.enter="enter($event, f)">
        </label>
    </form>
</template>
