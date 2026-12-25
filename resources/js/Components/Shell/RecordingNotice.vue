<script setup>
/**
 * Work row W-1119, lane 3: the notice of a recording (lib/recordingNotice.js). It stands in the app shell (DockHost.vue)
 * and on the page of a call guest, so it comes on every page while the call runs.
 *
 *   A recording starts or ends    a line with a tone and a spoken sentence. The person closes the line; the sign in the
 *                                 meeting controls stays as long as the recording runs.
 *   A person joins later          a question before the entry. Join and Do not join are the two answers.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { useCall } from '@/lib/callSession.js';
import { trapFocus } from '@/lib/focusTrap.js';
import { readMeeting, useMeeting } from '@/lib/meetingState.js';
import { askEntry, closeEntry, entry, sayAloud, wasAccepted } from '@/lib/recordingNotice.js';

const { t } = useI18n();
const call = useCall();
const { items } = useMeeting(() => call.session.value);
const item = computed(() => items.value.find((x) => x.key === 'recording') ?? null);
// The state of the box is the truth where this box holds the room; else the word of the call server, which comes at once.
const fact = computed(() => call.voice.roomFacts?.value?.recording === true);
watch(fact, () => { if (call.session.value) void readMeeting(call.session.value.room); });
const recorded = computed(() => !!call.session.value && call.phase.value !== 'idle' && (item.value ? item.value.on === true : fact.value));

const line = ref(null); // null | 'on' | 'off'
const who = computed(() => (item.value?.by ? t('c_dock.rn_on_by', { name: item.value.by }) : t('c_dock.rn_on')));
const watchers = (audience) => (audience === 'members' ? t('c_dock.rn_members') : audience === 'public' ? t('c_dock.rn_public') : '');
const text = computed(() => (line.value === 'on' ? [who.value, watchers(item.value?.audience)].filter(Boolean).join(' ') : t('c_dock.rn_off')));

let shut = null;
function tell(kind) {
    line.value = kind;
    clearTimeout(shut);
    if (kind === 'off') shut = setTimeout(() => { line.value = null; }, 12000);
    sayAloud(kind === 'on' ? t('c_dock.rn_say_on') : t('c_dock.rn_say_off'), kind === 'on');
}
watch(recorded, (now, before) => {
    if (now) { if (!wasAccepted(call.session.value?.room)) tell('on'); } else if (before && call.session.value) tell('off');
    else line.value = null; // the person left the call
}, { immediate: true });

const join = ref(null);
const layer = ref(null);
let before = null;
const question = computed(() => [entry.by ? t('c_dock.rn_on_by', { name: entry.by }) : t('c_dock.rn_on'), watchers(entry.audience), t('c_dock.rn_ask')].filter(Boolean).join(' '));
watch(() => entry.open, async (open) => {
    if (!open) { before?.focus?.(); before = null; return; }
    before = document.activeElement;
    sayAloud(t('c_dock.rn_say_ask'));
    await nextTick();
    join.value?.focus();
});
onMounted(() => call.askBeforeEntry(askEntry));
onBeforeUnmount(() => { clearTimeout(shut); call.askBeforeEntry(null); closeEntry(false); });
</script>

<template>
    <Teleport to="body">
        <div v-if="entry.open" ref="layer" class="rec-ask" role="alertdialog" aria-modal="true" aria-labelledby="rec-ask-title" aria-describedby="rec-ask-text" @keydown="trapFocus($event, layer)" @keydown.esc.stop.prevent="closeEntry(false)">
            <div class="rec-ask__box">
                <h2 id="rec-ask-title"><Icon name="record" size="sm" /> {{ entry.title ? t('c_dock.rn_title_of', { title: entry.title }) : t('c_dock.rn_title') }}</h2>
                <p id="rec-ask-text">{{ question }}</p>
                <div class="rec-ask__row">
                    <button ref="join" type="button" class="btn btn--primary" @click="closeEntry(true)">{{ t('c_dock.rn_join') }}</button>
                    <button type="button" class="btn btn--secondary" @click="closeEntry(false)">{{ t('c_dock.rn_stay_out') }}</button>
                </div>
            </div>
        </div>
        <div v-if="line" class="rec-line" :class="{ 'rec-line--on': line === 'on' }" role="alert">
            <Icon name="record" size="sm" />
            <span>{{ text }}</span>
            <button type="button" class="btn btn--ghost btn--sm" @click="line = null">{{ t('c_dock.dismiss') }}</button>
        </div>
    </Teleport>
</template>

<style scoped>
.rec-ask { position: fixed; inset: 0; z-index: 6000; display: grid; place-items: center; padding: 1rem; background: color-mix(in oklch, var(--cc-black) 60%, transparent); }
.rec-ask__box { background: var(--gov-surface); color: var(--gov-fg); border: 1px solid var(--gov-border); border-radius: .75rem; box-shadow: var(--shadow-lg); padding: 1.25rem; display: grid; gap: .85rem;
    inline-size: min(30rem, 100%); max-block-size: calc(100dvh - 2rem); overflow: auto; }
.rec-ask h2 { margin: 0; font-size: 1.25rem; overflow-wrap: anywhere; }
.rec-ask h2 :deep(svg), .rec-line :deep(svg) { color: var(--status-danger); flex: none; }
.rec-ask p { margin: 0; font-size: 1.05rem; }
.rec-ask__row { display: flex; flex-wrap: wrap; gap: .6rem; }
.rec-ask__row .btn { min-block-size: 2.75rem; }
.rec-line { position: fixed; inset-block-start: calc(var(--frame-head-h, 0rem) + .5rem); inset-inline: .5rem; margin-inline: auto; inline-size: fit-content; max-inline-size: min(44rem, calc(100vw - 1rem)); z-index: 5500;
    display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; background: var(--gov-surface); color: var(--gov-fg); border: 1px solid var(--gov-border); border-radius: .75rem; box-shadow: var(--shadow-lg); padding: .6rem .85rem; font-weight: 600; }
/* The call window and the question of a screen share stand on the inline end (DockHost.vue). The line stays beside them. */
@media (min-width: 60rem) { .rec-line { inset-inline-end: 25.5rem; } }
.rec-line--on { border-color: var(--status-danger); }
.rec-line span { flex: 1 1 14rem; }
:global([data-screen="tv"] .rec-line), :global([data-screen="tv"] .rec-ask p) { font-size: 1.6rem; }
:global([data-screen="tv"] .rec-ask h2) { font-size: 2rem; }
</style>
