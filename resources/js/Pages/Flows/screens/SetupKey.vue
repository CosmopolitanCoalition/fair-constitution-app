<script setup>
/* W-0824: the act of the DNS key step of the box-certificates guide. The key is a sealed value: it goes with this one request to the
 * sealed store of the box (FlowActs::sealedValues), the run never keeps it, and the field is empty again at once.
 * In practice a sample stands in the field, so nobody types a real token. */
import { computed, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import SecretInput from '@/Components/Wizard/SecretInput.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const SAMPLE = 'sample-dns-key-text-for-practice-only-nothing-real'
const practice = computed(() => props.flow.mode === 'practice')
// W-1118: the guide chat-bridges asks for the hash of a Telegram app on the same screen.
const K = props.flow.step.act.service === 'bridge.telegram' ? 'cbr_hash' : 'su_key'
const token = ref(practice.value ? SAMPLE : '')
const rec = computed(() => props.flow.lastAct || props.flow.actRecord)
const done = computed(() => rec.value?.status === 'accepted')

async function file() {
    if (done.value || props.flow.busy || token.value.trim() === '') return
    const r = await props.flow.act({ token: practice.value ? SAMPLE : token.value })
    if (r?.act?.status === 'accepted') token.value = ''
    if (r?.act?.words || r?.act?.reason) props.flow.say(r.act.words || r.act.reason)
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(flow.step.title)" :lede="w(flow.step.lede)" />
    <form v-if="!done" @submit.prevent="file">
        <p v-if="practice" class="fs-note" role="note">{{ w(K + '_sample') }}</p>
        <SecretInput v-model="token" class="fs-field" :label="w(K)" :hint="w(K + '_hint')" name="certificate-guide-dns-key" required :readonly="practice" />
        <div class="fs-field">
            <button type="submit" class="fs-btn fs-btn--primary" :class="{ 'fs-btn--busy': flow.busy }" :aria-disabled="flow.busy ? 'true' : 'false'">{{ flow.busy ? flow.busyText : w(flow.step.act.label) }}</button>
        </div>
    </form>
    <div v-if="rec" role="status" aria-live="polite">
        <p class="fs-h2">{{ done ? w(practice ? 'practice_accepted' : 'act_accepted') : w(practice ? 'practice_refused' : 'act_refused') }}</p>
        <p v-if="done && rec.words" class="fs-lede">{{ rec.words }}</p>
        <p v-if="!done && rec.reason" class="fs-note">{{ w('act_reason', { reason: rec.reason }) }}</p>
    </div>
</template>
