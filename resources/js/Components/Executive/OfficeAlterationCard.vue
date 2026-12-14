<script setup>
/**
 * Lane exec-articles (W-0686): the alterations of an elected executive office.
 *
 * Each row shows the change (type and seat count), the constituent vote with
 * its counts, and the election that applies a passed change. The office takes
 * the new shape when that election is certified. A failed vote changes
 * nothing. A member of the office's legislature can propose a change; a
 * member of a constituent legislature can open that legislature's decision.
 * Every number is read from the server; nothing is computed here.
 */
import { ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';

const { t } = useI18n();

const props = defineProps({
    alterations: { type: Object, default: () => ({ rows: [], can_propose: false, propose_url: '', current_type: null }) },
});

const targetType = ref(props.alterations.current_type === 'individual' ? 'committee' : 'individual');
const memberCount = ref(5);
const busy = ref(false);

const typeLabel = (type) => (type === 'individual'
    ? t('c_personal.exa_type_individual')
    : t('c_personal.exa_type_committee'));

const statusLabel = (status) => ({
    open: t('c_personal.exa_status_open'),
    scheduled: t('c_personal.exa_status_scheduled'),
    waiting: t('c_personal.exa_status_waiting'),
    failed: t('c_personal.exa_status_failed'),
    in_effect: t('c_personal.exa_status_in_effect'),
}[status] ?? status);

const statusTone = (status) => ({ open: 'info', scheduled: 'info', waiting: 'warning', failed: 'neutral', in_effect: 'success' }[status] ?? 'neutral');

function propose() {
    if (busy.value) return;
    const data = { target_type: targetType.value };
    if (targetType.value === 'committee') data.member_count = Number(memberCount.value);
    router.post(props.alterations.propose_url, data, {
        preserveScroll: true,
        onStart: () => { busy.value = true; },
        onFinish: () => { busy.value = false; },
    });
}

function openConsent(row) {
    if (busy.value || !row.process || !row.open_consent_as) return;
    router.post(`/constituent-votes/${row.process.id}/open`, { legislature_id: row.open_consent_as }, {
        preserveScroll: true,
        onStart: () => { busy.value = true; },
        onFinish: () => { busy.value = false; },
    });
}
</script>

<template>
    <Card as="section" :title="t('c_personal.exa_alter_title')">
        <p class="gloss">
            {{ t('c_personal.exa_alter_intro') }}
        </p>

        <p v-if="!alterations.rows.length" class="citation" style="margin-block-start: var(--space-2)">
            {{ t('c_personal.exa_alter_none') }}
        </p>

        <ul v-else class="stack" style="margin-block-start: var(--space-2); list-style: none; padding: 0">
            <li v-for="row in alterations.rows" :key="row.id" class="stack" style="gap: var(--space-1)">
                <p class="cluster" style="gap: var(--space-2)">
                    <StatusBadge :tone="statusTone(row.status)">{{ statusLabel(row.status) }}</StatusBadge>
                    <span>
                        {{ t('c_personal.exa_alter_change', { from: typeLabel(row.prior_type), to: typeLabel(row.target_type) }) }}
                        <template v-if="row.target_type === 'committee'">
                            · {{ t('c_personal.exa_alter_seats', { n: row.member_count }) }}
                        </template>
                    </span>
                </p>
                <p v-if="row.process" class="citation">
                    {{ t('c_personal.exa_alter_vote', { yes: row.process.yes, no: row.process.no, total: row.process.total, required: row.process.required }) }}
                </p>
                <p v-if="row.election" class="citation">
                    <Link :href="row.election.href">{{ t('c_personal.exa_alter_election') }}</Link>
                    <template v-if="row.election.certified_on">
                        · {{ t('c_personal.exa_alter_effect_on', { date: row.election.certified_on }) }}
                    </template>
                    <template v-else-if="row.election.voting_closes_on">
                        · {{ t('c_personal.exa_alter_effect_after', { date: row.election.voting_closes_on }) }}
                    </template>
                    <template v-else>
                        · {{ t('c_personal.exa_alter_effect_pending') }}
                    </template>
                </p>
                <p v-if="row.note" class="citation">{{ row.note }}</p>
                <p v-if="row.open_consent_as">
                    <Btn variant="secondary" size="sm" :disabled="busy" @click="openConsent(row)">
                        {{ t('c_personal.exa_open_consent') }}
                    </Btn>
                </p>
            </li>
        </ul>

        <form v-if="alterations.can_propose" class="stack" style="margin-block-start: var(--space-3); gap: var(--space-2)" @submit.prevent="propose">
            <p><strong>{{ t('c_personal.exa_alter_propose_title') }}</strong></p>
            <label class="stack">
                <span>{{ t('c_personal.exa_alter_form') }}</span>
                <select v-model="targetType">
                    <option value="committee">{{ typeLabel('committee') }}</option>
                    <option value="individual">{{ typeLabel('individual') }}</option>
                </select>
            </label>
            <label v-if="targetType === 'committee'" class="stack">
                <span>{{ t('c_personal.exa_alter_count') }}</span>
                <input v-model="memberCount" type="number" min="5" max="999" />
            </label>
            <p>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.exa_alter_submit') }}</Btn>
            </p>
        </form>
    </Card>
</template>
