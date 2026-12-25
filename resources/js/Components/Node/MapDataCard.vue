<script>
import { sizeText, clockText, BASELINE_REASONS } from '@/Components/Setup/DownloadsCard.vue';
import { hostOf } from '@/lib/hostOf.js';

/** The states of a run that is still going (BaselineFetch::RUNNING). */
export const ACTIVE = ['listed', 'fetching', 'fetched', 'loading'];

/** The reasons of MapFilesKeeper that have a sentence of their own (c_mapserve.box_<reason>). */
export const WHY = ['stopped', 'satellite', 'chosen', 'raw', 'no_space', 'load_failed'];

/**
 * The one line about the files on this box, as [mark, colour, catalogue key, values].
 * The page never invents progress: every number comes from the box.
 */
export function stateLine(s) {
    const f = s.fetch || {};
    const from = f.source_node?.name || hostOf(f.source_url || '');
    if (ACTIVE.includes(f.state)) {
        return ['clock', 'warn', f.state === 'fetched' || f.state === 'loading' ? 'box_loading' : from ? 'box_coming_from' : 'box_coming', { box: from }];
    }
    if (s.damaged) return ['alert-triangle', 'warn', 'box_damaged', { file: s.damaged }];
    if (WHY.includes(s.why)) return ['info', 'muted', 'box_' + s.why, {}];
    if (s.why === 'files' || s.why === 'load') {
        return s.look?.result ? ['clock', 'warn', s.look.result === 'no_space' ? 'box_no_space' : 'box_nobody', {}] : ['clock', 'warn', 'box_looking', {}];
    }
    if (s.held && !s.loaded) return ['info', 'muted', 'box_files_here', {}];
    return null;
}

/** Percent of the bytes here, or null when the size is not known. */
export function percentOf(f) {
    return f && f.bytes_total > 0 ? Math.min(100, Math.floor((f.bytes_done / f.bytes_total) * 100)) : null;
}

/** Is something under way that the page follows? */
export function isMoving(s) {
    return ACTIVE.includes(s?.fetch?.state) || ['queued', 'running'].includes(s?.share?.check?.state) || ['files', 'load'].includes(s?.why);
}

/** The catalogue key of the problem of the last run, or null. A stop by the owner is no problem. */
export function problemOf(s) {
    const f = s?.fetch || {};
    if (f.state !== 'failed' || !f.error || f.error === 'stopped' || s.held) return null;
    return 'reason_' + (BASELINE_REASONS.includes(f.error) ? f.error : 'other');
}
</script>

<script setup>
/**
 * W-0779, W-0793 - the map data and the communities of Earth on the page Tools to add: what this
 * box holds, getting the files from another box, letting other boxes get them here, and the address
 * they come from. Everyone reads the state. The owner of the box changes it.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    /** A state for a test or a sample. Null: the card reads it from the box. */
    initial: { type: Object, default: null },
});
const { t } = useI18n({ useScope: 'global' });
const lf = useLocaleFormat();
const tm = (key, values) => t('c_mapserve.' + key, values || {});

const state = ref(props.initial);
const failed = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const form = reactive({ url: '', sha256: '' });
const fieldErrors = ref({});
let timer = null;

const line = computed(() => (state.value ? stateLine(state.value) : null));
const percent = computed(() => (ACTIVE.includes(state.value?.fetch?.state) ? percentOf(state.value.fetch) : null));
const problem = computed(() => problemOf(state.value));
const running = computed(() => ACTIVE.includes(state.value?.fetch?.state));
const check = computed(() => state.value?.share?.check || {});
const checking = computed(() => ['queued', 'running'].includes(check.value.state));
const mayGet = computed(() => state.value?.can && !running.value && !(state.value.held && state.value.loaded && !state.value.damaged));

function take(next) {
    state.value = next;
    if (next.choices && !form.touched) {
        form.url = next.choices.url || '';
        form.sha256 = next.choices.sha256 || '';
    }
    clearTimeout(timer);
    if (isMoving(next)) timer = setTimeout(load, 5000);
}

async function load() {
    try {
        const r = await fetch('/node/map-data/data', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error(String(r.status));
        failed.value = false;
        take(await r.json());
    } catch {
        failed.value = true;
        clearTimeout(timer);
        timer = setTimeout(load, 15000);
    }
}

async function send(url, method, body, done) {
    busy.value = true;
    error.value = '';
    notice.value = '';
    fieldErrors.value = {};
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) {
            fieldErrors.value = j.errors || {};
            throw new Error(j.message || t('c_personal.failed'));
        }
        take(j);
        if (j.message) error.value = j.message;
        else notice.value = typeof done === 'function' ? done(j) : done;
        return true;
    } catch (e) {
        error.value = e.message;
        return false;
    } finally {
        busy.value = false;
    }
}

const getNow = () => send('/node/map-data/get', 'POST', {}, tm('box_asked'));
const stop = () => send('/node/map-data/stop', 'POST', {}, t('c_mapserve.stopped'));
const checkFiles = () => send('/node/map-data/check', 'POST', {}, tm('box_check_started'));
const choose = (key, on) => send('/node/map-data', 'PUT', { [key]: on }, tm('box_saved'));
async function saveAddress() {
    const ok = await send('/node/map-data', 'PUT', { url: form.url, sha256: form.sha256 },
        (j) => tm(j.answers === null ? 'box_address_empty' : j.answers ? 'box_address_answers' : 'box_address_silent'));
    if (ok) form.touched = false;
}
async function copyAddress() {
    try {
        await navigator.clipboard.writeText(state.value.share.address);
        notice.value = tm('box_copied');
    } catch {
        error.value = tm('box_copy_by_hand');
    }
}

onMounted(() => { if (!props.initial) load(); else take(props.initial); });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <FrameCard id="map-data" :title="tm('box_title')" mark="globe" space="box" data-map-data-card>
        <p>{{ tm('box_what') }}</p>
        <p v-if="!state && !failed" role="status" class="frame-row-s">{{ tm('box_reading') }}</p>
        <p v-if="failed" role="alert" class="frame-row-s">{{ tm('box_no_answer') }}</p>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>

        <template v-if="state">
            <p v-if="!state.ready" class="frame-row-s">{{ tm('reason_not_ready') }}</p>
            <template v-else>
                <p class="bx-chips">
                    <span class="frame-chip" :class="state.loaded ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="state.loaded ? 'check' : 'minus'" size="sm" />{{ tm(state.loaded ? 'box_loaded' : 'box_not_loaded') }}</span>
                    <span class="frame-chip" :class="state.held ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="state.held ? 'check' : 'minus'" size="sm" />{{ state.held ? tm('box_held', { size: sizeText(state.held.bytes), files: lf.number(state.held.files), count: lf.number(state.held.files) }) : tm('box_not_held') }}</span>
                    <span v-if="state.share.open" class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ tm('box_open') }}</span>
                </p>

                <p v-if="line" role="status" :data-line="line[2]"><Icon :name="line[0]" size="sm" /> {{ tm(line[2], line[3]) }}</p>
                <template v-if="percent !== null">
                    <div class="frame-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="percent" :aria-label="tm('box_bar')"><span :style="{ inlineSize: percent + '%' }"></span></div>
                    <p class="frame-row-s">
                        {{ tm('box_amount', { done: sizeText(state.fetch.bytes_done), total: sizeText(state.fetch.bytes_total) }) }}
                        <template v-if="state.fetch.state === 'fetching' && state.fetch.eta_seconds !== null"> {{ t('c_setupdata.dl_left', { time: clockText(state.fetch.eta_seconds) }) }}</template>
                    </p>
                </template>
                <p v-if="state.fetch.state === 'loading' && state.fetch.load" class="frame-row-s">{{ tm('load_progress', { loaded: state.fetch.load.loaded, indexed: state.fetch.load.indexed, total: state.fetch.load.tables_total }) }}</p>
                <p v-if="problem" class="frame-row-s" data-problem><Icon name="alert-triangle" size="sm" /> {{ tm(problem) }}</p>
                <p v-if="mayGet && state.choices?.found" class="frame-row-s">{{ tm('box_size_first', { size: sizeText(state.choices.found.bytes) }) }}</p>

                <div v-if="state.can" class="wz-actions">
                    <Btn v-if="mayGet" variant="primary" :disabled="busy" data-get @click="getNow"><Icon name="arrow-down" size="sm" />{{ tm(state.damaged ? 'box_repair' : state.fetch.state === 'failed' ? 'box_go_on' : 'box_get') }}</Btn>
                    <Btn v-if="running" variant="secondary" :disabled="busy" data-stop @click="stop"><Icon name="stop" size="sm" />{{ tm('stop') }}</Btn>
                </div>
                <p v-else class="frame-row-s"><Icon name="lock" size="sm" /> {{ tm('box_owner_only') }}</p>
                <FlowStart surface="node.bundles" flow="map-data" variant="secondary" :may="state.can" :label="t('c_flow_box.md_launch')" />

                <template v-if="state.can">
                    <details class="bx-more" :open="state.share.on || checking">
                        <summary>{{ tm('box_share_h') }}</summary>
                        <p>{{ tm('box_share_what') }}</p>
                        <CheckboxField :model-value="state.share.on" :disabled="busy || (!state.held && !state.share.on)" data-share @update:model-value="(on) => choose('share', on)">{{ tm('box_share_on') }}</CheckboxField>
                        <p v-if="!state.held" class="frame-row-s">{{ tm('box_share_no_files') }}</p>
                        <template v-if="checking">
                            <p role="status">{{ check.state === 'queued' ? tm('box_check_waits') : tm('box_check_runs', { done: check.done, total: check.total }) }}</p>
                            <div class="frame-bar" role="progressbar" aria-valuemin="0" :aria-valuemax="check.total" :aria-valuenow="check.done" :aria-label="tm('box_check_bar')"><span :style="{ inlineSize: (check.total ? Math.floor(check.done / check.total * 100) : 0) + '%' }"></span></div>
                        </template>
                        <p v-else-if="check.state === 'failed'" class="frame-row-s"><Icon name="alert-triangle" size="sm" /> {{ check.file ? tm('box_check_bad', { file: check.file }) : tm('box_check_failed') }}</p>
                        <p v-else-if="state.share.published" class="frame-row-s">{{ tm('box_checked', { when: lf.dateTime(state.share.published.at), size: sizeText(state.share.published.bytes) }) }}</p>
                        <div v-if="state.share.open" class="wz-copy">
                            <span class="wz-copy-label">{{ tm('box_address_h') }}</span>
                            <div v-if="state.share.address" class="wz-copy-row"><code dir="ltr">{{ state.share.address }}</code><Btn variant="secondary" size="sm" @click="copyAddress">{{ tm('box_copy') }}</Btn></div>
                            <p v-else class="frame-row-s">{{ tm('box_no_address') }} <a href="/node/reach">{{ tm('box_no_address_link') }}</a></p>
                            <p class="frame-row-s">{{ tm('box_speed', { speed: sizeText(state.share.rate_bytes) }) }}</p>
                        </div>
                        <div v-if="state.held" class="wz-actions"><Btn variant="ghost" :disabled="busy" @click="checkFiles">{{ tm('box_check_again') }}</Btn></div>
                    </details>

                    <details v-if="state.choices" class="bx-more">
                        <summary>{{ tm('box_from_h') }}</summary>
                        <p>{{ tm('box_from_what') }}</p>
                        <CheckboxField :model-value="state.choices.auto" :disabled="busy" @update:model-value="(on) => choose('auto', on)">{{ tm('box_auto') }}</CheckboxField>
                        <CheckboxField v-if="state.loaded" :model-value="state.choices.keep_files" :disabled="busy" @update:model-value="(on) => choose('keep_files', on)">{{ tm('box_keep') }}</CheckboxField>
                        <form class="wz-form" @submit.prevent="saveAddress" @input="form.touched = true">
                            <Field :label="tm('box_url')" :hint="state.choices.file_url ? tm('box_url_file', { url: state.choices.file_url }) : tm('box_url_hint')" :error="fieldErrors.url?.[0]">
                                <template #control="{ id, describedBy, invalid }"><input :id="id" v-model="form.url" :aria-describedby="describedBy" :aria-invalid="invalid ? 'true' : undefined" class="field-input" type="url" inputmode="url" dir="ltr" maxlength="300" autocomplete="off" spellcheck="false"></template>
                            </Field>
                            <Field :label="tm('box_sha')" :hint="tm('box_sha_hint')" :error="fieldErrors.sha256?.[0]">
                                <template #control="{ id, describedBy, invalid }"><input :id="id" v-model="form.sha256" :aria-describedby="describedBy" :aria-invalid="invalid ? 'true' : undefined" class="field-input" dir="ltr" maxlength="64" autocomplete="off" spellcheck="false"></template>
                            </Field>
                            <div class="wz-actions"><Btn type="submit" variant="secondary" :disabled="busy">{{ tm('box_save') }}</Btn></div>
                        </form>
                    </details>
                </template>
            </template>
        </template>
    </FrameCard>
</template>
