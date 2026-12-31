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
 *
 * A screen gets one prop, `flow`: step, mine, answers, mode, t(key, args), chapterText, busy,
 * answer(values), setDraft(values), next(), back(), act(sealed?), actRecord, acts, lastAct, read(),
 * words, readFailed, cite(id), say(text), blip(). Lane GF7 adds: variant, signedIn, keep(values),
 * data(), confirm(fn), signIn(), begin(), sound, setSound(change), hear(voice, tempo), boxName
 * (flows/flowView.js has the contract).
 *
 * Lane GF7: the first start runs on this page (resources/flows/first-start.json, /first-start).
 * What it needed is here for every flow:
 *   presentation "welcome"   the first-start look: the hero step, two sound buttons (music, all
 *                            sound) kept in the run under the extra answer "sound", the voice the
 *                            person chose, captions that can be hidden while the voice speaks, the
 *                            language of the page following the language step.
 *   an `overlay` step        its screen lies over the page until the person begins (flow.begin()).
 *                            Sound starts there: a browser plays sound only after a touch or a key.
 *   `ownButtons` on a step   the screen has its own go-on button (data-fs-next). It hides in the
 *                            stage, and the Next of the page takes its words and presses it.
 *   `next` on a step         the words of Next on that step.
 *   flow.inside(fn)          a screen with questions of its own inside registers fn. Back asks it first; true: it went
 *                            one question back, so the page stays. So a screen has one Back.
 *   flow.confirm(fn)         a screen that shows a default registers fn () => values. Next with no
 *                            answer yet keeps those values. Skip keeps nothing.
 *   screens "first-start"    the screens of resources/js/Pages/FirstStart/steps.
 *
 * Lane GF2: a practice run (?mode=practice) shows the practice banner on every screen; its acts
 * and reads are rehearsed on the server and nothing is saved. A finished practice run shows its
 * completion. The citations of the steps come resolved from the server (`citations`).
 *
 * Lane F29-W5: every screen class and every input (tests/js/flowDevices.test.mjs).
 *   focus     after a step change: the chosen option, else the first option or field, else Next; never
 *             a button of the screen, and on an act step or a step with its own go-on button the title,
 *             where OK does nothing (flows/frameInput.js has the rule). A pointer gives the title.
 *   Back      every Back key of a keyboard and a remote goes one step back; on the first step it does
 *             nothing, so a remote never leaves the flow by Back.
 *   reader    one live region says the step title (when the focus is not on it) and the assistant
 *             line once per step; the practice banner is said once per run.
 *   keyboard  an on-screen keyboard makes the frame as short as the part of the screen left above it,
 *             so the bar with Back and Next stays in reach.
 *   car       a step that needs a screen says that it waits until you are parked, and shows only on
 *             "I am parked"; typing is replaced by "Say it", the voice button of this frame (the same
 *             voice entry as the car bar, Layouts/carVoice.js); no video (first-start.css).
 *   scroll    a step whose text is longer than the screen and that holds no control is a stop for the focus
 *             itself (row W-1110): the keyboard and the arrows of a remote scroll it. Without that a person
 *             with no pointer could not read its end.
 *   name      the step is named by its own title (`titleId`), also when a screen draws its own heading.
 *   overlay   while the opening tap lies over the page, the rest of the page is inert.
 *
 * Lane T1: the grand tour plays a flow on this page (the prop `tour`, FlowTourController::play). The run is
 * a practice run of the tour. A player (flows/tourPlayer.js) waits for the voice on each step, gives the
 * sample answer of the script, does the act, and goes on; at the end the next flow of the tour opens.
 *   controls  Play and Pause in the bar of the page; Back is one step back, Next is one step on; the tour
 *             bar (Components/Flows/FlowTourBar.vue) has skip this guide, go to a guide, "watch" and the
 *             microphone. The media keys of a remote and the spoken words next, back, pause, skip do the same.
 *   sound     the tour starts by itself only after the viewer has touched the page (the Start of the door,
 *             or Play here): a browser plays no sound before that.
 *   a tour run records no completion, and its sample world rolls back as in every practice run.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { needsScrollStop, onSize } from '@/lib/scrollStop.js'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf.js'
import { i18n } from '@/i18n/index.js'
// The welcome look switches the language of the page (the language step); a plain flow never does.
import * as appI18n from '@/i18n/index.js'
import * as localeList from '@/i18n/locales.generated.js'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'
import * as sound from '@/firstStart/sound.js'
import { createNavigator } from '@/flows/navigator.js'
import { nextStep } from '@/flows/engine.js'
import { createRunClient } from '@/flows/runClient.js'
import { codeOf } from '@/flows/handover.js'
import { createFollower } from '@/flows/follow.js'
import { flowView, screenName } from '@/flows/flowView.js'
import { entryTarget, guardsGo, isBackKey } from '@/flows/frameInput.js'
import { useDeviceMode } from '@/lib/deviceMode.js'
import { forgetPassword } from '@/composables/useBoxControl.js'
import { ownAccount } from '@/Components/FirstStart/firstStartApi.js'
import FlowTourBar from '@/Components/Flows/FlowTourBar.vue'
import { createTourPlayer, readingMs, resolveRead, summaryText, tourKey, TOUR_CONTROLS } from '@/flows/tourPlayer.js'
import { createTourListener } from '@/flows/tourListen.js'

defineOptions({ layout: null })

const props = defineProps({
    definition: { type: Object, required: true },
    run: { type: Object, required: true },
    signed_in: { type: Boolean, default: false },
    practice_built: { type: Boolean, default: false },
    citations: { type: Object, default: () => ({}) },
    /* Lane D1: the source notes of the steps, step id => { article, section, name, line, text }. Empty when the box setting is off.
       Work row W-0965: text is the words of the section, a list of { heading, words }. */
    sources: { type: Object, default: () => ({}) },
    completion: { type: Object, default: null },
    // Lane GF7: the name of the box, from the host of the flow (the first start shows it).
    box_name: { type: String, default: null },
    // The language chosen in the installer of the box, { code, name }, while the first start has not kept one.
    box_language: { type: Object, default: null },
    // Lane T1: the grand tour plays this flow: { flow, script, index, of, prev, next, chapter, chapters }. Null: no tour.
    tour: { type: Object, default: null },
})

const { t: tt, te } = useI18n()
const cat = props.definition.catalogue
/* A flow with its own catalogue keeps its own words there. The words of the flow page itself
 * (buttons, the practice banner, the act answers) stay in c_flow: a key the flow's catalogue does
 * not hold reads from c_flow. */
const own = (key) => cat === 'c_flow' || te(cat + '.' + key) || te(cat + '.' + key, 'en')
const t = (key, args) => (key ? tt((own(key) ? cat : 'c_flow') + '.' + key, args || {}) : '')

// The screens of the flow: its `screens` folder (definition.js SCREEN_DIRS).
const SCREENS = {
    flows: { dir: './screens/', files: import.meta.glob('./screens/*.vue', { eager: true }) },
    'first-start': { dir: '../FirstStart/steps/', files: import.meta.glob('../FirstStart/steps/*.vue', { eager: true }) },
}
const screens = SCREENS[props.definition.screens] || SCREENS.flows
const componentFor = (s) => {
    const name = screenName(s)
    return name ? screens.files[screens.dir + name + '.vue']?.default || null : null
}
// Lane GF7: the look of the page, and the screen that lies over it until the person begins.
const welcome = props.definition.presentation === 'welcome'
/* The title of the browser page: the name of the guide. The first start says what it is; the name on its screens is the brand. */
const pageTitle = computed(() => (welcome ? tt('c_firststart.page_title') : t(props.definition.title)))
const overlayStep = props.definition.steps.find((s) => s.overlay) || null
const overlayView = overlayStep ? componentFor(overlayStep) : null

const api = createRunClient({
    flow: props.definition.id, mode: props.run.mode, subject: props.run.subject,
    fetcher: (url, opts) => csrfFetch(url, opts, tt), errorText: t('err_save'),
    // The box was set up on a phone while this screen stood on an old step: the first account has no password
    // as a rule, so this screen signs in with a short code.
    onSignIn: props.definition.id === 'first-start' && !usePage().props.auth?.user ? () => { if (!ownAccount()) window.location.assign('/pair') } : null,
    // The setup went on, on another device: the page opens again and says so (Held.vue).
    onHeld: !props.signed_in && !props.tour ? () => { if (!leaving.value) { leaving.value = true; sound.silence(); window.location.reload() } } : null,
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
// Lane T1: a flow of the tour opens without a page load, so the touch that started the tour still counts.
const heard = ref(Boolean(props.tour) && sound.unlocked())
// A flow with an overlay step waits under it: nothing is said and no key moves until the person begins.
// Lane T1: the tour starts with Play, so the opening screen of a flow does not show in it.
const started = ref(!overlayView || Boolean(props.tour))
const signedIn = ref(props.signed_in)
const frameEl = ref(null)
const { mode: deviceMode } = useDeviceMode()
const isCar = computed(() => deviceMode.value === 'car')

const step = computed(() => props.definition.steps.find((s) => s.id === state.at) || null)
const view = computed(() => componentFor(step.value))
const prog = computed(() => nav.progress())
const chapterText = computed(() => (prog.value.chapter ? t('ch_' + prog.value.chapter) : ''))
const hasBack = computed(() => nav.hasBack())
const isLast = computed(() => nav.isLast())

/* A screen with its own buttons (ownButtons) marks its go-on button with data-fs-next. The Next of
 * the page is always on screen and presses that button, so a person never has to scroll to go on.
 * The marked button hides in the stage (first-start.css). Next takes its words and its disabled state. */
const ownNext = ref(null)
let ownWatch = null, sizeOff = null
function ownNextButton() {
    const list = stageEl.value?.querySelectorAll ? [...stageEl.value.querySelectorAll('[data-fs-next]')] : []
    return list.length ? list[list.length - 1] : null
}
function readOwnNext() {
    const el = step.value?.ownButtons ? ownNextButton() : null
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
const canNext = computed(() => (step.value?.ownButtons ? Boolean(ownNext.value && !ownNext.value.disabled) : nav.canNext()))
const nextLabel = computed(() => {
    if (step.value?.ownButtons && ownNext.value?.label) return ownNext.value.label
    if (step.value?.next) return t(step.value.next)
    return isLast.value ? t(welcome ? 'btn_continue' : 'btn_finish') : t('btn_next')
})
const practice = computed(() => state.run.mode === 'practice')
// Work row W-1028: a practice run of a flow with a host (the first start) shows each screen as a
// sample. Its own controls change the real box or this device, so they do not work there.
const sampleOnly = computed(() => practice.value && Boolean(props.definition.host))
const completionShown = ref(false)
const cite = (id) => props.citations?.[id] || null
// Lane D1 (ruling flow-founding-text): the source note of the step on screen, or null.
const source = computed(() => props.sources?.[state.at] || null)
const sourceWhere = computed(() => (!source.value ? '' : source.value.section
    ? t('cite_section', { article: source.value.article, section: source.value.section, name: source.value.name })
    : t('cite_article', { article: source.value.article, name: source.value.name })))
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

/* The welcome look keeps its two sound buttons in the run (the extra answer "sound"), so the choice
 * follows the person to the next screen and the next device. The plain look keeps one on this device. */
const answers = computed(() => state.run.answers || {})
const soundState = computed(() => (welcome
    ? { all: answers.value.sound?.all !== false, music: answers.value.sound?.music !== false }
    : { all: soundOn.value, music: false }))
// W-1024: a tour is said in every branch. The sample person who picks a quiet assistant does not turn the tour's voice off; the sound button does.
const voiceOn = computed(() => soundState.value.all && (!welcome || !!props.tour || answers.value.assistant?.mode !== 'quiet'))
// Captions can be hidden only while the voice speaks: with no voice they are the only channel.
const captionsOn = computed(() => !welcome || answers.value.hearing?.captions !== false || !voiceOn.value)
const speechOpts = computed(() => (welcome
    ? {
        lang: i18n.global.locale.value || 'en', url: api.speakUrl,
        voice: answers.value.voice?.voice || null,
        tempo: Number(answers.value.voice?.tempo) > 0 ? Number(answers.value.voice.tempo) : 1,
        volume: Number(answers.value.hearing?.volume) || 100,
    }
    : { lang: i18n.global.locale.value || 'en', url: api.speakUrl }))

async function setSoundState(change) {
    const next = { all: soundState.value.all, music: soundState.value.music, ...change }
    // Shown at once; the server's answer follows.
    state.run = { ...state.run, answers: { ...answers.value, sound: next } }
    if (!next.all) sound.silence()
    try {
        await nav.keep('sound', next)
        // "Soft sounds" of the Sounds and words step is the same value.
        const hearing = answers.value.hearing
        if ('all' in change && hearing && hearing.sounds !== next.all) await nav.keep('hearing', { ...hearing, sounds: next.all })
    } catch { /* the error line shows */ }
}
function hear(voice, tempo) {
    if (!soundState.value.all) return undefined
    return sound.hear(voice === undefined ? speechOpts.value.voice : voice, {
        tempo: tempo || speechOpts.value.tempo || 1, volume: speechOpts.value.volume || 100, signedIn: signedIn.value, url: api.speakUrl,
        lang: speechOpts.value.lang, fallbackText: t('hear_sample'),
    })
}

sound.watchSpeech((s) => { orbState.value = s })
/* The one live region of the page (lane F29-W5). A screen reader hears a step once: its title when the
 * focus is not on the title, then the assistant line. The caption itself is not a live region. */
const liveText = ref('')
let liveTimer = null
function announce(text, said) {
    liveText.value = ''
    clearTimeout(liveTimer)
    if (text) liveTimer = setTimeout(() => { liveText.value = text; said?.() }, 60)
}
/* W-0839: the box has no voice for the language of the screens. The line says so in plain words,
 * under the caption, and the browser's own voice reads the captions when it has one. The line on the
 * screen is no live region of its own: the one live region says it, once. A step that changes before
 * the line was said carries the line with it. */
const noVoiceLine = ref('')
let noVoiceSaid = true
sound.watchNoVoice?.((code, message) => {
    noVoiceLine.value = message || ''
    noVoiceSaid = !noVoiceLine.value
    if (noVoiceLine.value) announce(noVoiceLine.value, () => { noVoiceSaid = true })
})
watch(() => i18n.global.locale.value, () => { noVoiceLine.value = ''; noVoiceSaid = true })
let practiceSaid = false
function announceStep() {
    const titleEl = document.getElementById('fs-h') || stageEl.value?.querySelector?.('h1') || null
    const onTitle = titleEl && document.activeElement === titleEl
    const parts = []
    if (practice.value && !practiceSaid) { practiceSaid = true; parts.push(t('practice_banner')) }
    if (!onTitle && titleEl?.textContent) parts.push(titleEl.textContent.trim())
    if (caption.value) parts.push(caption.value)
    const withNoVoice = !noVoiceSaid && !!noVoiceLine.value
    if (withNoVoice) parts.push(noVoiceLine.value)
    announce(parts.join(' '), withNoVoice ? () => { noVoiceSaid = true } : undefined)
}

/* The caption shows first; sound follows when it may. Nothing on the page waits on sound. */
let sayQuiet = false
/* The box makes the voice of the next step while this one is on screen, so that step is said with no wait. */
async function voiceAhead() {
    if (!welcome || !voiceOn.value || !heard.value || !state.at) return
    const after = nextStep(props.definition.steps, state.at, answers.value, nav.facts?.() || {})
    const id = typeof after === 'string' ? after : after?.id
    const text = t(props.definition.steps.find((s) => s.id === id)?.say)
    if (text) await sound.preload?.(text, speechOpts.value)
}
/* A step change says its caption aloud; the live region says it with the title (announceStep). */
function sayStep(text) {
    sayQuiet = true
    try { say(text) } finally { sayQuiet = false }
}
function say(text) {
    if (!text) return
    caption.value = text
    capKey.value++
    if (!sayQuiet) announce(text)
    try {
        if (voiceOn.value && heard.value) Promise.resolve(sound.speak(text, speechOpts.value)).then(voiceAhead).catch(() => {})
        else sound.hush()
    } catch { /* no sound on this device: the caption stands */ }
}
function blip() {
    if (soundState.value.all && heard.value) sound.blip()
}
function wake() {
    // Under an overlay step the sound starts when the person begins, not at a stray touch.
    if (heard.value || !started.value) return
    sound.unlockAudio()
    heard.value = true
}
const currentCaption = () => t(step.value?.say)

if (welcome) {
    watch(() => [started.value, soundState.value.all, soundState.value.music], ([s, all, music]) => {
        if (s && all && music) sound.ambientStart()
        else sound.ambientStop(all ? 1.5 : 0.3)
        if (!all) sound.hush()
    })
    // The language step changes the language of every screen and of the voice at once.
    watch(() => answers.value.language?.locale, async (code) => {
        // Work row W-1028: a practice run changes nothing, the language of this device included.
        if (practice.value) return
        if (!code || code === i18n.global.locale.value) return
        await appI18n.setLocale(code)
        document.documentElement.lang = code
        document.documentElement.dir = (localeList.RTL || []).includes(code) ? 'rtl' : 'ltr'
        if (started.value) say(currentCaption())
    })
}

const HOLD_MS = 8000
const pause = (ms) => new Promise((done) => { setTimeout(done, ms) })
async function holdForVoice(text) {
    const ready = (async () => {
        const end = Date.now() + HOLD_MS
        // The voice service can still be starting: it is asked again until it answers.
        while (Date.now() < end && (await sound.preload?.(text, speechOpts.value)) === 'wait') await pause(1000)
    })()
    holding.value = true
    await Promise.race([ready, pause(HOLD_MS)])
    holding.value = false
}
/* While the opening screen shows, the box makes the first line: the greeting and the step that follows it. */
function firstLineAhead() {
    if (!welcome || started.value || !voiceOn.value) return
    const steps = props.definition.steps
    const greeted = Boolean(step.value?.hero)
    let id = greeted ? nextStep(steps, state.at, answers.value, nav.facts()) : state.at
    const code = props.box_language?.code
    const kept = answers.value.language?.locale
    if (greeted && code && id === 'language' && (!kept || kept === code)) id = nextStep(steps, id, answers.value, nav.facts())
    const line = [greeted ? currentCaption() : '', t(steps.find((s) => s.id === id)?.say)].filter(Boolean).join(' ')
    if (line) sound.preload?.(line, speechOpts.value)
}
/* The person begins: the overlay step goes away, sound may start, the first caption is said. */
let beginning = false
const holding = ref(false)
async function begin({ askLanguage = false } = {}) {
    if (started.value || beginning) return
    beginning = true
    // In the touch itself: a browser starts sound only then.
    sound.unlockAudio()
    heard.value = true
    if (soundState.value.all) sound.chime()
    if (welcome && soundState.value.all && soundState.value.music) sound.ambientStart()
    // The opening screen is the greeting. The hero step holds the same words, so beginning goes past it,
    // and past the language step when the installer of the box asked for the language already.
    const greeted = Boolean(step.value?.hero)
    const greeting = greeted ? currentCaption() : ''
    try {
        if (greeted) await nav.next()
        const code = props.box_language?.code
        const kept = answers.value.language?.locale
        if (code && !askLanguage && state.at === 'language' && (!kept || kept === code)) {
            if (!kept) await nav.keep('language', { locale: code })
            await nav.next()
        }
    } catch { /* the error line of the step shows */ }
    const line = () => [step.value?.hero ? '' : greeting, currentCaption()].filter(Boolean).join(' ')
    // The first screen waits for the voice, at most HOLD_MS, so the words and the voice come together.
    const tapped = Date.now()
    if (voiceOn.value) await holdForVoice(line())
    started.value = true
    beginning = false
    // The voice starts after the chime has rung out.
    setTimeout(() => sayStep(line()), soundState.value.all ? Math.max(0, 1300 - (Date.now() - tapped)) : 0)
    nextTick(() => { readStep(); focusEntry(); announceStep() })
}

/* A screen that shows a default (light or dark, colours, text size, voice, language) registers the
   values it shows (flow.confirm). Next on that screen with no answer yet keeps those values as the
   answer, so a summary lists a default the person confirmed too. Skip keeps nothing. */
const confirmers = {}
/* A screen with questions of its own inside (flow.inside) goes one question back first. fn answers true when it did. */
const insiders = {}
async function keepShownDefault(id) {
    if (answers.value[id] !== undefined || typeof confirmers[id] !== 'function') return
    const values = confirmers[id]()
    if (!values) return
    try { await nav.keep(id, values) } catch { /* the error line shows; the move goes on */ }
}

/* fromStep: a screen called flow.next(). A screen with its own buttons goes on only then; the Next
 * of the page presses its marked button. Its own answer or its own Skip decided it, so the state of
 * that button never holds the flow there (Skip on "Where is this box?" with no place found). */
async function goNext(fromStep = false) {
    // A press while the step loads or moves does nothing: never "Choose or fill in first".
    if (nav.waiting()) return
    // Lane T1: in the tour, Next is one step on: the tour does the step on screen and goes on.
    if (player && fromStep !== true) { dir.value = 'next'; await player.nextStep(); return }
    const s = step.value
    if (s?.ownButtons && fromStep !== true) {
        if (!pressOwnNext()) say(t('need_pick'))
        return
    }
    const decided = Boolean(s?.ownButtons && fromStep === true)
    if (!decided && !canNext.value) {
        say(t('need_pick'))
        if (!welcome) state.error = 'need_pick'
        return
    }
    dir.value = 'next'
    blip()
    if (s) await keepShownDefault(s.id)
    const r = await nav.next({ decided })
    if (r === 'finished') await finish()
}
async function goBack() {
    if (state.busy) return
    dir.value = 'back'
    // Lane T1: in the tour, Back is one step back, and the tour pauses there.
    if (player) { await player.backStep(); return }
    if (insiders[step.value?.id]?.() === true) { blip(); return }
    await nav.back()
}
async function skip() {
    dir.value = 'next'
    const r = await nav.skip()
    if (r === 'finished') await finish()
}
async function finish() {
    // Lane T1: a flow of the tour ends by opening the next one. A tour run records no completion.
    if (player) { tourOpen(tourNext()); return }
    const r = await nav.finish()
    if (!r) return
    if (practice.value && state.completion) {
        // A practice run stays on screen to show its completion; the person leaves with Finish again.
        say(state.completion.passed ? t('practice_completed_pass') : t('practice_completed'))
        if (state.completion.of) announce((state.completion.passed ? t('practice_completed_pass') : t('practice_completed')) + ' ' + t('check_score', { right: state.completion.right, of: state.completion.of }))
        if (state.training && state.training.length) announce(t('practice_training_done'))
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
const flow = computed(() => {
    const id = step.value?.id
    return flowView({
        step: step.value, nav, state, t, cite, chapterText: chapterText.value,
        next: () => goNext(true), back: goBack, say: (text) => { screenLine = { id, text }; if (!id || tourRedrawn !== id) say(text) }, blip, contract: props.definition.screens,
        more: {
            get sound() { return soundState.value },
            get signedIn() { return signedIn.value },
            boxName: props.box_name,
            boxLanguage: props.box_language,
            confirm: (fn) => { if (id) confirmers[id] = fn },
            inside: (fn) => { if (id) insiders[id] = fn },
            signIn: () => { signedIn.value = true; nav.signIn() },
            begin,
            get holding() { return holding.value },
            // The QR code to go on, on a phone (Components/FirstStart/PhoneHere.vue): only a run the box holds.
            offerPhone: !props.signed_in && !props.tour && props.run.mode === 'real' ? () => api.offerPhone() : null,
            setSound: setSoundState,
            hear,
            // W-1024: what the acts of the tour will send sealed, from what this step read. A ballot screen shows it: the run never holds it.
            tourSealed: props.tour ? (read) => Object.assign({}, ...Object.values(props.tour.script?.sealed || {}).map((v) => resolveRead(v, { [id]: read }))) : null,
        },
    })
})

/*
 * Lane T1: the grand tour. The player does the steps; this page gives it the voice, the screen and the way on.
 */
const tourState = reactive({ status: 'paused', doing: '', summary: '', held: false })
const tourDraw = ref(0)
// W-1024: the step the tour drew again with its answer. Its screen said its line at the first look and does not say it twice.
let tourRedrawn = null
// W-1024: the line the screen of a step said from its facts. Play and Repeat of the tour say this line, not the short line of the step.
let screenLine = null
const tourWatch = ref(readTourWatch())
const tourListening = ref(false)
function readTourWatch() {
    try { return localStorage.getItem('cga-tour-watch') === 'on' } catch { return false }
}
/* Opens a flow of the tour, or the door of the tour after the last one. No page load: the sound stays allowed.
 * Work row W-1029: `stop` is a flow id, or { flow, walk } for one branch of a flow. */
async function tourOpen(stop) {
    player?.stop()
    tourListener?.stop()
    sound.hush()
    leaving.value = true
    const flowId = typeof stop === 'string' ? stop : stop?.flow
    const walk = typeof stop === 'string' ? null : stop?.walk
    const to = flowId ? '/tour/flows/' + encodeURIComponent(flowId) + (walk ? '?walk=' + encodeURIComponent(walk) : '') : '/tour/flows?end=1'
    try {
        const { router } = await import('@inertiajs/vue3')
        router.visit(to)
    } catch { window.location.assign(to) }
}
/* The stop after this one: the next branch of this flow, then the next flow (work row W-1029). */
function tourNext() {
    return props.tour.next_stop !== undefined ? props.tour.next_stop : props.tour.next
}
/* The title of a flow of the tour, from its own catalogue (the chapters of the tour prop). */
function tourFlowTitle(id) {
    const f = (props.tour?.chapters || []).flatMap((c) => c.flows || []).find((x) => x.id === id)
    return f ? tt(f.catalogue + '.' + f.title) : ''
}
/* Work row W-1022: the summary of this flow: its title, its branch, the acts the tour did, the stop after it. */
function tourSummary() {
    const w = (key, args) => tt('c_flow_tour.' + key, args || {})
    const branchOf = (walk) => (props.tour.walks || []).length > 1 ? (props.tour.walks.find((b) => b.walk === walk)?.label || null) : null
    const here = branchOf(props.tour.walk)
    const acts = props.definition.steps.filter((s) => s.kind === 'act' && nav.actOf(s.id)).map((s) => t(s.title)).filter(Boolean)
    const stop = tourNext()
    const nextFlow = typeof stop === 'string' ? stop : stop?.flow || null
    let next = nextFlow ? tourFlowTitle(nextFlow) : null
    if (nextFlow && nextFlow === props.tour.flow && stop?.walk && branchOf(stop.walk)) next = next + ': ' + w(branchOf(stop.walk))
    return summaryText({ title: t(props.definition.title), branch: here ? w(here) : null, acts, next, w })
}
/* Repeat: in the tour the player says the line again and stays on the step. */
function sayAgain() {
    if (player) player.repeat()
    else say(caption.value)
}
const player = props.tour ? createTourPlayer({
    nav, script: props.tour.script || {}, tour: tourState,
    hooks: {
        say: () => sayStep(screenLine && screenLine.id === step.value?.id ? screenLine.text : currentCaption()),
        hush: () => sound.hush(),
        caption: () => caption.value,
        voice: () => voiceOn.value && heard.value,
        speaking: () => orbState.value === 'speaking',
        coming: () => sound.speechComing(),
        // The time to read the step: by the length of the text of the step area.
        readMs: () => readingMs(stageEl.value?.querySelector?.('.fs-screen:not(.ft-bar)')?.textContent?.length || 0, 18, 1200, 7000),
        redraw: () => { tourRedrawn = step.value?.id || null; tourDraw.value++ },
        watch: () => tourWatch.value,
        need: () => say(t('need_pick')),
        summary: () => tourSummary(),
        speak: (text) => say(text),
        ended: () => tourOpen(tourNext()),
    },
}) : null
const tourListener = props.tour ? createTourListener({
    lang: i18n.global.locale.value || 'en',
    lists: Object.fromEntries(TOUR_CONTROLS.map((k) => [k, tt('c_flow_tour.words_' + k)])),
    onWord: (word) => player.command(word),
    onState: (on) => { tourListening.value = on },
}) : null
/* Play or Pause. The press is the touch a browser needs before it plays sound. */
function tourToggle() {
    sound.unlockAudio()
    heard.value = true
    player.toggle()
}
function setTourWatch(on) {
    tourWatch.value = on
    try { localStorage.setItem('cga-tour-watch', on ? 'on' : 'off') } catch { /* no storage: this page only */ }
    // The tour waited for the viewer at a check: in "watch" it answers and goes on.
    if (on && tourState.status === 'waiting') player.play()
}
function setTourListen(on) {
    if (on) tourListener.start()
    else tourListener.stop()
}

const shown = (el) => el && el.getClientRects().length > 0

/* Scroll the stage, and only the stage, so the element is in view. The frame never scrolls. */
function reveal(el) {
    const stage = stageEl.value
    if (!stage || !el || !stage.contains?.(el) || !stage.getBoundingClientRect) return
    const s = stage.getBoundingClientRect()
    const r = el.getBoundingClientRect()
    if (r.top < s.top) stage.scrollTop -= s.top - r.top + 16
    else if (r.bottom > s.bottom) stage.scrollTop += Math.min(r.bottom - s.bottom + 16, r.top - s.top - 16)
}

/* Lane F29-W5: the focus rule is flows/frameInput.js (entryTarget). It never gives the focus to a button
 * of the screen, so a second press of OK cannot do the act of the new step. */
function focusEntry() {
    const stage = stageEl.value
    if (!stage || !started.value) return
    const remote = document.documentElement.dataset.screen === 'tv' || lastKeyboard.value
    const el = entryTarget({ stage, step: step.value, remote, byId: (id) => document.getElementById(id), shown })
    // A heading takes the focus by script only (no ring, no stop for Tab).
    if (el && /^H[1-6]$/.test(el.tagName || '') && !el.hasAttribute?.('tabindex')) el.setAttribute?.('tabindex', '-1')
    el?.focus?.({ preventScroll: true })
    if (remote && el) reveal(el)
}

/* Lane F29-W5, the car. A step that needs a screen waits until the person says they are parked. A step
 * with a text field takes words by voice: "Say it" is the voice button of this frame. */
const parkedShown = ref(false)
const parked = computed(() => isCar.value && step.value?.spoken === 'screen' && !parkedShown.value)
const typing = ref(false)
const TYPING = 'textarea, input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="hidden"]):not([type="button"]):not([type="submit"])'
// An input step, or any screen that draws a text field (a new screen file is covered with no change here).
function readTyping() {
    typing.value = step.value?.kind === 'input' || Boolean(stageEl.value?.querySelector?.(TYPING))
}
/* Row W-1110. The title that names the step: #fs-h, or the heading a screen draws itself. A heading with no
 * id gets the id of the title. */
const titleId = ref('fs-h')
function readTitle() {
    const h1 = stageEl.value?.querySelector?.('.fs-screen h1')
    if (h1 && !h1.id && !document.getElementById('fs-h')) h1.id = 'fs-h'
    // A screen that is a named section itself names the step: the same name twice says nothing more.
    const own = h1?.closest?.('section[aria-labelledby]')
    titleId.value = own && !own.classList?.contains('fs-screen') ? undefined : h1?.id || 'fs-h'
}
/* Row W-1110. True when the step is taller than the screen and holds no control: the stage is then a stop. */
const scrollStop = ref(false)
function readScrollStop() { scrollStop.value = needsScrollStop(stageEl.value, '[data-fs-next]') }
function readStep() { readOwnNext(); readTyping(); readTitle(); readScrollStop() }
const listening = ref(false)
let carVoice = null
async function sayIt() {
    try {
        if (!carVoice) {
            const { useCarVoice } = await import('@/Layouts/carVoice.js')
            carVoice = useCarVoice(computed(() => window.location.pathname), () => t('car_thinking'))
            watch(carVoice.listening, (on) => { listening.value = on })
            watch(carVoice.lastReply, (text) => { if (text) say(text) })
        }
        carVoice.talk()
    } catch { say(t('car_no_voice')) }
}

/* Lane F29-W5, the on-screen keyboard. The frame is fixed to the screen; when a keyboard covers the lower
 * part (the visual viewport is shorter than the window), the frame takes the height that is left, so
 * the bar with Back and Next sits above the keyboard. */
function fitViewport() {
    const vv = window.visualViewport
    const el = frameEl.value
    if (!vv || !el?.style) return
    const short = vv.height < window.innerHeight - 1
    el.style.height = short ? vv.height + 'px' : ''
    el.style.top = short ? vv.offsetTop + 'px' : ''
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
    tourRedrawn = null
    parkedShown.value = false
    // Back to the greeting: the opening screen shows it again.
    if (step.value?.hero && overlayView && !props.tour && !beginning) started.value = false
    await nextTick()
    readStep()
    if (stageEl.value) stageEl.value.scrollTop = 0
    if (quiet || !started.value) { sound.hush(); caption.value = currentCaption(); capKey.value++ } else sayStep(currentCaption())
    focusEntry()
    if (started.value) announceStep()
})
watch(parkedShown, async () => { await nextTick(); readStep(); focusEntry() })

function onKey(e) {
    lastKeyboard.value = true
    const tag = e.target?.tagName
    const inField = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT'
    if (!started.value) {
        // Under the overlay step: Enter or Space begins (the sound buttons and the box controls keep their own keys).
        if ((e.key === 'Enter' || e.key === ' ') && !e.target?.closest?.('.fs-sound, [data-fs-own-keys]')) { e.preventDefault(); begin() }
        return
    }
    wake()
    if (e.defaultPrevented) return
    // Lane T1: the media keys of a remote, and Space with the focus on no control, move the tour.
    if (player) {
        const control = tourKey(e, e.target === document.body || e.target?.id === 'fs-h')
        if (control) { e.preventDefault(); player.command(control); return }
    }
    // Every Back key goes one step back. On the first step it does nothing: Back never leaves the flow.
    if (isBackKey(e, inField)) {
        e.preventDefault()
        if (hasBack.value) goBack()
        return
    }
    // An arrow with the focus on no control goes to the first choice of the step. On a TV the remote engine does it.
    if (e.key?.startsWith?.('Arrow') && document.documentElement.dataset.screen !== 'tv' && (e.target === document.body || /^H[1-6]$/.test(tag || ''))) {
        const el = entryTarget({ stage: stageEl.value, step: step.value, remote: true, byId: (id) => document.getElementById(id), shown })
        if (el && el.id !== 'fs-next' && !/^H[1-6]$/.test(el.tagName || '')) { e.preventDefault(); el.focus?.({ preventScroll: true }); reveal(el) }
        return
    }
    if (e.key === 'Enter' && (e.target === document.body || e.target?.id === 'fs-h')) {
        e.preventDefault()
        // OK on the title of an act step does nothing: a second OK after a step change never acts.
        if (!guardsGo(step.value)) goNext()
    }
}
/* This device came with the code of the box's screen, and no device has the run yet: it takes the run now.
 * With a code that does not work, the run is still open to this device: the page goes on. */
async function takeWithCode() {
    const code = codeOf(window.location?.hash)
    if (!code || props.signed_in || props.tour) return
    const taken = await api.takeOver(code).then(() => true, () => false)
    window.history?.replaceState?.(window.history.state, '', window.location.pathname)
    if (taken) { leaving.value = true; window.location.reload() }
}
const onPointer = () => { lastKeyboard.value = false; wake() }
// The welcome look never scrolls the page; a scroll that a browser makes anyway (focus, find in page) is undone.
const keepPageStill = () => { if (window.scrollX || window.scrollY) window.scrollTo(0, 0) }
// The stage scrolls up and down only.
const keepStageStraight = () => { if (stageEl.value?.scrollLeft) stageEl.value.scrollLeft = 0 }

/* Back from the next page can show this page again as it was left: faded out and blank. It loads again. */
const onShownAgain = (e) => { if (e.persisted && leaving.value) window.location.reload() }

onMounted(() => {
    document.documentElement.classList.add('fs-on')
    window.addEventListener('pageshow', onShownAgain)
    if (welcome) {
        // The first start is on screen: the "back to the first start" note of another page is done.
        try { sessionStorage.removeItem('fs-return') } catch { /* no storage: nothing to clear */ }
        window.addEventListener('scroll', keepPageStill, { passive: true })
    }
    window.addEventListener('keydown', onKey, true)
    window.addEventListener('pointerdown', onPointer, true)
    if (stageEl.value && typeof MutationObserver !== 'undefined') {
        ownWatch = new MutationObserver(readStep)
        ownWatch.observe(stageEl.value, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['disabled', 'aria-disabled', 'data-fs-next'] })
    }
    readStep()
    // The bar and the caption take room from the stage with no change of the window.
    sizeOff = onSize(stageEl.value, readScrollStop)
    caption.value = currentCaption()
    nextTick(() => { focusEntry(); if (started.value) announceStep() })
    window.visualViewport?.addEventListener?.('resize', fitViewport)
    window.visualViewport?.addEventListener?.('scroll', fitViewport)
    firstLineAhead()
    follower.start()
    takeWithCode()
    if (!state.at) finish() // no step shows for this run: go on
    // Lane T1: the tour plays on by itself when the viewer has started it; after a page load it waits for Play.
    else if (player && heard.value) nextTick(() => player.play())
})
onBeforeUnmount(() => {
    forgetPassword()
    player?.stop()
    tourListener?.stop()
    follower.stop()
    document.documentElement.classList.remove('fs-on')
    sizeOff?.()
    window.removeEventListener('pageshow', onShownAgain)
    window.removeEventListener('keydown', onKey, true)
    window.removeEventListener('pointerdown', onPointer, true)
    if (welcome) window.removeEventListener('scroll', keepPageStill)
    ownWatch?.disconnect()
    window.visualViewport?.removeEventListener?.('resize', fitViewport)
    window.visualViewport?.removeEventListener?.('scroll', fitViewport)
    clearTimeout(liveTimer)
    sound.silence()
})
</script>

<template>
    <Head :title="pageTitle" />
    <div class="fs" ref="frameEl" :class="{ 'fs-flow': !welcome, 'fs-hero': welcome && step?.hero, 'fs-leaving': leaving, 'fs-flow--practice': practice, 'fs-car': isCar }">
        <div class="fs-aura" aria-hidden="true" />
        <!-- Lane F29-W5: the one live region. A step is said once: its title (when the focus is elsewhere) and the assistant line. -->
        <p class="visually-hidden" role="status" aria-atomic="true" data-fs-live>{{ liveText }}</p>

        <header class="fs-top" :inert="!started">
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

        <!-- The sound buttons: on every screen. The welcome look has two (music, all sound), the opening tap included. -->
        <div class="fs-sound">
            <template v-if="welcome">
                <button type="button" class="fs-icon" :aria-pressed="soundState.music ? 'true' : 'false'"
                        :aria-label="t('music_button')" :title="soundState.music ? t('music_on') : t('music_off')"
                        @click="setSoundState({ music: !soundState.music })">
                    <FsIcon :name="soundState.music ? 'music' : 'music-off'" />
                </button>
                <button type="button" class="fs-icon" :aria-pressed="soundState.all ? 'true' : 'false'"
                        :aria-label="t('sound_button')" :title="soundState.all ? t('sound_on') : t('sound_off')"
                        @click="setSoundState({ all: !soundState.all })">
                    <FsIcon :name="soundState.all ? 'speaker' : 'mute'" />
                </button>
            </template>
            <button v-else type="button" class="fs-icon" :aria-pressed="soundOn ? 'true' : 'false'" :aria-label="t('sound_button')"
                    :title="soundOn ? t('sound_on') : t('sound_off')" @click="setSound(!soundOn)">
                <FsIcon :name="soundOn ? 'speaker' : 'mute'" />
            </button>
        </div>

        <aside class="fs-asst" :aria-label="t('assistant')" :inert="!started">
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
                    <ellipse v-if="welcome" cx="48" cy="44" rx="11" ry="6" fill="#fff" opacity=".22" transform="rotate(-30 48 44)" />
                </svg>
            </div>
            <p class="fs-cap-who">{{ t('assistant') }}</p>
            <p class="fs-cap" :class="{ off: !captionsOn }">
                <span :key="capKey" class="fs-cap-txt fresh">{{ caption }}</span>
            </p>
            <p v-if="noVoiceLine" class="fs-note fs-novoice" data-no-box-voice>{{ noVoiceLine }}</p>
            <button v-if="!welcome" type="button" class="fs-btn fs-btn--text" data-fs-repeat @click="sayAgain">{{ t('btn_repeat') }}</button>
        </aside>

        <div class="fs-stage-wrap" :inert="!started">
            <main ref="stageEl" class="fs-stage" :tabindex="scrollStop ? 0 : undefined" :aria-labelledby="scrollStop ? titleId : undefined" @scroll.passive="keepStageStraight">
                <!-- Polish lane three: one practice banner, at the top of the step area, in the width of the step.
                     Lane F29-W5: the live region says it once per run, not this line on each step. -->
                <FlowTourBar v-if="tour" :info="tour" :state="tourState" :watch="tourWatch" :can-listen="tourListener.supported"
                             :listening="tourListening" :sound="heard" @skip="player.skipFlow()" @go="tourOpen" @watch="setTourWatch" @listen="setTourListen" />
                <template v-else>
                <p v-if="practice" class="fs-screen fs-practice">{{ t('practice_banner') }}</p>
                </template>
                <p v-if="practice && completionShown && state.completion" class="fs-screen fs-h2">
                    {{ state.completion.passed ? t('practice_completed_pass') : t('practice_completed') }}
                    <template v-if="state.completion.of">{{ ' ' + t('check_score', { right: state.completion.right, of: state.completion.of }) }}</template>
                    <template v-if="state.training && state.training.length">{{ ' ' + t('practice_training_done') }}</template>
                </p>
                <!-- Lane F29-W5: in a car, a step that needs the screen waits until the person is parked. -->
                <section v-if="view && parked" :key="state.at + '-parked'" class="fs-screen fs-parked" aria-labelledby="fs-h">
                    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ t('car_parked_title') }}</h1>
                    <p class="fs-lede">{{ t('car_parked') }}</p>
                    <div class="fs-row">
                        <button type="button" class="fs-opt fs-opt--compact" @click="parkedShown = true">
                            <span class="fs-opt-tx"><span class="fs-opt-t">{{ t('car_parked_show') }}</span></span>
                        </button>
                    </div>
                </section>
                <!-- Work row W-1022: the summary of the guide that ended, before the next one opens. -->
                <section v-else-if="tour && tourState.status === 'summary'" class="fs-screen ft-summary" data-tour="summary" aria-labelledby="fs-h">
                    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ tt('c_flow_tour.sum_h') }}</h1>
                    <p class="fs-lede">{{ tourState.summary }}</p>
                    <div class="fs-row">
                        <button type="button" class="fs-btn fs-btn--primary" data-tour="summary-next" @click="player.nextStep()">{{ tt('c_flow_tour.sum_open_next') }}</button>
                        <button type="button" class="fs-btn fs-btn--ghost" data-tour="summary-repeat" @click="player.repeat()">{{ t('btn_repeat') }}</button>
                    </div>
                </section>
                <section v-else-if="view" :key="tour ? state.at + ':' + tourDraw : state.at + (state.run?.live ? ':' + state.run.live : '')" class="fs-screen" :class="started ? (dir === 'back' ? 'in-back' : 'in-next') : ''" :aria-labelledby="titleId">
                    <p v-if="sampleOnly" class="fs-note" data-fs-sample>{{ t('practice_sample_screen') }}</p>
                    <div :inert="sampleOnly"><component :is="view" v-if="started" :flow="flow" /></div>
                    <!-- Lane D1: the source note of the step, a small disclosure. Closed until the person opens it. -->
                    <details v-if="source" class="fs-why">
                        <summary>{{ t('why_open') }}</summary>
                        <p>{{ t(source.line) }}</p>
                        <p>{{ sourceWhere }}</p>
                        <!-- Work row W-0965: the words of the section, as the committed text file holds them. -->
                        <div v-if="source.text?.length" class="fs-why-text" data-fs-source-text>
                            <template v-for="c in source.text" :key="c.heading">
                                <p class="fs-why-clause">{{ c.heading }}</p>
                                <blockquote v-for="(para, i) in c.words.split('\n')" :key="i">{{ para }}</blockquote>
                            </template>
                        </div>
                        <p data-fs-source-advisory>{{ t('cite_advisory') }}</p>
                    </details>
                    <!-- Lane F29-W5: in a car the text fields hide (first-start.css); the words are said. -->
                    <p v-if="isCar && typing" class="fs-note fs-car-say">{{ t('car_say_note') }}</p>
                    <p v-if="errorText" class="fs-error" role="alert">{{ errorText }}</p>
                </section>
            </main>
        </div>

        <footer class="fs-nav" :inert="!started">
            <button v-if="hasBack" type="button" class="fs-btn fs-btn--ghost" :aria-disabled="state.busy ? 'true' : 'false'" @click="goBack">
                <FsIcon name="back" /><span>{{ t('btn_back') }}</span>
            </button>
            <span class="fs-hint-tv" aria-hidden="true">{{ t('tv_hint') }}</span>
            <span class="fs-spacer" />
            <button v-if="state.finished && !welcome && !tour" type="button" class="fs-btn fs-btn--text" @click="again">{{ t('btn_again') }}</button>
            <button v-if="step?.optional && !tour" type="button" class="fs-btn fs-btn--text" @click="skip">{{ t('btn_skip') }}</button>
            <!-- Lane T1: Play and Pause of the tour, always on screen. -->
            <button v-if="tour" id="ft-play" type="button" class="fs-btn fs-btn--ghost" @click="tourToggle">
                <span>{{ tourState.status === 'playing' || (tourState.status === 'summary' && !tourState.held) ? tt('c_flow_tour.pause') : tt('c_flow_tour.play') }}</span>
            </button>
            <!-- Lane F29-W5: the voice button of this frame in a car ("Say it"); Ui/CarSayIt.vue finds it by .shell-menu-voice. -->
            <button v-if="isCar" type="button" class="fs-btn fs-btn--ghost fs-say shell-menu-voice" :aria-pressed="listening ? 'true' : 'false'" @click="sayIt">
                <FsIcon name="wave" /><span>{{ listening ? t('car_listening') : t('car_say') }}</span>
            </button>
            <!-- Next is always here, on every screen; on a screen with its own buttons it presses the marked one. -->
            <button id="fs-next" type="button" data-tv-next class="fs-btn fs-btn--primary" :aria-disabled="(!tour && !canNext) || waiting ? 'true' : 'false'"
                    :aria-busy="waiting ? 'true' : 'false'" @click="goNext()">
                <span>{{ nextLabel }}</span><FsIcon name="next" />
            </button>
        </footer>

        <!-- The overlay step: over the page until the person begins. -->
        <component :is="overlayView" v-if="overlayView && !started" :flow="flow" />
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
    /* Here the column is a row above the step: the line takes the room beside the orb and "Say it again"
       goes under it. A long line (a read-back) scrolls in at most a third of the screen: it never takes
       the room of the step. */
    .fs-flow .fs-asst { flex-wrap: wrap; align-items: flex-start; align-content: flex-start; justify-content: flex-start; max-height: 34vh; max-height: 34dvh; }
    .fs-flow .fs-cap { max-width: 100%; flex: 1 1 calc(100% - 4rem); width: 0; min-width: 0; }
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
