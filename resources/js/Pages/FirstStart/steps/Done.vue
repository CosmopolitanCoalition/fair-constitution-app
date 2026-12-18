<script setup>
/* Lane S5, step "done": a summary built from the answers of this run. Next ends the run; the server
 * answers the home to open (FirstStart::finish: the space that fits "What you want", else the
 * present home), and the page fades into it. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const a = computed(() => props.flow.answers)
// The language in its own name, as the language screen shows it.
function langName(code) {
    try { return new Intl.DisplayNames([code], { type: 'language' }).of(code) || code } catch { return code }
}

const lines = computed(() => {
    const out = []
    if (a.value.who?.name) out.push([t('c_firststart.done_you'), a.value.who.name])
    if (a.value.who?.box_name) out.push([t('c_firststart.done_box'), a.value.who.box_name])
    if (a.value.language?.locale) out.push([t('c_firststart.done_language'), langName(a.value.language.locale)])
    if (a.value.assistant?.mode) out.push([t('c_firststart.done_assistant'), t('c_firststart.done_assistant_' + a.value.assistant.mode)])
    if (a.value.find?.joined) out.push([t('c_firststart.done_joined'), a.value.find.name || a.value.find.address])
    if (a.value.home?.household?.name) out.push([t('c_firststart.done_household'), a.value.home.household.name])
    const uses = a.value.uses?.uses || []
    if (uses.length) out.push([t('c_firststart.done_uses'), uses.map((u) => t('c_firststart.use_' + u)).join(', ')])
    const places = a.value.places?.places || []
    if (places.length) out.push([t('c_firststart.done_places'), places.map((p) => p.label).join(', ')])
    if (a.value.people?.invited?.length) out.push([t('c_firststart.done_people'), a.value.people.invited.map((p) => p.name).join(', ')])
    if (a.value.orgstart?.name) out.push([t('c_firststart.done_org'), a.value.orgstart.name])
    if (a.value.reach?.chosen) out.push([t('c_firststart.done_reach'), t('c_firststart.done_reach_' + a.value.reach.chosen, a.value.reach.chosen)])
    return out
})
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_done')" :title="t('c_firststart.done_title')" :lede="t('c_firststart.done_lede')" />
    <dl v-if="lines.length" class="fs-summary">
        <div v-for="[k, v] in lines" :key="k"><dt>{{ k }}</dt><dd>{{ v }}</dd></div>
    </dl>
    <p class="fs-note">{{ t('c_firststart.done_later') }}</p>
</template>
