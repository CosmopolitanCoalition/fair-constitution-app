<script setup>
/*
 * Setup flow wave V1 (W-0767, design R2, R3, R5): the steps of the setup rehearsal.
 *
 * Used inside Setup/Rehearsal.vue only; it is not a page of its own. It shows a list of entries
 * in order: one entry for one step, or every step of the variant for 'All steps'. An entry with
 * a target mounts the real page component by name with the sample props the server sent (the
 * prop 'setup' holds mode 'rehearsal', so its saves go to the check address). An entry with a
 * card shows the row of the step list: title, text, choices, and 'Not built yet' or the terminal
 * text. S4.1 and S4.2 show the sample long task with its clock controls (lib/rehearsalClock.js).
 * Every other step from stage 4 on shows the Downloads card with the same sample task: sample
 * data only, the real card is built elsewhere. Stage 8 opens when the sample task is done; until
 * then its steps show a line that it waits for the download. An entry with stored sample answers
 * (typed before, then Back) lists them under the page.
 */
import { computed, defineAsyncComponent, h } from 'vue'
import { useI18n } from 'vue-i18n'
import { CLOCK_JUMPS } from '@/lib/rehearsalClock'
import { answerLines, answersFor, showsDownloads, showsSampleTask, stageOpen, wordKey } from '@/lib/setupRehearsal'
import { listText } from '@/lib/listText.js';
import { fixedText } from '@/lib/numberText.js';

const { t, locale } = useI18n()

const props = defineProps({
    entries: { type: Array, required: true },
    /** The stored sample answers by step id (lib/setupRehearsal.js getAnswers). */
    answers: { type: Object, default: () => ({}) },
    task: { type: Object, default: null },
    frame: { type: String, default: null },
})

const emit = defineEmits(['jump', 'halt', 'resume'])

/** Every page component, loaded when it is first shown. The keys start at the project root: a relative
    pattern names the pages of this folder './...', so no Setup page was found. */
const PAGES = '/resources/js/Pages/'
const pages = import.meta.glob('/resources/js/Pages/**/*.vue')

const FRAME_WIDTH = { phone: '390px', tablet: '820px', desktop: '1280px', tv: '1920px', car: '1280px' }

const frameStyle = computed(() => (props.frame && FRAME_WIDTH[props.frame] ? { maxWidth: FRAME_WIDTH[props.frame] } : {}))

const cache = new Map()

function pageFor(name) {
    if (!cache.has(name)) {
        const loader = pages[`${PAGES}${name}.vue`]
        cache.set(name, loader
            ? defineAsyncComponent({ loader, loadingComponent: { render: () => h('p', { class: 'p-4 text-gov-fg-strong' }, t('c_rehearsal.loading')) } })
            : null)
    }
    return cache.get(name)
}

/* One step on the page: its title is the h1. On the sheet of all steps the sheet has the h1. */
const heading = computed(() => (props.entries.length === 1 ? 'h1' : 'h2'))
const titleOf = (id) => t('c_setupflow.' + String(id).replace('.', '_') + '_title')

function typedLines(id) {
    return answerLines(answersFor(id, props.answers), { yes: t('c_rehearsal.typed_yes'), no: t('c_rehearsal.typed_no'), lang: locale?.value })
}

function words(field, values) {
    return listText((Array.isArray(values) ? values : [values]).map((v) => t(wordKey(field, v))))
}

function gb(bytes) {
    return fixedText(Number(bytes || 0) / (1024 * 1024 * 1024), 1)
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
            <div v-if="task && showsDownloads(entry.id)" class="mb-3 rounded border border-gov-border-strong bg-gov-surface p-4 text-gov-fg" data-downloads>
                <h2 class="font-semibold">{{ t('c_rehearsal.dl_title') }}</h2>
                <p class="text-sm text-[var(--status-warning-fg)]">{{ t('c_rehearsal.dl_sample') }}</p>
                <p class="mt-2 text-sm font-semibold">{{ t(task.label) }}</p>
                <div class="mt-1 h-3 w-full rounded bg-slate-700" role="progressbar" :aria-valuenow="task.percent" aria-valuemin="0" aria-valuemax="100" :aria-label="t(task.label)">
                    <div class="h-3 rounded bg-emerald-500" :style="{ width: task.percent + '%' }"></div>
                </div>
                <p class="mt-1 text-sm">
                    {{ t('c_rehearsal.clk_progress', { done: gb(task.done), total: gb(task.total) }) }}.
                    {{ t('c_rehearsal.st_' + task.state) }}.
                    {{ t('c_rehearsal.clk_elapsed', { t: clockText(task.elapsed_s) }) }}.
                    {{ t('c_rehearsal.clk_eta', { t: clockText(task.eta_s) }) }}.
                </p>
                <p v-if="task.state !== 'done'" class="mt-1 text-sm">{{ t('c_rehearsal.dl_go_on') }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <button v-if="task.state === 'running'" type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('halt')">{{ t('c_rehearsal.clk_halt') }}</button>
                    <button v-else-if="task.state !== 'done'" type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('resume')">{{ t('c_rehearsal.clk_resume') }}</button>
                </div>
            </div>

            <article v-if="!stageOpen(entry.id, task)" class="rounded border border-gov-border-strong bg-gov-surface p-4 text-gov-fg" data-stage-waits>
                <p class="text-xs uppercase tracking-wide text-gov-fg-muted">{{ entry.id }}</p>
                <component :is="heading" class="mt-1 text-xl font-semibold">{{ titleOf(entry.id) }}</component>
                <p class="mt-1">{{ t('c_rehearsal.dl_stage8_waits') }}</p>
                <button type="button" class="mt-2 rounded border border-gov-border-strong px-2 py-1 text-sm" @click="emit('jump', 'done')">{{ t('c_rehearsal.dl_jump_done') }}</button>
            </article>

            <template v-else-if="entry.target">
                <component :is="pageFor(entry.target.component)" v-if="pageFor(entry.target.component)" v-bind="entry.target.props" />
                <div v-else class="p-4">
                    <component :is="heading" class="text-xl font-semibold text-gov-fg">{{ titleOf(entry.id) }}</component>
                    <p class="mt-1 text-status-danger">{{ t('c_rehearsal.missing_page', { name: entry.target.component }) }}</p>
                </div>
            </template>

            <article v-else-if="entry.card" class="rounded border border-gov-border-strong bg-gov-surface p-4 text-gov-fg">
                <p class="text-xs uppercase tracking-wide text-gov-fg-muted">{{ entry.card.id }} {{ t(entry.card.stage_key) }}</p>
                <component :is="heading" class="mt-1 text-xl font-semibold">{{ t(entry.card.title_key) }}</component>
                <p class="mt-1 inline-block rounded bg-status-warning/15 px-2 py-0.5 text-xs text-[var(--status-warning-fg)]">
                    {{ entry.card.mark === 'terminal' ? t('c_rehearsal.card_terminal') : t('c_rehearsal.card_not_built') }}
                </p>
                <p class="mt-3">{{ t(entry.card.text_key) }}</p>
                <p class="mt-2 text-sm text-gov-fg-muted">
                    {{ t('c_rehearsal.card_kind', { kind: words('kind', entry.card.kind) }) }}.
                    {{ t('c_rehearsal.card_asked', { who: words('asked', entry.card.asked) }) }}.
                    {{ t('c_rehearsal.card_repeat', { repeat: words('repeat', entry.card.repeat) }) }}.
                </p>
                <div v-if="entry.card.choice_keys.length" class="mt-3">
                    <h2 class="font-semibold">{{ t('c_rehearsal.card_choices') }}</h2>
                    <ul class="ms-5 list-disc">
                        <li v-for="k in entry.card.choice_keys" :key="k">{{ t(k) }}</li>
                    </ul>
                </div>
                <div v-if="entry.card.terminal" class="mt-3">
                    <h2 class="font-semibold">{{ t('c_rehearsal.card_lines') }}</h2>
                    <pre v-if="Object.keys(entry.card.lines).length" class="mt-1 overflow-x-auto rounded bg-black p-3 font-mono text-xs text-emerald-200"><template v-for="(line, k) in entry.card.lines" :key="k">{{ line }}
</template></pre>
                    <p v-else class="text-gov-fg-muted">{{ t('c_rehearsal.card_no_lines') }}</p>
                </div>
            </article>

            <div v-if="stageOpen(entry.id, task) && typedLines(entry.id).length" class="mt-3 rounded border border-gov-border-strong bg-gov-surface p-4 text-gov-fg" data-typed-answers>
                <h2 class="font-semibold">{{ t('c_rehearsal.typed_title') }}</h2>
                <ul class="ms-5 list-disc text-sm">
                    <li v-for="line in typedLines(entry.id)" :key="line.key">{{ t('c_rehearsal.typed_line', { key: line.label, value: line.value }) }}</li>
                </ul>
            </div>

            <div v-if="task && showsSampleTask(entry.id)" class="mt-3 rounded border border-gov-border-strong bg-gov-surface p-4 text-gov-fg">
                <h2 class="font-semibold">{{ t(task.label) }}</h2>
                <p class="text-sm text-[var(--status-warning-fg)]">{{ t('c_rehearsal.clk_sizes') }}</p>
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
                    <button v-if="task.state === 'running'" type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('halt')">{{ t('c_rehearsal.clk_halt') }}</button>
                    <button v-else-if="task.state !== 'done'" type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('resume')">{{ t('c_rehearsal.clk_resume') }}</button>
                    <span>{{ t('c_rehearsal.clk_jump') }}</span>
                    <button v-for="(_, j) in CLOCK_JUMPS" :key="j" type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('jump', j)">{{ t('c_rehearsal.jump_' + j) }}</button>
                </div>
            </div>
        </section>
    </div>
</template>
