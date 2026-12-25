<script setup>
/**
 * Lane start-point (S3): bring back a backup (design screen "Pick a backup").
 *
 * 1. The person picks where the backup is:
 *      file       an archive of a backup folder they pick (POST {base}/backups/upload)
 *      folder     a backup folder on this box or on an attached drive (GET {base}/backups?place=folder)
 *      household  the household box: that restore needs the earlier account, so this step ends
 *                 and the engine signs the person in and opens the copies restore (/settings/copies)
 * 2. Each backup shows its date, how many people, households and rows it holds, and its size.
 * 3. "Bring it back" starts the restore as a queued job (POST {base}/restore). This screen reads its
 *    state (GET {base}/restore/{run}) and shows the table and the rows done, batch by batch.
 *    A backup that the key of this box does not open asks for the key of the box that made it.
 *    On a box that has an owner, the person must tick the confirmation: only absent rows are added.
 *
 * Props:   base   the address prefix, default /first-start/start-point
 * Emits:   done   { place: 'household' }  or
 *                 { place: 'file' | 'folder', restored: true, run, backup: { label, made_at, people },
 *                   tables: [{ table, want, read, written, kept }] }
 *          back   when the person goes back to the start point
 * Keys:    arrow keys, Home and End move the choice in each list; every control is a large button.
 */
import { sizeIn } from '@/lib/fileSize.js';
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf'
import { choiceTabIndex, onChoiceKey } from './choiceKeys.js'

const { t, locale } = useI18n()

const props = defineProps({
    base: { type: String, default: '/first-start/start-point' },
})
const emit = defineEmits(['done', 'back'])

const POLL_MS = 1500
const PLACES = ['file', 'folder', 'household']

const place = ref(null)
const loading = ref(false)
const backups = ref([])
const ownerExists = ref(false)
const chosen = ref(null)
const listError = ref(null)
const key = ref('')
const confirmed = ref(false)
const starting = ref(false)
const startError = ref(null)
const run = ref(null)
const state = ref(null)
const fileInput = ref(null)
let timer = null

const ids = computed(() => backups.value.map((b) => b.id))
const backup = computed(() => backups.value.find((b) => b.id === chosen.value) || null)
const needsKey = computed(() => backup.value && !backup.value.key_fits)
const canStart = computed(() => backup.value && !starting.value && (!needsKey.value || key.value.trim()) && (!ownerExists.value || confirmed.value))
const percent = computed(() => {
    const s = state.value
    if (!s || !s.rows_total) return 0
    return Math.min(100, Math.round((s.rows_done / s.rows_total) * 100))
})

function when(iso) {
    if (!iso) return t('c_firststart.restore_no_date')
    const d = new Date(iso)
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString(locale.value)
}

function size(bytes) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB']
    let n = Number(bytes) || 0
    let i = 0
    while (n >= 1024 && i < units.length - 1) { n /= 1024; i++ }
    return sizeIn(n.toFixed(i ? 1 : 0), units[i])
}

async function call(method, path, body, isForm = false) {
    const res = await csrfFetch(props.base + path, {
        method,
        headers: body && !isForm ? { 'Content-Type': 'application/json' } : {},
        body: body ? (isForm ? body : JSON.stringify(body)) : undefined,
    }, t)
    let json = {}
    try { json = await res.json() } catch { json = {} }
    return { ok: res.ok, status: res.status, json }
}

function pickBackup(id) {
    chosen.value = id
}

let loadTimer = null

/** The arrow keys move the choice; the list is read once the choice rests, so each key press sends no request. */
function pickPlace(id) {
    place.value = id
    backups.value = []
    chosen.value = null
    listError.value = null
    clearTimeout(loadTimer)
    if (id === 'household') return
    loadTimer = setTimeout(() => loadPlace(id), 300)
}

async function loadPlace(id) {
    if (place.value !== id) return
    loading.value = true
    try {
        const { ok, status: code, json } = await call('GET', `/backups?place=${id}`)
        if (!ok) {
            listError.value = code === 403 ? 'forbidden' : 'failed'
            return
        }
        backups.value = json.backups || []
        ownerExists.value = !!json.owner_exists
        if (backups.value.length === 1) chosen.value = backups.value[0].id
        if (!backups.value.length && id === 'folder') listError.value = 'none_found'
    } catch {
        listError.value = 'failed'
    } finally {
        loading.value = false
    }
}

async function upload(event) {
    const file = event.target.files?.[0]
    if (!file) return
    loading.value = true
    listError.value = null
    try {
        const form = new FormData()
        form.append('file', file)
        const { ok, status: code, json } = await call('POST', '/backups/upload', form, true)
        if (!ok) {
            listError.value = json.error || (code === 413 || code === 422 ? 'too_large' : 'failed')
            return
        }
        backups.value = [json.backup, ...backups.value.filter((b) => b.id !== json.backup.id)]
        chosen.value = json.backup.id
    } catch {
        listError.value = 'failed'
    } finally {
        loading.value = false
        if (fileInput.value) fileInput.value.value = ''
    }
}

function goOn() {
    if (place.value === 'household') emit('done', { place: 'household' })
}

async function start() {
    if (!canStart.value) return
    starting.value = true
    startError.value = null
    try {
        const body = { backup: backup.value.id }
        if (needsKey.value) body.key = key.value.trim()
        if (ownerExists.value) body.confirm = true
        const { ok, json } = await call('POST', '/restore', body)
        if (!ok) {
            startError.value = json.error || 'failed'
            if (json.error === 'confirm_needed') ownerExists.value = true
            return
        }
        key.value = ''
        run.value = json.run
        state.value = json.state
        watchRun()
    } catch {
        startError.value = 'failed'
    } finally {
        starting.value = false
    }
}

function again() {
    clearTimeout(timer)
    run.value = null
    state.value = null
}

async function refresh() {
    try {
        const { ok, json } = await call('GET', `/restore/${run.value}`)
        if (ok) state.value = json.state
    } catch {
        // The next read tries again.
    }
    watchRun()
}

function watchRun() {
    clearTimeout(timer)
    const s = state.value?.state
    if (s === 'done') {
        emit('done', {
            place: place.value,
            restored: true,
            run: run.value,
            backup: { label: backup.value?.label ?? null, made_at: backup.value?.made_at ?? null, people: backup.value?.people ?? 0 },
            tables: state.value.tables || [],
        })
        return
    }
    if (s === 'queued' || s === 'running') timer = setTimeout(refresh, POLL_MS)
}

onBeforeUnmount(() => { clearTimeout(timer); clearTimeout(loadTimer) })
</script>

<template>
    <section class="fs-step" aria-labelledby="fs-restore-title">
        <p class="fs-kicker">{{ t('c_firststart.kicker') }}</p>
        <h1 id="fs-restore-title" class="fs-title">{{ t('c_firststart.restore_title') }}</h1>

        <template v-if="!run">
            <p id="fs-restore-where" class="fs-lead">{{ t('c_firststart.restore_where') }}</p>
            <div class="fs-choices" role="radiogroup" aria-labelledby="fs-restore-where" @keydown="onChoiceKey($event, PLACES, place, pickPlace)">
                <button
                    v-for="p in PLACES"
                    :key="p"
                    type="button"
                    role="radio"
                    class="fs-choice"
                    :data-choice="p"
                    :aria-checked="place === p ? 'true' : 'false'"
                    :tabindex="choiceTabIndex(p, PLACES, place)"
                    @click="pickPlace(p)"
                >
                    <span class="fs-choice-mark" aria-hidden="true"></span>
                    <span class="fs-choice-text">
                        <span class="fs-choice-title">{{ t('c_firststart.restore_place_' + p + '_title') }}</span>
                        <span class="fs-choice-desc">{{ t('c_firststart.restore_place_' + p + '_desc') }}</span>
                    </span>
                </button>
            </div>

            <div v-if="place === 'file'" class="fs-row">
                <label class="fs-btn">
                    {{ t('c_firststart.restore_pick_file') }}
                    <input ref="fileInput" class="fs-sr" type="file" accept=".tar,.tgz,.gz,.zip" @change="upload">
                </label>
                <span class="fs-hint">{{ t('c_firststart.restore_file_hint') }}</span>
            </div>

            <div v-if="loading" class="fs-panel" role="status">{{ t('c_firststart.restore_looking') }}</div>
            <p v-if="listError" class="fs-panel" role="status">{{ t('c_firststart.restore_error_' + listError) }}</p>

            <template v-if="backups.length">
                <p id="fs-restore-which" class="fs-lead">{{ t('c_firststart.restore_which') }}</p>
                <div class="fs-choices" role="radiogroup" aria-labelledby="fs-restore-which" @keydown="onChoiceKey($event, ids, chosen, pickBackup)">
                    <button
                        v-for="b in backups"
                        :key="b.id"
                        type="button"
                        role="radio"
                        class="fs-choice"
                        :data-choice="b.id"
                        :aria-checked="chosen === b.id ? 'true' : 'false'"
                        :tabindex="choiceTabIndex(b.id, ids, chosen)"
                        @click="pickBackup(b.id)"
                    >
                        <span class="fs-choice-mark" aria-hidden="true"></span>
                        <span class="fs-choice-text">
                            <span class="fs-choice-title">{{ when(b.made_at) }}</span>
                            <span class="fs-choice-desc">
                                {{ t('c_firststart.restore_holds', { people: b.people, count: b.people, households: b.households, rows: b.rows, size: size(b.bytes) }) }}
                            </span>
                        </span>
                    </button>
                </div>
            </template>

            <label v-if="needsKey" class="fs-field">
                <span>{{ t('c_firststart.restore_key_label') }}</span>
                <input v-model="key" class="fs-input" type="text" autocomplete="off" spellcheck="false">
                <small class="fs-hint">{{ t('c_firststart.restore_key_hint') }}</small>
            </label>
            <label v-if="backup && ownerExists" class="fs-check">
                <input v-model="confirmed" type="checkbox">
                <span>{{ t('c_firststart.restore_confirm_owner') }}</span>
            </label>
            <p v-if="startError" class="fs-panel fs-panel-bad" role="alert">{{ t('c_firststart.restore_error_' + startError) }}</p>

            <div class="fs-row">
                <button type="button" class="fs-btn" @click="emit('back')">{{ t('c_firststart.back') }}</button>
                <button data-fs-next v-if="place === 'household'" type="button" class="fs-btn fs-btn-primary" @click="goOn">{{ t('c_firststart.restore_sign_in_first') }}</button>
                <button data-fs-next v-else type="button" class="fs-btn fs-btn-primary" :disabled="!canStart" @click="start">
                    {{ starting ? t('c_firststart.restore_starting') : t('c_firststart.restore_start') }}
                </button>
            </div>
        </template>

        <template v-else>
            <div class="fs-panel" :class="{ 'fs-panel-ok': state?.state === 'done', 'fs-panel-bad': ['failed', 'refused'].includes(state?.state) }" role="status" aria-live="polite">
                <p style="margin: 0 0 var(--space-3)">{{ t('c_firststart.restore_state_' + (state?.state || 'queued')) }}</p>
                <div class="fs-bar" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100" :aria-label="t('c_firststart.restore_progress')">
                    <div class="fs-bar-fill" :style="{ width: percent + '%' }"></div>
                </div>
                <p class="fs-hint" style="margin: var(--space-2) 0 0">
                    {{ t('c_firststart.restore_rows', { done: state?.rows_done || 0, total: state?.rows_total || 0 }) }}
                    <template v-if="state?.table"> · {{ state.table }} · {{ state.line }}</template>
                </p>
            </div>
            <ul v-if="state?.problems?.length" class="fs-list">
                <li v-for="(p, i) in state.problems" :key="i">{{ p }}</li>
            </ul>
            <div v-if="['failed', 'refused'].includes(state?.state)" class="fs-row">
                <button type="button" class="fs-btn" @click="again">{{ t('c_firststart.join_try_again') }}</button>
            </div>
        </template>
    </section>
</template>

<style scoped src="./firstStart.css"></style>
