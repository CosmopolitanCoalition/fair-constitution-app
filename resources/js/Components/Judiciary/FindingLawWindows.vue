<script setup>
/**
 * Court chain lane (W-0688). A constitutional finding may name several laws.
 * This block lists every named law with its own remedy window and veto window,
 * and offers the per-law controls: name several laws in the finding, recommend
 * a remedy for one law, open an override vote on one law, and apply the
 * court's remedy to one law. The server sends the state and the hints; the
 * engine is the only judge of each action.
 */
import { computed, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    challengeId: { type: String, default: null },
    /** { laws: [...], options: [...], can: { nameSeveral, recommend, override, remedy } } */
    data: { type: Object, default: () => ({ laws: [], options: [], can: {} }) },
});

const { t } = useI18n();

const laws = computed(() => props.data?.laws ?? []);
const options = computed(() => props.data?.options ?? []);
const can = computed(() => props.data?.can ?? {});
const base = computed(() => `/constitutional-challenges/${props.challengeId}`);

const busy = ref('');
const error = ref('');
const notice = ref('');

const naming = reactive({ law_ids: [], opinion_text: '', full_court: false });
const forms = reactive({});

// One remedy form per named law, made when the list arrives.
watch(laws, (list) => {
    for (const law of list) {
        if (!forms[law.law_id]) {
            forms[law.law_id] = { remedy_kind: 'modify', recommended_text: '', rationale_text: '', remedy_timeframe_days: 30, veto_window_days: 30 };
        }
    }
}, { immediate: true });

function post(action, url, data) {
    if (busy.value) return;
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => { busy.value = action; error.value = ''; notice.value = ''; },
        onFinish: () => { busy.value = ''; },
        onError: (errs) => { error.value = errs.constitution || Object.values(errs)[0] || t('c_personal.cch_refused', 'This was refused. Please try again.'); },
        onSuccess: () => { notice.value = t('c_personal.cch_saved', 'Saved on the public record.'); },
    });
}

function nameSeveral() {
    post('name', `${base.value}/finding`, {
        finds_contradiction: true,
        offending_law_ids: naming.law_ids,
        opinion_text: naming.opinion_text,
        full_court: naming.full_court,
    });
}

function recommend(law) {
    const f = forms[law.law_id];
    post(`rec-${law.id}`, `${base.value}/remedy-recommendation`, {
        law_id: law.law_id,
        remedy_kind: f.remedy_kind,
        recommended_text: f.remedy_kind === 'modify' ? f.recommended_text : '',
        rationale_text: f.rationale_text,
        remedy_timeframe_days: f.remedy_timeframe_days,
        veto_window_days: f.veto_window_days,
    });
}

function override(law) {
    post(`ovr-${law.id}`, `${base.value}/override`, { finding_law_id: law.id });
}

function applyRemedy(law) {
    post(`app-${law.id}`, `${base.value}/remedy`, { finding_law_id: law.id });
}

const STATE_LABELS = computed(() => ({
    named: t('c_personal.cch_state_named', 'Named. No remedy yet.'),
    legislative_window_open: t('c_personal.cch_state_open', 'Windows are open.'),
    amended_by_legislature: t('c_personal.cch_state_amended', 'Fixed by the legislature.'),
    overridden: t('c_personal.cch_state_overridden', 'The legislature overruled the finding on this law.'),
    judicial_remedy_applied: t('c_personal.cch_state_remedied', 'The court applied its remedy.'),
}));

function lawLabel(law) {
    return law.title ? `${t('c_personal.cch_act', 'Act')} ${law.act_number}: ${law.title}` : `${t('c_personal.cch_act', 'Act')} ${law.act_number}`;
}
</script>

<template>
    <section v-if="challengeId && (laws.length > 0 || can.nameSeveral)" class="cch-block" :aria-label="t('c_personal.cch_title', 'Laws named in the finding')">
        <h2>{{ t('c_personal.cch_title', 'Laws named in the finding') }}</h2>
        <p class="cch-gloss">{{ t('c_personal.cch_intro', 'A finding can name more than one law. Each law has its own time to fix it and its own time to overrule. Each law is closed on its own.') }}</p>

        <form v-if="can.nameSeveral && options.length > 1" class="cch-form" @submit.prevent="nameSeveral">
            <h3>{{ t('c_personal.cch_name_title', 'Record a finding that names several laws') }}</h3>
            <label for="cch-laws">{{ t('c_personal.cch_name_laws', 'Laws in error. Pick two or more.') }}</label>
            <select id="cch-laws" v-model="naming.law_ids" multiple size="6">
                <option v-for="o in options" :key="o.id" :value="o.id">{{ o.label }}</option>
            </select>
            <label for="cch-opinion">{{ t('c_personal.cch_opinion', 'Opinion') }}</label>
            <textarea id="cch-opinion" v-model="naming.opinion_text" rows="3" maxlength="10000" />
            <label class="cch-check"><input v-model="naming.full_court" type="checkbox" /> {{ t('c_personal.cch_full_court', 'Heard by the full court') }}</label>
            <button type="submit" :disabled="busy !== '' || naming.law_ids.length < 2">{{ t('c_personal.cch_name_btn', 'Record the finding') }}</button>
        </form>

        <ul v-if="laws.length > 0" class="cch-list">
            <li v-for="law in laws" :key="law.id" class="cch-law">
                <h3>{{ lawLabel(law) }}</h3>
                <p>{{ STATE_LABELS[law.state] ?? law.state }}</p>
                <dl v-if="law.remedy_kind" class="cch-windows">
                    <dt>{{ t('c_personal.cch_remedy', 'Remedy') }}</dt>
                    <dd>{{ law.remedy_kind === 'remove' ? t('c_personal.cch_remove', 'Remove the law') : t('c_personal.cch_modify', 'Change the text') }}</dd>
                    <dt>{{ t('c_personal.cch_fix_until', 'Time to fix it ends') }}</dt>
                    <dd>{{ law.remedy_due_on }} · {{ law.remedy_window_open ? t('c_personal.cch_open', 'open') : t('c_personal.cch_closed', 'closed') }}</dd>
                    <dt>{{ t('c_personal.cch_veto_until', 'Time to overrule ends') }}</dt>
                    <dd>{{ law.veto_closes_on }} · {{ law.veto_window_open ? t('c_personal.cch_open', 'open') : t('c_personal.cch_closed', 'closed') }}</dd>
                </dl>
                <p v-if="law.resolved_at">{{ t('c_personal.cch_resolved_on', 'Closed on {date}.', { named: { date: law.resolved_at } }) }}</p>

                <form v-if="law.state === 'named' && can.recommend && forms[law.law_id]" class="cch-form" @submit.prevent="recommend(law)">
                    <label :for="`cch-kind-${law.id}`">{{ t('c_personal.cch_remedy', 'Remedy') }}</label>
                    <select :id="`cch-kind-${law.id}`" v-model="forms[law.law_id].remedy_kind">
                        <option value="modify">{{ t('c_personal.cch_modify', 'Change the text') }}</option>
                        <option value="remove">{{ t('c_personal.cch_remove', 'Remove the law') }}</option>
                    </select>
                    <template v-if="forms[law.law_id].remedy_kind === 'modify'">
                        <label :for="`cch-text-${law.id}`">{{ t('c_personal.cch_new_text', 'New text') }}</label>
                        <textarea :id="`cch-text-${law.id}`" v-model="forms[law.law_id].recommended_text" rows="3" maxlength="20000" />
                    </template>
                    <label :for="`cch-why-${law.id}`">{{ t('c_personal.cch_why', 'Why this fixes the law') }}</label>
                    <textarea :id="`cch-why-${law.id}`" v-model="forms[law.law_id].rationale_text" rows="2" maxlength="10000" />
                    <label :for="`cch-tf-${law.id}`">{{ t('c_personal.cch_fix_days', 'Days to fix it') }}</label>
                    <input :id="`cch-tf-${law.id}`" v-model.number="forms[law.law_id].remedy_timeframe_days" type="number" min="1" />
                    <label :for="`cch-veto-${law.id}`">{{ t('c_personal.cch_veto_days', 'Days to overrule') }}</label>
                    <input :id="`cch-veto-${law.id}`" v-model.number="forms[law.law_id].veto_window_days" type="number" min="1" />
                    <button type="submit" :disabled="busy !== ''">{{ t('c_personal.cch_recommend_btn', 'Recommend the remedy for this law') }}</button>
                </form>

                <div v-if="law.state === 'legislative_window_open'" class="cch-actions">
                    <button v-if="can.override" type="button" :disabled="busy !== '' || !law.veto_window_open" @click="override(law)">
                        {{ t('c_personal.cch_override_btn', 'Open an override vote on this law') }}
                    </button>
                    <button v-if="can.remedy" type="button" :disabled="busy !== '' || !law.both_windows_closed" @click="applyRemedy(law)">
                        {{ t('c_personal.cch_apply_btn', 'Apply the court remedy to this law') }}
                    </button>
                </div>
            </li>
        </ul>

        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
    </section>
</template>

<style scoped>
.cch-block { display: grid; gap: var(--space-3); margin-block: var(--space-4); }
.cch-gloss { color: var(--gov-fg-muted, inherit); }
.cch-list { list-style: none; padding: 0; display: grid; gap: var(--space-3); }
.cch-law { border: 1px solid var(--gov-border, currentColor); border-radius: var(--radius-2, 6px); padding: var(--space-3); display: grid; gap: var(--space-2); }
.cch-windows { display: grid; grid-template-columns: max-content 1fr; gap: var(--space-1) var(--space-3); margin: 0; }
.cch-windows dd { margin: 0; }
/* A narrow screen reads each name above its value. */
@media (max-width: 40rem) { .cch-windows { grid-template-columns: minmax(0, 1fr); } }
.cch-form { display: grid; gap: var(--space-2); max-width: 40rem; }
.cch-actions { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.cch-check { display: flex; gap: var(--space-2); align-items: center; }
</style>
