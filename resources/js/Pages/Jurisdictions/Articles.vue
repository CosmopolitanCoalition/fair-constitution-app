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
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';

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
}[a] ?? a);

const statusLabel = (s) => ({
    open: t('c_personal.exa_proposal_open'),
    adopted: t('c_personal.exa_proposal_adopted'),
    rejected: t('c_personal.exa_proposal_rejected'),
}[s] ?? s);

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
    <PageScaffold :surface="surface" :title="t('c_personal.exa_page_title', { name: place.name })">
        <template #intro>
            {{ t('c_personal.exa_page_intro') }}
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="formError" tone="emergency">{{ formError }}</Banner>

        <div class="cluster">
            <Link :href="place.href">{{ place.name }} →</Link>
            <Link v-if="legislature" :href="legislature.chamber_href">{{ t('c_personal.exa_chamber_link') }}</Link>
        </div>

        <Card as="section" :title="t('c_personal.exa_how_title')">
            <p v-if="path === 'constituents'">{{ t('c_personal.exa_how_constituents', { n: constituentCount }) }}</p>
            <p v-else-if="path === 'chamber'">{{ t('c_personal.exa_how_chamber') }}</p>
            <p v-else>{{ t('c_personal.exa_how_none') }}</p>
            <p class="citation" style="margin-block-start: var(--space-2)">{{ t('c_personal.exa_how_rules') }}</p>
        </Card>

        <Card as="section" :title="t('c_personal.exa_articles_title')">
            <p v-if="!articles.length" class="gloss">{{ t('c_personal.exa_articles_none') }}</p>
            <article v-for="article in articles" :key="article.id" class="stack" style="margin-block-start: var(--space-3); gap: var(--space-1)">
                <p class="cluster" style="gap: var(--space-2)">
                    <strong>{{ article.title }}</strong>
                    <span class="citation" data-no-i18n>{{ article.act_number }}</span>
                    <StatusBadge :tone="article.status === 'in_force' ? 'success' : 'neutral'">
                        {{ article.status === 'in_force' ? t('c_personal.exa_in_force') : t('c_personal.exa_repealed') }}
                    </StatusBadge>
                </p>
                <p style="white-space: pre-wrap">{{ article.versions[0]?.text }}</p>
                <details>
                    <summary>{{ t('c_personal.exa_history', { n: article.versions.length }) }}</summary>
                    <div v-for="v in article.versions" :key="v.version_no" class="stack" style="margin-block-start: var(--space-2)">
                        <p class="citation">{{ t('c_personal.exa_version_line', { n: v.version_no, date: v.created_on ?? '', how: sourceLabel(v.source) }) }}</p>
                        <p style="white-space: pre-wrap">{{ v.text }}</p>
                    </div>
                </details>
                <p v-if="can.propose && article.status === 'in_force'" class="cluster" style="gap: var(--space-2)">
                    <Btn size="sm" variant="secondary" @click="startAmend(article)">{{ t('c_personal.exa_amend_this') }}</Btn>
                    <Btn size="sm" variant="ghost" @click="startRepeal(article)">{{ t('c_personal.exa_repeal_this') }}</Btn>
                </p>
            </article>
        </Card>

        <Card as="section" :title="t('c_personal.exa_proposals_title')">
            <p v-if="!proposals.length" class="gloss">{{ t('c_personal.exa_proposals_none') }}</p>
            <div v-for="p in proposals" :key="p.id" class="stack" style="margin-block-start: var(--space-3); gap: var(--space-1)">
                <p class="cluster" style="gap: var(--space-2)">
                    <StatusBadge :tone="p.status === 'adopted' ? 'success' : p.status === 'rejected' ? 'neutral' : 'info'">{{ statusLabel(p.status) }}</StatusBadge>
                    <strong>{{ actionLabel(p.action) }}</strong>
                    <span>{{ p.title }}</span>
                    <span class="citation">{{ p.proposed_on }}</span>
                </p>
                <p v-if="p.process" class="citation">
                    {{ t('c_personal.exa_process_line', { yes: p.process.yes, no: p.process.no, total: p.process.total, required: p.process.required }) }}
                </p>
                <template v-if="p.chamber_vote">
                    <p v-for="lane in p.chamber_vote.lanes" :key="lane.lane" class="citation">
                        {{ t('c_personal.exa_chamber_line', { yes: lane.yes, serving: lane.serving, required: lane.required_yes }) }}
                    </p>
                    <p class="citation"><Link :href="p.chamber_vote.href">{{ t('c_personal.exa_vote_link') }}</Link></p>
                </template>
                <p v-if="p.open_consent_as">
                    <Btn size="sm" variant="secondary" :disabled="busy" @click="openConsent(p)">{{ t('c_personal.exa_open_consent') }}</Btn>
                </p>
            </div>
        </Card>

        <Card v-if="can.propose" as="section" :title="t('c_personal.exa_propose_title')">
            <form class="stack" style="gap: var(--space-2)" @submit.prevent="submit">
                <label class="stack">
                    <span>{{ t('c_personal.exa_field_action') }}</span>
                    <select v-model="action">
                        <option value="add">{{ actionLabel('add') }}</option>
                        <option value="amend" :disabled="!inForce.length">{{ actionLabel('amend') }}</option>
                        <option value="repeal" :disabled="!inForce.length">{{ actionLabel('repeal') }}</option>
                    </select>
                </label>
                <label v-if="action !== 'add'" class="stack">
                    <span>{{ t('c_personal.exa_field_article') }}</span>
                    <select v-model="lawId">
                        <option v-for="a in inForce" :key="a.id" :value="a.id">{{ a.title }}</option>
                    </select>
                </label>
                <label v-if="action === 'add'" class="stack">
                    <span>{{ t('c_personal.exa_field_title') }}</span>
                    <input v-model="title" type="text" maxlength="255" />
                </label>
                <label v-if="action !== 'repeal'" class="stack">
                    <span>{{ action === 'amend' ? t('c_personal.exa_field_new_text') : t('c_personal.exa_field_text') }}</span>
                    <textarea v-model="body" rows="8" maxlength="30000" />
                </label>
                <div v-if="action !== 'repeal'" class="stack" style="gap: var(--space-1)">
                    <p>{{ t('c_personal.exa_settings_label') }}</p>
                    <p class="citation">{{ t('c_personal.exa_settings_hint') }}</p>
                    <div v-for="(row, i) in settings" :key="i" class="cluster" style="gap: var(--space-2)">
                        <input v-model="row.key" type="text" :aria-label="t('c_personal.exa_setting_key')" :placeholder="t('c_personal.exa_setting_key')" />
                        <input v-model="row.value" type="text" :aria-label="t('c_personal.exa_setting_value')" :placeholder="t('c_personal.exa_setting_value')" />
                        <Btn size="sm" variant="ghost" @click="removeSetting(i)">{{ t('c_personal.exa_setting_remove') }}</Btn>
                    </div>
                    <p><Btn size="sm" variant="ghost" @click="addSetting">{{ t('c_personal.exa_setting_add') }}</Btn></p>
                </div>
                <p>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.exa_submit') }}</Btn>
                </p>
            </form>
        </Card>
    </PageScaffold>
</template>
