<script setup>
/* Lane GF5-B: the election step of the flow `stand-for-office`. It reads the elections that take a
 * candidacy from the person now (candidacy.open): an election in its approval phase in a place where
 * the person is a resident, where the person does not stand yet. The person chooses one. When there
 * is none it says why (no residency, none open, declared in every one) and offers practice. The run
 * keeps { why, election_id, place }: where the person stands, never more. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import { useLocaleFormat } from '@/composables/useLocaleFormat.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const practice = props.flow.mode === 'practice'
const r = ref(null)
const failed = ref(false)

const fmt = useLocaleFormat()
const date = (iso) => {
    try { return fmt.dateTime(iso, { dateStyle: 'long' }) } catch { return iso }
}
const KINDS = { general: 'cand_kind_general', special: 'cand_kind_special', executive: 'cand_kind_executive', judicial: 'cand_kind_judicial', restoration: 'cand_kind_restoration' }
const WHY = { not_resident: 'cand_office_not_resident', declared: 'cand_office_declared', none: 'cand_office_none' }
const kind = (o) => w(KINDS[o.kind] || 'cand_kind_other')
const title = (o) => w('cand_office_item', { place: o.place, kind: kind(o) })

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    if (!got.open) {
        const why = got.why || 'none'
        if (props.flow.mine?.why !== why) await props.flow.answer({ why })
        props.flow.say(w(WHY[why] || WHY.none))
        return
    }
    const offices = got.offices || []
    // One election: it is the choice. Several: the person picks one.
    if (offices.length === 1 && props.flow.mine?.election_id !== offices[0].election_id) await pick(offices[0], false)
    else props.flow.say(w('cand_office_say'))
})

async function pick(o, sound = true) {
    if (sound) props.flow.blip?.()
    await props.flow.answer({ why: 'open', election_id: o.election_id, place: o.place })
    props.flow.say(title(o))
}
</script>

<template>
    <template v-if="r && !r.open">
        <FsHead :eyebrow="flow.chapterText" :title="w('cand_office_none_h')" :lede="w(WHY[r.why] || WHY.none)" />
        <p v-if="!practice" class="fs-field">
            <a class="fs-btn fs-btn--primary" href="/flows/stand-for-office?mode=practice">{{ w('cand_try_practice') }}</a>
        </p>
    </template>
    <template v-else>
        <FsHead :eyebrow="flow.chapterText" :title="w('cand_office_h')" :lede="w('cand_office_lede')" />
        <p v-if="practice" class="fs-note">{{ w('cand_office_practice') }}</p>
        <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
        <p v-else-if="!r" class="fs-note" role="status">{{ w('loading') }}</p>
        <div v-else class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
            <FsOption v-for="o in r.offices" :key="o.election_id" role="radio" :checked="flow.mine?.election_id === o.election_id"
                      :title="title(o)" :desc="o.closes_at ? w('cand_office_closes', { date: date(o.closes_at) }) : null" @pick="pick(o)" />
        </div>
    </template>
</template>
