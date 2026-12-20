<script setup>
/* Lane GF1: the built-in screen of an input step: a small form. The values are a draft until Next,
 * which saves them (flow.setDraft). Enter in a one-line field goes on. A time field (lane F29-W1) is
 * the native time picker; Enter there is the picker's own key, so a TV remote opens it with Enter. */
import { reactive, watch } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import DictateButton from '@/Components/Speech/DictateButton.vue'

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
        <template v-for="f in s().fields" :key="f.name">
            <label class="fs-field">
                <span class="fs-h2">{{ flow.t(f.label) }}<span v-if="f.required" class="fs-tag">{{ flow.t('required') }}</span></span>
                <textarea v-if="f.type === 'textarea'" v-model="values[f.name]" class="fs-inp" rows="4" :maxlength="f.max || null" :required="f.required || null" />
                <!-- A time field is the native time picker: a remote's Enter opens it (lib/tvInput.js), and the value is HH:MM. -->
                <input v-else-if="f.type === 'time'" v-model="values[f.name]" class="fs-inp fs-inp--time" type="time" step="60"
                       :required="f.required || null" autocomplete="off">
                <input v-else v-model="values[f.name]" class="fs-inp" :type="f.type === 'number' ? 'number' : f.type === 'date' ? 'date' : 'text'"
                       :maxlength="f.max || null" :required="f.required || null" autocomplete="off" @keydown.enter="enter($event, f)">
            </label>
            <!-- Work row W-0905: a long text (the text of a bill) is spoken into its field. The button sits beside the label, so the field keeps its own name. -->
            <DictateButton v-if="f.type === 'textarea'" v-model="values[f.name]" :field="flow.t(f.label)" />
        </template>
    </form>
</template>
