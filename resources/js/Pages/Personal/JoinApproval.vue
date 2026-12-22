<script setup>
/**
 * The page "Who may join" (W-0615). It lists each place this person owns: themselves, their
 * households, the organizations they act for, and the community of this node for an operator.
 * For each one the owner chooses how a new node or person joins: wait for approval by the
 * place's own rule, or accept at once. Every change shows who made it and when.
 * Lane R2: the page sits in the one frame (Household space). Dates follow the reader's locale.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import '../../../css/cga/household.css';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.initial || {});
const error = ref(''), notice = ref(''), busy = ref('');

const bodies = computed(() => state.value.bodies || []);
const key = b => `${b.kind}:${b.id || ''}`;
const when = v => { if (!v) return ''; const d = new Date(v); return Number.isNaN(d.getTime()) ? '' : localeFmt.dateTime(d); };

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
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.jap_title')" :intro="t('c_personal.jap_intro')" />
        <HhStatus :notice="notice" :error="error" />
        <EmptyState v-if="state.ready === false" icon="clock" :title="t('c_personal.jap_not_ready')" />

        <template v-else>
            <p class="hh-note">
                {{ t('c_personal.jap_where_decide') }}
                <Link href="/settings/sharing?part=links">{{ t('c_personal.jap_where_decide_link') }}</Link>
            </p>
            <div class="frame-grid">
                <FrameCard v-for="b in bodies" :key="key(b)" :title="title(b)">
                    <p>{{ decider(b) }}</p>
                    <p class="hh-actions">
                        <span class="frame-chip" :class="b.mode === 'open' ? 'frame-chip--warn' : 'frame-chip--ok'"><Icon :name="b.mode === 'open' ? 'users' : 'shield'" size="sm" />{{ b.mode === 'open' ? t('c_personal.jap_mode_open') : t('c_personal.jap_mode_approve') }}</span>
                    </p>
                    <p class="hh-note">{{ b.mode === 'open' ? t('c_personal.jap_mode_open_does') : t('c_personal.jap_mode_approve_does') }}</p>
                    <div class="hh-actions">
                        <Btn v-if="b.mode === 'open'" variant="primary" :disabled="busy !== ''" @click="setMode(b, 'approve')">{{ t('c_personal.jap_set_approve') }}</Btn>
                        <Btn v-else variant="secondary" :disabled="busy !== ''" @click="setMode(b, 'open')">{{ t('c_personal.jap_set_open') }}</Btn>
                    </div>
                    <details class="hh-more">
                        <summary>{{ t('c_personal.jap_history_title') }}</summary>
                        <p v-if="!b.history || b.history.length === 0" class="hh-note">{{ t('c_personal.jap_history_empty') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="(h, i) in b.history" :key="i" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ h.mode === 'open' ? t('c_personal.jap_mode_open') : t('c_personal.jap_mode_approve') }}</span>
                                    <span class="frame-row-s">{{ t('c_personal.jap_history_by', { name: h.by || t('c_personal.jap_someone'), when: when(h.at) }) }}</span>
                                </span>
                            </li>
                        </ul>
                    </details>
                </FrameCard>
            </div>
        </template>
    </div>
</template>
