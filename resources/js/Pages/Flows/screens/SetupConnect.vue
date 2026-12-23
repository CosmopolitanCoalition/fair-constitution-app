<script setup>
/* W-0527, W-0673: the step where a person signs in at an outside service. The step's service gives the
 * services that fit ({ id, name, made, page, console, help, video }). With several, the person picks one.
 * The sign-in page of the service shows as a QR code (HomeQr) and as a link; the help document and the
 * video show when there is one. `page` is the step-by-step page of the service on this box: it opens in
 * the same tab and its Done comes back here. A key is entered there and goes to the vault. The run
 * keeps the id of the service and nothing else. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import HomeQr from './HomeQr.vue'
import SetupCopy from './SetupCopy.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
const picked = ref(props.flow.mine?.id || '')
const services = computed(() => r.value?.services || [])
const one = computed(() => services.value.find((s) => s.id === picked.value) || (services.value.length === 1 ? services.value[0] : null))

async function load() {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    failed.value = false
    r.value = { ...got, services: got.services || (got.console ? [{ id: got.service, name: 'Cloudflare', made: false, page: null, console: got.console, help: got.help, video: got.video }] : []) }
    // A service that is connected already is the choice.
    if (!picked.value) picked.value = services.value.find((s) => s.made)?.id || ''
}
// Read again when the person comes back to this tab from the service.
const back = () => { if (typeof document !== 'undefined' && document.visibilityState === 'visible') load() }

onMounted(async () => {
    await load()
    try { props.flow.say(w(props.flow.step.say)) } catch { /* the words are on screen */ }
    if (typeof document !== 'undefined') document.addEventListener?.('visibilitychange', back)
})
onBeforeUnmount(() => { if (typeof document !== 'undefined') document.removeEventListener?.('visibilitychange', back) })

async function pick(s) {
    picked.value = s.id
    props.flow.blip?.()
    await props.flow.answer({ id: s.id })
}
const local = (p) => typeof p === 'string' && p.startsWith('/') && !p.startsWith('//')
const outside = (p) => typeof p === 'string' && p.startsWith('https://')
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(flow.step.title)" :lede="w(flow.step.lede)" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('su_loading') }}</p>
    <template v-else>
        <p v-for="(line, i) in r.lines || []" :key="'l' + i" class="fs-lede" aria-live="polite">{{ w(line.key, line.args) }}</p>
        <div v-if="services.length > 1" class="fs-opts fs-opts--one" role="radiogroup" :aria-label="w('su_which')">
            <FsOption v-for="s in services" :key="s.id" role="radio" compact :checked="one?.id === s.id" :title="s.name" :desc="s.made ? w('su_done', { name: s.name }) : null" @pick="pick(s)" />
        </div>
        <section v-if="one" class="setup-service" :data-service="one.id">
            <p v-if="one.made && services.length === 1" class="fs-note" role="status">{{ w('su_done', { name: one.name }) }}</p>
            <div v-if="local(one.page)" class="fs-row">
                <a class="fs-btn fs-btn--primary" :href="one.page">{{ w('su_steps', { name: one.name }) }}</a>
            </div>
            <template v-if="outside(one.console)">
                <p class="fs-note">{{ w('su_qr', { name: one.name }) }}</p>
                <HomeQr :value="one.console" :label="w('su_qr', { name: one.name })" :copy-text="w('su_copy')" :copied-text="w('su_copied')" />
            </template>
            <SetupCopy v-for="(x, i) in r.records || []" :key="i" :label="w('su_rec_' + x.about)" :value="x.value" :copy-text="w('su_copy')" :copied-text="w('su_copied')" />
            <div class="fs-row">
                <a v-if="outside(one.console)" class="fs-btn" :href="one.console" target="_blank" rel="noopener noreferrer">{{ w('su_open', { name: one.name }) }}</a>
                <a v-if="local(one.help)" class="fs-btn" :href="one.help" target="_blank" rel="noopener">{{ w('su_help', { name: one.name }) }}</a>
                <a v-if="outside(one.video)" class="fs-btn" :href="one.video" target="_blank" rel="noopener noreferrer" data-setup-video>{{ w('su_video', { name: one.name }) }}</a>
            </div>
            <p v-if="local(one.page)" class="fs-note">{{ w('su_secret') }}</p>
        </section>
    </template>
</template>

<style scoped>
.setup-service { display: grid; gap: var(--space-3); margin-block-start: var(--space-4); }
.setup-service p { margin: 0; }
</style>
