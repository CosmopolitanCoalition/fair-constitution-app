<script setup>
/**
 * Phase M — WordPress-style self-bootstrap page. SCHEMA ONLY.
 *
 * Per the operator's founding-order ruling (2026-07-05): the first question
 * after the code is live is JOIN-or-START, not the operator account. So this
 * page does one job — get the database schema in place — then hands off to the
 * fork (/setup → /setup/mode). The operator account, node address and roles are
 * the operator-setup step that comes AFTER the fork (on the START path).
 *
 * Same page also handles future delta migrations on an existing box.
 */
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import { csrfFetch } from '@/lib/csrf'

const { t } = useI18n()

defineOptions({
    // ShellV2 (operator, 2026-08-04). Setup ran on the v1 shell with
    // `chrome: 'minimal'`, which is why it had NO bottom command bar and the
    // OLD dev controls: CmdBar and the Dev* panels are ShellV2 components, so
    // a v1 setup page could never receive either. Menus that cannot work yet
    // are locked by MenuNav while instance.setupComplete is false.
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    status: { type: Object, required: true },
})

const status = ref(props.status)
const submittingMigration = ref(false)
const migrationOutput     = ref(null)

async function refreshStatus() {
    try {
        const res = await fetch('/api/setup/bootstrap/status', {
            headers:     { 'Accept': 'application/json' },
            credentials: 'same-origin',
        })
        status.value = await res.json()
    } catch (e) {
        // Stale status is acceptable — operator can refresh manually.
    }
}

async function runMigrations() {
    submittingMigration.value = true
    migrationOutput.value     = null
    try {
        const res = await csrfFetch('/api/setup/bootstrap/migrate', { method: 'POST' })
        const data = await res.json().catch(() => ({}))
        migrationOutput.value = data.output || data.error || t('c_setup.bootstrap.unknown_response', 'Unknown response.')
        if (data.status) status.value = data.status
        else await refreshStatus()
    } catch (e) {
        migrationOutput.value = e.message
    } finally {
        submittingMigration.value = false
    }
}

function continueToFork() {
    // /setup routes to the JOIN-or-START fork.
    router.visit('/setup')
}

const schemaCardLabel = computed(() => {
    const s = status.value
    if (s.schema_state === 'uninitialised') {
        return t('c_setup.bootstrap.schema_fresh', 'Fresh database — the complete schema installs in one step.')
    }
    if (s.schema_state === 'pending') {
        return t('c_setup.bootstrap.schema_pending', { count: s.pending_count, plural: s.pending_count === 1 ? '' : 's' })
    }
    return t('c_setup.bootstrap.schema_up_to_date', 'Schema is up to date')
})

const isFreshInstall = computed(() => status.value.schema_state === 'uninitialised')
const schemaCardOk   = computed(() => status.value.schema_state === 'up_to_date')
</script>

<template>
    <Head><title>{{ t('c_setup.bootstrap.page_title', 'Set up this node') }}</title></Head>
    <div class="max-w-3xl mx-auto w-full px-6 py-12 space-y-8">
        <header>
            <h1 class="text-3xl font-bold text-gov-fg">{{ t('c_setup.bootstrap.page_title', 'Set up this node') }}</h1>
            <p class="text-gov-fg-muted mt-2">
                {{ t('c_setup.bootstrap.intro', 'First, set up the database. Then you\'ll choose whether to start a new world or join an existing mesh — and, if you\'re starting fresh, create your operator account.') }}
            </p>
        </header>

        <!-- ─── Schema ─── -->
        <section class="bg-gov-surface border border-gov-border rounded-lg p-6">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-xl font-semibold text-gov-fg">{{ t('c_setup.bootstrap.db_heading', '1 · Database') }}</h2>
                <span v-if="schemaCardOk" class="text-status-success text-sm">{{ t('c_setup.bootstrap.ready', '✓ Ready') }}</span>
                <span v-else class="text-status-warning text-sm">{{ t('c_setup.bootstrap.setup_required', 'Setup required') }}</span>
            </div>

            <p class="text-gov-fg-strong">{{ schemaCardLabel }}</p>

            <!-- Update details are for operators diagnosing an EXISTING box; a fresh install never shows internals. -->
            <div v-if="status.schema_state === 'pending' && status.pending_count > 0" class="mt-3">
                <details class="text-sm text-gov-fg-muted">
                    <summary class="cursor-pointer hover:text-gov-fg select-none">
                        {{ t('c_setup.bootstrap.show_update_details', { count: status.pending_count }) }}
                    </summary>
                    <ul class="mt-2 ml-4 space-y-1 font-mono text-xs">
                        <li v-for="m in status.pending_migrations" :key="m">{{ m }}</li>
                    </ul>
                </details>
            </div>

            <button
                v-if="!schemaCardOk"
                :disabled="submittingMigration || status.etl_running"
                @click="runMigrations"
                class="mt-4 px-4 py-2 bg-blue-600 hover:bg-blue-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md transition"
            >
                {{ submittingMigration
                    ? (isFreshInstall ? t('c_setup.bootstrap.btn_setting_up', 'Setting up…') : t('c_setup.bootstrap.btn_applying', 'Applying…'))
                    : (isFreshInstall ? t('c_setup.bootstrap.btn_setup_db', 'Set up the database') : t('c_setup.bootstrap.btn_apply_updates', 'Apply schema updates')) }}
            </button>

            <p v-if="status.etl_running" class="mt-2 text-xs text-status-warning">
                {{ t('c_setup.bootstrap.etl_disabled', 'Disabled while an ETL run is in progress.') }}
            </p>

            <pre
                v-if="migrationOutput"
                class="mt-4 p-3 bg-black rounded text-xs text-gray-300 overflow-x-auto whitespace-pre-wrap"
            >{{ migrationOutput }}</pre>
        </section>

        <!-- ─── Continue to the fork ─── -->
        <section v-if="schemaCardOk" class="flex justify-end">
            <button
                @click="continueToFork"
                class="px-6 py-3 bg-emerald-700 hover:bg-emerald-600 text-white rounded-md font-semibold transition"
            >
                {{ t('c_setup.bootstrap.continue', 'Continue →') }}
            </button>
        </section>
    </div>
</template>
