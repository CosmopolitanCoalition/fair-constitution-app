<script setup>
/*
 * Setup flow wave V1 (W-0767, W-0769): the rehearsal of the setup flow (design stage R).
 *
 * The owner walks every setup step in any variant and nothing is saved. The fixed bar holds the
 * step picker, Back and Next, the variant and layout pickers, the switches, the clock, Notes,
 * Reset and Exit. Under the bar the real page of the step shows with sample answers, or a card
 * from the step list. view=all shows every step of the variant on one long page.
 *
 * The address holds the step and every choice. The browser holds the notes, the typed sample
 * answers and the clock (lib/setupRehearsal.js). The server holds nothing. A step shows its
 * stored sample answers again when the person comes back to it (Back). After Reset the clock
 * stands stopped at zero; it starts again only on the next step action: another step shown (Next,
 * Back, the step picker), a sample save on a step page, a jump, or a task state. A layout, speed,
 * freeze or switch choice is not a step action.
 * On mount the page sets the secure address and layout overrides for this page only; it clears
 * them on unmount. freeze=1 stops the clock and hides the caret for pictures.
 */
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import RehearsalBar from '@/Components/Setup/RehearsalBar.vue'
import RehearsalNotes from '@/Components/Setup/RehearsalNotes.vue'
import RehearsalSheet from './RehearsalSheet.vue'
import { setSecureAddressOverride } from '@/lib/installedApp'
import { setDeviceModeOverride } from '@/lib/deviceMode'
import {
    answersFor, getAnswers, getClock, isClockStopped, listenAnswers, noteCount as countNotes, rehearsalUrl, reset as resetState,
    setClock, startClock, visitStep, withAnswers,
} from '@/lib/setupRehearsal'
import { clockReset, clockState, clockStepAction, clockTick, jumpTo, taskAt } from '@/lib/rehearsalClock'

const { t } = useI18n()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    rehearsal: { type: Object, required: true },
    target: { type: Object, default: null },
    card: { type: Object, default: null },
    sheet: { type: Array, default: null },
})

const choices = computed(() => ({
    variant: props.rehearsal.variant,
    device: props.rehearsal.device,
    secure: props.rehearsal.secure ? '1' : '0',
    model: props.rehearsal.model_key ? '1' : '0',
    online: props.rehearsal.online ? '1' : '0',
    state: props.rehearsal.state,
    speed: props.rehearsal.speed !== 1 ? String(props.rehearsal.speed) : null,
    freeze: props.rehearsal.freeze ? '1' : null,
    view: props.rehearsal.view === 'all' ? 'all' : null,
}))

/* The typed sample answers by step, read once on mount and after each answer. */
const answers = ref(getAnswers())

/* A page shows the answers typed on it before (after Back), laid over its sample props. */
function withTyped(entry) {
    if (!entry?.target) return entry
    const typed = answersFor(entry.id, answers.value)
    if (!Object.keys(typed).length) return entry
    return { ...entry, target: { ...entry.target, props: withAnswers(entry.target.props, typed) } }
}

const entries = computed(() => {
    if (props.rehearsal.view === 'all' && Array.isArray(props.sheet)) return props.sheet.map(withTyped)
    if (!props.rehearsal.step) return []
    return [withTyped({ id: props.rehearsal.step, target: props.target, card: props.card })]
})

const notesOpen = ref(false)
const notes = ref(0)
/* The sample clock: { elapsed, stopped }, moved only by clockReset, clockStepAction and clockTick. */
const clock = ref({ elapsed: 0, stopped: false })
let timer = null
let stopListening = () => {}

const shownState = computed(() => clockState(props.rehearsal.state))
const task = computed(() => taskAt({ elapsedSeconds: clock.value.elapsed, speed: props.rehearsal.speed, state: shownState.value, stopped: clock.value.stopped }))

const stepTitle = computed(() => (props.rehearsal.step ? t('c_setupflow.' + props.rehearsal.step.replace('.', '_') + '_title') : ''))

/* The title of the browser page: the step on screen, or the list of all steps. */
const pageTitle = computed(() => (props.rehearsal.view === 'all' ? t('c_rehearsal.sheet_title') : stepTitle.value || t('c_rehearsal.bar_label')))

/* The bar choices that are step actions: another step, or a task state (halt, resume). */
const STEP_ACTION_KEYS = ['step', 'state']

function go(patch) {
    // A step action: the clock may run again after a Reset. Layout, speed, freeze and the
    // switches are not step actions; the clock stays as it is.
    if (STEP_ACTION_KEYS.some((k) => Object.prototype.hasOwnProperty.call(patch ?? {}, k))) startClock()
    const step = patch.step ?? props.rehearsal.step
    router.visit(rehearsalUrl(step, { ...choices.value, ...patch }))
}

function applyOverrides() {
    setSecureAddressOverride(!!props.rehearsal.secure)
    setDeviceModeOverride(props.rehearsal.device ?? null)
}

function tick() {
    const next = clockTick(clock.value, { freeze: !!props.rehearsal.freeze, state: shownState.value, speed: props.rehearsal.speed })
    if (next.elapsed === clock.value.elapsed) return
    clock.value = next
    setClock(next.elapsed)
}

function jump(name) {
    startClock()
    clock.value = clockStepAction(clock.value, jumpTo(name, { speed: props.rehearsal.speed }))
    setClock(clock.value.elapsed)
}

function resetAll() {
    clock.value = clockReset()
    notesOpen.value = false
    router.visit(resetState())
}

watch(() => [props.rehearsal.secure, props.rehearsal.device], applyOverrides)

/* Another step shown on the same page instance is a step action too. */
watch(() => props.rehearsal.step, (step) => {
    clock.value = { ...clock.value, stopped: visitStep(step) }
})

onMounted(() => {
    applyOverrides()
    clock.value = { elapsed: getClock(), stopped: isClockStopped() && visitStep(props.rehearsal.step) }
    notes.value = countNotes()
    // A sample save (the step page's own Next) is a step action; listenAnswers clears the marker.
    stopListening = listenAnswers(null, undefined, (all) => {
        answers.value = all
        clock.value = clockStepAction(clock.value)
    })
    timer = window.setInterval(tick, 1000)
})

onUnmounted(() => {
    setSecureAddressOverride(null)
    setDeviceModeOverride(null)
    stopListening()
    if (timer) window.clearInterval(timer)
})
</script>

<template>
    <Head :title="pageTitle" />
    <div class="w-full" :class="{ 'srh-freeze': rehearsal.freeze }" :data-rehearsal-step="rehearsal.step">
        <RehearsalBar
            :rehearsal="rehearsal"
            :choices="choices"
            :note-count="notes"
            :notes-open="notesOpen"
            @go="go"
            @reset="resetAll"
            @toggle-notes="notesOpen = !notesOpen"
        />

        <div v-if="notesOpen && rehearsal.step" class="mx-auto max-w-3xl px-3 pt-3">
            <RehearsalNotes
                :step="rehearsal.step"
                :title="stepTitle"
                :variant="rehearsal.variant"
                :device="rehearsal.device"
                :state="rehearsal.state"
                @close="notesOpen = false"
                @changed="notes = $event"
            />
        </div>

        <div class="px-3 py-4">
            <h1 v-if="rehearsal.view === 'all'" class="mb-4 text-xl font-semibold text-gov-fg">{{ t('c_rehearsal.sheet_title') }}</h1>
            <RehearsalSheet
                :entries="entries"
                :answers="answers"
                :task="task"
                :frame="rehearsal.device"
                @jump="jump"
                @halt="go({ state: 'halted' })"
                @resume="go({ state: 'running' })"
            />
            <p v-if="rehearsal.view !== 'all' && !rehearsal.next_url" class="mt-4 text-center text-gov-fg-muted">{{ t('c_rehearsal.last_step') }}</p>
        </div>
    </div>
</template>

<style>
/* The bar sticks from 64rem on (RehearsalBar.vue): a control that takes the focus stops below it. */
@media (min-width: 64rem) {
    html:has(.srh-bar) { scroll-padding-block-start: 12rem; }
}
.srh-freeze,
.srh-freeze * {
    caret-color: transparent !important;
    animation-play-state: paused !important;
    transition: none !important;
}
</style>
