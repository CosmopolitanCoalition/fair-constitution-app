<script setup>
/* Lane S5, step "accounts": connect your accounts. Optional. Steps\AccountsStep lists the services
 * with a guided setup page, the payments page and the assistant model keys. Each is a link that
 * opens that page with ?from=first-start; the page shows a way back here, and the flow resumes at
 * this screen. Nothing is typed on this screen. */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const data = ref(null)
const failed = ref(false)
const GROUP_ORDER = ['assistant', 'accounts', 'messages', 'home', 'web', 'other']

onMounted(async () => {
    try { data.value = await props.flow.data() } catch { failed.value = true }
})

const groups = () => GROUP_ORDER
    .map((g) => ({ id: g, items: (data.value?.services || []).filter((s) => s.group === g) }))
    .filter((g) => g.items.length)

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
        <template v-for="g in groups()" :key="g.id">
            <h2 class="fs-h2">{{ t('c_firststart.accounts_group_' + g.id) }}</h2>
            <ul class="fs-links">
                <li v-for="s in g.items" :key="s.id">
                    <button type="button" class="fs-opt fs-opt--compact" @click="open(s.id, s.href)">
                        <span class="fs-opt-ic"><FsIcon :name="s.connected ? 'check' : 'link'" /></span>
                        <span class="fs-opt-tx">
                            <span class="fs-opt-t">{{ s.name }}<span v-if="s.connected" class="fs-tag">{{ t('c_firststart.accounts_connected') }}</span></span>
                            <span class="fs-opt-d">{{ s.does }}</span>
                        </span>
                        <span class="fs-opt-go">{{ t('c_firststart.accounts_connect_now') }}</span>
                    </button>
                </li>
            </ul>
        </template>
        <h2 class="fs-h2">{{ t('c_firststart.accounts_more') }}</h2>
        <div class="fs-row">
            <button v-if="data.payments" type="button" class="fs-btn fs-btn--ghost" @click="open('payments', data.payments)">{{ t('c_firststart.accounts_payments') }}</button>
            <button v-if="data.model_keys" type="button" class="fs-btn fs-btn--ghost" @click="open('model_keys', data.model_keys)">{{ t('c_firststart.accounts_model_keys') }}</button>
            <button v-if="data.keys_page" type="button" class="fs-btn fs-btn--ghost" @click="open('keys', data.keys_page)">{{ t('c_firststart.accounts_keys_page') }}</button>
            <button v-if="data.all_services" type="button" class="fs-btn fs-btn--ghost" @click="open('services', data.all_services)">{{ t('c_firststart.accounts_all') }}</button>
        </div>
        <p class="fs-note">{{ t('c_firststart.accounts_later') }}</p>
    </template>
</template>
