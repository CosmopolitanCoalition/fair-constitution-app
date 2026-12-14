<script setup>
/**
 * The page "Who may join" (W-0615). It lists each place this person owns: themselves, their
 * households, the organizations they act for, and the community of this node for an operator.
 * For each one the owner chooses how a new node or person joins: wait for approval by the
 * place's own rule, or accept at once. Every change shows who made it and when.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t } = useI18n();
const state = ref(props.initial || {});
const error = ref(''), notice = ref(''), busy = ref('');

const bodies = computed(() => state.value.bodies || []);
const key = b => `${b.kind}:${b.id || ''}`;
const when = v => (v ? new Date(v).toLocaleString() : '');

// Who decides in each kind of place, in plain words.
function decider(b) {
    if (b.kind === 'household') return t(`c_personal.jap_decider_household_${b.rule || 'head_decides'}`);
    return t(`c_personal.jap_decider_${b.kind}`);
}
function title(b) {
    return b.kind === 'person' ? t('c_personal.jap_body_person') : t(`c_personal.jap_body_${b.kind}`, { name: b.label || '' });
}

async function setMode(b, mode) {
    if (mode === 'open' && !window.confirm(t('c_personal.jap_open_confirm'))) return;
    error.value = ''; notice.value = ''; busy.value = key(b);
    try {
        const r = await csrfFetch('/settings/join-approval', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ kind: b.kind, target_id: b.id, mode }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.jap_failed'));
        state.value = j;
        notice.value = mode === 'open' ? t('c_personal.jap_saved_open') : t('c_personal.jap_saved_approve');
    } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
</script>

<template>
    <SettingsShell current="join-approval" :title="t('c_personal.jap_title')">
        <template #intro>{{ t('c_personal.jap_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="state.ready === false" class="muted">{{ t('c_personal.jap_not_ready') }}</p>

        <template v-else>
            <p class="muted">
                {{ t('c_personal.jap_where_decide') }}
                <Link href="/node/sharing">{{ t('c_personal.jap_where_decide_link') }}</Link>
            </p>
            <section v-for="b in bodies" :key="key(b)" class="app-setting-card" :aria-labelledby="`jap-${key(b)}`">
                <h3 :id="`jap-${key(b)}`">{{ title(b) }}</h3>
                <p>{{ decider(b) }}</p>
                <p>
                    <span class="settings-pill">{{ b.mode === 'open' ? t('c_personal.jap_mode_open') : t('c_personal.jap_mode_approve') }}</span>
                    {{ b.mode === 'open' ? t('c_personal.jap_mode_open_does') : t('c_personal.jap_mode_approve_does') }}
                </p>
                <div class="cluster">
                    <Btn v-if="b.mode === 'open'" variant="primary" :disabled="busy !== ''" @click="setMode(b, 'approve')">{{ t('c_personal.jap_set_approve') }}</Btn>
                    <Btn v-else variant="secondary" :disabled="busy !== ''" @click="setMode(b, 'open')">{{ t('c_personal.jap_set_open') }}</Btn>
                </div>
                <h4>{{ t('c_personal.jap_history_title') }}</h4>
                <p v-if="!b.history || b.history.length === 0" class="muted">{{ t('c_personal.jap_history_empty') }}</p>
                <ul v-else class="settings-list">
                    <li v-for="(h, i) in b.history" :key="i">
                        {{ h.mode === 'open' ? t('c_personal.jap_mode_open') : t('c_personal.jap_mode_approve') }}
                        <small class="muted"> · {{ t('c_personal.jap_history_by', { name: h.by || t('c_personal.jap_someone'), when: when(h.at) }) }}</small>
                    </li>
                </ul>
            </section>
        </template>
    </SettingsShell>
</template>
