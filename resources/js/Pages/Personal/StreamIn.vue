<script setup>
/**
 * Send a stream from another tool. The person chooses the accounts it goes to and presses start.
 * The page then shows the server address and the stream key to paste into OBS, another streaming
 * tool, or another node. The key is shown once. Below it: the person's running broadcasts with an
 * end button, and the recent ones.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ ready: Boolean, accounts: Array, push_to: String, running: Array, recent: Array });
const { t } = useI18n();
const state = ref({ ready: props.ready, accounts: props.accounts, push_to: props.push_to, running: props.running, recent: props.recent });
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
    return Number.isNaN(d.getTime()) ? String(s) : d.toLocaleString();
}
const places = b => [...b.targets.map(x => x.name), ...(b.on_node ? [t('c_personal.pbr_this_node')] : [])].join(' · ');
const stateWord = b => (b.status === 'live' ? t('c_personal.pbr_state_live') : b.source === 'push' ? t('c_personal.pbr_state_waiting') : t('c_personal.pbr_state_starting'));
const endedWord = b => (['owner', 'host', 'operator', 'call'].includes(b.ended_by) ? t(`c_personal.pbr_ended_by_${b.ended_by}`) : '');

onMounted(() => { poll = setInterval(load, 5000); });
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <SettingsShell current="services" :title="t('c_personal.pbr_title')">
        <template #intro>{{ t('c_personal.pbr_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="settings-notice settings-notice--error">{{ t('c_personal.pbr_not_ready') }}</p>

        <!-- The key of the broadcast just started. Shown until the page closes or the broadcast ends. -->
        <section v-if="fresh" class="app-setting-card settings-tile--open" aria-labelledby="pbr-paste">
            <h3 id="pbr-paste">{{ t('c_personal.pbr_paste_title') }}
                <span class="settings-pill">{{ freshRow ? stateWord(freshRow) : t('c_personal.pbr_state_waiting') }}</span>
            </h3>
            <p><strong>{{ t('c_personal.pbr_once') }}</strong></p>
            <ol class="settings-steps">
                <li>
                    <h4>{{ t('c_personal.pbr_step_open') }}</h4>
                    <p>{{ t('c_personal.pbr_step_open_body') }}</p>
                </li>
                <li>
                    <h4>{{ t('c_personal.pbr_step_server') }}</h4>
                    <div v-if="state.push_to" class="settings-copy"><code>{{ state.push_to }}</code><button type="button" class="btn btn--secondary" @click="copy(state.push_to)">{{ t('c_personal.copy') }}</button></div>
                    <p v-else class="muted">{{ t('c_personal.pbr_no_address') }}</p>
                </li>
                <li>
                    <h4>{{ t('c_personal.pbr_step_key') }}</h4>
                    <div class="settings-copy"><code>{{ fresh.key }}</code><button type="button" class="btn btn--secondary" @click="copy(fresh.key)">{{ t('c_personal.copy') }}</button></div>
                </li>
                <li>
                    <h4>{{ t('c_personal.pbr_step_go') }}</h4>
                    <p>{{ t('c_personal.pbr_step_go_body') }}</p>
                </li>
            </ol>
            <template v-if="fullAddress">
                <p class="muted">{{ t('c_personal.pbr_one_line') }}</p>
                <div class="settings-copy"><code>{{ fullAddress }}</code><button type="button" class="btn btn--secondary" @click="copy(fullAddress)">{{ t('c_personal.copy') }}</button></div>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="pbr-start">
            <h3 id="pbr-start">{{ t('c_personal.pbr_start_title') }}</h3>
            <form @submit.prevent="start">
                <label>{{ t('c_personal.pbr_name') }} <input v-model="title" maxlength="160" :placeholder="t('c_personal.pbr_default_title')"></label>
                <fieldset>
                    <legend>{{ t('c_personal.pbr_where') }}</legend>
                    <label><input v-model="onNode" type="checkbox"> {{ t('c_personal.pbr_on_node') }}</label>
                    <label v-for="a in state.accounts" :key="a.key">
                        <input v-model="chosen" type="checkbox" :value="a.key"> {{ a.name }}<span v-if="a.name !== a.service" class="muted"> · {{ a.service }}</span>
                    </label>
                    <p class="muted">
                        {{ state.accounts.length ? t('c_personal.pbr_more_accounts') : t('c_personal.pbr_no_accounts') }}
                        <Link href="/connections/services">{{ t('c_personal.pbr_connect') }}</Link>
                    </p>
                </fieldset>
                <p class="muted">{{ t('c_personal.pbr_start_note') }}</p>
                <button class="btn btn--primary" :disabled="!canStart">{{ t('c_personal.pbr_start') }}</button>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="pbr-running">
            <h3 id="pbr-running">{{ t('c_personal.pbr_running_title') }}</h3>
            <p v-if="!state.running.length" class="muted">{{ t('c_personal.pbr_running_none') }}</p>
            <ul class="settings-list">
                <li v-for="b in state.running" :key="b.id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ b.title }}</strong> <span class="settings-pill">{{ stateWord(b) }}</span>
                        <br><span class="muted">{{ b.source === 'push' ? t('c_personal.pbr_from_tool') : t('c_personal.pbr_from_room') }} · {{ t('c_personal.pbr_goes_to', { places: places(b) }) }}</span>
                        <br><span class="muted">{{ t('c_personal.pbr_started', { when: when(b.started_at) }) }}</span>
                    </span>
                    <span class="cluster">
                        <a v-if="b.watch_url" class="btn btn--secondary" :href="b.watch_url" target="_blank" rel="noopener">{{ t('c_personal.pbr_watch') }}</a>
                        <button type="button" class="btn btn--ghost" :disabled="busy" @click="end(b)">{{ t('c_personal.pbr_end') }}</button>
                    </span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="pbr-recent">
            <h3 id="pbr-recent">{{ t('c_personal.pbr_recent_title') }}</h3>
            <p v-if="!state.recent.length" class="muted">{{ t('c_personal.pbr_recent_none') }}</p>
            <ul class="settings-list">
                <li v-for="b in state.recent" :key="b.id">
                    <strong>{{ b.title }}</strong>
                    <br><span class="muted">{{ b.source === 'push' ? t('c_personal.pbr_from_tool') : t('c_personal.pbr_from_room') }} · {{ t('c_personal.pbr_went_to', { places: places(b) }) }}</span>
                    <br><span class="muted">{{ t('c_personal.pbr_ran', { from: when(b.started_at), to: when(b.ended_at) }) }}<template v-if="endedWord(b)"> · {{ endedWord(b) }}</template></span>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
