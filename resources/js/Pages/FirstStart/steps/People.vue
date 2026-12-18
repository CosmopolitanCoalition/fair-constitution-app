<script setup>
/* Lane S5, step "people": bring in people. Optional. Steps\PeopleStep invites to the person's
 * household through Households (by email for an account on this box, with its notice; else a
 * one-time invite link to pass on). The organizations of the person are listed with their page,
 * where their people are invited. No name is filled in for the person. */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const data = ref(null)
const failed = ref(false)
const name = ref('')
const email = ref('')
const role = ref('adult')
const busy = ref(false)
const problem = ref('')
const copied = ref('')

async function load() {
    try { data.value = await props.flow.data() } catch { failed.value = true }
}
onMounted(load)

async function invite() {
    problem.value = ''
    if (!name.value.trim() || !email.value.trim()) {
        problem.value = t('c_firststart.people_need')
        return
    }
    busy.value = true
    try {
        await props.flow.answer({ name: name.value.trim(), email: email.value.trim(), role: role.value })
        props.flow.blip()
        name.value = ''
        email.value = ''
        await load()
    } catch (e) {
        problem.value = e.message
    } finally {
        busy.value = false
    }
}

async function copy(url) {
    try { await navigator.clipboard.writeText(url); copied.value = url } catch { copied.value = '' }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_extras')" :title="t('c_firststart.people_title')" :lede="t('c_firststart.people_lede')" />
    <p v-if="failed" class="fs-error" role="alert">{{ t('c_firststart.err_load') }}</p>
    <p v-else-if="!data" class="fs-note" role="status">{{ t('c_firststart.loading') }}</p>
    <template v-else>
        <template v-if="data.household">
            <h2 class="fs-h2">{{ t('c_firststart.people_household', { name: data.household.name }) }}</h2>
            <ul v-if="data.household.members.length || data.household.link_invites.length" class="fs-links">
                <li v-for="m in data.household.members" :key="m.user_id" class="fs-line">
                    <span class="fs-opt-t">{{ m.name }}</span>
                    <span class="fs-opt-d">{{ t('c_firststart.people_status_' + m.status, m.status) }}</span>
                </li>
                <li v-for="l in data.household.link_invites" :key="l.id" class="fs-line">
                    <span class="fs-opt-t">{{ l.name }}</span>
                    <span class="fs-opt-d">{{ t('c_firststart.people_link_made') }}</span>
                    <code class="fs-url">{{ l.url }}</code>
                    <button type="button" class="fs-btn fs-btn--ghost" @click="copy(l.url)">{{ copied === l.url ? t('c_firststart.people_copied') : t('c_firststart.people_copy') }}</button>
                </li>
            </ul>
            <label class="fs-field"><span>{{ t('c_firststart.people_name') }}</span>
                <input v-model="name" class="fs-inp" type="text" autocomplete="off" maxlength="120"></label>
            <label class="fs-field"><span>{{ t('c_firststart.people_email') }}</span>
                <input v-model="email" class="fs-inp" type="email" autocomplete="off" maxlength="255"></label>
            <div class="fs-opts fs-opts--compact" role="radiogroup" :aria-label="t('c_firststart.people_role')">
                <FsOption v-for="r in ['adult', 'child', 'guest']" :key="r" compact :checked="role === r" :title="t('c_firststart.people_role_' + r)" @pick="role = r" />
            </div>
            <div class="fs-row">
                <button type="button" class="fs-btn fs-btn--primary" :aria-disabled="busy ? 'true' : 'false'" @click="invite">{{ t('c_firststart.people_invite') }}</button>
            </div>
            <p v-if="problem" class="fs-error" role="alert">{{ problem }}</p>
            <p class="fs-note">{{ t('c_firststart.people_how') }}</p>
        </template>
        <template v-if="data.uses.includes('org') || data.uses.includes('business')">
            <h2 class="fs-h2">{{ t('c_firststart.people_orgs') }}</h2>
            <ul v-if="data.organizations.length" class="fs-links">
                <li v-for="o in data.organizations" :key="o.id"><a :href="o.href + '?from=first-start'">{{ o.name }}</a></li>
            </ul>
            <p v-else class="fs-note">{{ t('c_firststart.people_orgs_none') }}</p>
        </template>
    </template>
</template>
