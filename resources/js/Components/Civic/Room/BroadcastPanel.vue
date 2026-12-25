<script setup>
/**
 * Broadcast this room. Shown under the call controls once the person is in the call. The person
 * chooses the accounts to send to, starts, and stops. It also lists other people who are live
 * from the same room; the room's owner can end those.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Radio, Square } from 'lucide-vue-next';
import Btn from '@/Components/Ui/Btn.vue';
import BroadcastScenes from '@/Components/Civic/Room/BroadcastScenes.vue';
import PlaceStates from '@/Components/Civic/Room/PlaceStates.vue'; // work row W-0543
import ScheduledBroadcasts from '@/Components/Civic/Room/ScheduledBroadcasts.vue'; // lane scheduled-stream (W-0645)
import { allowBroadcast, askCohost, broadcast, decideCohost, endBroadcast, endCohost, listBroadcasts, startBroadcast, stopBroadcast, withdrawCohost } from '@/lib/roomBroadcast.js';
import { callPeople, startCallBroadcast } from '@/lib/callBroadcast.js';
import { useSpoken } from '@/lib/spokenAct';
import { LIVE_PART, liveAskStep, liveBroadcastChoice, liveBroadcastStep, liveCohostStep, liveHostStep, pullLine, readLiveAct } from '@/lib/liveRoomActs.js';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    room: { type: String, required: true },
    jurisdictionId: { type: String, default: null }, // set for a public room, empty for a private one
    title: { type: String, default: '' },
    inCall: { type: Boolean, default: false },
    displayNames: { type: Object, default: () => ({}) },
    sharingScreen: { type: Boolean, default: false }, // this display shares its screen, or is about to
    // Work row W-1119: the control bar beside this panel holds the broadcast switch. Each press counts one up and opens the choices.
    ask: { type: Number, default: null },
});

const { t } = useI18n();
const tx = (k, f, p) => t('c_rooms.broadcast.' + k, p ?? {}, f);
const open = ref(false);
const ready = ref(true);
const choices = ref(null);
watch(() => props.ask, async (now) => {
    if (!now) return;
    open.value = true;
    await nextTick();
    choices.value?.querySelector('input')?.focus();
});
const accounts = ref([]);
const live = ref([]);
const refused = ref(false); // the host ended this person's broadcast of this room
const hosting = ref(false);
const refusals = ref([]); // for the host: the people the host refused
// Work row W-0545, between two boxes.
const away = ref(null); // the room is on another box: { id, box, state: none | asked | allowed | refused }
const asks = ref([]); // for the host: people of other boxes who ask, and the ones the host refused
const askProblem = ref(''); // the sentence of the box when a question could not be sent
const chosen = ref([]);
const onNode = ref(true);
const framing = ref('landscape');
const copied = ref(false);
let poll = null;

const mineHere = computed(() => broadcast.info && broadcast.info.room === props.room);
const others = computed(() => live.value.filter((b) => !b.mine && b.room === props.room));
// The box reports the state of each place. The list of live broadcasts holds the newest one.
const mineNow = computed(() => live.value.find((b) => b.id === broadcast.info?.id) ?? broadcast.info);
const problem = computed(() => (broadcast.errorKey ? t(`c_zq_connect.${broadcast.errorKey}`) : broadcast.error));
// Everyone in the room is told when it goes out, whoever started it.
const roomIsOut = computed(() => live.value.some((b) => b.room === props.room) || Boolean(mineHere.value));
// Other people's broadcasts show the kind of place only: the service names and this node.
const placesOf = (b) => listText([...(b.places ?? []), ...(b.on_node ? [t('c_personal.coh_this_node')] : [])]);
const clock = computed(() => {
    const s = broadcast.seconds;
    return [Math.floor(s / 3600), Math.floor(s / 60) % 60, s % 60].map((n) => String(n).padStart(2, '0')).join(':');
});
// In a room on another box, the start waits for the yes of its host.
const awayWaits = computed(() => Boolean(away.value) && away.value.state !== 'allowed');
watch(awayWaits, (waits) => { if (waits) open.value = false; }); // the choices close; the button that opens them is off
const canStart = computed(() => props.inCall && broadcast.phase === 'idle' && !refused.value && !awayWaits.value && (onNode.value || chosen.value.length > 0));

async function load() {
    try {
        const r = await listBroadcasts(props.room, props.jurisdictionId);
        ready.value = r.ready;
        accounts.value = r.accounts;
        live.value = r.live;
        refused.value = Boolean(r.refused);
        refusals.value = r.refusals ?? [];
        hosting.value = Boolean(r.host);
        away.value = r.away ?? null;
        asks.value = r.asks ?? [];
    } catch { /* the list is a courtesy; the next poll tries again */ }
}

// Work row W-1119: the people are read from the call itself (lib/callBroadcast.js), so the picture follows who joins and
// leaves after this page is left too. The same part ends the broadcast when the person leaves the call.
const start = () => startBroadcast({
    room: props.room, jurisdictionId: props.jurisdictionId, title: props.title, accounts: chosen.value, onNode: onNode.value, framing: framing.value, screenWord: t('c_zq_connect.br_screen'),
    participants: callPeople(props.room), nameOf: (id, p) => props.displayNames[id] || p.display_name || id,
}).then(load);
const stop = () => stopBroadcast().then(load);
// Lane scheduled-stream (W-0645): a schedule started this room's broadcast; this browser sends its picture.
const attach = (sch) => {
    if (!props.inCall || broadcast.phase !== 'idle') return;
    startBroadcast({
        room: props.room, jurisdictionId: props.jurisdictionId, existingId: sch.broadcast_id, sceneId: sch.scene_id, screenWord: t('c_zq_connect.br_screen'),
        participants: callPeople(props.room), nameOf: (id, p) => props.displayNames[id] || p.display_name || id,
    }).then(load);
};
// A person of another box is ended through the request of that person, not through a broadcast of this box.
const endOther = (b) => (b.away ? endCohost(b.id) : endBroadcast(b.id)).catch(() => {}).then(load);
const allow = (r) => allowBroadcast(r.id).catch(() => {}).then(load);
// Work row W-0545, between two boxes: the question of the person, and the answer of the host.
const askHost = () => { askProblem.value = ''; return askCohost(props.room).catch((e) => { askProblem.value = e.message; }).then(load); };
const askBack = () => (away.value?.id ? withdrawCohost(away.value.id).catch(() => {}).then(load) : null);
const decide = (a, yes) => decideCohost(a.id, yes).catch(() => {}).then(load);
// The box ended this browser's broadcast: read at once whether the host refused it.
watch(() => broadcast.phase, (now, before) => { if (now === 'idle' && before !== 'idle') load(); });
async function copy(text) {
    await navigator.clipboard?.writeText(text);
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2000);
}

// Operator ruling 2026-12-20: the address other tools pull the stream from shows on request only, and never while this
// display shares its screen. A share that starts takes the line away; it does not come back by itself.
const pullAsked = ref(false);
const pull = computed(() => pullLine({ url: broadcast.info?.pull_url, asked: pullAsked.value, sharing: props.sharingScreen }));
watch(() => [props.sharingScreen, broadcast.info?.id], () => { pullAsked.value = false; }, { flush: 'sync' });

// Work row W-0545: "go live" and "stop the broadcast" by voice, in a person's own room. "Go live" sends the room to the
// places the person confirmed, with the same start and the same checks as the button. With no confirmed place nothing starts.
// Said before the call is joined, it starts when the call is joined.
let liveWaits = null;
async function spokenLive(said) {
    const { act, places } = readLiveAct(said) ?? {};
    if (act === 'go_live') await load();
    if (act === 'ask_live') {
        await load();
        if (liveAskStep(act, away.value)) await askHost();
        return;
    }
    if (act === 'refuse_live' || act === 'allow_live' || act === 'refuse_ask') {
        await load();
        const { end, allow: again } = liveHostStep(act, { others: others.value, refusals: refusals.value });
        const far = liveCohostStep(act, { others: others.value, asks: asks.value });
        for (const id of end) await endOther({ id });
        for (const id of again) await allow({ id });
        for (const id of far.end) await endOther({ id, away: true });
        for (const id of far.allow) await decide({ id }, true);
        for (const id of far.refuse) await decide({ id }, false);
        return;
    }
    const step = liveBroadcastStep(act, { inCall: props.inCall, phase: broadcast.phase, ready: ready.value && !refused.value, mine: Boolean(mineHere.value) });
    if (step === 'wait') { liveWaits = said; return; }
    if (step === 'stop') { liveWaits = null; stop(); return; }
    if (step !== 'start') return;
    const choice = liveBroadcastChoice(places, accounts.value);
    if (!choice) return;
    onNode.value = choice.onNode;
    chosen.value = choice.accounts;
    start();
}
useSpoken(LIVE_PART, spokenLive);
watch(() => props.inCall, (now) => { if (now && liveWaits) { const said = liveWaits; liveWaits = null; spokenLive(said); } });

// While this browser broadcasts, the list is read each 5 seconds, so a place that refuses shows soon.
let beats = 0;
onMounted(() => { startCallBroadcast(); load(); poll = setInterval(() => { beats += 1; if (mineHere.value || away.value?.state === 'asked' || beats % 3 === 0) load(); }, 5000); });
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <div v-if="inCall || others.length || mineHere || refusals.length || asks.length" class="space-y-2 rounded-xl border border-black/10 p-3 text-sm dark:border-white/10">
        <!-- The notice every person in the room sees while the room goes out -->
        <p v-if="roomIsOut" class="flex items-start gap-2 rounded-lg bg-red-600/15 px-3 py-2 font-medium text-gov-fg" role="status">
            <Radio :size="16" class="mt-0.5 shrink-0 text-status-danger" aria-hidden="true" />
            <span>{{ t('c_personal.coh_notice') }} {{ t('c_personal.coh_notice_detail') }}</span>
        </p>
        <!-- Live now, from this browser -->
        <div v-if="mineHere" class="space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <span class="inline-flex items-center gap-1.5 rounded-full bg-red-600 px-2.5 py-1 text-xs font-semibold uppercase tracking-wide text-white">
                    <Radio :size="14" aria-hidden="true" /> {{ broadcast.phase === 'starting' ? tx('starting', 'Starting') : tx('live', 'Live') }}
                </span>
                <span class="tabular-nums text-gov-fg-muted" role="timer">{{ clock }}</span>
                <span class="text-gov-fg-muted">{{ [...broadcast.info.targets.map((x) => x.name), ...(broadcast.info.on_node ? [tx('this_node', 'This node')] : [])].join(' · ') }}</span>
                <Btn variant="danger" class="ms-auto" :disabled="broadcast.phase !== 'live'" @click="stop">
                    <Square :size="14" class="me-1.5 inline" aria-hidden="true" />{{ tx('stop', 'Stop broadcast') }}
                </Btn>
            </div>
            <PlaceStates :broadcast="mineNow" />
            <div class="flex flex-wrap items-center gap-3 text-xs text-gov-fg-muted">
                <label class="inline-flex items-center gap-1.5">{{ tx('layout', 'Picture') }}
                    <select v-model="broadcast.layout" class="form-select rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10">
                        <option value="grid">{{ tx('layout_grid', 'Everyone the same size') }}</option>
                        <option value="speaker">{{ tx('layout_speaker', 'Speaker large') }}</option>
                        <option value="screen">{{ t('c_personal.bsc_layout_screen') }}</option>
                    </select>
                </label>
                <label class="inline-flex items-center gap-1.5"><input v-model="broadcast.muted" type="checkbox" class="rounded" /> {{ tx('mute', 'Sound off in the broadcast') }}</label>
                <template v-if="broadcast.info.watch_url">
                    <a :href="broadcast.info.watch_url" target="_blank" rel="noopener" class="underline">{{ tx('watch_page', 'Open the watch page') }}</a>
                    <button type="button" class="underline" @click="copy(broadcast.info.watch_url)">{{ copied ? tx('copied', 'Copied') : tx('copy_link', 'Copy the watch link') }}</button>
                </template>
            </div>
            <template v-if="pull !== 'hidden'">
                <Btn variant="secondary" size="sm" :pressed="pull === 'line'" @click="pullAsked = !pullAsked">
                    {{ pull === 'line' ? tx('pull_hide', 'Hide the address for other tools') : tx('pull_show', 'Show the address for other tools') }}
                </Btn>
                <p v-if="pull === 'line'" class="text-xs text-gov-fg-muted">{{ tx('pull', 'Other tools can pull this stream from') }} <code class="select-all break-all">{{ broadcast.info.pull_url }}</code></p>
            </template>
        </div>

        <!-- Not live: the start button, then the choices -->
        <template v-else-if="inCall">
            <p v-if="others.length && ready" class="text-xs text-gov-fg-muted">{{ t('c_personal.coh_also') }}</p>
            <!-- Work row W-0545, between two boxes: the room is on another box, and its host decides -->
            <div v-if="away && ready && !refused" class="space-y-2">
                <p class="text-xs text-gov-fg-muted">{{ t('c_personal.coh_away', { box: away.box }) }}</p>
                <div v-if="away.state === 'none'" class="flex flex-wrap items-center gap-2">
                    <Btn variant="secondary" @click="askHost">{{ t('c_personal.coh_ask') }}</Btn>
                </div>
                <div v-else-if="away.state === 'asked'" class="flex flex-wrap items-center gap-2">
                    <p class="text-sm" role="status">{{ t('c_personal.coh_asked') }}</p>
                    <Btn variant="secondary" size="sm" @click="askBack">{{ t('c_personal.coh_ask_back') }}</Btn>
                </div>
                <p v-else-if="away.state === 'allowed'" class="text-sm" role="status">{{ t('c_personal.coh_ask_allowed') }}</p>
                <p v-if="askProblem" class="text-sm text-status-warning" role="alert">{{ askProblem }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Btn v-if="ask === null" variant="secondary" :pressed="open" :disabled="!ready || refused || awayWaits" @click="open = !open">
                    <Radio :size="16" class="me-1.5 inline" aria-hidden="true" />{{ tx('button', 'Broadcast this room') }}
                </Btn>
                <span v-if="!ready" class="text-xs text-gov-fg-muted">{{ tx('not_ready', 'Broadcasting is not set up on this node.') }}</span>
            </div>
            <p v-if="refused" class="text-sm text-status-warning" role="status">{{ t('c_personal.coh_refused') }}</p>
            <form v-if="open && ready && !refused" ref="choices" class="space-y-3" @submit.prevent="start">
                <fieldset class="space-y-1.5">
                    <legend class="font-medium">{{ tx('where', 'Where does it go?') }}</legend>
                    <label class="flex items-center gap-2"><input v-model="onNode" type="checkbox" class="rounded" /> {{ tx('on_node', 'This node. You get a link that anyone can watch.') }}</label>
                    <label v-for="a in accounts" :key="a.key" class="flex items-center gap-2">
                        <input v-model="chosen" type="checkbox" class="rounded" :value="a.key" /> {{ a.name }}<span v-if="a.name !== a.service" class="text-xs text-gov-fg-muted">{{ a.service }}</span>
                    </label>
                    <p class="text-xs text-gov-fg-muted">
                        {{ accounts.length ? tx('more_accounts', 'To add another account:') : tx('no_accounts', 'No streaming account is connected yet.') }}
                        <Link href="/connections/services" class="underline">{{ tx('connect', 'Connect a streaming account') }}</Link>
                    </p>
                </fieldset>
                <fieldset class="flex flex-wrap items-center gap-4">
                    <legend class="font-medium">{{ tx('shape', 'Shape of the picture') }}</legend>
                    <label class="inline-flex items-center gap-1.5"><input v-model="framing" type="radio" value="landscape" /> {{ tx('landscape', 'Wide, for video sites and TV') }}</label>
                    <label class="inline-flex items-center gap-1.5"><input v-model="framing" type="radio" value="portrait" /> {{ tx('portrait', 'Tall, for phones') }}</label>
                </fieldset>
                <Btn variant="primary" type="submit" :disabled="!canStart">{{ tx('go', 'Go live') }}</Btn>
            </form>
        </template>

        <!-- Scenes: layouts, title and name strips, and the person's picture. Set up before going live, switched while live. -->
        <BroadcastScenes v-if="inCall || mineHere" />

        <p v-if="problem && !refused" class="text-sm text-status-warning" role="alert">{{ problem }}</p>

        <!-- Other people live from this room -->
        <ul v-if="others.length" class="space-y-1 text-xs text-gov-fg-muted">
            <li v-for="b in others" :key="b.id" class="flex flex-wrap items-center gap-2">
                <Radio :size="13" class="text-status-danger" aria-hidden="true" />
                <template v-if="b.away">{{ placesOf(b) ? t('c_personal.coh_other_box_to', { name: b.by, box: b.box, places: placesOf(b) }) : t('c_personal.coh_other_box', { name: b.by, box: b.box }) }}</template>
                <template v-else>{{ placesOf(b) ? t('c_personal.coh_other_to', { name: b.by, places: placesOf(b) }) : t('c_personal.coh_other', { name: b.by }) }}</template>
                <a v-if="b.watch_url" :href="b.watch_url" target="_blank" rel="noopener" class="underline">{{ tx('watch', 'Watch') }}</a>
                <Btn v-if="b.can_end" variant="secondary" size="sm" :aria-label="t('c_personal.coh_end_label', { name: b.by })" @click="endOther(b)">{{ t('c_personal.coh_end') }}</Btn>
            </li>
        </ul>
        <p v-if="hosting && others.some((b) => b.can_end)" class="text-xs text-gov-fg-muted">{{ t('c_personal.coh_end_note') }}</p>

        <!-- Work row W-0545, between two boxes: for the host, the people of other boxes who ask, and the ones the host allowed or refused -->
        <div v-if="asks.length" class="space-y-1 text-xs text-gov-fg-muted">
            <p class="font-medium" role="status">{{ t('c_personal.coh_asks_title') }}</p>
            <p>{{ t('c_personal.coh_asks_note') }}</p>
            <ul class="space-y-1">
                <li v-for="a in asks" :key="a.id" class="flex flex-wrap items-center gap-2">
                    {{ a.state === 'refused' ? t('c_personal.coh_ask_refused', { name: a.name, box: a.box }) : a.state === 'allowed' ? t('c_personal.coh_ask_may', { name: a.name, box: a.box }) : t('c_personal.coh_ask_from', { name: a.name, box: a.box }) }}
                    <Btn v-if="a.state !== 'allowed'" variant="secondary" size="sm" :aria-label="t('c_personal.coh_ask_allow_label', { name: a.name })" @click="decide(a, true)">{{ a.state === 'refused' ? t('c_personal.coh_allow') : t('c_personal.coh_ask_allow') }}</Btn>
                    <Btn v-if="a.state !== 'refused'" variant="secondary" size="sm" :aria-label="a.state === 'allowed' ? t('c_personal.coh_ask_stop_label', { name: a.name }) : t('c_personal.coh_ask_refuse_label', { name: a.name })" @click="decide(a, false)">{{ a.state === 'allowed' ? t('c_personal.coh_ask_stop') : t('c_personal.coh_ask_refuse') }}</Btn>
                </li>
            </ul>
        </div>

        <!-- Work row W-0545: for the host, the people whose broadcast the host ended -->
        <div v-if="refusals.length" class="space-y-1 text-xs text-gov-fg-muted">
            <p class="font-medium">{{ t('c_personal.coh_refused_title') }}</p>
            <ul class="space-y-1">
                <li v-for="r in refusals" :key="r.id" class="flex flex-wrap items-center gap-2">
                    {{ r.name }}
                    <Btn variant="secondary" size="sm" :aria-label="t('c_personal.coh_allow_label', { name: r.name })" @click="allow(r)">{{ t('c_personal.coh_allow') }}</Btn>
                </li>
            </ul>
        </div>
    </div>
    <!-- Lane scheduled-stream (W-0645): the next scheduled broadcast of this room, and the person's own schedules -->
    <ScheduledBroadcasts :room="room" :jurisdiction-id="jurisdictionId" :title="title" :accounts="accounts" :in-call="inCall" class="mt-2" @attach="attach" />
</template>
