<script setup>
/*
 * Lane S1: the first start. A full-screen flow outside the app shell: the assistant orb and its
 * caption at the side (above the choice on a narrow screen), one choice per screen, Back / Skip for
 * now / Next, the progress, and two sound buttons in the corner of every screen.
 *
 * The step list and the branch logic: resources/js/firstStart/steps.js (read its contract).
 * The sound and the voice: resources/js/firstStart/sound.js. The server: App\Services\FirstStart.
 * The layout: resources/css/cga/first-start.css (fluid; it follows the real screen and rotates).
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf.js'
import { setLocale, i18n } from '@/i18n/index.js'
import { RTL } from '@/i18n/locales.generated.js'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'
import TapToBegin from './steps/TapToBegin.vue'
import {
    SOUND_STEP, canGoOn, captionKey, nextStep, prevStep, progress, resumeAt, shouldGoOn, stepById,
} from '@/firstStart/steps.js'
import * as sound from '@/firstStart/sound.js'

defineOptions({ layout: null })

const props = defineProps({
    // App\Services\FirstStart\FirstStart::run: { mode, at, answers, finished }
    run: { type: Object, required: true },
    signed_in: { type: Boolean, default: false },
    box_name: { type: String, default: null },
})

const { t } = useI18n()
const MODULES = import.meta.glob('./steps/*.vue', { eager: true })
const componentFor = (name) => MODULES['./steps/' + name + '.vue']?.default || null

// The step list to follow: the server's `flow` (the owner made during the box run goes on with the box list).
const mode = props.run.flow || props.run.mode || 'box'
const signedIn = ref(props.signed_in)
const answers = reactive({ ...(props.run.answers || {}) })
const at = ref(resumeAt(props.run.at, answers, mode))
const dir = ref('next')
const started = ref(false)
const caption = ref('')
const capKey = ref(0)
const orbState = ref('idle')
const error = ref('')
const busy = ref(false)
const lastKeyboard = ref(false)
const stageEl = ref(null)
const leaving = ref(false)

const step = computed(() => stepById(at.value))
const view = computed(() => (step.value ? componentFor(step.value.component) : null))
const prog = computed(() => progress(at.value, answers, mode))
const hasBack = computed(() => prevStep(at.value, answers, mode) !== null)
const isLast = computed(() => nextStep(at.value, answers, mode) === null)

/* A screen with its own buttons (own: true) marks its go-on button with data-fs-next. The nav Next
 * is always on screen and presses that button, so a person never has to scroll to go on. The marked
 * button hides in the stage (first-start.css). The nav Next takes its words and its disabled state. */
const ownNext = ref(null)
let ownWatch = null
function ownNextButton() {
    const list = stageEl.value ? [...stageEl.value.querySelectorAll('[data-fs-next]')] : []
    return list.length ? list[list.length - 1] : null
}
function readOwnNext() {
    const el = step.value?.own ? ownNextButton() : null
    ownNext.value = el
        ? { label: el.textContent.trim(), disabled: el.disabled === true || el.getAttribute('aria-disabled') === 'true' }
        : null
}
function pressOwnNext() {
    const el = ownNextButton()
    if (!el || el.disabled || el.getAttribute('aria-disabled') === 'true') return false
    if (el.type === 'submit' && el.form) el.form.requestSubmit(el)
    else el.click()
    return true
}

const canNext = computed(() => (step.value?.own ? Boolean(ownNext.value && !ownNext.value.disabled) : canGoOn(at.value, answers)))
const nextLabel = computed(() => {
    if (step.value?.own && ownNext.value?.label) return ownNext.value.label
    if (step.value?.next) return t('c_firststart.' + step.value.next)
    return isLast.value ? t('c_firststart.btn_continue') : t('c_firststart.btn_next')
})

/* ---------------------------------------------------------------- sound */
const soundState = computed(() => ({ all: answers.sound?.all !== false, music: answers.sound?.music !== false }))
const voiceOn = computed(() => soundState.value.all && answers.assistant?.mode !== 'quiet')
// Captions can be hidden only while the voice speaks: with no voice they are the only channel.
const captionsOn = computed(() => answers.hearing?.captions !== false || !voiceOn.value)
const speechOpts = computed(() => ({
    lang: i18n.global.locale.value || 'en',
    voice: answers.voice?.voice || null,
    tempo: Number(answers.voice?.tempo) > 0 ? Number(answers.voice.tempo) : 1,
    volume: Number(answers.hearing?.volume) || 100,
}))

sound.watchSpeech((s) => { orbState.value = s })

function say(text) {
    if (!text) return
    caption.value = text
    capKey.value++
    if (started.value && voiceOn.value) sound.speak(text, speechOpts.value)
    else sound.hush()
}

function blip() {
    if (started.value && soundState.value.all) sound.blip()
}

watch(() => [started.value, soundState.value.all, soundState.value.music], ([s, all, music]) => {
    if (s && all && music) sound.ambientStart()
    else sound.ambientStop(all ? 1.5 : 0.3)
    if (!all) sound.hush()
})

/* ---------------------------------------------------------------- server */
async function api(method, url, body) {
    const r = await csrfFetch(url, {
        method,
        headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
        ...(body ? { body: JSON.stringify(body) } : {}),
    }, t)
    const j = await r.json().catch(() => ({}))
    if (!r.ok) throw new Error(j.message || t('c_firststart.err_save'))
    return j
}

async function saveAnswer(id, values) {
    const s = stepById(id)
    error.value = ''
    try {
        if (s?.server || id === SOUND_STEP) {
            const j = await api('PUT', '/api/first-start/steps/' + id, values)
            answers[id] = j.answer
            return j.answer
        }
        await api('PUT', '/api/first-start/answer', { step: id, answer: values })
        answers[id] = values
        return values
    } catch (e) {
        error.value = e.message || t('c_firststart.err_save')
        throw e
    }
}

function keepPosition(id) {
    api('PUT', '/api/first-start/position', { at: id }).catch(() => { /* the next move tries again */ })
}

async function setSound(change) {
    const next = { ...soundState.value, ...change }
    answers.sound = next
    if (!next.all) sound.silence()
    try {
        await saveAnswer(SOUND_STEP, next)
        // "Soft sounds" of the Sounds and words step is the same value.
        if ('all' in change && answers.hearing && answers.hearing.sounds !== next.all) {
            await saveAnswer('hearing', { ...answers.hearing, sounds: next.all })
        }
    } catch { /* the error line shows */ }
}

function hear(voice, tempo) {
    if (!soundState.value.all) return
    sound.hear(voice, {
        tempo: tempo || 1, volume: speechOpts.value.volume, signedIn: signedIn.value,
        lang: speechOpts.value.lang, fallbackText: t('c_firststart.hear_sample'),
    })
}

/* ---------------------------------------------------------------- moving */
function show(id, direction) {
    dir.value = direction
    at.value = id
    keepPosition(id)
}

/* A screen that shows a default (light or dark, colours, text size, words and volume, voice, language)
   registers the values it shows (flow.confirm). Next on that screen with no answer yet keeps those values
   as the answer, so the summary lists a default the person confirmed too. Skip keeps nothing. */
const confirmers = {}
async function keepShownDefault(id) {
    if (answers[id] !== undefined || typeof confirmers[id] !== 'function') return
    const values = confirmers[id]()
    if (!values) return
    try { await saveAnswer(id, values) } catch { /* the error line shows; the move goes on */ }
}

async function goNext(fromStep = false) {
    if (busy.value) return
    // A screen with its own buttons goes on only when it says so (flow.next). The nav Next presses its button.
    if (step.value?.own && fromStep !== true) {
        if (!pressOwnNext()) say(t('c_firststart.need_pick'))
        return
    }
    // A screen with its own buttons that calls flow.next() is done: its own answer or its own Skip
    // decided that. Its marked go-on button may be off at that moment (Skip on "Where is this box?"
    // with no place found), so that button's state never holds the flow here (shouldGoOn).
    if (!shouldGoOn(step.value, fromStep === true, canNext.value)) {
        say(t('c_firststart.need_pick'))
        return
    }
    blip()
    await keepShownDefault(at.value)
    const id = nextStep(at.value, answers, mode)
    if (id) show(id, 'next')
    else await finish()
}

function goBack() {
    const id = prevStep(at.value, answers, mode)
    if (id) show(id, 'back')
}

function skip() {
    if (!step.value?.optional) return
    const id = nextStep(at.value, answers, mode)
    if (id) show(id, 'next')
    else finish()
}

async function finish() {
    busy.value = true
    try {
        const j = await api('POST', '/api/first-start/finish')
        sound.silence()
        // A short fade into the home the server names (no fade when the person asked for less motion).
        leaving.value = true
        const calm = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
        setTimeout(() => window.location.assign(j.next || '/'), calm ? 0 : 450)
    } catch (e) {
        error.value = e.message
        busy.value = false
    }
}

function begin() {
    if (started.value) return
    sound.unlockAudio()
    started.value = true
    if (soundState.value.all) sound.chime()
    // The greeting starts after the chime has rung out.
    setTimeout(() => say(currentCaption()), soundState.value.all ? 1300 : 0)
    nextTick(focusEntry)
}

/* The step component's view of the flow. See the contract in firstStart/steps.js. */
const flow = computed(() => {
    const id = at.value
    return {
        get answers() { return answers },
        get mine() { return answers[id] },
        get sound() { return soundState.value },
        mode,
        get signedIn() { return signedIn.value },
        boxName: props.box_name,
        answer: (values) => saveAnswer(id, values),
        confirm: (fn) => { confirmers[id] = fn },
        data: () => api('GET', '/api/first-start/steps/' + id),
        say,
        blip,
        next: () => goNext(true),
        back: goBack,
        signIn: () => { signedIn.value = true },
        begin,
        setSound,
        hear,
    }
})

function currentCaption() {
    const key = captionKey(at.value, answers, mode)
    return key ? t('c_firststart.' + key) : ''
}

const shown = (el) => el && el.getClientRects().length > 0

/* Scroll the stage, and only the stage, so the element is in view. The frame never scrolls. */
function reveal(el) {
    const stage = stageEl.value
    if (!stage || !el || !stage.contains(el)) return
    const s = stage.getBoundingClientRect()
    const r = el.getBoundingClientRect()
    if (r.top < s.top) stage.scrollTop -= s.top - r.top + 16
    else if (r.bottom > s.bottom) stage.scrollTop += Math.min(r.bottom - s.bottom + 16, r.top - s.top - 16)
}

function focusEntry() {
    const stage = stageEl.value
    if (!stage || !started.value) return
    const tv = document.documentElement.dataset.screen === 'tv'
    if (tv || lastKeyboard.value) {
        let el = stage.querySelector('[aria-checked="true"]')
        if (!shown(el)) el = [...stage.querySelectorAll('input, .fs-opt, .fs-switch, .fs-btn, .btn')].find(shown) || null
        if (!el || step.value?.hero) el = document.getElementById('fs-next')
        el?.focus({ preventScroll: true })
        reveal(el)
    } else {
        document.getElementById('fs-h')?.focus({ preventScroll: true })
    }
}

watch(at, async () => {
    error.value = ''
    await nextTick()
    readOwnNext()
    if (stageEl.value) stageEl.value.scrollTop = 0
    if (started.value) say(currentCaption())
    focusEntry()
})

// The language step changes the language of every screen and of the voice at once.
watch(() => answers.language?.locale, async (code) => {
    if (!code || code === i18n.global.locale.value) return
    await setLocale(code)
    document.documentElement.lang = code
    document.documentElement.dir = RTL.includes(code) ? 'rtl' : 'ltr'
    if (started.value) say(currentCaption())
})

/* ---------------------------------------------------------------- keys */
function onKey(e) {
    lastKeyboard.value = true
    const tag = e.target?.tagName
    const typing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT'
    if (!started.value) {
        if ((e.key === 'Enter' || e.key === ' ') && !e.target?.closest?.('.fs-sound')) { e.preventDefault(); begin() }
        return
    }
    if (e.defaultPrevented) return
    // Back keys move one screen back and never leave the flow (the TV engine would go back in history).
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
const onPointer = () => { lastKeyboard.value = false }
// The page never scrolls; a scroll that a browser makes anyway (focus, find in page) is undone.
const keepPageStill = () => { if (window.scrollX || window.scrollY) window.scrollTo(0, 0) }
// The stage scrolls up and down only.
const keepStageStraight = () => { if (stageEl.value?.scrollLeft) stageEl.value.scrollLeft = 0 }

onMounted(() => {
    document.documentElement.classList.add('fs-on')
    try { sessionStorage.removeItem('fs-return') } catch { /* no storage: nothing to clear */ }
    window.addEventListener('keydown', onKey, true) // before the TV engine
    window.addEventListener('pointerdown', onPointer, true)
    window.addEventListener('scroll', keepPageStill, { passive: true })
    if (stageEl.value && typeof MutationObserver !== 'undefined') {
        ownWatch = new MutationObserver(readOwnNext)
        ownWatch.observe(stageEl.value, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['disabled', 'aria-disabled', 'data-fs-next'] })
    }
    readOwnNext()
    caption.value = currentCaption()
    if (!at.value) finish() // nothing is built for this run: go on
})
onBeforeUnmount(() => {
    document.documentElement.classList.remove('fs-on')
    window.removeEventListener('keydown', onKey, true)
    window.removeEventListener('pointerdown', onPointer, true)
    window.removeEventListener('scroll', keepPageStill)
    ownWatch?.disconnect()
    sound.silence()
})
</script>

<template>
    <div class="fs" :class="{ 'fs-hero': step?.hero, 'fs-leaving': leaving }">
        <div class="fs-aura" aria-hidden="true" />

        <header class="fs-top">
            <div class="fs-brand">
                <StatecraftLogo />
                <span>{{ t('c_firststart.brand') }}</span>
            </div>
            <div class="fs-prog">
                <div class="fs-prog-bar" role="progressbar" :aria-label="t('c_firststart.progress')" aria-valuemin="0" aria-valuemax="100"
                     :aria-valuenow="prog.pct" :aria-valuetext="t('c_firststart.progress_text', { chapter: t('c_firststart.ch_' + prog.chapter), n: prog.index + 1, of: prog.count })">
                    <span :style="{ width: prog.pct + '%' }" />
                </div>
                <span class="fs-prog-ch">{{ t('c_firststart.ch_' + prog.chapter) }}</span>
            </div>
        </header>

        <!-- The two sound buttons: on every screen, Tap to begin included. -->
        <div class="fs-sound">
            <button type="button" class="fs-icon" :aria-pressed="soundState.music ? 'true' : 'false'"
                    :aria-label="t('c_firststart.music_button')" :title="soundState.music ? t('c_firststart.music_on') : t('c_firststart.music_off')"
                    @click="setSound({ music: !soundState.music })">
                <FsIcon :name="soundState.music ? 'music' : 'music-off'" />
            </button>
            <button type="button" class="fs-icon" :aria-pressed="soundState.all ? 'true' : 'false'"
                    :aria-label="t('c_firststart.sound_button')" :title="soundState.all ? t('c_firststart.sound_on') : t('c_firststart.sound_off')"
                    @click="setSound({ all: !soundState.all })">
                <FsIcon :name="soundState.all ? 'speaker' : 'mute'" />
            </button>
        </div>

        <aside class="fs-asst" :aria-label="t('c_firststart.assistant')">
            <div class="fs-orb" :data-state="orbState" aria-hidden="true">
                <svg viewBox="0 0 120 120">
                    <defs>
                        <radialGradient id="fs-og" cx="38%" cy="32%" r="75%">
                            <stop offset="0" style="stop-color: var(--gov-gold)" />
                            <stop offset=".45" style="stop-color: var(--gov-primary)" />
                            <stop offset="1" style="stop-color: color-mix(in oklch, var(--gov-primary) 45%, black)" />
                        </radialGradient>
                    </defs>
                    <circle class="halo" cx="60" cy="60" r="52" />
                    <circle class="ring r1" cx="60" cy="60" r="38" />
                    <circle class="ring r2" cx="60" cy="60" r="38" />
                    <circle class="ring r3" cx="60" cy="60" r="38" />
                    <circle class="core" cx="60" cy="60" r="36" fill="url(#fs-og)" />
                    <ellipse cx="48" cy="44" rx="11" ry="6" fill="#fff" opacity=".22" transform="rotate(-30 48 44)" />
                </svg>
            </div>
            <p class="fs-cap-who">{{ t('c_firststart.assistant') }}</p>
            <p class="fs-cap" :class="{ off: !captionsOn }" aria-live="polite">
                <span :key="capKey" class="fs-cap-txt fresh">{{ caption }}</span>
            </p>
        </aside>

        <div class="fs-stage-wrap">
            <main ref="stageEl" class="fs-stage" @scroll.passive="keepStageStraight">
                <section v-if="view" :key="at" class="fs-screen" :class="started ? (dir === 'back' ? 'in-back' : 'in-next') : ''" aria-labelledby="fs-h">
                    <component :is="view" :flow="flow" />
                    <p v-if="error" class="fs-error" role="alert">{{ error }}</p>
                </section>
            </main>
        </div>

        <footer class="fs-nav">
            <button v-if="hasBack" type="button" class="fs-btn fs-btn--ghost" @click="goBack">
                <FsIcon name="back" /><span>{{ t('c_firststart.btn_back') }}</span>
            </button>
            <span class="fs-hint-tv" aria-hidden="true">{{ t('c_firststart.tv_hint') }}</span>
            <span class="fs-spacer" />
            <button v-if="step?.optional" type="button" class="fs-btn fs-btn--text" @click="skip">{{ t('c_firststart.btn_skip') }}</button>
            <!-- Next is always here, on every screen; on a screen with its own buttons it presses the marked one. -->
            <button id="fs-next" type="button" class="fs-btn fs-btn--primary" :aria-disabled="!canNext || busy ? 'true' : 'false'" @click="goNext()">
                <span>{{ nextLabel }}</span><FsIcon name="next" />
            </button>
        </footer>

        <TapToBegin v-if="!started" :flow="flow" />
    </div>
</template>
