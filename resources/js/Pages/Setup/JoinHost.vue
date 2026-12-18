<script setup>
import { computed, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import SyncProgress from '@/Components/Federation/SyncProgress.vue'
import { csrfHeaders } from '@/lib/csrf'

const { t } = useI18n()

// Setup wizard: minimal chrome (header + footer, no sidebar), wide canvas.
defineOptions({
    // ShellV2 (operator, 2026-08-04). Setup ran on the v1 shell with
    // `chrome: 'minimal'`, which is why it had NO bottom command bar and the
    // OLD dev controls: CmdBar and the Dev* panels are ShellV2 components, so
    // a v1 setup page could never receive either. Menus that cannot work yet
    // are locked by MenuNav while instance.setupComplete is false.
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    settings: { type: Object, required: true },
    server_id: { type: String, default: null },
})

const hostUrl = ref('')
const joinKey = ref('')
const submitting = ref(false)
const error = ref(null)
const state = ref(null) // 'ready' | 'syncing' | 'pending_host_approval'
const sync = ref(null)   // <SyncProgress> ref
const finalizing = ref(false)
const syncLifecycle = ref('idle') // mirrors SyncProgress's lifecycle: idle | running | done | failed

// Once a prior attempt has pinned this box as a mirror, RESUME needs no host URL — the server resumes
// the already-pinned host (SetupController isMirror() branch). So after a page reload (hostUrl resets to
// blank) the Resume button must stay live; guarding it on hostUrl would strand the operator on a failed
// drain with a dead button.
const isMirror = computed(() => !!props.settings?.is_mirror)

// ── Auto-discovery ────────────────────────────────────────────────────────────
const discovering = ref(false)
const discoverError = ref(null)
const federations = ref([])
const discovered = ref(false)
const scanLan = ref(false)
const lanCidr = ref('')

// Pre-fill the LAN range from the address you reached this box on. You're on the LAN by IP (e.g.
// http://192.168.1.230:8080), so window.location.hostname is already an address on your subnet — derive
// the /24. This is the reliable way to suggest the range: the old WebRTC local-IP trick is masked by
// mDNS in modern browsers, so a page genuinely cannot read your 192.168.x.x any other way. Falls back to
// blank for localhost / a hostname, where you type it.
onMounted(() => {
    const m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.\d{1,3}$/.exec(window.location.hostname)
    if (!m) return
    const [a, b, c] = [Number(m[1]), Number(m[2]), Number(m[3])]
    const isPrivate = a === 10 || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168)
    if (isPrivate) lanCidr.value = `${a}.${b}.${c}.0/24`
})

async function discover() {
    if (discovering.value) return
    discovering.value = true
    discoverError.value = null
    try {
        const res = await fetch('/api/setup/discover', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ lan: scanLan.value, cidr: scanLan.value ? lanCidr.value.trim() : null }),
        })
        const data = await res.json()
        if (!res.ok) {
            discoverError.value = data.error || data.message || t('c_setup.join_host.err_discovery', 'Discovery failed.')
            return
        }
        federations.value = data.federations || []
        // The front door still returns results even when the LAN range is rejected — surface the range
        // error without hiding the federations that were found.
        discoverError.value = data.lan_error || null
        discovered.value = true
    } catch (e) {
        discoverError.value = e.message || t('c_setup.join_host.err_network', 'Network error')
    } finally {
        discovering.value = false
    }
}

function choose(fed) {
    hostUrl.value = fed.url
}

async function submit() {
    // A fresh join needs a host URL; a resume (already a mirror) does not — the server picks up the
    // pinned host. Never early-return on a blank URL when we are already mirroring.
    if (submitting.value || (!isMirror.value && !hostUrl.value.trim())) return
    submitting.value = true
    error.value = null
    try {
        const res = await fetch('/api/setup/join', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...csrfHeaders() },
            body: JSON.stringify({
                host_url: hostUrl.value.trim(),
                join_key: joinKey.value.trim() || null,
            }),
        })
        const data = await res.json()
        if (!res.ok) {
            error.value = data.error || data.message || t('c_setup.join_host.err_join', 'Join failed.')
            return
        }
        state.value = data.state
        if (data.state === 'ready') {
            router.visit(data.next || '/')
        } else if (data.state === 'syncing') {
            // The seed + drain now runs in the background. Start polling the live progress panel
            // immediately; it auto-finalizes (below) when the corpus catches up.
            sync.value?.start()
        }
    } catch (e) {
        error.value = e.message || t('c_setup.join_host.err_network', 'Network error')
    } finally {
        submitting.value = false
    }
}

// Fired by <SyncProgress> when the background drain catches up (membership LIVE). Re-POST so the
// server stamps setup complete and hands us the next URL — no host_url needed (the server resumes the
// already-pinned mirror).
async function finalize() {
    if (finalizing.value) return
    finalizing.value = true
    try {
        const res = await fetch('/api/setup/join', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ host_url: hostUrl.value.trim() || null, join_key: joinKey.value.trim() || null }),
        })
        const data = await res.json()
        if (res.ok && data.state === 'ready') {
            router.visit(data.next || '/')
        }
    } catch (e) {
        // Leave the panel up — the operator can re-submit to finalize.
    } finally {
        finalizing.value = false
    }
}

// The host-approval instruction carries a live link to the host's /federation
// page. Build the HTML once so the sentence stays one translatable string.
const approvalHtml = computed(() => {
    const base = hostUrl.value.trim().replace(/\/+$/, '')
    const link = base
        ? `<a href="${base}/federation" target="_blank" rel="noopener" class="underline text-[var(--status-warning-fg)] hover:text-gov-fg">${base}/federation</a>`
        : t('c_setup.join_host.approval_its_federation_page', 'its <code>/federation</code> page')
    return t('c_setup.join_host.approval_body', { link })
})
</script>

<template>
    <div class="max-w-2xl mx-auto px-6 py-12 w-full">
        <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setup.join_host.heading', 'Join an existing mesh') }}</h1>
        <p class="text-gov-fg-muted mb-8">
            {{ t('c_setup.join_host.intro', 'Connect this node to a federation already in play. It syncs the whole game — map foundation, constitution, and institutions — and becomes a read-only mirror. There\'s no institution-building: you\'re playing the same game as the rest of the mesh.') }}
        </p>

        <!-- Discover: find a federation with no address up front. -->
        <div class="mb-8 bg-gov-surface border border-gov-border rounded-lg p-5">
            <div class="flex items-center justify-between mb-1">
                <h2 class="text-base font-semibold text-gov-fg">{{ t('c_setup.join_host.find_federation', 'Find a federation') }}</h2>
                <button type="button" :disabled="discovering" @click="discover"
                    class="bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 text-white px-4 py-1.5 rounded text-sm font-semibold">
                    {{ discovering ? t('c_setup.join_host.btn_searching', 'Searching…') : t('c_setup.join_host.btn_discover', 'Discover') }}
                </button>
            </div>
            <p class="text-xs text-gov-fg-subtle mb-3">
                {{ t('c_setup.join_host.discover_help', 'Checks the public front door, and — if you opt in — scans your own local network. No address needed.') }}
            </p>

            <label class="flex items-center gap-2 text-sm text-gov-fg-strong mb-2">
                <input type="checkbox" v-model="scanLan" class="rounded border-gov-border-strong bg-gov-surface-2" />
                {{ t('c_setup.join_host.scan_lan', 'Also scan my local network') }}
            </label>
            <label v-if="scanLan" class="block mb-3">
                <span class="block text-xs text-gov-fg-subtle mb-1">{{ t('c_setup.join_host.lan_range', 'Your LAN range (CIDR)') }}</span>
                <input v-model="lanCidr" type="text" placeholder="192.168.1.0/24"
                    class="w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg text-sm" />
            </label>

            <div v-if="discoverError" class="text-sm text-status-danger mb-2">{{ discoverError }}</div>

            <ul v-if="federations.length" class="space-y-2">
                <li v-for="fed in federations" :key="(fed.server_id || fed.url)"
                    class="flex items-center justify-between gap-3 bg-gov-surface-2 border border-gov-border rounded px-3 py-2">
                    <div class="min-w-0">
                        <div class="text-sm text-gov-fg truncate">{{ fed.name }}</div>
                        <div class="text-xs text-gov-fg-subtle truncate">{{ fed.url }}</div>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <span class="text-[10px] uppercase tracking-wide rounded px-1.5 py-0.5"
                            :class="fed.source === 'lan' ? 'bg-status-info/15 text-status-info' : 'bg-gov-border text-gov-fg-muted'">
                            {{ fed.source === 'lan' ? t('c_setup.join_host.source_lan', 'LAN') : t('c_setup.join_host.source_front_door', 'front door') }}
                        </span>
                        <span v-if="!fed.accepting_joins" class="text-[10px] text-status-warning">{{ t('c_setup.join_host.not_open', 'not open') }}</span>
                        <button type="button" @click="choose(fed)"
                            class="bg-sky-700 hover:bg-sky-600 text-white px-3 py-1 rounded text-xs font-semibold">
                            {{ t('c_setup.join_host.use', 'Use') }}
                        </button>
                    </div>
                </li>
            </ul>
            <p v-else-if="discovered && !discovering" class="text-sm text-gov-fg-subtle">
                {{ t('c_setup.join_host.none_found', 'No federations found. Enter a host URL manually below, or check your network range and try again.') }}
            </p>
        </div>

        <div v-if="server_id" class="mb-6 bg-gov-surface border border-gov-border rounded-lg p-4">
            <div class="text-xs text-gov-fg-subtle uppercase tracking-wide mb-1">{{ t('c_setup.join_host.mesh_id_label', 'This node\'s mesh id (give it to the host)') }}</div>
            <code class="text-status-info text-sm break-all">{{ server_id }}</code>
        </div>

        <label class="block mb-4">
            <span class="block text-sm text-gov-fg-strong mb-1">{{ t('c_setup.join_host.host_url', 'Host URL') }}</span>
            <input v-model="hostUrl" type="url" :placeholder="t('c_setup.join_host.host_url_ph', 'http://192.168.1.202:8081')"
                class="w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg text-sm" />
        </label>

        <label class="block mb-6">
            <span class="block text-sm text-gov-fg-strong mb-1">
                {{ t('c_setup.join_host.join_key', 'Join key') }}
                <span class="text-gov-fg-subtle">{{ t('c_setup.join_host.join_key_optional', '(optional — leave blank to request the host operator\'s approval)') }}</span>
            </span>
            <input v-model="joinKey" type="text" :placeholder="t('c_setup.join_host.join_key_ph', 'handle.secret')"
                class="w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg text-sm" />
        </label>

        <div v-if="error" class="mb-4 text-sm text-status-danger">{{ error }}</div>

        <div v-if="state === 'pending_host_approval'" class="mb-4 rounded border border-status-warning/40 bg-status-warning/15 p-3 text-sm text-status-warning">
            <p class="font-medium">{{ t('c_setup.join_host.approval_title', 'Request sent — the host operator must approve it.') }}</p>
            <p class="mt-1 text-[var(--status-warning-fg)]" v-html="approvalHtml"></p>
        </div>
        <div v-else-if="state === 'syncing'" class="mb-4 text-sm text-status-info">
            {{ t('c_setup.join_host.syncing_body', 'Connected — pulling the corpus in the background. Live progress is shown below; this finishes on its own (and resumes if interrupted). You can leave this page.') }}
        </div>

        <!-- Live seed + drain progress (per-table bars, %/ETA) — the same panel the federation console
             uses. It self-hides when idle, shows progress while the background job runs, and auto-finalizes
             the join the moment the corpus catches up. -->
        <SyncProgress ref="sync" class="mb-4" @done="finalize" @lifecycle="(v) => (syncLifecycle = v)" />

        <!-- While the drain is actively running there is nothing to resume — show a non-actionable
             "Syncing…" (the panel above is the live status). A true pause/stop isn't built: the drain is
             designed to run to completion and resume itself if interrupted. -->
        <button v-if="syncLifecycle === 'running'" type="button" disabled
            class="bg-gray-700 text-gray-300 px-5 py-2 rounded text-sm font-semibold cursor-default">
            {{ t('c_setup.join_host.btn_syncing', 'Syncing…') }}
        </button>
        <button v-else type="button" :disabled="submitting || (!isMirror && !hostUrl.trim())" @click="submit"
            class="bg-sky-600 hover:bg-sky-500 disabled:bg-gray-700 text-white px-5 py-2 rounded text-sm font-semibold">
            {{ submitting ? t('c_setup.join_host.btn_joining', 'Joining…') : (isMirror ? t('c_setup.join_host.btn_resume', 'Resume the sync') : t('c_setup.join_host.btn_join', 'Join the mesh')) }}
        </button>

        <!-- Escape hatch: if the drain claims to be running but looks stuck (e.g. the worker died), let the
             operator re-kick it. Safe — the job is overlap-guarded, so this is a no-op if it really is running,
             and resumes from the cursor if it isn't. -->
        <button v-if="syncLifecycle === 'running' && isMirror" type="button" @click="submit"
            class="mt-2 block text-xs text-status-info hover:text-gov-fg underline">
            {{ t('c_setup.join_host.resume_nudge', 'Not moving? Resume the sync') }}
        </button>
        <p v-else-if="isMirror && state !== 'ready'" class="mt-2 text-xs text-gov-fg-subtle">
            {{ t('c_setup.join_host.already_connected', 'Already connected to a host — this resumes the sync where it left off (no host URL needed).') }}
        </p>
    </div>
</template>
