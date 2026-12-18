<script setup>
/* Lane S5, step "restore": bring back a backup (RestoreStep, lane S3: a file, a drive on this box,
 * or the household box). A restore brings back the people of the backup, so the box has accounts
 * after it: the flow ends here and the person signs in with their earlier account. The household-box
 * way needs that account first: sign in, then the copies page (/settings/copies). */
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import RestoreStep from '@/Components/FirstStart/RestoreStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const leaving = ref(false)

async function done(v) {
    leaving.value = true
    // Kept while the box still takes answers from its first visitor; after a restore it may not.
    try { await props.flow.answer({ place: v.place, restored: Boolean(v.restored) }) } catch { /* the sign-in page comes next either way */ }
    window.location.assign('/login')
}
</script>

<template>
    <p v-if="leaving" class="fs-lede" role="status">{{ t('c_firststart.restore_sign_in_next') }}</p>
    <RestoreStep v-else @done="done" @back="flow.back()" />
</template>
