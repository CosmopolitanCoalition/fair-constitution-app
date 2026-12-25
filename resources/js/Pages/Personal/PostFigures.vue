<script setup>
/**
 * W-1114: the numbers of each post in each place, beside its numbers on this site. A number of an ad
 * stands apart, because it was paid for. A service that gives no numbers says so; no number is made up.
 */
import { onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import OwnerSelect from '@/Components/Social/OwnerSelect.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ owners: { type: Array, default: () => [] }, owner: { type: String, default: 'me' } });
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const owner = ref(props.owner), rows = ref(null), reading = ref('');
const query = new URLSearchParams(String(usePage().url || '').split('?')[1] || '');
const one = ref(['archive', 'feed'].includes(query.get('source')) && query.get('post') ? { source: query.get('source'), post: query.get('post') } : null);
const NUMBERS = ['seen', 'reached', 'liked', 'answered', 'shared', 'pressed'];
const numbers = (n) => NUMBERS.filter((k) => n && n[k] !== undefined && n[k] !== null).map((k) => ({ key: k, n: n[k] }));

const load = () => run(async () => { rows.value = (await ask(withQuery('/posts/figures', { owner: owner.value, ...(one.value || {}) }))).data; });
onMounted(load);
async function read(p) {
    reading.value = p.post_id;
    const j = await run(() => ask(`/posts/figures/${p.post_id}`, 'POST'));
    if (j) rows.value = rows.value.map((x) => (x.post_id === j.post_id ? j : x));
    reading.value = '';
}
const adHref = (p) => withQuery('/workspace/ads', { owner: owner.value === 'me' ? '' : owner.value, kind: 'sent', post: p.post_id });
</script>

<template>
    <MePage page="workspace-post-figures">
        <template #intro>{{ t('c_outsocial.fig_intro') }}</template>
        <template #actions>
            <Link href="/workspace/posts" class="btn btn--ghost btn--sm">{{ t('c_outsocial.go_queue') }}</Link>
            <Link href="/workspace/ads" class="btn btn--ghost btn--sm">{{ t('c_outsocial.ads_title') }}</Link>
        </template>
        <template v-if="owners.length > 1" #tabs><OwnerSelect v-model="owner" :owners="owners" :disabled="busy" @change="one = null; load()" /></template>

        <PageSays :notice="notice" :error="error" :problems="problems" />
        <p v-if="one"><Btn variant="ghost" size="sm" @click="one = null; load()">{{ t('c_outsocial.fig_all') }}</Btn></p>
        <p v-if="!rows && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>
        <EmptyState v-if="rows && !rows.length" icon="bar-chart" :title="t('c_outsocial.fig_none')" :body="t('c_outsocial.fig_none_body')">
            <Link href="/workspace/posts" class="btn btn--ghost btn--sm">{{ t('c_outsocial.go_queue') }}</Link>
        </EmptyState>
        <section v-for="p in rows || []" :key="p.post_id" class="frame-card" :aria-labelledby="`so-f-${p.post_id}`">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="bar-chart" size="sm" /></span><h2 :id="`so-f-${p.post_id}`">{{ p.platform_name }}</h2>
                <span class="frame-row-s">{{ p.sent_at ? fmt.dateTime(p.sent_at) : '' }}</span></div>
            <p class="me-prose">{{ p.text || t('c_outsocial.no_text') }}</p>
            <div class="so-places">
                <div><h3>{{ t('c_outsocial.fig_there', { name: p.platform_name }) }}</h3>
                    <dl v-if="numbers(p.there).length"><div v-for="x in numbers(p.there)" :key="x.key"><dt>{{ t(`c_outsocial.n_${x.key}`) }}</dt><dd>{{ fmt.number(x.n) }}</dd></div></dl>
                    <p v-else class="muted">{{ p.can_read ? t('c_outsocial.fig_not_read') : p.note }}</p>
                    <p v-if="p.can_read && p.note" class="frame-row-s">{{ p.note }}</p>
                    <p v-if="p.read_at" class="frame-row-s">{{ t('c_outsocial.read_at', { when: fmt.dateTime(p.read_at) }) }}</p></div>
                <div v-if="p.site"><h3>{{ t('c_outsocial.fig_here') }}</h3>
                    <dl><div v-for="x in numbers(p.site)" :key="x.key"><dt>{{ t(`c_outsocial.n_${x.key}`) }}</dt><dd>{{ fmt.number(x.n) }}</dd></div></dl></div>
                <div v-for="a in p.ads" :key="a.id"><h3><span class="frame-chip frame-chip--warn">{{ t('c_outsocial.ad_mark') }}</span> {{ a.state_label }}</h3>
                    <dl v-if="numbers(a.results).length"><div v-for="x in numbers(a.results)" :key="x.key"><dt>{{ t(`c_outsocial.n_${x.key}`) }}</dt><dd>{{ fmt.number(x.n) }}</dd></div></dl>
                    <p v-else class="muted">{{ t('c_outsocial.fig_not_read') }}</p></div>
            </div>
            <p v-if="p.message" class="field-error">{{ p.message }}</p>
            <div class="frame-card-foot">
                <Btn v-if="p.can_read" variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.fig_read_one', { name: p.platform_name })" @click="read(p)">{{ reading === p.post_id ? t('c_outsocial.loading') : t('c_outsocial.fig_read') }}</Btn>
                <a v-if="/^https:/.test(p.url || '')" :href="p.url" target="_blank" rel="noopener" class="btn btn--ghost btn--sm"><Icon name="external-link" size="sm" />{{ t('c_outsocial.see_post') }}</a>
                <Link :href="adHref(p)" class="btn btn--ghost btn--sm">{{ t('c_outsocial.promote') }}</Link>
            </div>
        </section>
    </MePage>
</template>

<style scoped>
.so-places { display: grid; gap: var(--space-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
.so-places h3 { margin: 0 0 var(--space-2); font-size: var(--text-base); }
.so-places dl { margin: 0; display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-4); }
.so-places dt { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.so-places dd { margin: 0; font-size: var(--text-xl); font-weight: 700; }
</style>
