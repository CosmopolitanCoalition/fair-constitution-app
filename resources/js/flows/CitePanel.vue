<script setup>
/* Lane GF1: the citation panel of a flow step. A step names its citations in `cite`.
 * Lane GF2: the server resolves them (App\Services\Flows\FlowCitations) and the page passes
 * `resolve(id)` => a list of entries, or null. An id with nothing to show renders nothing, so no raw
 * id ever shows to a person.
 *   law       a law in force on this box: title, act number, version
 *   setting   the value in force of a setting in the run's place, with its default (work row W-0859)
 *   founding  the article number and name of the founding text, only when the box setting is on,
 *             always with the line that the app's rules are the ones in force. Never its text. */
import { computed } from 'vue'

const props = defineProps({
    cite: { type: Array, default: () => [] },
    t: { type: Function, required: true },
    resolve: { type: Function, default: null },
})

const entries = computed(() => (props.resolve ? props.cite.flatMap((id) => (props.resolve(id) || []).map((e, i) => ({ key: id + ':' + i, ...e }))) : []))
const advisory = computed(() => entries.value.some((e) => e.kind === 'founding'))

function line(e) {
    if (e.kind === 'law') return props.t('cite_law', { title: e.title, number: e.act_number, version: e.version })
    if (e.kind === 'setting') {
        return e.value !== null && e.value !== undefined
            ? props.t('cite_setting', { name: e.name, value: e.value, place: e.place, default: e.default })
            : props.t('cite_setting_default', { name: e.name, default: e.default })
    }
    if (e.section) return props.t('cite_section', { article: e.article, section: e.section, name: e.name })
    return props.t('cite_article', { article: e.article, name: e.name })
}
</script>

<template>
    <aside v-if="entries.length" class="fs-note" :aria-label="t('cite_panel')">
        <p class="fs-cap-who">{{ t('cite_panel') }}</p>
        <ul>
            <li v-for="e in entries" :key="e.key">{{ line(e) }}</li>
        </ul>
        <p v-if="advisory">{{ t('cite_advisory') }}</p>
    </aside>
</template>
