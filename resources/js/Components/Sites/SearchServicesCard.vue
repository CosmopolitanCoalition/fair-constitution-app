<script setup>
/**
 * W-1107: the search services of one site, in the site editor.
 *
 * Part one: the owner pastes the verification mark of a search service (Google, Bing): the token
 * or the whole tag. The server keeps the checked token only. The mark is on the front page after
 * the next publish.
 * Part two: an editor picks one of their own read-only search data connections. The card then
 * shows the clicks, the views and the top queries of the last 28 days.
 *
 * `data` is the search_services part of the editor data. `call` is the editor's own request
 * function: it sends the change and takes the whole editor data again.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';

const props = defineProps({ data: { type: Object, required: true }, busy: { type: Boolean, default: false }, call: { type: Function, required: true } });
const { t, n } = useI18n();

const marks = ref({ google: props.data.marks?.google || '', bing: props.data.marks?.bing || '' });
const choice = ref(props.data.current || '');
watch(() => props.data, (d) => { marks.value = { google: d.marks?.google || '', bing: d.marks?.bing || '' }; choice.value = d.current || ''; });

const saveMarks = () => props.call('/search-marks', 'PUT', marks.value, t('c_zo_sites.ss_marks_saved'));
const saveConnection = () => props.call('/search-connection', 'PUT', { integration_id: choice.value || null }, t('c_zo_sites.ss_saved'));
const refresh = () => props.call('/search-figures', 'POST', null, null);

const isLive = (meta) => (props.data.live || []).includes(meta);
const figures = computed(() => props.data.figures || null);
const columns = computed(() => [
    { key: 'query', label: t('c_zo_sites.ss_col_query') },
    { key: 'clicks', label: t('c_zo_sites.ss_col_clicks'), align: 'end' },
    { key: 'views', label: t('c_zo_sites.ss_col_views'), align: 'end' },
]);
</script>

<template>
    <section class="frame-card" aria-labelledby="sit-search-services">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="search" size="sm" /></span><h2 id="sit-search-services">{{ t('c_zo_sites.ss_title') }}</h2></div>
        <p class="muted">{{ t('c_zo_sites.ss_note') }}</p>
        <FlowStart surface="sites.search" flow="site-search" variant="secondary" :label="t('c_flow_keys.sf_launch')" />
        <form class="me-form" @submit.prevent="saveMarks">
            <Field id="sit-ss-google" :label="t('c_zo_sites.ss_f_google')" :hint="t('c_zo_sites.ss_google_hint')"><template #control="{ id, describedBy }">
                <input :id="id" v-model="marks.google" class="field-input" type="text" maxlength="600" autocomplete="off" spellcheck="false" :aria-describedby="describedBy">
            </template></Field>
            <p v-if="data.marks.google" class="ssc-note" :class="isLive('google-site-verification') ? 'frame-chip frame-chip--ok' : 'frame-chip frame-chip--muted'">{{ isLive('google-site-verification') ? t('c_zo_sites.ss_mark_live') : t('c_zo_sites.ss_mark_waits') }}</p>
            <Field id="sit-ss-bing" :label="t('c_zo_sites.ss_f_bing')" :hint="t('c_zo_sites.ss_bing_hint')"><template #control="{ id, describedBy }">
                <input :id="id" v-model="marks.bing" class="field-input" type="text" maxlength="600" autocomplete="off" spellcheck="false" :aria-describedby="describedBy">
            </template></Field>
            <p v-if="data.marks.bing" class="ssc-note" :class="isLive('msvalidate.01') ? 'frame-chip frame-chip--ok' : 'frame-chip frame-chip--muted'">{{ isLive('msvalidate.01') ? t('c_zo_sites.ss_mark_live') : t('c_zo_sites.ss_mark_waits') }}</p>
            <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_zo_sites.ss_marks_save') }}</Btn></div>
        </form>

        <h3 class="ssc-gap">{{ t('c_zo_sites.ss_figures_title') }}</h3>
        <p class="muted">{{ t('c_zo_sites.ss_figures_note') }}</p>
        <div v-if="(data.choices || []).length === 0">
            <p class="muted">{{ t('c_zo_sites.ss_none') }}</p>
            <Link href="/connections/services/search_console/setup" class="btn btn--ghost btn--sm">{{ t('c_zo_sites.ss_connect') }}</Link>
        </div>
        <!-- W-1107: with one connection the setup page stays one press away, for the sign-in and for a second account. -->
        <form v-else class="me-form" @submit.prevent="saveConnection">
            <Field id="sit-ss-pick" :label="t('c_zo_sites.ss_f_connection')"><template #control="{ id }"><select :id="id" v-model="choice" class="select">
                <option value="">{{ t('c_zo_sites.ss_off') }}</option>
                <option v-for="c in data.choices" :key="c.id" :value="c.id" :disabled="!c.valid">{{ c.valid ? c.label : t('c_zo_sites.ss_invalid', { label: c.label }) }}</option>
            </select></template></Field>
            <div class="ssc-actions">
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_zo_sites.ss_save') }}</Btn>
                <Btn v-if="data.current" variant="ghost" :disabled="busy" @click="refresh">{{ t('c_zo_sites.ss_refresh') }}</Btn>
                <Link href="/connections/services/search_console/setup" class="btn btn--ghost btn--sm">{{ t('c_zq_connect.ss_open_setup') }}</Link>
            </div>
        </form>
        <template v-if="figures">
            <p v-if="!figures.ok && figures.message" class="muted ssc-note" role="status">{{ figures.message }}</p>
            <template v-if="figures.from">
                <p class="ssc-note">{{ t('c_zo_sites.ss_period', { from: figures.from, to: figures.to, site: figures.property }) }}</p>
                <dl class="ssc-facts">
                    <div><dt>{{ t('c_zo_sites.ss_col_clicks') }}</dt><dd>{{ n(figures.clicks) }}</dd></div>
                    <div><dt>{{ t('c_zo_sites.ss_col_views') }}</dt><dd>{{ n(figures.views) }}</dd></div>
                </dl>
                <DataTable v-if="figures.queries.length" :columns="columns" :rows="figures.queries" row-key="query" :caption="t('c_zo_sites.ss_queries_caption')" />
                <p v-else class="muted">{{ t('c_zo_sites.ss_no_queries') }}</p>
            </template>
        </template>
    </section>
</template>

<style scoped>
.muted { color: var(--gov-fg-muted); }
.ssc-note { justify-self: start; margin: 0; }
.ssc-gap { margin-block: var(--space-4) 0; font-size: var(--text-base); }
.ssc-actions { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.ssc-facts { display: flex; flex-wrap: wrap; gap: var(--space-4); margin: 0; }
.ssc-facts dt { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.ssc-facts dd { margin: 0; font-size: var(--text-xl); font-weight: 600; }
</style>
