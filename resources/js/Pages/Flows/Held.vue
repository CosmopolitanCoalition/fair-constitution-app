<script setup>
/*
 * Lane GF7: a flow the box runs before any account belongs to the one device that started it
 * (App\Services\Flows\BoxClaim). This page is what any other device sees in the meantime. It shows
 * nothing of the run. It asks again by itself, so it opens the flow when the other screen is done
 * or has been away long enough.
 *
 * The hand-over to a phone (flows/handover.js). The screen that showed the QR code says that the setup goes
 * on, on the phone, and has one button to go on here instead (`go_on_here`). A phone that opens the code
 * lands here too, because the box's screen has the run: it takes the run and opens it.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf.js'
import { codeOf } from '@/flows/handover.js'
import { createRunClient } from '@/flows/runClient.js'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'

defineOptions({ layout: null })
const props = defineProps({
    minutes: { type: Number, default: 10 },
    flow: { type: String, default: 'first-start' },
    go_on_here: { type: Boolean, default: false },
    // The owner is made on the phone. This screen connects by itself when the setup ends (FirstStart\SetupScreen).
    connects: { type: Boolean, default: false },
})
const phone = props.go_on_here || props.connects

const { t } = useI18n()
let timer = null
const again = () => window.location.reload()
const error = ref('')
const taking = ref(false)
let asking = false
const api = createRunClient({ flow: props.flow, fetcher: (url, opts) => csrfFetch(url, opts, t), errorText: t('c_flow.err_save') })

/* 423: the other device still has the run. 403: the box has its first account now, so this screen signs in,
 * as the flow page does (Run.vue). Any other failure is a pause of the box: it asks again. */
async function look() {
    if (asking || taking.value || document.visibilityState === 'hidden') return
    asking = true
    if (props.connects) {
        try {
            const r = await fetch('/pair/screen', { headers: { Accept: 'application/json' }, cache: 'no-store' })
            if (r.ok && (await r.json()).waiting === false) window.location.assign('/pair')
        } catch { /* a pause of the box: it asks again */ } finally { asking = false }
        return
    }
    try {
        await api.state()
        again()
    } catch (e) {
        if (e.status === 403) props.flow === 'first-start' ? window.location.assign('/pair') : again()
    } finally {
        asking = false
    }
}
async function move(call) {
    if (taking.value) return
    taking.value = true
    error.value = ''
    try {
        await call()
        again()
    } catch (e) {
        taking.value = false
        error.value = e.message
    }
}
const goOnHere = () => move(() => api.goOnHere())
function takeWithCode() {
    const code = codeOf(window.location?.hash)
    if (!code) return
    // The code works once: it leaves the address, so a reload does not send it again.
    window.history?.replaceState?.(window.history.state, '', window.location.pathname)
    move(() => api.takeOver(code))
}

onMounted(() => {
    document.documentElement.classList.add('fs-on')
    timer = setInterval(look, 5000)
    // A code scanned while this page is open changes only the end of the address.
    window.addEventListener?.('hashchange', takeWithCode)
    takeWithCode()
})
onBeforeUnmount(() => {
    document.documentElement.classList.remove('fs-on')
    clearInterval(timer)
    window.removeEventListener?.('hashchange', takeWithCode)
})
</script>

<template>
    <Head :title="t(phone ? 'c_flow.held_phone_title' : 'c_flow.held_title')" />
    <div class="fs fs-hero">
        <div class="fs-aura" aria-hidden="true" />
        <header class="fs-top">
            <div class="fs-brand"><StatecraftLogo /></div>
        </header>
        <div class="fs-stage-wrap">
            <!-- Lane F29-W5: the text may scroll on a small screen; the arrows of a remote and the keys stop on it. -->
            <main class="fs-stage" tabindex="0" aria-labelledby="fs-h">
                <section class="fs-screen" aria-labelledby="fs-h">
                    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ t(phone ? 'c_flow.held_phone_title' : 'c_flow.held_title') }}</h1>
                    <p v-if="taking" class="fs-lede" role="status">{{ t('c_flow.held_taking') }}</p>
                    <p v-else-if="phone" class="fs-lede">{{ t('c_flow.held_phone_lede') }}</p>
                    <template v-else>
                        <p class="fs-lede">{{ t('c_flow.held_lede') }}</p>
                        <p class="fs-lede">{{ t('c_flow.held_wait', { n: minutes }) }}</p>
                    </template>
                    <p v-if="error" class="fs-error" role="alert">{{ error }}</p>
                </section>
            </main>
        </div>
        <footer class="fs-nav">
            <button v-if="go_on_here" type="button" class="fs-btn fs-btn--primary" :aria-disabled="taking ? 'true' : 'false'" @click="goOnHere">{{ t('c_flow.held_here') }}</button>
            <a v-else-if="connects" class="fs-btn fs-btn--ghost" href="/pair?code=1">{{ t('c_personal.dvs_pair_title') }}</a>
            <button v-else type="button" class="fs-btn fs-btn--primary" @click="again">{{ t('c_flow.held_again') }}</button>
        </footer>
    </div>
</template>
