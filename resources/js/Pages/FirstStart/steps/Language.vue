<script setup>
/* Lane S1, step "language": the product's languages (config/locales.php through LanguageStep).
 * A pick changes the screens and the voice at once (the flow page watches the answer). The short list
 * shows the device's own languages first, then the most widely spoken ones (firstStart/languages.js),
 * then "All N languages". A search field finds any of the languages.
 *
 * Lane F29-W5: no list of 76 arrow presses. "All N languages" keeps the short list first and adds the
 * rest after it, and the focus goes to the first of the rest. A letter key goes to the next language
 * whose name starts with it (type-ahead), and opens the rest when the short list has none. The search
 * field takes words from a phone keyboard and from the on-screen keyboard of a TV. */
import { computed, nextTick, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import PhoneHere from '@/Components/FirstStart/PhoneHere.vue'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'
import { deviceLanguages, restList, shortList, typeAhead } from '@/firstStart/languages.js'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const locales = ref([])
const current = ref(props.flow.mine?.locale || null)
const query = ref('')
const more = ref(false)
const loading = ref(true)
// W-0839: the languages the box's own voice speaks (LanguageVoices). Null until the data comes.
const boxVoices = ref(null)
// The short list keeps its order while the person picks, so a pick never moves the list under the finger.
const first = ref(null)
// Next with no change keeps the language the screen shows (the summary lists it).
props.flow.confirm?.(() => (current.value ? { locale: current.value } : null))

onMounted(async () => {
    try {
        const d = await props.flow.data()
        locales.value = d.locales || []
        boxVoices.value = Array.isArray(d.box_voices) ? d.box_voices : null
        if (!current.value && d.current) await pick(d.current, true)
        first.value = current.value
    } finally {
        loading.value = false
    }
})

const device = deviceLanguages()
const short = computed(() => shortList(locales.value, device, first.value))
const rest = computed(() => (more.value ? restList(locales.value, short.value) : []))
const found = computed(() => {
    const q = query.value.trim().toLowerCase()
    return q ? locales.value.filter((l) => l.name.toLowerCase().includes(q) || l.code.toLowerCase().startsWith(q)) : null
})
const shown = computed(() => found.value || short.value)
/* W-0839: the plain line when the box has no voice for the chosen language. */
const voiceCode = (code) => (/^zh/i.test(String(code || '')) ? 'zh-Hans' : String(code || 'en').split(/[-_]/)[0].toLowerCase())
const noBoxVoice = computed(() => {
    if (!current.value || !boxVoices.value) return null
    if (boxVoices.value.includes(voiceCode(current.value))) return null
    return locales.value.find((l) => l.code === current.value)?.name || current.value
})
const listEl = ref(null)
const focusCode = (code) => {
    const el = listEl.value?.querySelector?.(`[data-code="${code}"]`)
    el?.focus?.({ preventScroll: true })
    el?.scrollIntoView?.({ block: 'nearest' })
}
async function showAll() {
    more.value = true
    await nextTick()
    if (rest.value.length) focusCode(rest.value[0].code)
}
/* A letter goes to the next language that starts with it. Arrows, Enter and the remote keep their own work. */
async function onListKey(e) {
    if (e.ctrlKey || e.altKey || e.metaKey || typeof e.key !== 'string' || [...e.key].length !== 1 || e.key === ' ') return
    const list = [...shown.value, ...rest.value]
    const at = list.findIndex((l) => l.code === e.target?.dataset?.code)
    let i = typeAhead(list, at, e.key)
    if (i < 0 && !more.value && !found.value) {
        more.value = true
        await nextTick()
        const all = [...shown.value, ...rest.value]
        i = typeAhead(all, at, e.key)
        if (i >= 0) { e.preventDefault?.(); focusCode(all[i].code) }
        return
    }
    if (i >= 0) { e.preventDefault?.(); focusCode(list[i].code) }
}

async function pick(code, quiet = false) {
    current.value = code
    if (!quiet) props.flow.blip()
    try { await props.flow.answer({ locale: code }) } catch { /* the error line shows */ }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_your_way')" :title="t('c_firststart.language_title')" :lede="t('c_firststart.language_lede')" />
    <PhoneHere :flow="props.flow" />
    <label class="fs-field">
        <span class="fs-opt-d">{{ t('c_firststart.language_search') }}</span>
        <input v-model="query" class="fs-inp" type="search" autocomplete="off" :placeholder="t('c_firststart.language_search_hint')">
    </label>
    <p v-if="loading" class="fs-note" role="status">{{ t('c_firststart.loading') }}</p>
    <div ref="listEl" class="fs-opts fs-opts--compact" role="radiogroup" aria-labelledby="fs-h" @keydown="onListKey">
        <FsOption v-for="l in shown" :key="l.code" compact :checked="current === l.code" :title="l.name" :lang="l.code" :data-code="l.code" @pick="pick(l.code)" />
        <button v-if="!query && !more && locales.length > shown.length" type="button" class="fs-opt fs-opt--compact" data-lang-more @click="showAll">
            <span class="fs-opt-tx"><span class="fs-opt-t">{{ t('c_firststart.language_more', { n: locales.length }) }}</span></span>
            <span class="fs-opt-ic"><FsIcon name="plus" /></span>
        </button>
        <template v-if="!found && rest.length">
            <!-- The short list stays first; the rest follow under one line, so nothing moves under the focus. -->
            <p class="fs-lang-rest">{{ t('c_firststart.language_more', { n: locales.length }) }}</p>
            <FsOption v-for="l in rest" :key="l.code" compact :checked="current === l.code" :title="l.name" :lang="l.code" :data-code="l.code" @pick="pick(l.code)" />
        </template>
    </div>
    <p v-if="query && !shown.length" class="fs-note">{{ t('c_firststart.language_none') }}</p>
    <p v-if="noBoxVoice" class="fs-note" role="status" data-no-box-voice>{{ t('c_firststart.no_box_voice', { language: noBoxVoice }) }}</p>
</template>
