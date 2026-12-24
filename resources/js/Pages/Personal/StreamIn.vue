<script setup>
/**
 * Send a stream from another tool. The person chooses the accounts it goes to and presses start.
 * The page then shows the server address and the stream key to paste into OBS, another streaming
 * tool, or another node. The key is shown once. Below it: the person's running broadcasts with an
 * end button, and the recent ones.
 * Lane R2: the page sits in the one frame (Household space). Dates follow the reader's locale.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import RepeaterCard from '@/Components/Civic/Room/RepeaterCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import '../../../css/cga/household.css';
import { csrfFetch } from '@/lib/csrf';
import PlaceStates from '@/Components/Civic/Room/PlaceStates.vue'; // work row W-0543
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ ready: Boolean, accounts: Array, push_to: String, repeaters: Object, running: Array, recent: Array });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ ready: props.ready, accounts: props.accounts, push_to: props.push_to, repeaters: props.repeaters, running: props.running, recent: props.recent });
const title = ref('');
const chosen = ref([]);
const onNode = ref(true);
const busy = ref(false), error = ref(''), notice = ref('');
const fresh = ref(null); // { id, key }: the stream key of the broadcast just started. It is not kept after the page closes.
let poll = null;

const canStart = computed(() => state.value.ready && !busy.value && (onNode.value || chosen.value.length > 0));
const freshRow = computed(() => fresh.value && state.value.running.find(b => b.id === fresh.value.id));
const fullAddress = computed(() => (fresh.value && state.value.push_to ? `${state.value.push_to}/${fresh.value.key}` : ''));

async function load() {
    try {
        const r = await fetch('/broadcasts/mine', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) state.value = await r.json();
    } catch { /* the next poll tries again */ }
    // The key belongs to a running broadcast. When that one has ended, the key is of no use.
    if (fresh.value && !state.value.running.some(b => b.id === fresh.value.id)) fresh.value = null;
}

async function send(url, data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data ?? {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function start() {
    const j = await send('/broadcasts', { source: 'push', title: title.value || t('c_personal.pbr_default_title'), accounts: chosen.value, on_node: onNode.value });
    if (!j) return;
    fresh.value = { id: j.broadcast.id, key: `${j.broadcast.id}?token=${j.push_token}` };
    await load();
}

async function end(b) {
    if (!await send(`/broadcasts/${b.id}/stop`)) return;
    notice.value = t('c_personal.pbr_ended_notice');
    await load();
}

async function copy(text) {
    try { await navigator.clipboard.writeText(text); notice.value = t('c_personal.copied'); } catch { error.value = t('c_personal.pbr_copy_failed'); }
}

/** The database gives "2026-12-14 10:00:00+00". Browsers want "2026-12-14T10:00:00+00:00". */
function when(s) {
    if (!s) return '';
    const d = new Date(String(s).replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00'));
    return Number.isNaN(d.getTime()) ? String(s) : localeFmt.dateTime(d);
}
const from = b => (b.source === 'repeat' ? t('c_personal.rbx_from', { box: b.origin }) : b.source === 'push' ? t('c_personal.pbr_from_tool') : t('c_personal.pbr_from_room'));
const through = b => (b.repeater ? ` · ${t('c_personal.rbx_goes_through', { box: b.repeater })}` : '');
const places = b => [...b.targets.map(x => x.name), ...(b.on_node ? [t('c_personal.pbr_this_node')] : [])].join(' · ');
const stateWord = b => (b.status === 'live' ? t('c_personal.pbr_state_live') : b.source !== 'browser' ? t('c_personal.pbr_state_waiting') : t('c_personal.pbr_state_starting'));
const endedWord = b => (['owner', 'host', 'operator', 'call', 'repeater', 'schedule'].includes(b.ended_by) ? t(`c_personal.pbr_ended_by_${b.ended_by}`) : '');

onMounted(() => { poll = setInterval(load, 5000); });
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.pbr_title')" :intro="t('c_personal.pbr_intro')" />
        <FlowStart surface="broadcasts.send" flow="first-broadcast" :label="t('c_flow_keys.fb_launch')" />
        <p class="hh-actions"><Link class="btn btn--ghost btn--sm" href="/broadcasts/rooms"><Icon name="radio" size="sm" />{{ t('c_personal.awr_title') }}</Link></p>
        <HhStatus :notice="notice" :error="error || (!state.ready ? t('c_personal.pbr_not_ready') : '')" />

        <!-- The key of the broadcast just started. Shown until the page closes or the broadcast ends. -->
        <FrameCard v-if="fresh" :title="t('c_personal.pbr_paste_title')">
            <p class="hh-actions">
                <span class="frame-chip" :class="freshRow && freshRow.status === 'live' ? 'frame-chip--ok' : 'frame-chip--info'"><Icon :name="freshRow && freshRow.status === 'live' ? 'radio' : 'pause'" />{{ freshRow ? stateWord(freshRow) : t('c_personal.pbr_state_waiting') }}</span>
            </p>
            <p class="hh-msg hh-msg--ok"><Icon name="key" size="sm" /><strong>{{ t('c_personal.pbr_once') }}</strong></p>
            <ol class="hh-steps">
                <li>
                    <strong>{{ t('c_personal.pbr_step_open') }}</strong>
                    <span class="hh-note">{{ t('c_personal.pbr_step_open_body') }}</span>
                </li>
                <li>
                    <strong>{{ t('c_personal.pbr_step_server') }}</strong>
                    <span v-if="state.push_to" class="pbr-copy"><code>{{ state.push_to }}</code><Btn variant="secondary" @click="copy(state.push_to)"><Icon name="copy" size="sm" />{{ t('c_personal.copy') }}</Btn></span>
                    <span v-else class="hh-note">{{ t('c_personal.pbr_no_address') }}</span>
                </li>
                <li>
                    <strong>{{ t('c_personal.pbr_step_key') }}</strong>
                    <span class="pbr-copy"><code>{{ fresh.key }}</code><Btn variant="secondary" @click="copy(fresh.key)"><Icon name="copy" size="sm" />{{ t('c_personal.copy') }}</Btn></span>
                </li>
                <li>
                    <strong>{{ t('c_personal.pbr_step_go') }}</strong>
                    <span class="hh-note">{{ t('c_personal.pbr_step_go_body') }}</span>
                </li>
            </ol>
            <template v-if="fullAddress">
                <p class="hh-note">{{ t('c_personal.pbr_one_line') }}</p>
                <span class="pbr-copy"><code>{{ fullAddress }}</code><Btn variant="secondary" @click="copy(fullAddress)"><Icon name="copy" size="sm" />{{ t('c_personal.copy') }}</Btn></span>
            </template>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.pbr_start_title')">
                <form class="hh-stack" @submit.prevent="start">
                    <Field :label="t('c_personal.pbr_name')">
                        <template #control="{ id }"><input :id="id" v-model="title" class="field-input" maxlength="160" :placeholder="t('c_personal.pbr_default_title')"></template>
                    </Field>
                    <fieldset class="hh-fieldset">
                        <legend>{{ t('c_personal.pbr_where') }}</legend>
                        <CheckboxField v-model="onNode">{{ t('c_personal.pbr_on_node') }}</CheckboxField>
                        <CheckboxField v-for="a in state.accounts" :key="a.key" :model-value="chosen.includes(a.key)" @update:model-value="on => { chosen = on ? [...chosen, a.key] : chosen.filter(x => x !== a.key); }">
                            {{ a.name }}<span v-if="a.name !== a.service" class="hh-note"> · {{ a.service }}</span>
                        </CheckboxField>
                        <p class="hh-note">
                            {{ state.accounts.length ? t('c_personal.pbr_more_accounts') : t('c_personal.pbr_no_accounts') }}
                            <Link href="/connections/services">{{ t('c_personal.pbr_connect') }}</Link>
                        </p>
                    </fieldset>
                    <p class="hh-note">{{ t('c_personal.pbr_start_note') }}</p>
                    <div class="hh-actions"><Btn type="submit" variant="primary" :disabled="!canStart"><Icon name="radio" />{{ t('c_personal.pbr_start') }}</Btn></div>
                </form>
            </FrameCard>

            <FrameCard :title="t('c_personal.pbr_running_title')">
                <EmptyState v-if="!state.running.length" icon="info" :title="t('c_personal.pbr_running_none')" />
                <ul v-else class="frame-list">
                    <li v-for="b in state.running" :key="b.id" class="frame-row">
                        <span class="hh-lead" aria-hidden="true"><Icon name="radio" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ b.title }}</span>
                            <span class="frame-row-s">{{ from(b) }} · {{ t('c_personal.pbr_goes_to', { places: places(b) }) }}{{ through(b) }}</span>
                            <span class="frame-row-s">{{ t('c_personal.pbr_started', { when: when(b.started_at) }) }}</span>
                            <PlaceStates :broadcast="b" />
                        </span>
                        <span class="frame-chip" :class="b.status === 'live' ? 'frame-chip--ok' : 'frame-chip--info'"><Icon :name="b.status === 'live' ? 'radio' : 'pause'" />{{ stateWord(b) }}</span>
                        <span class="frame-row-end">
                            <a v-if="b.watch_url" class="btn btn--secondary" :href="b.watch_url" target="_blank" rel="noopener">{{ t('c_personal.pbr_watch') }}</a>
                            <Btn variant="danger" :disabled="busy" @click="end(b)"><Icon name="stop" />{{ t('c_personal.pbr_end') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </div>

        <RepeaterCard v-if="state.repeaters && state.repeaters.ready" :repeaters="state.repeaters" @change="r => { state.repeaters = r; }" />

        <FrameCard :title="t('c_personal.pbr_recent_title')">
            <EmptyState v-if="!state.recent.length" icon="clock" :title="t('c_personal.pbr_recent_none')" />
            <ul v-else class="frame-list">
                <li v-for="b in state.recent" :key="b.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ b.title }}</span>
                        <span class="frame-row-s">{{ from(b) }} · {{ t('c_personal.pbr_went_to', { places: places(b) }) }}{{ through(b) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pbr_ran', { from: when(b.started_at), to: when(b.ended_at) }) }}<template v-if="endedWord(b)"> · {{ endedWord(b) }}</template></span>
                    </span>
                </li>
            </ul>
        </FrameCard>
    </div>
</template>

<style scoped>
.hh-steps { margin: 0; padding-inline-start: var(--space-5); display: grid; gap: var(--space-3); }
.hh-steps li { display: grid; gap: var(--space-1); }
.pbr-copy { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.pbr-copy code { overflow-wrap: anywhere; word-break: break-all; font-family: var(--font-mono); min-inline-size: 0; flex: 1 1 12rem; }
</style>
