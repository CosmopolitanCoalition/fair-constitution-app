<script setup>
/* Lane S5, step "accounts": connect your accounts. Optional.
 *
 * Work row W-1108: the step offers every connection that has a guide. Steps\AccountsStep gives the one
 * list (App\Services\Integrations\ConnectionList) in groups, and Components/Connect/ConnectionOffers
 * draws it: connect now (the page of the guide, with a way back here), later with a time for the
 * reminder, no, or on the phone by a code on this screen. Nothing is typed on this screen, and Next
 * goes on at any time: what is not answered stays in Settings, under Connections to offer. */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import ConnectionOffers from '@/Components/Connect/ConnectionOffers.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const data = ref(null)
const failed = ref(false)

onMounted(async () => {
    try { data.value = await props.flow.data() } catch { failed.value = true }
})

async function open(id, href) {
    try { await props.flow.answer({ opened: id }) } catch { /* the link opens either way */ }
    window.location.assign(href)
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_extras')" :title="t('c_firststart.accounts_title')" :lede="t('c_firststart.accounts_lede')" />
    <p v-if="failed" class="fs-error" role="alert">{{ t('c_firststart.err_load') }}</p>
    <p v-else-if="!data" class="fs-note" role="status">{{ t('c_firststart.loading') }}</p>
    <p v-else-if="!data.signed_in" class="fs-note">{{ t('c_firststart.accounts_sign_in') }}</p>
    <template v-else>
        <div v-if="flow.answers.assistant?.mode === 'own' && data.model_keys" class="fs-panel">
            <p class="fs-opt-t">{{ t('c_firststart.accounts_own_title') }}</p>
            <p class="fs-opt-d">{{ t('c_firststart.accounts_own_desc') }}</p>
            <div class="fs-row">
                <button type="button" class="fs-btn fs-btn--primary" @click="open('model_keys', data.model_keys)">{{ t('c_firststart.accounts_model_keys') }}</button>
            </div>
        </div>
        <ConnectionOffers v-if="data.list" fs from="first-start" :list="data.list" :owners="data.owners || []" :whens="data.whens || undefined" />
        <h2 class="fs-h2">{{ t('c_firststart.accounts_more') }}</h2>
        <div class="fs-row">
            <button v-if="data.model_keys" type="button" class="fs-btn fs-btn--ghost" @click="open('model_keys', data.model_keys)">{{ t('c_firststart.accounts_model_keys') }}</button>
            <button v-if="data.keys_page" type="button" class="fs-btn fs-btn--ghost" @click="open('keys', data.keys_page)">{{ t('c_firststart.accounts_keys_page') }}</button>
            <button v-if="data.offer" type="button" class="fs-btn fs-btn--ghost" @click="open('offer', data.offer)">{{ t('c_firststart.accounts_offer') }}</button>
        </div>
        <p class="fs-note">{{ t('c_firststart.accounts_later') }}</p>
    </template>
</template>
