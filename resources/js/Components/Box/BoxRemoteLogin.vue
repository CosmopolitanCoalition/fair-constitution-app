<script setup>
/* Remote login of this box: one switch. Turning it on shows all that a helper needs to log in: the
 * line to type, a password that the box made, and a QR code with both and a new login key. The password
 * and the key are only in the memory of this page, so they go away with it. An own password is the
 * second choice. The first and easiest way needs no password: while this panel is open, a computer at home
 * can ask, and the person lets it in here with one press (App\Services\Node\LoginDoor).
 * `box` is useBoxControl(). Used by the first start and by the page /node/controls. */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxHelperNote from '@/Components/Box/BoxHelperNote.vue'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'
import QrCode from '@/Components/Sharing/QrCode.vue'
import SecretInput from '@/Components/Wizard/SecretInput.vue'
import { forgetPassword, shownKey as key, shownPassword as password } from '@/composables/useBoxControl.js'

const props = defineProps({ box: { type: Object, required: true } })
const { t } = useI18n()
const own = ref('')
const ownOpen = ref(false)
const turnedOn = ref(false)
const keyOpen = ref(false)
const info = ref(null)

const state = computed(() => props.box.state.value)
const login = computed(() => props.box.login.value)
const busy = computed(() => props.box.busy.value)
const lines = computed(() => (login.value.addresses || []).map((a) => `ssh ${login.value.port === 22 ? '' : `-p ${login.value.port} `}${login.value.account}@${a}`))
/* The text of the QR code. The phone shows it as plain text to copy. */
const all = computed(() => (key.value && password.value && lines.value.length
    ? [t('c_personal.bxc_login_title'), `ssh ${login.value.account}@${login.value.addresses[0]} -p ${login.value.port}`,
        `${t('c_personal.bxc_password')} ${password.value}`, `${t('c_personal.bxc_key_label')}:`, key.value.trim()].join('\n')
    : ''))
/* The box took the choice, and remote login is still off. */
const failed = computed(() => turnedOn.value && !state.value.asked && !login.value.on)

async function turnOn(typed = null) {
    const done = await props.box.ask('remote-login', typed ? { on: true, password: typed } : { on: true })
    if (!done) return
    password.value = done.password || typed || ''
    key.value = done.key || ''
    keyOpen.value = false
    turnedOn.value = true
    own.value = ''; ownOpen.value = false
    await nextTick()
    info.value?.scrollIntoView?.({ block: 'nearest' })
}
async function flip() {
    if (!login.value.on) { await turnOn(); return }
    if (await props.box.ask('remote-login', { on: false })) { forgetPassword(); turnedOn.value = false }
}
/* Six digits in two groups are easier to compare. */
const knock = computed(() => (state.value?.knock ? { ...state.value.knock, shown: state.value.knock.number.replace(/^(...)/, '$1 ') } : null))
const letIn = (yes) => props.box.ask('let-in', { id: knock.value.id, yes })
let listening = null
const canListen = computed(() => state.value?.helper === 'on' && login.value.available === true)
onMounted(() => {
    if (canListen.value) props.box.listen(true)
    listening = setInterval(() => { if (canListen.value) props.box.listen(true) }, 60000)
    listening?.unref?.()
})
onBeforeUnmount(() => { own.value = ''; clearInterval(listening); if (canListen.value) props.box.listen(false) })
</script>

<template>
    <div class="bxc">
        <BoxHelperNote v-if="state.helper !== 'on'" :helper="state.helper" />
        <p v-else-if="!login.available" role="status">{{ t('c_personal.bxc_login_missing') }}</p>
        <div v-if="state.helper === 'on' && login.available" class="bxc-door" aria-live="assertive" data-login-door>
            <template v-if="knock">
                <p class="bxc-label">{{ t('c_personal.bxc_knock', { name: knock.name }) }}</p>
                <p class="bxc-big" dir="ltr" data-no-i18n data-knock-number>{{ knock.shown }}</p>
                <p>{{ t('c_personal.bxc_knock_number') }}</p>
                <div class="bxc-door-row">
                    <button type="button" class="fs-btn fs-btn--primary" :disabled="busy" data-let-in @click="letIn(true)">{{ t('c_personal.bxc_knock_yes') }}</button>
                    <button type="button" class="fs-btn fs-btn--ghost" :disabled="busy" data-keep-out @click="letIn(false)">{{ t('c_personal.bxc_knock_no') }}</button>
                </div>
            </template>
            <p v-else-if="login.on && login.has_key">{{ t('c_personal.bxc_knock_in') }}</p>
            <p v-else>{{ t('c_personal.bxc_knock_wait') }}</p>
        </div>
        <FsSwitch icon="device" :on="login.on === true" :disabled="busy || state.helper !== 'on' || !login.available"
                  :title="t('c_personal.bxc_login_title')" :desc="t('c_personal.bxc_login_desc')" @flip="flip" />
        <p v-if="box.error.value" role="alert" class="fs-error">{{ box.error.value }}</p>
        <p v-if="busy || (state.asked && state.wanted?.remote_login)" role="status">{{ t('c_personal.bxc_waiting') }}</p>
        <p v-else-if="failed" role="alert" class="fs-error">{{ t('c_personal.bxc_login_failed') }}</p>

        <div v-if="login.on && state.helper === 'on'" ref="info" class="bxc-info" data-login-info>
            <div class="bxc-tx">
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
            <div v-if="all" class="bxc-qr" data-login-qr>
                <p class="bxc-label">{{ t('c_personal.bxc_qr_title') }}</p>
                <!-- secret: the code is a sign-in, so no text beside it names what it holds. -->
                <QrCode :value="all" secret :label="t('c_personal.bxc_qr_title')" size="24rem" />
                <p>{{ t('c_personal.bxc_qr_note') }}</p>
            </div>
            <div v-if="key" class="bxc-key">
                <button type="button" class="fs-btn fs-btn--text" :aria-expanded="keyOpen ? 'true' : 'false'" @click="keyOpen = !keyOpen">{{ t(keyOpen ? 'c_personal.bxc_key_hide' : 'c_personal.bxc_key_show') }}</button>
                <pre v-if="keyOpen" dir="ltr" data-no-i18n data-key tabindex="0" :aria-label="t('c_personal.bxc_key_label')">{{ key }}</pre>
            </div>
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
