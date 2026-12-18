<script setup>
/**
 * Jurisdictions/Articles — lane exec-articles (W-0714).
 *
 * The additional articles of one place, each with its full version history,
 * and the proposals to add, amend or repeal one. Public read. A serving member
 * of the place's legislature can propose; a member of a constituent
 * legislature can open that legislature's decision. Every count is read from
 * the server (the required number is the engine's snapshot); nothing is
 * computed here.
 */
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    place: { type: Object, required: true },
    legislature: { type: Object, default: null },
    path: { type: String, default: null },
    constituentCount: { type: Number, default: 0 },
    articles: { type: Array, default: () => [] },
    proposals: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ propose: false }) },
    storeUrl: { type: String, default: '' },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const formError = computed(() => page.props.errors?.constitution ?? Object.values(page.props.errors ?? {})[0] ?? null);

const inForce = computed(() => props.articles.filter((a) => a.status === 'in_force'));

const action = ref('add');
const lawId = ref('');
const title = ref('');
const body = ref('');
const settings = ref([]);
const busy = ref(false);

const actionLabel = (a) => ({
    add: t('c_personal.exa_action_add'),
    amend: t('c_personal.exa_action_amend'),
    repeal: t('c_personal.exa_action_repeal'),
}[a] ?? t('c_civic_frame.stage_unknown'));

const statusLabel = (s) => ({
    open: t('c_personal.exa_proposal_open'),
    adopted: t('c_personal.exa_proposal_adopted'),
    rejected: t('c_personal.exa_proposal_rejected'),
}[s] ?? t('c_civic_frame.stage_unknown'));
const statusTone = (s) => ({ open: 'info', adopted: 'ok', rejected: 'bad' }[s] ?? 'muted');

/* The path of a proposal: proposed, decided by the chamber or the constituents, adopted. */
const proposalSteps = computed(() => [
    { key: 'proposed', label: t('c_civic_frame.rd_art_step_proposed') },
    { key: 'deciding', label: t('c_civic_frame.rd_art_step_deciding') },
    { key: 'adopted', label: t('c_personal.exa_proposal_adopted') },
]);

const sourceLabel = (s) => (s === 'enactment' ? t('c_personal.exa_source_enactment') : t('c_personal.exa_source_amendment'));

function startAmend(article) {
    action.value = 'amend';
    lawId.value = article.id;
    body.value = article.versions[0]?.text ?? '';
}

function startRepeal(article) {
    action.value = 'repeal';
    lawId.value = article.id;
    body.value = '';
}

function addSetting() {
    settings.value.push({ key: '', value: '' });
}

function removeSetting(i) {
    settings.value.splice(i, 1);
}

function submit() {
    if (busy.value) return;
    const stated = {};
    for (const row of settings.value) {
        if (row.key.trim() !== '') stated[row.key.trim()] = String(row.value);
    }
    router.post(props.storeUrl, {
        article_action: action.value,
        law_id: action.value === 'add' ? null : lawId.value,
        title: action.value === 'add' ? title.value : null,
        body: action.value === 'repeal' ? null : body.value,
        settings: stated,
    }, {
        preserveScroll: true,
        onStart: () => { busy.value = true; },
        onFinish: () => { busy.value = false; },
        onSuccess: () => { title.value = ''; body.value = ''; settings.value = []; },
    });
}

function openConsent(proposal) {
    if (busy.value || !proposal.process || !proposal.open_consent_as) return;
    router.post(`/constituent-votes/${proposal.process.id}/open`, { legislature_id: proposal.open_consent_as }, {
        preserveScroll: true,
        onStart: () => { busy.value = true; },
        onFinish: () => { busy.value = false; },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_personal.exa_page_title', { name: place.name })" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_personal.exa_page_intro') }}
        </template>
        <template #actions>
            <Link v-if="legislature" :href="legislature.chamber_href" class="btn btn--ghost btn--sm">{{ t('c_personal.exa_chamber_link') }}</Link>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="formError" tone="emergency">{{ formError }}</Banner>

        <FrameCard :title="t('c_personal.exa_how_title')">
            <p v-if="path === 'constituents'">{{ t('c_personal.exa_how_constituents', { n: constituentCount }) }}</p>
            <p v-else-if="path === 'chamber'">{{ t('c_personal.exa_how_chamber') }}</p>
            <p v-else>{{ t('c_personal.exa_how_none') }}</p>
            <p class="civ-note frame-card-foot">{{ t('c_personal.exa_how_rules') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_personal.exa_articles_title')">
            <EmptyState v-if="!articles.length" icon="info" :title="t('c_personal.exa_articles_none')" />
            <ul v-else class="frame-list">
                <li v-for="article in articles" :key="article.id" class="frame-row ar-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ article.title }}</span>
                        <span class="frame-row-s" data-no-i18n>{{ article.act_number }}</span>
                        <span class="ar-text">{{ article.versions[0]?.text }}</span>
                        <details class="ar-details">
                            <summary>{{ t('c_personal.exa_history', { n: article.versions.length }) }}</summary>
                            <div v-for="v in article.versions" :key="v.version_no" class="ar-version">
                                <p class="civ-note">{{ t('c_personal.exa_version_line', { n: v.version_no, date: v.created_on ?? '', how: sourceLabel(v.source) }) }}</p>
                                <p class="ar-text">{{ v.text }}</p>
                            </div>
                        </details>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="article.status === 'in_force'" tone="ok" icon="check">{{ t('c_personal.exa_in_force') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="minus">{{ t('c_personal.exa_repealed') }}</CivicChip>
                        <template v-if="can.propose && article.status === 'in_force'">
                            <Btn size="sm" variant="secondary" @click="startAmend(article)">{{ t('c_personal.exa_amend_this') }}</Btn>
                            <Btn size="sm" variant="ghost" @click="startRepeal(article)">{{ t('c_personal.exa_repeal_this') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.exa_proposals_title')">
            <EmptyState v-if="!proposals.length" icon="info" :title="t('c_personal.exa_proposals_none')" />
            <ul v-else class="frame-list">
                <li v-for="p in proposals" :key="p.id" class="frame-row ar-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ actionLabel(p.action) }} · {{ p.title }}</span>
                        <span class="frame-row-s">{{ p.proposed_on }}</span>
                        <CivicSteps class="ar-steps" :steps="proposalSteps" :current="p.status === 'open' ? 'deciding' : 'adopted'" :finished="p.status === 'adopted'" :stopped="p.status === 'rejected'" :label="t('c_civic_frame.rd_art_steps_label')" />
                        <span v-if="p.process" class="civ-note">
                            {{ t('c_personal.exa_process_line', { yes: p.process.yes, no: p.process.no, total: p.process.total, required: p.process.required }) }}
                        </span>
                        <template v-if="p.chamber_vote">
                            <span v-for="lane in p.chamber_vote.lanes" :key="lane.lane" class="civ-note">
                                {{ t('c_personal.exa_chamber_line', { yes: lane.yes, serving: lane.serving, required: lane.required_yes }) }}
                            </span>
                        </template>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusTone(p.status)">{{ statusLabel(p.status) }}</CivicChip>
                        <Link v-if="p.chamber_vote" :href="p.chamber_vote.href" class="btn btn--ghost btn--sm">{{ t('c_personal.exa_vote_link') }}</Link>
                        <Btn v-if="p.open_consent_as" size="sm" variant="secondary" :disabled="busy" @click="openConsent(p)">{{ t('c_personal.exa_open_consent') }}</Btn>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.exa_propose_title')">
            <form v-if="can.propose" class="civ-form ar-form" @submit.prevent="submit">
                <label class="field">
                    <span class="field-label">{{ t('c_personal.exa_field_action') }}</span>
                    <select v-model="action" class="field-input">
                        <option value="add">{{ actionLabel('add') }}</option>
                        <option value="amend" :disabled="!inForce.length">{{ actionLabel('amend') }}</option>
                        <option value="repeal" :disabled="!inForce.length">{{ actionLabel('repeal') }}</option>
                    </select>
                </label>
                <label v-if="action !== 'add'" class="field">
                    <span class="field-label">{{ t('c_personal.exa_field_article') }}</span>
                    <select v-model="lawId" class="field-input">
                        <option v-for="a in inForce" :key="a.id" :value="a.id">{{ a.title }}</option>
                    </select>
                </label>
                <label v-if="action === 'add'" class="field">
                    <span class="field-label">{{ t('c_personal.exa_field_title') }}</span>
                    <input v-model="title" class="field-input" type="text" maxlength="255" />
                </label>
                <label v-if="action !== 'repeal'" class="field">
                    <span class="field-label">{{ action === 'amend' ? t('c_personal.exa_field_new_text') : t('c_personal.exa_field_text') }}</span>
                    <textarea v-model="body" class="field-input" rows="8" maxlength="30000" />
                </label>
                <div v-if="action !== 'repeal'" class="civ-form">
                    <p>{{ t('c_personal.exa_settings_label') }}</p>
                    <p class="civ-note">{{ t('c_personal.exa_settings_hint') }}</p>
                    <div v-for="(row, i) in settings" :key="i" class="civ-actions">
                        <input v-model="row.key" class="field-input ar-setting" type="text" :aria-label="t('c_personal.exa_setting_key')" :placeholder="t('c_personal.exa_setting_key')" />
                        <input v-model="row.value" class="field-input ar-setting" type="text" :aria-label="t('c_personal.exa_setting_value')" :placeholder="t('c_personal.exa_setting_value')" />
                        <Btn size="sm" variant="ghost" @click="removeSetting(i)">{{ t('c_personal.exa_setting_remove') }}</Btn>
                    </div>
                    <div class="civ-actions"><Btn size="sm" variant="ghost" @click="addSetting">{{ t('c_personal.exa_setting_add') }}</Btn></div>
                </div>
                <div class="civ-actions">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.exa_submit') }}</Btn>
                </div>
            </form>
            <p v-else class="civ-note">{{ t('c_civic_frame.rd_art_propose_who') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ar-row { flex-wrap: wrap; align-items: flex-start; }
.ar-text { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
.ar-details > summary { cursor: pointer; min-block-size: var(--frame-target); display: flex; align-items: center; color: var(--gov-link, inherit); }
.ar-details > summary:focus-visible { outline: 3px solid var(--gov-accent); outline-offset: 3px; }
.ar-version { margin-block-start: var(--space-2); }
.ar-steps { margin-block: var(--space-2); }
.ar-form { max-inline-size: 48rem; }
.ar-setting { inline-size: auto; flex: 1 1 10rem; min-inline-size: 0; }
</style>
