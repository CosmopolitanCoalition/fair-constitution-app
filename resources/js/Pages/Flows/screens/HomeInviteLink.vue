<script setup>
/* Lane GF5-C: the link step of the invite-household flow. The open invite link the person just
 * made (household.link: the list the Household page shows), as text with a copy button and as a QR
 * code the invited person can scan. The box sends no mail; the person passes the link on. In
 * practice the link was rolled back with everything else, so the screen says it does not work. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import HomeQr from './HomeQr.vue'
import { useLocaleFormat } from '@/composables/useLocaleFormat.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
const practice = props.flow.mode === 'practice'
const fmt = useLocaleFormat()
const day = (iso) => { try { return fmt.date(iso) } catch { return '' } }

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    if (got.found) { try { props.flow.say(w('hi_link_say')) } catch { /* the words are on screen */ } }
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('hi_link_h')"
            :lede="r && r.found ? w('hi_link_lede', { name: r.name, date: day(r.expires_at) }) : null" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('hi_link_loading') }}</p>
    <template v-else-if="r.found">
        <p v-if="practice" class="fs-note" role="status">{{ w('hi_link_practice') }}</p>
        <div class="fs-field">
            <HomeQr :value="r.url" :label="w('hi_link_qr')" :copy-text="w('home_copy')" :copied-text="w('home_copied')" />
        </div>
        <p v-if="r.note === 'lan'" class="fs-note">{{ w('hi_link_note_lan') }}</p>
        <p v-else-if="r.note === 'localhost_only'" class="fs-note">{{ w('hi_link_note_localhost_only') }}</p>
    </template>
    <p v-else class="fs-note" role="status">{{ w('hi_link_none') }}</p>
</template>
