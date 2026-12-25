<script setup>
/**
 * The first-login step for the assistant, and setup step S1.5 (person step P3, W-0776):
 * getting to know you. One page for both addresses (/node/assistant/start and /setup/walk/S1.5).
 *
 * 'Hi. I can help without an AI model.' Then one question per screen, each with Skip. Each answer
 * shows 'I will remember: ...' with Keep or Skip. The kept answers go to the server in one save
 * through useSetupSubmit (the setup prop); in the rehearsal nothing is saved. The last screen
 * lists what the assistant now knows, with 'Answer the questions again' (the step repeats, design
 * S9.12). 'Not now' on the greeting marks the step skipped (the same address as the 'Finish
 * getting started' bar), so the bar does not come back. Below: try one request, and where to add
 * a model key later.
 *
 * Prop contract of a setup step page: all data arrives through defineProps.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import { MARK_URL } from '@/lib/finishStartedBar.js';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    status: Object,
    finished: Boolean,
    // [{ key, say }]: the label is a text key, 'say' is the phrase the assistant knows.
    examples: { type: Array, default: () => [] },
    // { questions, tiles, memory_on, assistant_set_up, chosen, known }
    interview: { type: Object, default: null },
    // App\Support\SetupRun::props. Absent only on an old page.
    setup: { type: Object, default: null },
});
const { t } = useI18n();
const message = ref('');
const answer = ref(null); // the last reply: { text, mode }
const asking = ref(false), tryError = ref('');
const { busy, error, send } = useSetupSubmit(() => props.setup, t);

const questions = computed(() => props.interview?.questions ?? []);
/* A finished step opens on its last screen. 'Answer the questions again' opens the greeting. */
const again = ref(false);
const done = computed(() => props.finished && !again.value);
const nextUrl = computed(() => props.setup?.next_url || '/workspace');
const rehearsal = computed(() => props.setup?.mode === 'rehearsal');

/* The interview: screen -1 is the greeting, then one screen per question. */
const screen = ref(-1);
const current = computed(() => questions.value[screen.value] ?? null);
const kept = ref({});
const draft = ref({ call: '', household: '', help: [...(props.interview?.chosen ?? [])], day_start: '07:00', quiet_from: '22:00', quiet_until: '07:00' });
const showKnown = ref(false);

function startAgain() {
    kept.value = {};
    showKnown.value = false;
    screen.value = -1;
    again.value = true;
}

/* 'Not now' on the greeting. A real run marks the step skipped, then goes on. The rehearsal and a
 * finished step mark nothing. */
const laterBusy = ref(false), laterError = ref('');
async function later() {
    if (laterBusy.value) return;
    laterError.value = '';
    if (!rehearsal.value && !props.finished) {
        laterBusy.value = true;
        try {
            const r = await csrfFetch(MARK_URL, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ state: 'skipped' }) }, t);
            if (!r.ok) throw new Error('mark');
        } catch {
            laterError.value = t('c_setuppersonal.bar_failed');
            return;
        } finally {
            laterBusy.value = false;
        }
    }
    router.visit(nextUrl.value);
}

const tileText = (id) => t(`c_setuppersonal.tile_${id}`);
function toggleTile(id) {
    const list = draft.value.help;
    draft.value.help = list.includes(id) ? list.filter((x) => x !== id) : [...list, id];
}

/** The line 'I will remember: ...' for the current answer, or '' when there is nothing to keep. */
const preview = computed(() => {
    const d = draft.value;
    switch (current.value) {
        case 'call': return d.call.trim() ? t('c_setuppersonal.remember_call', { name: d.call.trim() }) : '';
        case 'household': return d.household.trim() ? t('c_setuppersonal.remember_household', { people: d.household.trim() }) : '';
        case 'help': return d.help.length ? t('c_setuppersonal.remember_help', { list: listText(d.help.map(tileText)) }) : '';
        case 'day_start': return d.day_start ? t('c_setuppersonal.remember_day_start', { time: d.day_start }) : '';
        case 'quiet': return d.quiet_from && d.quiet_until && d.quiet_from !== d.quiet_until
            ? t('c_setuppersonal.remember_quiet', { from: d.quiet_from, until: d.quiet_until }) : '';
        default: return '';
    }
});

/** The answers kept so far, in the shape the save address reads. */
function body() {
    const out = {};
    for (const [q, value] of Object.entries(kept.value)) {
        if (q === 'quiet') { out.quiet_from = value.from; out.quiet_until = value.until; } else out[q] = value;
    }
    return out;
}

async function next(keep) {
    const q = current.value;
    if (keep && q && preview.value) {
        const d = draft.value;
        kept.value = { ...kept.value, [q]: q === 'quiet' ? { from: d.quiet_from, until: d.quiet_until } : (q === 'help' ? [...d.help] : d[q].trim()) };
    } else if (q) {
        const rest = { ...kept.value };
        delete rest[q];
        kept.value = rest;
    }
    if (screen.value + 1 < questions.value.length) {
        screen.value += 1;
        return;
    }
    // The last question: one save. The page opens again on its last screen. In a run again the
    // address keeps ?run=again, so Continue stays inside the stage.
    const to = props.setup?.mode === 'again' && props.setup?.step ? `/setup/walk/${props.setup.step}?run=again` : null;
    await send(body(), { to });
}

async function ask(text) {
    const said = (text ?? message.value).trim();
    if (!said || asking.value) return;
    message.value = said;
    asking.value = true; tryError.value = '';
    try {
        const r = await csrfFetch('/node/assistant/chat', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ message: said }) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        answer.value = j;
    } catch (e) { tryError.value = e.message; } finally { asking.value = false; }
}
</script>

<template>
    <NodeFrame page="node-assistant-start" :title="t('c_personal.afl_start_title')">
        <template #intro>{{ t('c_personal.afl_start_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <!-- S1.5 getting to know you -->
        <section v-if="interview" class="app-setting-card" aria-labelledby="gtk-title">
            <h3 id="gtk-title">{{ t('c_setuppersonal.gtk_title') }}</h3>
            <p v-if="!interview.assistant_set_up" class="settings-notice" role="status">{{ t('c_setuppersonal.gtk_not_set_up') }}</p>

            <!-- The last screen: what the assistant knows. -->
            <template v-if="done">
                <p>{{ t('c_setuppersonal.gtk_done') }}</p>
                <Btn variant="ghost" @click="showKnown = true">{{ t('c_setuppersonal.gtk_ask_known') }}</Btn>
                <div v-if="showKnown" role="status" aria-live="polite" class="afl-answer">
                    <ul v-if="interview.known.length">
                        <li v-for="(line, i) in interview.known" :key="i">{{ line }}</li>
                    </ul>
                    <p v-else>{{ t('c_setuppersonal.gtk_known_none') }}</p>
                </div>
                <p class="muted">{{ interview.memory_on ? t('c_setuppersonal.gtk_memory_on') : t('c_setuppersonal.gtk_memory_off') }}</p>
                <div class="cluster">
                    <Link :href="nextUrl" class="btn btn--primary">{{ t('c_setuppersonal.gtk_continue') }}</Link>
                    <Btn v-if="!setup?.locked" variant="ghost" @click="startAgain">{{ t('c_setuppersonal.gtk_again') }}</Btn>
                </div>
            </template>

            <!-- The greeting. -->
            <template v-else-if="screen < 0">
                <p>{{ t('c_setuppersonal.gtk_hello') }}</p>
                <p class="muted">{{ t('c_setuppersonal.gtk_count', { n: questions.length }) }}</p>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy || !questions.length" @click="screen = 0">{{ t('c_setuppersonal.gtk_start') }}</Btn>
                    <Btn variant="ghost" :disabled="laterBusy" @click="later">{{ t('c_setuppersonal.gtk_later') }}</Btn>
                </div>
                <p v-if="laterError" role="alert" class="settings-notice settings-notice--error">{{ laterError }}</p>
            </template>

            <!-- One question per screen. -->
            <template v-else>
                <p class="muted">{{ t('c_setuppersonal.gtk_step', { n: screen + 1, of: questions.length }) }}</p>
                <Field v-if="current === 'call'" :label="t('c_setuppersonal.q_call')">
                    <template #control="{ id }"><input :id="id" v-model="draft.call" class="field-input" type="text" maxlength="60" autocomplete="nickname"></template>
                </Field>
                <Field v-else-if="current === 'household'" :label="t('c_setuppersonal.q_household')" :hint="t('c_setuppersonal.q_household_hint')">
                    <template #control="{ id }"><input :id="id" v-model="draft.household" class="field-input" type="text" maxlength="200" autocomplete="off"></template>
                </Field>
                <fieldset v-else-if="current === 'help'" class="gtk-tiles">
                    <legend>{{ t('c_setuppersonal.q_help') }}</legend>
                    <button v-for="tile in interview.tiles" :key="tile" type="button" class="gtk-tile"
                        :aria-pressed="draft.help.includes(tile) ? 'true' : 'false'" @click="toggleTile(tile)">{{ tileText(tile) }}</button>
                </fieldset>
                <Field v-else-if="current === 'day_start'" :label="t('c_setuppersonal.q_day_start')">
                    <template #control="{ id }"><input :id="id" v-model="draft.day_start" class="field-input" type="time"></template>
                </Field>
                <fieldset v-else-if="current === 'quiet'" class="gtk-quiet">
                    <legend>{{ t('c_setuppersonal.q_quiet') }}</legend>
                    <Field :label="t('c_setuppersonal.q_quiet_from')">
                        <template #control="{ id }"><input :id="id" v-model="draft.quiet_from" class="field-input" type="time"></template>
                    </Field>
                    <Field :label="t('c_setuppersonal.q_quiet_until')">
                        <template #control="{ id }"><input :id="id" v-model="draft.quiet_until" class="field-input" type="time"></template>
                    </Field>
                </fieldset>

                <p v-if="preview" class="settings-notice" role="status">{{ t('c_setuppersonal.gtk_remember', { text: preview }) }}</p>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy || !preview" @click="next(true)">{{ t('c_setuppersonal.gtk_keep') }}</Btn>
                    <Btn variant="ghost" :disabled="busy" @click="next(false)">{{ t('c_setuppersonal.gtk_skip') }}</Btn>
                    <Btn v-if="screen > 0" variant="ghost" :disabled="busy" @click="screen -= 1">{{ t('c_setuppersonal.gtk_back') }}</Btn>
                </div>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="afl-what">
            <h3 id="afl-what">{{ t('c_personal.afl_what_title') }}</h3>
            <p>{{ t('c_personal.afl_what_1') }}</p>
            <p>{{ t('c_personal.afl_what_2') }}</p>
            <p v-if="status" class="settings-notice" role="status">
                <template v-if="status.source === 'node'">
                    {{ t('c_personal.afl_status_node') }}
                    <span v-if="status.daily_requests > 0"> {{ t('c_personal.afl_status_daily_fmt', { n: status.daily_requests, used: status.used }) }}</span>
                </template>
                <template v-else>{{ t(`c_personal.afl_status_${status.source}`) }}</template>
            </p>
        </section>

        <section v-if="!rehearsal" class="app-setting-card" aria-labelledby="afl-try">
            <h3 id="afl-try">{{ t('c_personal.afl_try_title') }}</h3>
            <p class="muted">{{ t('c_personal.afl_try_note') }}</p>
            <p v-if="tryError" role="alert" class="settings-notice settings-notice--error">{{ tryError }}</p>
            <div class="cluster">
                <Btn variant="ghost" v-for="e in examples" :key="e.key" :disabled="asking" @click="ask(e.say)">{{ t(e.key) }}</Btn>
            </div>
            <form class="afl-form" @submit.prevent="ask()">
                <Field :label="t('c_personal.afl_try_label')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="message" type="text" maxlength="4000" autocomplete="off"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="asking || !message.trim()">{{ t('c_personal.afl_try_send') }}</Btn>
            </form>
            <div v-if="answer" class="afl-answer" role="status" aria-live="polite">
                <strong>{{ t('c_personal.afl_answer') }}</strong>
                <p>{{ answer.text }}</p>
                <p class="muted">{{ answer.mode === 'model' ? t('c_personal.afl_answer_by_model') : t('c_personal.afl_answer_by_phrase') }}</p>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="afl-own">
            <h3 id="afl-own">{{ t('c_personal.afl_own_title') }}</h3>
            <p>{{ t('c_personal.afl_own_body') }}</p>
            <p><Link href="/connections/services">{{ t('c_personal.afl_own_link') }}</Link></p>
            <p class="muted">{{ t('c_personal.afl_own_anytime') }}</p>
        </section>
    </NodeFrame>
</template>

<style scoped>
.afl-form { display: grid; gap: var(--space-2, 0.5rem); margin-top: var(--space-3, 0.75rem); max-width: 40rem; }
.afl-form label { display: grid; gap: 0.25rem; }
.afl-answer { margin-top: var(--space-3, 0.75rem); padding: var(--space-3, 0.75rem); border: 1px solid var(--border, currentColor); border-radius: 0.5rem; }
.afl-answer p { white-space: pre-wrap; margin: 0.25rem 0 0; }
.gtk-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(10rem, 1fr)); gap: var(--space-2, 0.5rem); border: 0; padding: 0; margin: var(--space-3, 0.75rem) 0; }
.gtk-tiles legend, .gtk-quiet legend { margin-bottom: var(--space-2, 0.5rem); }
.gtk-tile { min-height: 3rem; padding: var(--space-2, 0.5rem); border: 1px solid var(--border, currentColor); border-radius: 0.5rem; background: transparent; color: inherit; text-align: start; }
.gtk-tile[aria-pressed='true'] { outline: 2px solid var(--accent, currentColor); font-weight: 600; }
.gtk-quiet { border: 0; padding: 0; display: grid; gap: var(--space-2, 0.5rem); max-width: 20rem; }
</style>
