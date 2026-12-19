<script setup>
/*
 * Lane GF1: the one page of every guided flow (/flows/<id>). The first-start frame made generic:
 * the assistant orb and its caption at the side (above the screen on a narrow screen), one choice or
 * one act per screen, Back / Skip for now / Next in the same place, the progress, and the sound
 * button. The layout is first-start.css, fluid on phone, touch, monitor and TV; arrows and OK work
 * on a TV (lib/tvFocus.js), Escape and Backspace go back.
 *
 * The definition: resources/flows/<id>.json (author contract: resources/js/flows/definition.js).
 * The navigation: resources/js/flows/navigator.js. The server: App\Http\Controllers\Flows\FlowController.
 * The first start keeps its own page (Pages/FirstStart/Flow.vue) and reads its list from
 * resources/flows/first-start.json through resources/js/firstStart/steps.js.
 *
 * A screen gets one prop, `flow`: step, mine, answers, mode, t(key, args), chapterText, busy,
 * answer(values), setDraft(values), next(), back(), act(sealed?), actRecord, acts, lastAct, read(),
 * words, readFailed, cite(id), say(text), blip().
 *
 * Lane GF2: a practice run (?mode=practice) shows the practice banner on every screen; its acts
 * and reads are rehearsed on the server and nothing is saved. A finished practice run shows its
 * completion. The citations of the steps come resolved from the server (`citations`).
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf.js'
import { i18n } from '@/i18n/index.js'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'
import * as sound from '@/firstStart/sound.js'
import { createNavigator } from '@/flows/navigator.js'
import { createRunClient } from '@/flows/runClient.js'
import { createFollower } from '@/flows/follow.js'
import { flowView, screenName } from '@/flows/flowView.js'

defineOptions({ layout: null })

const props = defineProps({
    definition: { type: Object, required: true },
    run: { type: Object, required: true },
    signed_in: { type: Boolean, default: false },
    practice_built: { type: Boolean, default: false },
    citations: { type: Object, default: () => ({}) },
    completion: { type: Object, default: null },
})

const { t: tt, te } = useI18n()
const cat = props.definition.catalogue
/* A flow with its own catalogue keeps its own words there. The words of the flow page itself
 * (buttons, the practice banner, the act answers) stay in c_flow: a key the flow's catalogue does
 * not hold reads from c_flow. */
const own = (key) => cat === 'c_flow' || te(cat + '.' + key) || te(cat + '.' + key, 'en')
const t = (key, args) => (key ? tt((own(key) ? cat : 'c_flow') + '.' + key, args || {}) : '')

const SCREENS = import.meta.glob('./screens/*.vue', { eager: true })
const componentFor = (s) => {
    const name = screenName(s)
    return name ? SCREENS['./screens/' + name + '.vue']?.default || null : null
}

const api = createRunClient({
    flow: props.definition.id, mode: props.run.mode, subject: props.run.subject,
    fetcher: (url, opts) => csrfFetch(url, opts, tt), errorText: t('err_save'),
})
const state = reactive({})
const nav = createNavigator({ definition: props.definition, run: props.run, api, state })

const dir = ref('next')
const caption = ref('')
const capKey = ref(0)
const orbState = ref('idle')
const lastKeyboard = ref(false)
const stageEl = ref(null)
const leaving = ref(false)
const soundOn = ref(readSound())
// A browser plays sound only after a touch, a click or a key: the voice starts at the first one.
const heard = ref(false)

const step = computed(() => props.definition.steps.find((s) => s.id === state.at) || null)
const view = computed(() => componentFor(step.value))
const prog = computed(() => nav.progress())
const chapterText = computed(() => (prog.value.chapter ? t('ch_' + prog.value.chapter) : ''))
const hasBack = computed(() => nav.hasBack())
const canNext = computed(() => nav.canNext())
const isLast = computed(() => nav.isLast())
const practice = computed(() => state.run.mode === 'practice')
const completionShown = ref(false)
const cite = (id) => props.citations?.[id] || null
const errorText = computed(() => (state.error === 'need_pick' ? t('need_pick') : state.error))
// A move, an act or the read of the step under way: Back and Next wait (a practice act takes seconds).
const waiting = computed(() => nav.waiting())

function readSound() {
    try { return localStorage.getItem('cga-flow-sound') !== 'off' } catch { return true }
}
function setSound(on) {
    soundOn.value = on
    try { localStorage.setItem('cga-flow-sound', on ? 'on' : 'off') } catch { /* no storage: this page only */ }
    if (!on) sound.silence()
}

sound.watchSpeech((s) => { orbState.value = s })

/* The caption shows first; sound follows when it may. Nothing on the page waits on sound. */
function say(text) {
    if (!text) return
    caption.value = text
    capKey.value++
    try {
        if (soundOn.value && heard.value) Promise.resolve(sound.speak(text, { lang: i18n.global.locale.value || 'en', url: api.speakUrl })).catch(() => {})
        else sound.hush()
    } catch { /* no sound on this device: the caption stands */ }
}
function blip() {
    if (soundOn.value && heard.value) sound.blip()
}
function wake() {
    if (heard.value) return
    sound.unlockAudio()
    heard.value = true
}
const currentCaption = () => t(step.value?.say)

async function goNext() {
    // A press while the step loads or moves does nothing: never "Choose or fill in first".
    if (nav.waiting()) return
    if (!canNext.value) {
        say(t('need_pick'))
        state.error = 'need_pick'
        return
    }
    dir.value = 'next'
    blip()
    const r = await nav.next()
    if (r === 'finished') await finish()
}
async function goBack() {
    if (state.busy) return
    dir.value = 'back'
    await nav.back()
}
async function skip() {
    dir.value = 'next'
    const r = await nav.skip()
    if (r === 'finished') await finish()
}
async function finish() {
    const r = await nav.finish()
    if (!r) return
    if (practice.value && state.completion) {
        // A practice run stays on screen to show its completion; the person leaves with Finish again.
        say(state.completion.passed ? t('practice_completed_pass') : t('practice_completed'))
        if (!completionShown.value) { completionShown.value = true; return }
    }
    sound.silence()
    leaving.value = true
    const calm = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    setTimeout(() => window.location.assign(state.nextUrl || '/'), calm ? 0 : 450)
}
async function again() {
    await nav.restart()
}

/* The screen's view of the flow (flows/flowView.js). One object per step: its getters read the
 * state when the screen draws. */
const flow = computed(() => flowView({
    step: step.value, nav, state, t, cite, chapterText: chapterText.value,
    next: goNext, back: goBack, say, blip,
}))

const shown = (el) => el && el.getClientRects().length > 0
function focusEntry() {
    const stage = stageEl.value
    if (!stage) return
    const tv = document.documentElement.dataset.screen === 'tv'
    if (tv || lastKeyboard.value) {
        let el = stage.querySelector('[aria-checked="true"]')
        if (!shown(el)) el = [...stage.querySelectorAll('input, textarea, .fs-opt, .fs-btn')].find(shown) || null
        ;(el || document.getElementById('fs-next'))?.focus({ preventScroll: true })
    } else {
        document.getElementById('fs-h')?.focus({ preventScroll: true })
    }
}

/*
 * Lane F29-W1: one run, one position. The run may be moved by voice or on another screen; the page
 * follows it (flows/follow.js). A step that came from elsewhere shows its caption and is not said
 * aloud here: the room said it already.
 */
let movedElsewhere = false
const follower = createFollower({
    nav, api, visible: () => document.visibilityState !== 'hidden' && !leaving.value,
    onMoved: ({ from, to, finished }) => {
        if (from !== to) { movedElsewhere = true; dir.value = 'next' }
        if (finished) finish()
    },
})

watch(() => state.at, async () => {
    const quiet = movedElsewhere
    movedElsewhere = false
    await nextTick()
    if (stageEl.value) stageEl.value.scrollTop = 0
    if (quiet) { sound.hush(); caption.value = currentCaption(); capKey.value++ } else say(currentCaption())
    focusEntry()
})

function onKey(e) {
    lastKeyboard.value = true
    wake()
    if (e.defaultPrevented) return
    const tag = e.target?.tagName
    const typing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT'
    if (e.key === 'Escape' || e.key === 'BrowserBack' || e.key === 'GoBack' || (e.key === 'Backspace' && !typing)) {
        e.preventDefault()
        if (hasBack.value) goBack()
        return
    }
    if (e.key === 'Enter' && (e.target === document.body || e.target?.id === 'fs-h')) {
        e.preventDefault()
        goNext()
    }
}
const onPointer = () => { lastKeyboard.value = false; wake() }

onMounted(() => {
    document.documentElement.classList.add('fs-on')
    window.addEventListener('keydown', onKey, true)
    window.addEventListener('pointerdown', onPointer, true)
    caption.value = currentCaption()
    nextTick(focusEntry)
    follower.start()
})
onBeforeUnmount(() => {
    follower.stop()
    document.documentElement.classList.remove('fs-on')
    window.removeEventListener('keydown', onKey, true)
    window.removeEventListener('pointerdown', onPointer, true)
    sound.silence()
})
</script>

<template>
    <div class="fs fs-flow" :class="{ 'fs-leaving': leaving, 'fs-flow--practice': practice }">
        <div class="fs-aura" aria-hidden="true" />

        <header class="fs-top">
            <div class="fs-brand">
                <StatecraftLogo />
                <span>{{ t(definition.title) }}</span>
            </div>
            <div class="fs-prog">
                <div class="fs-prog-bar" role="progressbar" :aria-label="t('progress')" aria-valuemin="0" aria-valuemax="100"
                     :aria-valuenow="prog.pct" :aria-valuetext="t('progress_text', { chapter: chapterText, n: prog.index + 1, of: prog.count })">
                    <span :style="{ width: prog.pct + '%' }" />
                </div>
                <span class="fs-prog-ch">{{ chapterText }}</span>
            </div>
        </header>

        <div class="fs-sound">
            <button type="button" class="fs-icon" :aria-pressed="soundOn ? 'true' : 'false'" :aria-label="t('sound_button')"
                    :title="soundOn ? t('sound_on') : t('sound_off')" @click="setSound(!soundOn)">
                <FsIcon :name="soundOn ? 'speaker' : 'mute'" />
            </button>
        </div>

        <aside class="fs-asst" :aria-label="t('assistant')">
            <div class="fs-orb" :data-state="orbState" aria-hidden="true">
                <svg viewBox="0 0 120 120">
                    <defs>
                        <radialGradient id="fl-og" cx="38%" cy="32%" r="75%">
                            <stop offset="0" style="stop-color: var(--gov-gold)" />
                            <stop offset=".45" style="stop-color: var(--gov-primary)" />
                            <stop offset="1" style="stop-color: color-mix(in oklch, var(--gov-primary) 45%, black)" />
                        </radialGradient>
                    </defs>
                    <circle class="halo" cx="60" cy="60" r="52" />
                    <circle class="ring r1" cx="60" cy="60" r="38" />
                    <circle class="ring r2" cx="60" cy="60" r="38" />
                    <circle class="ring r3" cx="60" cy="60" r="38" />
                    <circle class="core" cx="60" cy="60" r="36" fill="url(#fl-og)" />
                </svg>
            </div>
            <p class="fs-cap-who">{{ t('assistant') }}</p>
            <p class="fs-cap" aria-live="polite">
                <span :key="capKey" class="fs-cap-txt fresh">{{ caption }}</span>
            </p>
            <button type="button" class="fs-btn fs-btn--text" @click="say(caption)">{{ t('btn_repeat') }}</button>
        </aside>

        <div class="fs-stage-wrap">
            <main ref="stageEl" class="fs-stage">
                <!-- Polish lane three: one practice banner, at the top of the step area, in the width of the step. -->
                <p v-if="practice" class="fs-screen fs-practice" role="status">{{ t('practice_banner') }}</p>
                <p v-if="practice && completionShown && state.completion" class="fs-screen fs-h2" role="status">
                    {{ state.completion.passed ? t('practice_completed_pass') : t('practice_completed') }}
                    <template v-if="state.completion.of">{{ ' ' + t('check_score', { right: state.completion.right, of: state.completion.of }) }}</template>
                </p>
                <section v-if="view" :key="state.at" class="fs-screen" :class="dir === 'back' ? 'in-back' : 'in-next'" aria-labelledby="fs-h">
                    <component :is="view" :flow="flow" />
                    <p v-if="errorText" class="fs-error" role="alert">{{ errorText }}</p>
                </section>
            </main>
        </div>

        <footer class="fs-nav">
            <button v-if="hasBack" type="button" class="fs-btn fs-btn--ghost" :aria-disabled="state.busy ? 'true' : 'false'" @click="goBack">
                <FsIcon name="back" /><span>{{ t('btn_back') }}</span>
            </button>
            <span class="fs-hint-tv" aria-hidden="true">{{ t('tv_hint') }}</span>
            <span class="fs-spacer" />
            <button v-if="state.finished" type="button" class="fs-btn fs-btn--text" @click="again">{{ t('btn_again') }}</button>
            <button v-if="step?.optional" type="button" class="fs-btn fs-btn--text" @click="skip">{{ t('btn_skip') }}</button>
            <button id="fs-next" type="button" class="fs-btn fs-btn--primary" :aria-disabled="!canNext || waiting ? 'true' : 'false'"
                    :aria-busy="waiting ? 'true' : 'false'" @click="goNext">
                <span>{{ isLast ? t('btn_finish') : t('btn_next') }}</span><FsIcon name="next" />
            </button>
        </footer>
    </div>
</template>

<style scoped>
/* Polish lane three. The practice banner: one, at the top of the step area, readable across a room.
   Its colour (--fs-practice) is used for nothing else on this page. */
.fs-flow { --fs-practice: var(--cc-blue-500); }
.fs-practice {
    display: flex; align-items: center; gap: .6rem; margin-block: 0 1.25rem; padding: .6rem 1rem;
    border: 3px solid var(--fs-practice); border-radius: .75rem;
    background: color-mix(in oklch, var(--fs-practice) 16%, var(--gov-bg)); color: var(--gov-fg);
    font-size: 1.25rem; font-weight: 700; line-height: 1.3;
}
:root[data-screen='tv'] .fs-practice { font-size: 1.75rem; padding: .8rem 1.25rem; }
/* The step area: the banner and the step stand together, centred in the height. */
.fs-flow .fs-stage > .fs-screen { flex: none; }

/* The title ring: first-start.css (.fs-h, #fs-h) removes it on every screen class. */

/* Lane GF8: the assistant column holds a long line. The line wraps inside the column width (a long
   word breaks too), no part of the column shrinks under its text, and the column scrolls when the
   text is taller than the column. So "Say it again" always sits below the text, never over it. */
.fs-flow .fs-asst { justify-content: safe center; overflow-y: auto; overflow-x: hidden; overscroll-behavior: contain; }
.fs-flow .fs-asst > * { flex-shrink: 0; }
.fs-flow .fs-cap { max-width: min(100%, 22ch); overflow-wrap: anywhere; }
:root[data-screen='tv'] .fs-flow .fs-cap { max-width: min(100%, 18ch); }
@media (max-aspect-ratio: 1/1) and (max-width: 63.99rem), (max-width: 29.99rem) {
    /* Here the column is a row above the step: the line takes the room beside the orb. */
    .fs-flow .fs-cap { max-width: 100%; flex: 1 1 auto; min-width: 0; }
}

/* A wide monitor: the step, the header and the assistant column grow with the screen. */
@media (min-width: 90rem) {
    :root[data-screen='monitor'] .fs-flow .fs-screen, :root:not([data-screen]) .fs-flow .fs-screen { max-width: 52rem; zoom: 1.15; }
    :root[data-screen='monitor'] .fs-flow :is(.fs-top, .fs-asst, .fs-nav), :root:not([data-screen]) .fs-flow :is(.fs-top, .fs-asst, .fs-nav) { zoom: 1.15; }
}
@media (min-width: 110rem) {
    :root[data-screen='monitor'] .fs-flow .fs-screen, :root:not([data-screen]) .fs-flow .fs-screen { max-width: 56rem; zoom: 1.3; }
    :root[data-screen='monitor'] .fs-flow :is(.fs-top, .fs-asst, .fs-nav), :root:not([data-screen]) .fs-flow :is(.fs-top, .fs-asst, .fs-nav) { zoom: 1.3; }
}
</style>
