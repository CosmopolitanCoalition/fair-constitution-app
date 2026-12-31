<script setup>
/**
 * Lane home-shares (W-0723): keep your calendar and tasks in step with another node of your own,
 * for example the box in your car. Each link to such a node shows what you allow, a button to
 * catch up now, and the result of the last time. A change made on both nodes during a gap shows a
 * card with both values. Nothing is lost: the card waits until you choose.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ state: Object });
const { t } = useI18n();
const state = ref(props.state || {});
const busy = ref(false), error = ref(''), notice = ref('');

async function call(path, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/own-sync${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { error.value = j.message || t('c_personal.hsh_failed'); return null; }
        if (j.state) state.value = j.state;
        return j;
    } finally { busy.value = false; }
}

const allow = (l, store) => call(`/${l.id}/allow`, { store });
async function runSync(l) {
    const j = await call(`/${l.id}/run`);
    if (j && j.result) notice.value = t('c_personal.hsh_sync_done', { sent: j.result.sent, received: j.result.received, conflicts: j.result.conflicts });
}
const choose = (c, side) => call(`/cards/${c.id}`, { side });
const STORE_KEYS = { calendar: 'c_personal.hsh_store_calendar', tasks: 'c_personal.hsh_store_tasks', contacts: 'c_personal.hsh_store_contacts', notes: 'c_personal.hsh_store_notes', assistant_memory: 'c_personal.hsh_store_memory' };
const storeName = (s) => t(STORE_KEYS[s] || STORE_KEYS.tasks);
// The name of a field in plain words, not the name of its column.
const FIELD_KEYS = {
    title: 'c_personal.hsh_f_title', starts_at: 'c_personal.hsh_f_starts_at', ends_at: 'c_personal.hsh_f_ends_at', all_day: 'c_personal.hsh_f_all_day',
    location: 'c_personal.hsh_f_location', notes: 'c_personal.hsh_f_notes', status: 'c_personal.hsh_f_status', deleted: 'c_personal.hsh_f_deleted',
    priority: 'c_personal.hsh_f_priority', due_at: 'c_personal.hsh_f_due_at', remind_at: 'c_personal.hsh_f_remind_at',
    completed_at: 'c_personal.hsh_f_completed_at', repeat_rule: 'c_personal.hsh_f_repeat_rule',
};
const fieldName = (f) => (FIELD_KEYS[f] ? t(FIELD_KEYS[f]) : f);
const show = (v) => (v === true ? t('c_personal.hsh_yes') : v === false ? t('c_personal.hsh_no') : v === null || v === '' ? t('c_personal.hsh_empty') : String(v));
</script>

<template>
    <SettingsShell current="own-sync" :title="t('c_personal.hsh_sync_title')">
        <p class="muted">{{ t('c_personal.hsh_sync_intro') }}</p>
        <p v-if="!state.ready" class="settings-notice settings-notice--error">{{ t('c_personal.hsh_not_ready') }}</p>
        <p v-if="error" class="settings-notice settings-notice--error" role="alert">{{ error }}</p>
        <p v-if="notice" aria-live="polite">{{ notice }}</p>

        <section v-if="(state.cards || []).length" class="app-setting-card">
            <h2>{{ t('c_personal.hsh_cards_head') }}</h2>
            <p class="muted">{{ t('c_personal.hsh_cards_note') }}</p>
            <div v-for="c in state.cards" :key="c.id" class="choice">
                <h3>{{ c.title || storeName(c.store) }}</h3>
                <p class="muted">{{ t('c_personal.hsh_card_field', { field: fieldName(c.field) }) }}</p>
                <div class="row">
                    <Btn variant="secondary" :disabled="busy" @click="choose(c, 'here')">{{ t('c_personal.hsh_keep_here') }}: {{ show(c.here) }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="choose(c, 'there')">{{ t('c_personal.hsh_take_there', { node: c.there_name }) }}: {{ show(c.there) }}</Btn>
                </div>
            </div>
        </section>

        <section class="app-setting-card">
            <h2>{{ t('c_personal.hsh_links_head') }}</h2>
            <p v-if="!(state.links || []).length" class="muted">{{ t('c_personal.hsh_no_links') }}</p>
            <div v-for="l in state.links || []" :key="l.id" class="link">
                <h3>{{ l.node }}</h3>
                <p v-if="!l.active" class="muted">{{ t('c_personal.hsh_link_ended') }}</p>
                <template v-else>
                    <p v-for="s in l.can_allow" :key="s">
                        {{ storeName(s) }}:
                        <span v-if="l.allowed.includes(s)">{{ t('c_personal.hsh_allowed') }}</span>
                        <Btn v-else variant="ghost" :disabled="busy" @click="allow(l, s)">{{ t('c_personal.hsh_allow') }}</Btn>
                    </p>
                    <p v-if="!l.can_allow.length" class="muted">{{ t('c_personal.hsh_link_no_scope') }}</p>
                    <Btn variant="primary" :disabled="busy" @click="runSync(l)">{{ t('c_personal.hsh_sync_now') }}</Btn>
                    <p v-if="l.last_result" class="muted">{{ l.last_result }}</p>
                </template>
            </div>
            <p class="muted">{{ t('c_personal.hsh_links_note') }}</p>
        </section>
    </SettingsShell>
</template>

<style scoped>
.row { display: flex; gap: .5rem; flex-wrap: wrap; }
.choice, .link { margin: .75rem 0; }
</style>
