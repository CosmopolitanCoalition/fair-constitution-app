<script setup>
/*
 * Setup flow wave V1 (W-0767, design R2, R3, R5): the steps of the setup rehearsal.
 *
 * Used inside Setup/Rehearsal.vue only; it is not a page of its own. It shows a list of entries
 * in order: one entry for one step, or every step of the variant for 'All steps'. An entry with
 * a target mounts the real page component by name with the sample props the server sent (the
 * prop 'setup' holds mode 'rehearsal', so its saves go to the check address). An entry with a
 * card shows the row of the step list: title, text, choices, and 'Not built yet' or the terminal
 * text. The cards of S4.1, S4.2 and S4.3 show the sample long task (lib/rehearsalClock.js).
 */
import { computed, defineAsyncComponent, h } from 'vue'
import { useI18n } from 'vue-i18n'
import { CLOCK_JUMPS } from '@/lib/rehearsalClock'

const { t } = useI18n()

const props = defineProps({
    entries: { type: Array, required: true },
    task: { type: Object, default: null },
    frame: { type: String, default: null },
})

const emit = defineEmits(['jump', 'halt', 'resume'])

/** Every page component, loaded when it is first shown. */
const pages = import.meta.glob('../**/*.vue')

const CLOCK_STEPS = ['S4.1', 'S4.2', 'S4.3']

const FRAME_WIDTH = { phone: '390px', tablet: '820px', desktop: '1280px', tv: '1920px', car: '1280px' }

const frameStyle = computed(() => (props.frame && FRAME_WIDTH[props.frame] ? { maxWidth: FRAME_WIDTH[props.frame] } : {}))

const cache = new Map()

function pageFor(name) {
    if (!cache.has(name)) {
        const loader = pages[`../${name}.vue`]
        cache.set(name, loader
            ? defineAsyncComponent({ loader, loadingComponent: { render: () => h('p', { class: 'p-4 text-slate-300' }, t('c_rehearsal.loading')) } })
            : null)
    }
    return cache.get(name)
}

function gb(bytes) {
    return (Number(bytes || 0) / (1024 * 1024 * 1024)).toFixed(1)
}

function clockText(seconds) {
    if (seconds === null || seconds === undefined) return '-'
    const s = Math.max(0, Math.round(seconds))
    const hh = Math.floor(s / 3600)
    const mm = String(Math.floor((s % 3600) / 60)).padStart(2, '0')
    const ss = String(s % 60).padStart(2, '0')
    return `${hh}:${mm}:${ss}`
}
</script>

<template>
    <div class="mx-auto w-full" :style="frameStyle">
        <section v-for="entry in entries" :key="entry.id" class="mb-8" :aria-label="t('c_rehearsal.bar_step', { id: entry.id })">
            <template v-if="entry.target">
                <component :is="pageFor(entry.target.component)" v-if="pageFor(entry.target.component)" v-bind="entry.target.props" />
                <p v-else class="p-4 text-red-300">{{ t('c_rehearsal.missing_page', { name: entry.target.component }) }}</p>
            </template>

            <article v-else-if="entry.card" class="rounded border border-slate-700 bg-slate-900 p-4 text-slate-100">
                <p class="text-xs uppercase tracking-wide text-slate-400">{{ entry.card.id }} {{ t(entry.card.stage_key) }}</p>
                <h1 class="mt-1 text-xl font-semibold">{{ t(entry.card.title_key) }}</h1>
                <p class="mt-1 inline-block rounded bg-amber-900/60 px-2 py-0.5 text-xs text-amber-200">
                    {{ entry.card.mark === 'terminal' ? t('c_rehearsal.card_terminal') : t('c_rehearsal.card_not_built') }}
                </p>
                <p class="mt-3">{{ t(entry.card.text_key) }}</p>
                <p class="mt-2 text-sm text-slate-400">
                    {{ t('c_rehearsal.card_kind', { kind: entry.card.kind }) }}.
                    {{ t('c_rehearsal.card_asked', { who: entry.card.asked.join(', ') }) }}.
                    {{ t('c_rehearsal.card_repeat', { repeat: entry.card.repeat }) }}.
                </p>
                <div v-if="entry.card.choice_keys.length" class="mt-3">
                    <h2 class="font-semibold">{{ t('c_rehearsal.card_choices') }}</h2>
                    <ul class="ml-5 list-disc">
                        <li v-for="k in entry.card.choice_keys" :key="k">{{ t(k) }}</li>
                    </ul>
                </div>
                <div v-if="entry.card.terminal" class="mt-3">
                    <h2 class="font-semibold">{{ t('c_rehearsal.card_lines') }}</h2>
                    <pre v-if="Object.keys(entry.card.lines).length" class="mt-1 overflow-x-auto rounded bg-black p-3 font-mono text-xs text-emerald-200"><template v-for="(line, k) in entry.card.lines" :key="k">{{ line }}
</template></pre>
                    <p v-else class="text-slate-400">{{ t('c_rehearsal.card_no_lines') }}</p>
                </div>
            </article>

            <div v-if="task && CLOCK_STEPS.includes(entry.id)" class="mt-3 rounded border border-slate-700 bg-slate-900 p-4 text-slate-100">
                <h2 class="font-semibold">{{ t(task.label) }}</h2>
                <p class="text-sm text-amber-200">{{ t('c_rehearsal.clk_sizes') }}</p>
                <div class="mt-2 h-3 w-full rounded bg-slate-700" role="progressbar" :aria-valuenow="task.percent" aria-valuemin="0" aria-valuemax="100" :aria-label="t(task.label)">
                    <div class="h-3 rounded bg-emerald-500" :style="{ width: task.percent + '%' }"></div>
                </div>
                <p class="mt-1 text-sm">
                    {{ t('c_rehearsal.clk_progress', { done: gb(task.done), total: gb(task.total) }) }}.
                    {{ t('c_rehearsal.st_' + task.state) }}.
                    {{ t('c_rehearsal.clk_elapsed', { t: clockText(task.elapsed_s) }) }}.
                    {{ t('c_rehearsal.clk_eta', { t: clockText(task.eta_s) }) }}.
                </p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <button v-if="task.state === 'running'" type="button" class="rounded border border-slate-600 px-2 py-1" @click="emit('halt')">{{ t('c_rehearsal.clk_halt') }}</button>
                    <button v-else-if="task.state !== 'done'" type="button" class="rounded border border-slate-600 px-2 py-1" @click="emit('resume')">{{ t('c_rehearsal.clk_resume') }}</button>
                    <span>{{ t('c_rehearsal.clk_jump') }}</span>
                    <button v-for="(_, j) in CLOCK_JUMPS" :key="j" type="button" class="rounded border border-slate-600 px-2 py-1" @click="emit('jump', j)">{{ t('c_rehearsal.jump_' + j) }}</button>
                </div>
            </div>
        </section>
    </div>
</template>
