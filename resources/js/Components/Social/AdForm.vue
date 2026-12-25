<script setup>
/**
 * W-1114: the plan of one ad: which post, on which ad account, who sees it, how long and the most it
 * may cost. Saving the plan spends nothing and shows nothing to anybody.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, countries, countryNames, isoFromLocal, localInput, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';

const props = defineProps({
    owner: { type: String, required: true }, list: { type: Object, required: true },
    /** The ad to change, or null for a new one. */
    ad: { type: Object, default: null },
    /** The post the person came with: { kind, id }. */
    start: { type: Object, default: null },
});
const emit = defineEmits(['saved', 'close']);
const { t, locale } = useI18n();
const { busy, error, notice, problems, run } = useSocialPage();
const usable = computed(() => props.list.accounts.filter((a) => a.can && a.on && a.connected));
const a = props.ad;
const form = ref({
    account_id: a?.account_id || (usable.value.length === 1 ? usable.value[0].id : ''), ad_account: a?.ad_account || '', name: a?.name || '', total: a?.total || '',
    kind: a?.post.kind || props.start?.kind || 'sent', post: a?.post.kind === 'link' ? a?.post.url || a?.post.id || '' : a?.post.id || props.start?.id || '',
    countries: [...(a?.audience?.countries || [])], age_min: a?.audience?.age_min ?? props.list.ages[0], age_max: a?.audience?.age_max ?? props.list.ages[1],
    category: a?.category || 'none', advertiser: a?.advertiser || '', starts: localInput(a?.starts_at), ends: localInput(a?.ends_at),
});
const adAccounts = ref([]), posts = ref([]);
const all = computed(() => countries(locale.value));
const names = computed(() => countryNames(form.value.countries, locale.value));
const currency = computed(() => adAccounts.value.find((x) => x.id === form.value.ad_account)?.currency || a?.currency || '');

const readAccounts = () => run(async () => {
    adAccounts.value = [];
    if (!form.value.account_id) return;
    adAccounts.value = (await ask(withQuery(`/posts/ads/accounts/${form.value.account_id}`, { owner: props.owner }))).ad_accounts;
    const ok = adAccounts.value.filter((x) => x.usable);
    if (!ok.some((x) => x.id === form.value.ad_account)) form.value.ad_account = ok.length === 1 ? ok[0].id : '';
});
async function readPosts() {
    posts.value = [];
    if (form.value.kind === 'link') return;
    try {
        const j = await ask(form.value.kind === 'sent' ? withQuery('/posts/figures', { owner: props.owner }) : withQuery('/posts/archive', { owner: props.owner }));
        posts.value = j.data.map((p) => ({ id: p.post_id || p.id, text: `${p.platform_name || p.platform}: ${(p.text || p.title || t('c_outsocial.no_text')).slice(0, 80)}` }));
    } catch { /* the list stays empty, and the form says that there is no post */ }
}
onMounted(async () => { await readAccounts(); await readPosts(); });
function addCountry(code) { if (code && !form.value.countries.includes(code)) form.value.countries.push(code); }

async function save() {
    const f = form.value;
    const body = {
        owner: props.owner, account_id: f.account_id, ad_account: f.ad_account, name: f.name, total: String(f.total).trim(), post: { kind: f.kind, id: f.post }, countries: f.countries,
        age_min: Number(f.age_min), age_max: Number(f.age_max), category: f.category, advertiser: f.advertiser || null, starts_at: isoFromLocal(f.starts), ends_at: isoFromLocal(f.ends),
    };
    const j = await run(() => ask(a ? `/posts/ads/${a.id}` : '/posts/ads', a ? 'PUT' : 'POST', body));
    if (j) emit('saved', j);
}
</script>

<template>
    <form class="me-form" :aria-label="ad ? t('c_outsocial.ad_change') : t('c_outsocial.ad_new')" @submit.prevent="save">
        <p class="muted">{{ t('c_outsocial.ad_form_intro') }}</p>
        <fieldset class="so-part"><legend>{{ t('c_outsocial.ad_grp_what') }}</legend>
            <Field :label="t('c_outsocial.ad_account')">
                <template #control="{ id }"><select :id="id" v-model="form.account_id" class="select" required @change="readAccounts">
                    <option value="" disabled>{{ t('c_outsocial.choose') }}</option>
                    <option v-for="x in usable" :key="x.id" :value="x.id">{{ [x.platform_name, x.name].filter(Boolean).join(' · ') }}</option>
                </select></template>
            </Field>
            <Field :label="t('c_outsocial.ad_pays')" :hint="t('c_outsocial.ad_pays_hint')">
                <template #control="{ id, describedBy }"><select :id="id" v-model="form.ad_account" class="select" required :aria-describedby="describedBy">
                    <option value="" disabled>{{ t('c_outsocial.choose') }}</option>
                    <option v-for="x in adAccounts" :key="x.id" :value="x.id" :disabled="!x.usable">{{ t('c_outsocial.ad_account_one', { name: x.name, currency: x.currency }) }}</option>
                </select></template>
            </Field>
            <Field :label="t('c_outsocial.ad_post_from')">
                <template #control="{ id }"><select :id="id" v-model="form.kind" class="select" @change="form.post = ''; readPosts()">
                    <option v-for="k in ['sent', 'archive', 'link']" :key="k" :value="k">{{ t(`c_outsocial.ad_from_${k}`) }}</option>
                </select></template>
            </Field>
            <Field v-if="form.kind === 'link'" :label="t('c_outsocial.ad_link')">
                <template #control="{ id }"><input :id="id" v-model="form.post" type="url" class="field-input" required maxlength="300"></template>
            </Field>
            <Field v-else :label="t('c_outsocial.ad_post')" :hint="posts.length ? null : t('c_outsocial.ad_no_posts')">
                <template #control="{ id, describedBy }"><select :id="id" v-model="form.post" class="select" required :aria-describedby="describedBy">
                    <option value="" disabled>{{ t('c_outsocial.choose') }}</option>
                    <option v-if="form.post && !posts.some((p) => p.id === form.post)" :value="form.post">{{ ad?.post.text || t('c_outsocial.ad_this_post') }}</option>
                    <option v-for="p in posts" :key="p.id" :value="p.id">{{ p.text }}</option>
                </select></template>
            </Field>
            <Field :label="t('c_outsocial.ad_name')" :hint="t('c_outsocial.ad_name_hint')">
                <template #control="{ id, describedBy }"><input :id="id" v-model="form.name" class="field-input" required maxlength="80" :aria-describedby="describedBy"></template>
            </Field>
        </fieldset>
        <fieldset class="so-part"><legend>{{ t('c_outsocial.ad_grp_money') }}</legend>
            <Field :label="currency ? t('c_outsocial.ad_total_in', { currency }) : t('c_outsocial.ad_total')" :hint="t('c_outsocial.ad_total_hint')">
                <template #control="{ id, describedBy }"><input :id="id" v-model="form.total" class="field-input" inputmode="decimal" required maxlength="12" :aria-describedby="describedBy"></template>
            </Field>
            <div class="me-form-pair">
                <Field :label="t('c_outsocial.ad_starts')" :hint="t('c_outsocial.ad_starts_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form.starts" type="datetime-local" class="field-input" :aria-describedby="describedBy"></template></Field>
                <Field :label="t('c_outsocial.ad_ends')" :hint="t('c_outsocial.ad_ends_hint', { n: list.most_days })"><template #control="{ id, describedBy }"><input :id="id" v-model="form.ends" type="datetime-local" class="field-input" required :aria-describedby="describedBy"></template></Field>
            </div>
        </fieldset>
        <fieldset class="so-part"><legend>{{ t('c_outsocial.ad_who') }}</legend>
            <Field :label="t('c_outsocial.ad_country')">
                <template #control="{ id }"><select :id="id" class="select" value="" @change="addCountry($event.target.value); $event.target.value = ''">
                    <option value="">{{ t('c_outsocial.ad_country_add') }}</option>
                    <option v-for="c in all" :key="c.code" :value="c.code">{{ c.name }}</option>
                </select></template>
            </Field>
            <ul v-if="form.countries.length" class="so-tags" :aria-label="t('c_outsocial.ad_country')">
                <li v-for="(c, i) in form.countries" :key="c"><Btn variant="ghost" size="sm" icon="x" :aria-label="t('c_outsocial.ad_country_drop', { name: names[i] })" @click="form.countries.splice(i, 1)">{{ names[i] }}</Btn></li>
            </ul>
            <div class="me-form-pair">
                <Field :label="t('c_outsocial.ad_age_min')"><template #control="{ id }"><input :id="id" v-model="form.age_min" type="number" class="field-input" :min="list.ages[0]" :max="list.ages[1]"></template></Field>
                <Field :label="t('c_outsocial.ad_age_max')"><template #control="{ id }"><input :id="id" v-model="form.age_max" type="number" class="field-input" :min="list.ages[0]" :max="list.ages[1]"></template></Field>
            </div>
            <Field :label="t('c_outsocial.ad_category')" :hint="t('c_outsocial.ad_category_hint')">
                <template #control="{ id, describedBy }"><select :id="id" v-model="form.category" class="select" :aria-describedby="describedBy"><option v-for="c in list.categories" :key="c.key" :value="c.key">{{ c.label }}</option></select></template>
            </Field>
            <Field :label="t('c_outsocial.ad_advertiser')" :hint="t('c_outsocial.ad_advertiser_hint')">
                <template #control="{ id, describedBy }"><input :id="id" v-model="form.advertiser" class="field-input" maxlength="100" :aria-describedby="describedBy"></template>
            </Field>
        </fieldset>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <div class="frame-card-foot"><Btn type="submit" variant="primary" :disabled="busy || !form.countries.length">{{ t('c_outsocial.ad_save') }}</Btn>
            <Btn variant="ghost" @click="emit('close')">{{ t('c_outsocial.close') }}</Btn></div>
    </form>
</template>

<style scoped>
.so-part { display: grid; gap: var(--space-3); margin: 0; padding: 0; border: 0; min-inline-size: 0; }
.so-part legend { padding: 0; margin-block-end: var(--space-2); font-weight: var(--weight-semibold, 600); }
.so-tags { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--space-2); }
</style>
