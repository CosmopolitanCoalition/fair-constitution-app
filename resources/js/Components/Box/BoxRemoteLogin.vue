<script setup>
/* Remote login of this box: one switch. Turning it on shows all that a helper needs to log in: the
 * line to type and a password that the box made. The password is only in the memory of this page, so
 * it goes away with the page. An own password is the second choice.
 * `box` is useBoxControl(). Used by the first start and by the page /node/controls. */
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxHelperNote from '@/Components/Box/BoxHelperNote.vue'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'
import SecretInput from '@/Components/Wizard/SecretInput.vue'
import { forgetPassword, shownPassword as password } from '@/composables/useBoxControl.js'

const props = defineProps({ box: { type: Object, required: true } })
const { t } = useI18n()
const own = ref('')
const ownOpen = ref(false)
const turnedOn = ref(false)

const state = computed(() => props.box.state.value)
const login = computed(() => props.box.login.value)
const busy = computed(() => props.box.busy.value)
const lines = computed(() => (login.value.addresses || []).map((a) => `ssh ${login.value.port === 22 ? '' : `-p ${login.value.port} `}${login.value.account}@${a}`))
/* The box took the choice, and remote login is still off. */
const failed = computed(() => turnedOn.value && !state.value.asked && !login.value.on)

async function turnOn(typed = null) {
    const done = await props.box.ask('remote-login', typed ? { on: true, password: typed } : { on: true })
    if (!done) return
    password.value = done.password || typed || ''
    turnedOn.value = true
    own.value = ''; ownOpen.value = false
}
async function flip() {
    if (!login.value.on) { await turnOn(); return }
    if (await props.box.ask('remote-login', { on: false })) { forgetPassword(); turnedOn.value = false }
}
onBeforeUnmount(() => { own.value = '' })
</script>

<template>
    <div class="bxc">
        <BoxHelperNote v-if="state.helper !== 'on'" :helper="state.helper" />
        <p v-else-if="!login.available" role="status">{{ t('c_personal.bxc_login_missing') }}</p>
        <FsSwitch icon="device" :on="login.on === true" :disabled="busy || state.helper !== 'on' || !login.available"
                  :title="t('c_personal.bxc_login_title')" :desc="t('c_personal.bxc_login_desc')" @flip="flip" />
        <p v-if="box.error.value" role="alert" class="fs-error">{{ box.error.value }}</p>
        <p v-if="busy || (state.asked && state.wanted?.remote_login)" role="status">{{ t('c_personal.bxc_waiting') }}</p>
        <p v-else-if="failed" role="alert" class="fs-error">{{ t('c_personal.bxc_login_failed') }}</p>

        <div v-if="login.on && state.helper === 'on'" class="bxc-info" data-login-info>
            <p class="bxc-label">{{ t('c_personal.bxc_connect') }}</p>
            <p v-for="line in lines" :key="line" class="bxc-big" dir="ltr" data-no-i18n data-ssh>{{ line }}</p>
            <p v-if="!lines.length">{{ t('c_personal.bxc_no_address') }}</p>
            <p>{{ t('c_personal.bxc_port') }} <strong dir="ltr" data-no-i18n>{{ login.port }}</strong></p>
            <p class="bxc-label">{{ t('c_personal.bxc_password') }}</p>
            <template v-if="password">
                <p class="bxc-big" dir="ltr" data-no-i18n data-password>{{ password }}</p>
                <p>{{ t('c_personal.bxc_password_once') }}</p>
            </template>
            <p v-else>{{ t('c_personal.bxc_password_gone') }}</p>
            <button type="button" class="fs-btn fs-btn--ghost" :disabled="busy" @click="turnOn()">{{ t('c_personal.bxc_password_new') }}</button>
        </div>

        <template v-if="state.helper === 'on' && login.available">
            <button type="button" class="fs-btn fs-btn--text" :aria-expanded="ownOpen ? 'true' : 'false'" @click="ownOpen = !ownOpen">{{ t('c_personal.bxc_own') }}</button>
            <form v-if="ownOpen" class="bxc-own" @submit.prevent="turnOn(own)">
                <SecretInput v-model="own" :label="t('c_personal.bxc_own_label')" :hint="t('c_personal.bxc_own_hint')" name="box-login-password" />
                <button type="submit" class="fs-btn fs-btn--ghost" :disabled="busy || own.length < 10">{{ t('c_personal.bxc_own_use') }}</button>
            </form>
        </template>
    </div>
</template>

<style src="./boxControls.css"></style>
