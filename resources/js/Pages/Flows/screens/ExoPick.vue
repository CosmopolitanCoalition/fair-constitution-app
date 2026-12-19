<script setup>
/* Lane GF6-B: the step of the flow `executive-order` where the person picks what the order rests
 * on. It reads the instruments in force over the executive's place (exo.bases): the laws in force
 * and the emergency powers in force. One instrument is the choice; of several the person picks
 * one. None: the screen says so, and the engine will refuse an order with no instrument. The run
 * keeps { id, type, name }: the instrument, never more. Spoken form: App\Services\Flows\Spoken\Screens\ExoSpoken. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

function text(line) {
    const args = { ...(line?.args || {}) }
    for (const [name, key] of Object.entries(line?.keys || {})) args[name] = w(key)
    return line?.key ? w(line.key, args) : ''
}

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    const items = got.items || []
    if (!items.length) {
        if (props.flow.mine?.type !== 'none') await props.flow.answer({ type: 'none' })
    } else if (items.length === 1 && props.flow.mine?.id !== items[0].id) {
        await pick(items[0], false)
        return
    }
    props.flow.say((got.lines || []).map(text).join(' '))
})

async function pick(it, sound = true) {
    if (sound) props.flow.blip?.()
    await props.flow.answer({ id: it.id, type: it.type, name: it.name })
    props.flow.say(text(it.line))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title || 'eo_basis_h')" :lede="w('eo_basis_lede')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('loading') }}</p>
    <template v-else>
        <p v-for="(line, i) in r.lines || []" :key="'l' + i" class="fs-lede">{{ text(line) }}</p>
        <div v-if="(r.items || []).length" class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
            <FsOption v-for="it in r.items" :key="it.id" role="radio" :checked="flow.mine?.id === it.id" :title="text(it.line)" @pick="pick(it)" />
        </div>
    </template>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
