<script setup>
/**
 * Lane T1: the bar of the grand tour on the flow page (Pages/Flows/Run.vue with its `tour` prop).
 * It stands at the top of the step area, where the practice banner stands in a practice run.
 *
 * It says that the people and places on screen are samples and that nothing is saved, where the
 * viewer is in the tour (guide n of N, the chapter), and what the tour does on this step. Its
 * controls: skip this guide, go to a guide of a chapter, "the tour answers the check questions"
 * (watch), the microphone for the words next, back, pause and skip, and the way out. Play and
 * Pause, Back and Next are in the bar of the page, always on screen.
 *
 * Every control is a button, a select or a link: a remote, touch, a mouse and a keyboard reach it.
 * The words: the catalogue c_flow_tour; a guide's title is read from its own catalogue.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
    /** The `tour` prop of the page: { flow, index, of, walk, walk_index, walk_of, walks: [{ walk, label }], chapter,
     *  chapters: [{ id, title, flows: [{ id, catalogue, title, plays }] }] }. */
    info: { type: Object, required: true },
    /** The state of the player (flows/tourPlayer.js): { status, doing }. */
    state: { type: Object, required: true },
    watch: { type: Boolean, default: false },
    canListen: { type: Boolean, default: false },
    listening: { type: Boolean, default: false },
    /** False until the viewer has touched the page: a browser plays no sound before that. */
    sound: { type: Boolean, default: true },
})
const emit = defineEmits(['skip', 'go', 'watch', 'listen'])

const { t } = useI18n()
const w = (key, args) => t('c_flow_tour.' + key, args || {})
const chapter = computed(() => (props.info.chapters || []).find((c) => c.id === props.info.chapter) || null)
// Work row W-1029: the branch of the flow that plays, in plain words. A flow with one branch shows none.
const branches = computed(() => ((props.info.walks || []).length > 1 ? props.info.walks : []))
const branch = computed(() => branches.value.find((b) => b.walk === props.info.walk) || null)
const status = computed(() => {
    const s = props.state
    if (s.status === 'playing' && s.doing) return w('st_' + s.doing)
    if (s.status === 'waiting') return w('st_wait_check')
    // Work row W-1022: the summary of the guide shows; the next guide opens on Next or after the time to read.
    if (s.status === 'summary') return w(s.held ? 'st_summary_held' : 'st_summary')
    if (s.status === 'paused' && !props.sound) return w('st_sound')
    return w('st_' + (s.status || 'paused'))
})
</script>

<template>
    <section class="fs-screen ft-bar" :aria-label="w('bar')">
        <p class="ft-banner">{{ w('banner') }}</p>
        <p class="ft-place">
            <span>{{ w('place', { n: info.index + 1, of: info.of }) }}</span>
            <span v-if="chapter">{{ w(chapter.title) }}</span>
        </p>
        <p v-if="branch" class="ft-place" data-tour="branch">
            <span>{{ w('branch_place', { n: info.walk_index + 1, of: info.walk_of }) }}</span>
            <span>{{ w(branch.label) }}</span>
        </p>
        <p class="ft-status" role="status" :data-tour-status="state.status">{{ status }}</p>
        <details class="ft-more">
            <summary class="fs-btn fs-btn--text">{{ w('more') }}</summary>
            <div class="ft-row">
                <button type="button" class="fs-btn fs-btn--ghost" data-tour="skip" @click="emit('skip')">{{ w('skip_flow') }}</button>
                <button type="button" class="fs-btn fs-btn--ghost" role="switch" :aria-checked="watch ? 'true' : 'false'" data-tour="watch"
                        @click="emit('watch', !watch)">{{ w('watch') }}</button>
                <button v-if="canListen" type="button" class="fs-btn fs-btn--ghost" role="switch" :aria-checked="listening ? 'true' : 'false'"
                        data-tour="listen" @click="emit('listen', !listening)">{{ w('listen') }}</button>
            </div>
            <label class="fs-field ft-pick">
                <span class="fs-h2">{{ w('pick') }}</span>
                <select class="fs-inp" :value="info.flow" @change="emit('go', $event.target.value)">
                    <optgroup v-for="c in info.chapters" :key="c.id" :label="w(c.title)">
                        <option v-for="f in c.flows.filter((x) => x.plays)" :key="f.id" :value="f.id">{{ t(f.catalogue + '.' + f.title) }}</option>
                    </optgroup>
                </select>
            </label>
            <label v-if="branches.length" class="fs-field ft-pick">
                <span class="fs-h2">{{ w('branch_pick') }}</span>
                <select class="fs-inp" data-tour="branch-pick" :value="info.walk" @change="emit('go', { flow: info.flow, walk: $event.target.value })">
                    <option v-for="b in branches" :key="b.walk" :value="b.walk">{{ w(b.label) }}</option>
                </select>
            </label>
            <p class="ft-row"><a class="fs-btn fs-btn--text" href="/tour/flows">{{ w('leave') }}</a></p>
        </details>
    </section>
</template>

<style scoped>
/* The colour of the tour banner is the colour of the practice banner (Run.vue, --fs-practice): a tour is practice. */
.ft-bar { flex: none; margin-block: 0 1.25rem; padding: .6rem 1rem; border: 3px solid var(--fs-practice, var(--cc-blue-500)); border-radius: .75rem;
    background: color-mix(in oklch, var(--fs-practice, var(--cc-blue-500)) 16%, var(--gov-bg)); color: var(--gov-fg); }
.ft-banner { margin: 0; font-size: 1.25rem; font-weight: 700; line-height: 1.3; }
.ft-place { margin: .35rem 0 0; display: flex; flex-wrap: wrap; gap: .25rem 1rem; font-weight: 600; }
.ft-status { margin: .35rem 0 0; min-height: 1.5em; }
.ft-more { margin-block-start: .35rem; }
.ft-more > summary { cursor: pointer; display: inline-flex; padding-inline: 0; }
.ft-row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; margin: .5rem 0 0; }
.ft-row .fs-btn { white-space: normal; text-align: start; line-height: 1.2; }
.ft-row .fs-btn[aria-checked='true'] { background: var(--gov-primary); color: var(--gov-primary-fg); }
.ft-pick { display: block; margin: .75rem 0 0; }
:root[data-screen='tv'] .ft-banner { font-size: 1.75rem; }
:root[data-screen='tv'] .ft-place, :root[data-screen='tv'] .ft-status { font-size: 1.25rem; }
</style>
