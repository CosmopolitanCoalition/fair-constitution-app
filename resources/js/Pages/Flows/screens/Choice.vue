<script setup>
/* Lane GF1: the built-in screen of a choice step. One choice (radio) or many (checkbox). Each
 * option is a button with role radio or checkbox, so arrows and OK work on a TV. */
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step

const picked = (v) => (s().many ? (props.flow.mine?.values || []).includes(v) : props.flow.mine?.value === v)

async function pick(v) {
    props.flow.blip()
    if (s().many) {
        const now = new Set(props.flow.mine?.values || [])
        if (now.has(v)) now.delete(v)
        else now.add(v)
        await props.flow.answer({ values: [...now] })
    } else {
        await props.flow.answer({ value: v })
    }
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <div class="fs-opts fs-opts--one" :role="s().many ? 'group' : 'radiogroup'" aria-labelledby="fs-h">
        <FsOption v-for="o in s().options" :key="o.value" :role="s().many ? 'checkbox' : 'radio'" :checked="picked(o.value)"
                  :title="flow.t(o.label)" :desc="o.desc ? flow.t(o.desc) : null" @pick="pick(o.value)" />
    </div>
</template>
