<script setup>
/* Lane S5, step "done": a summary built from the answers of this run. Next ends the run; the server
 * answers the home to open (FirstStart::nextFor: the space that fits "What you want", else the
 * present home), and the page fades into it. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import { listText } from '@/lib/listText.js';

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const a = computed(() => props.flow.answers)
// The language in its own name, as the language screen shows it.
function langName(code) {
    try { return new Intl.DisplayNames([code], { type: 'language' }).of(code) || code } catch { return code }
}

const on = (b) => t(b ? 'c_firststart.done_on' : 'c_firststart.done_off')

/* Every answer of the run, in plain words, in the order of the flow. A skipped step gave no answer
 * and shows no line, except the place of the box, which says that it is not set yet. */
const lines = computed(() => {
    const out = []
    if (a.value.start?.choice) out.push([t('c_firststart.done_start'), t('c_firststart.start_' + a.value.start.choice + '_title')])
    if (a.value.who?.name) out.push([t('c_firststart.done_you'), a.value.who.name])
    if (a.value.who?.box_name) out.push([t('c_firststart.done_box'), a.value.who.box_name])
    if (a.value.language?.locale) out.push([t('c_firststart.done_language'), langName(a.value.language.locale)])
    const look = a.value.look
    if (look?.theme) {
        out.push([t('c_firststart.done_look'), t('c_firststart.theme_' + look.theme) + (look.contrast === 'high' ? ', ' + t('c_firststart.contrast') : '')])
    }
    if (a.value.colours?.scheme) out.push([t('c_firststart.done_colours'), t('c_firststart.scheme_' + String(a.value.colours.scheme).replace(/-/g, '_'))])
    if (a.value.size?.text) out.push([t('c_firststart.done_size'), t('c_firststart.size_' + a.value.size.text)])
    const sound = a.value.sound
    const hearing = a.value.hearing
    if (sound || hearing) {
        const all = sound ? sound.all !== false : hearing.sounds !== false
        const parts = [t('c_firststart.done_sound_all', { state: on(all) })]
        if (sound) parts.push(t('c_firststart.done_sound_music', { state: on(all && sound.music !== false) }))
        out.push([t('c_firststart.done_sound'), listText(parts)])
    }
    if (hearing) {
        const vol = Object.entries({ quieter: 75, normal: 100, louder: 130 }).reduce((best, [k, v]) => (Math.abs(v - hearing.volume) < Math.abs(best[1] - hearing.volume) ? [k, v] : best), ['normal', 100])[0]
        out.push([t('c_firststart.done_hearing'), t('c_firststart.done_captions', { state: on(hearing.captions !== false) }) + ', ' + t('c_firststart.volume_' + vol)])
    }
    if (a.value.assistant?.mode) out.push([t('c_firststart.done_assistant'), t('c_firststart.done_assistant_' + a.value.assistant.mode)])
    if (a.value.voice?.speed) {
        out.push([t('c_firststart.done_voice'), (a.value.voice.voice || t('c_firststart.voice_box')) + ', ' + t('c_firststart.speed_' + a.value.voice.speed)])
    }
    if (a.value.find?.joined) out.push([t('c_firststart.done_joined'), a.value.find.name || a.value.find.address])
    if (a.value.home?.member) out.push([t('c_firststart.done_home'), t('c_firststart.home_' + a.value.home.member)])
    if (a.value.home?.household?.name) out.push([t('c_firststart.done_household'), a.value.home.household.name])
    const uses = a.value.uses?.uses || []
    if (uses.length) out.push([t('c_firststart.done_uses'), listText(uses.map((u) => t('c_firststart.use_' + u)))])
    const places = a.value.places?.places || []
    const where = a.value.where
    if (places.length) {
        out.push([t('c_firststart.done_places'), listText(places.map((p) => (p.mode === 'move' ? p.label + ' (' + t('c_firststart.places_on_move') + ')' : p.label)))])
    } else if (where?.mode === 'move') {
        out.push([t('c_firststart.done_where'), t('c_firststart.places_on_move')])
    } else if (where?.label && !where.skipped) {
        out.push([t('c_firststart.done_where'), where.label])
    } else if (where?.skipped) {
        out.push([t('c_firststart.done_where'), t('c_firststart.done_where_skipped')])
    }
    if (a.value.people?.invited?.length) out.push([t('c_firststart.done_people'), listText(a.value.people.invited.map((p) => p.name))])
    if (a.value.orgstart?.name) out.push([t('c_firststart.done_org'), a.value.orgstart.name])
    if (a.value.reach?.chosen) out.push([t('c_firststart.done_reach'), t('c_firststart.done_reach_' + a.value.reach.chosen, a.value.reach.chosen)])
    if (typeof a.value.community?.community_on === 'boolean') out.push([t('c_firststart.done_community'), on(a.value.community.community_on)])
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
