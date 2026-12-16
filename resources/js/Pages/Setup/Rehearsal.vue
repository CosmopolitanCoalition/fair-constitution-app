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
 * answers and the clock (lib/setupRehearsal.js). The server holds nothing.
 * On mount the page sets the secure address and layout overrides for this page only; it clears
 * them on unmount. freeze=1 stops the clock and hides the caret for pictures.
 */
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import RehearsalBar from '@/Components/Setup/RehearsalBar.vue'
import RehearsalNotes from '@/Components/Setup/RehearsalNotes.vue'
import RehearsalSheet from './RehearsalSheet.vue'
import { setSecureAddressOverride } from '@/lib/installedApp'
import { setDeviceModeOverride } from '@/lib/deviceMode'
import { getClock, listenAnswers, noteCount as countNotes, rehearsalUrl, reset as resetState, setClock } from '@/lib/setupRehearsal'
import { clockState, jumpTo, taskAt } from '@/lib/rehearsalClock'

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

const entries = computed(() => {
    if (props.rehearsal.view === 'all' && Array.isArray(props.sheet)) return props.sheet
    if (!props.rehearsal.step) return []
    return [{ id: props.rehearsal.step, target: props.target, card: props.card }]
})

const notesOpen = ref(false)
const notes = ref(0)
const elapsed = ref(0)
let timer = null
let stopListening = () => {}

const shownState = computed(() => clockState(props.rehearsal.state))
const task = computed(() => taskAt({ elapsedSeconds: elapsed.value, speed: props.rehearsal.speed, state: shownState.value }))

const stepTitle = computed(() => (props.rehearsal.step ? t('c_setupflow.' + props.rehearsal.step.replace('.', '_') + '_title') : ''))

function go(patch) {
    const step = patch.step ?? props.rehearsal.step
    router.visit(rehearsalUrl(step, { ...choices.value, ...patch }))
}

function applyOverrides() {
    setSecureAddressOverride(!!props.rehearsal.secure)
    setDeviceModeOverride(props.rehearsal.device ?? null)
}

function tick() {
    if (props.rehearsal.freeze || shownState.value !== 'running' || task.value.state === 'done') return
    elapsed.value += 1
    setClock(elapsed.value)
}

function jump(name) {
    elapsed.value = jumpTo(name, { speed: props.rehearsal.speed })
    setClock(elapsed.value)
}

function resetAll() {
    elapsed.value = 0
    notesOpen.value = false
    router.visit(resetState())
}

watch(() => [props.rehearsal.secure, props.rehearsal.device], applyOverrides)

onMounted(() => {
    applyOverrides()
    elapsed.value = getClock()
    notes.value = countNotes()
    stopListening = listenAnswers()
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
            <h1 v-if="rehearsal.view === 'all'" class="mb-4 text-xl font-semibold text-white">{{ t('c_rehearsal.sheet_title') }}</h1>
            <RehearsalSheet
                :entries="entries"
                :task="task"
                :frame="rehearsal.device"
                @jump="jump"
                @halt="go({ state: 'halted' })"
                @resume="go({ state: 'running' })"
            />
            <p v-if="rehearsal.view !== 'all' && !rehearsal.next_url" class="mt-4 text-center text-slate-400">{{ t('c_rehearsal.last_step') }}</p>
        </div>
    </div>
</template>

<style>
.srh-freeze,
.srh-freeze * {
    caret-color: transparent !important;
    animation-play-state: paused !important;
    transition: none !important;
}
</style>
