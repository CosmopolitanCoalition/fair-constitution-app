<script setup>
/* W-0498, W-0673: the exact entries a person makes on an outside page: the records of a domain, or the one
 * entry of the home router. The step's service gives the records ({ about, type?, host?, value, short? }),
 * an entry with more than one value gives `fields` ({ name, value }) and its `name`,
 * the lines beside them and the links to a page of this box when something is missing. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import SetupCopy from './SetupCopy.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    try { props.flow.say(w(props.flow.step.say)) } catch { /* the words are on screen */ }
})

// Only a path on this box opens.
const safe = (p) => typeof p === 'string' && p.startsWith('/') && !p.startsWith('//')
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(flow.step.title)" :lede="w(flow.step.lede)" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('su_loading') }}</p>
    <template v-else>
        <section v-for="(x, i) in r.records || []" :key="i" class="setup-record" :data-record="x.about">
            <h2 class="fs-h2">{{ w('su_rec_' + x.about, { name: x.name || '' }) }}</h2>
            <p v-if="x.type" class="fs-lede"><span class="fs-note">{{ w('su_type') }}</span> <strong>{{ x.type }}</strong></p>
            <SetupCopy v-if="x.host" :label="w('su_host')" :value="x.host" :copy-text="w('su_copy')" :copied-text="w('su_copied')" />
            <p v-if="x.short" class="fs-note">{{ w('su_short', { short: x.short }) }}</p>
            <template v-if="x.fields"><SetupCopy v-for="f in x.fields" :key="f.name" :label="w('su_f_' + f.name)" :value="f.value" :copy-text="w('su_copy')" :copied-text="w('su_copied')" /></template>
            <SetupCopy v-else :label="w('su_value')" :value="x.value" :copy-text="w('su_copy')" :copied-text="w('su_copied')" />
        </section>
        <p v-for="(line, i) in r.lines || []" :key="'l' + i" class="fs-lede">{{ w(line.key, line.args) }}</p>
        <div v-if="(r.links || []).length" class="fs-row">
            <a v-for="l in r.links.filter((x) => safe(x.href))" :key="l.href" class="fs-btn" :href="l.href">{{ w(l.key) }}</a>
        </div>
    </template>
</template>

<style scoped>
.setup-record { display: grid; gap: var(--space-2); margin-block-end: var(--space-5); }
.setup-record p { margin: 0; }
</style>
