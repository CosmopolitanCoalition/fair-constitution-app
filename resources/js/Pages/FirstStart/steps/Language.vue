<script setup>
/* Lane S1, step "language": the product's languages (config/locales.php through LanguageStep).
 * A pick changes the screens and the voice at once (Flow.vue watches the answer). A search field
 * finds any of the languages; a TV shows a short list first. */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const locales = ref([])
const current = ref(props.flow.mine?.locale || null)
const query = ref('')
const more = ref(false)
const loading = ref(true)

onMounted(async () => {
    try {
        const d = await props.flow.data()
        locales.value = d.locales || []
        if (!current.value && d.current) await pick(d.current, true)
    } finally {
        loading.value = false
    }
})

const tv = computed(() => typeof document !== 'undefined' && document.documentElement.dataset.screen === 'tv')
const shown = computed(() => {
    const q = query.value.trim().toLowerCase()
    let list = locales.value
    if (q) list = list.filter((l) => l.name.toLowerCase().includes(q) || l.code.toLowerCase().startsWith(q))
    else if (!more.value) {
        // The chosen language first, then the rest; a short list until "More languages".
        const head = list.filter((l) => l.code === current.value)
        list = head.concat(list.filter((l) => l.code !== current.value)).slice(0, tv.value ? 5 : 11)
    }
    return list
})

async function pick(code, quiet = false) {
    current.value = code
    if (!quiet) props.flow.blip()
    try { await props.flow.answer({ locale: code }) } catch { /* the error line shows */ }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_your_way')" :title="t('c_firststart.language_title')" :lede="t('c_firststart.language_lede')" />
    <label class="fs-field">
        <span class="fs-opt-d">{{ t('c_firststart.language_search') }}</span>
        <input v-model="query" class="fs-inp" type="search" autocomplete="off" :placeholder="t('c_firststart.language_search_hint')">
    </label>
    <p v-if="loading" class="fs-note" role="status">{{ t('c_firststart.loading') }}</p>
    <div class="fs-opts fs-opts--compact" role="radiogroup" aria-labelledby="fs-h">
        <FsOption v-for="l in shown" :key="l.code" compact :checked="current === l.code" :title="l.name" :lang="l.code" @pick="pick(l.code)" />
        <button v-if="!query && !more && locales.length > shown.length" type="button" class="fs-opt fs-opt--compact" @click="more = true">
            <span class="fs-opt-tx"><span class="fs-opt-t">{{ t('c_firststart.language_more', { n: locales.length }) }}</span></span>
            <span class="fs-opt-ic"><FsIcon name="plus" /></span>
        </button>
    </div>
    <p v-if="query && !shown.length" class="fs-note">{{ t('c_firststart.language_none') }}</p>
</template>
