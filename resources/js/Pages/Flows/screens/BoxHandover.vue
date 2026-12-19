<script setup>
/* Lane GF11: the hand-over step of the box guides. A job that needs a password, a key or a sign-in
 * is done on its own page, never in a guide. This screen reads where that page is and whether the job
 * is done (people.page, backup.state, outside.state), opens the page in a new tab, and reads again
 * when the person comes back. It shows the words of the read only; the read holds no link, key or
 * token. The person presses Next when they are ready. */
import { onBeforeUnmount, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

async function load() {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    failed.value = false
    r.value = got
}

// Read again when the person comes back to this tab from the page.
const back = () => { if (typeof document !== 'undefined' && document.visibilityState === 'visible') load() }

onMounted(async () => {
    await load()
    try { props.flow.say(w(props.flow.step.say)) } catch { /* the words are on screen */ }
    if (typeof document !== 'undefined') document.addEventListener?.('visibilitychange', back)
})
onBeforeUnmount(() => { if (typeof document !== 'undefined') document.removeEventListener?.('visibilitychange', back) })

// Only a path on this box opens.
const safe = (p) => typeof p === 'string' && p.startsWith('/') && !p.startsWith('//')
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(flow.step.title)" :lede="w('bx_secret')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('bx_loading') }}</p>
    <template v-else>
        <p v-if="r.words" class="fs-lede" aria-live="polite">{{ r.words }}</p>
        <div v-if="safe(r.page)" class="fs-row">
            <a class="fs-btn" :href="r.page" target="_blank" rel="noopener">{{ w('bx_open') }}</a>
        </div>
        <p class="fs-note">{{ r.done ? w('bx_done') : w('bx_back') }}</p>
    </template>
</template>
