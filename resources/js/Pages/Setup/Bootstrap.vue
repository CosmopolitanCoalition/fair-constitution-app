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
 *
 * Lane R5b: one act in the first-start pattern (Setup/StepFrame). The state of the database is a
 * mark and a word; the names of the pending updates are not shown, only their count. What the
 * update wrote stays in a fold for the operator who looks into a problem.
 */
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import { csrfFetch } from '@/lib/csrf'
import StepFrame from '@/Components/Setup/StepFrame.vue'
import Btn from '@/Components/Ui/Btn.vue'
import Icon from '@/Components/Ui/Icon.vue'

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

const isFreshInstall = computed(() => status.value.schema_state === 'uninitialised')
const schemaCardOk   = computed(() => status.value.schema_state === 'up_to_date')
</script>

<template>
    <StepFrame :title="t('c_setup.bootstrap.page_title', 'Set up this node')">
        <template #lede>{{ t('c_boxpages.bs_lede') }}</template>

        <h2 class="bx-h3">{{ t('c_boxpages.bs_db') }}</h2>
        <p class="bx-chips">
            <span v-if="schemaCardOk" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_boxpages.bs_ready') }}</span>
            <span v-else class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_boxpages.bs_needed') }}</span>
        </p>
        <p>{{ isFreshInstall ? t('c_boxpages.bs_fresh') : schemaCardOk ? t('c_boxpages.bs_current') : t('c_boxpages.bs_pending', { n: status.pending_count }) }}</p>

        <div v-if="status.etl_running" class="wz-msg"><Icon name="clock" size="sm" /><p>{{ t('c_boxpages.bs_busy') }}</p></div>
        <div v-if="submittingMigration" role="status" class="wz-msg"><Icon name="clock" size="sm" /><p>{{ isFreshInstall ? t('c_setup.bootstrap.btn_setting_up', 'Setting up…') : t('c_setup.bootstrap.btn_applying', 'Applying…') }}</p></div>

        <details v-if="migrationOutput" class="bx-more">
            <summary>{{ t('c_boxpages.bs_output') }}</summary>
            <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="bx-pre">{{ migrationOutput }}</pre>
        </details>

        <template #next>
            <Btn v-if="!schemaCardOk" variant="primary" :disabled="submittingMigration || status.etl_running" @click="runMigrations">
                {{ isFreshInstall ? t('c_setup.bootstrap.btn_setup_db', 'Set up the database') : t('c_setup.bootstrap.btn_apply_updates', 'Apply schema updates') }}
            </Btn>
            <Btn v-else variant="primary" @click="continueToFork">{{ t('c_boxpages.st_continue') }}<Icon name="chevron-right" size="sm" /></Btn>
        </template>
    </StepFrame>
</template>
