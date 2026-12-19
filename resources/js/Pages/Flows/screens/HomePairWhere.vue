<script setup>
/* Lane GF5-C: the "where" step of the pair-screen flow. The address a new screen opens to ask the
 * box for a pairing code (screens.where: the same address the Interfaces page shows), as text and
 * as a QR code a tablet can scan. In practice it names the sample screen and the code it shows.
 * The screen itself then shows the code, and a QR code for the person's phone. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import HomeQr from './HomeQr.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('ps_where_h')" :lede="w('ps_where_lede')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('ps_where_loading') }}</p>
    <template v-else>
        <p v-if="r.sample_code" class="fs-lede" aria-live="polite">{{ w('ps_where_sample', { name: r.sample_name, code: r.sample_code }) }}</p>
        <div class="fs-field">
            <HomeQr v-if="r.address" :value="r.address" :label="w('ps_where_qr')" :copy-text="w('home_copy')" :copied-text="w('home_copied')" />
        </div>
        <p v-if="r.note === 'lan'" class="fs-note">{{ w('hi_link_note_lan') }}</p>
        <p v-else-if="r.note === 'localhost_only'" class="fs-note">{{ w('hi_link_note_localhost_only') }}</p>
        <p class="fs-note">{{ w('ps_where_phone') }}</p>
    </template>
</template>
