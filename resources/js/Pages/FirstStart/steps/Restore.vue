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
    <!-- Lane S7: the box run keeps "restored" when the restore ends (RestoreBackupJob). A person who signs in
         afterwards and opens the flow again sees that it is done, never a second restore. -->
    <div v-if="flow.mine?.restored && !leaving" class="fs-recap">
        <h1 id="fs-h" class="fs-h" tabindex="-1">{{ t('c_firststart.restore_title') }}</h1>
        <p class="fs-lede">{{ t('c_firststart.restore_state_done') }}</p>
        <div class="fs-row"><button data-fs-next type="button" class="fs-btn fs-btn--primary" @click="flow.next()">{{ t('c_firststart.btn_next') }}</button></div>
    </div>
    <p v-else-if="leaving" class="fs-lede" role="status">{{ t('c_firststart.restore_sign_in_next') }}</p>
    <RestoreStep v-else @done="done" @back="flow.back()" />
</template>
