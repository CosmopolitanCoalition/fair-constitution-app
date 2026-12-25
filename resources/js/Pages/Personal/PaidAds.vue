<script setup>
/**
 * W-1114: paid ads for own posts, on the ad account of the owner at the outside service. The service
 * takes the money, never this box. A plan costs nothing. "Make it at the service" puts the ad there
 * switched off. It starts only when a person confirms the exact total. A stop works at once.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import OwnerSelect from '@/Components/Social/OwnerSelect.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import AdForm from '@/Components/Social/AdForm.vue';
import { ask, countryNames, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ owners: { type: Array, default: () => [] }, owner: { type: String, default: 'me' } });
const { t, locale } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const owner = ref(props.owner), list = ref(null), editing = ref(null), confirming = ref(''), agreed = ref(false), removing = ref('');
let timer = null, gone = false;

const query = new URLSearchParams(String(usePage().url || '').split('?')[1] || '');
const start = ['sent', 'archive'].includes(query.get('kind')) && query.get('post') ? { kind: query.get('kind'), id: query.get('post') } : null;
const usable = computed(() => (list.value?.accounts || []).some((a) => a.can && a.on && a.connected));
const CHIP = { running: 'ok', starting: 'info', making: 'info', stopping: 'info', failed: 'warn' };

const load = () => run(async () => { list.value = await ask(withQuery('/posts/ads', { owner: owner.value })); });
function put(ad) { list.value.ads = list.value.ads.some((x) => x.id === ad.id) ? list.value.ads.map((x) => (x.id === ad.id ? ad : x)) : [ad, ...list.value.ads]; }
// An ad on its way at the service is read again until it stands still.
function look() {
    clearTimeout(timer);
    if (gone) return;
    timer = setTimeout(async () => {
        const moving = (list.value?.ads || []).filter((x) => ['making', 'starting', 'stopping'].includes(x.state));
        for (const x of moving.slice(0, 5)) { try { put(await ask(`/posts/ads/${x.id}`)); } catch { /* read again next time */ } }
        look();
    }, 4000);
}
onMounted(async () => { await load(); if (start && usable.value) editing.value = 'new'; look(); });
onBeforeUnmount(() => { gone = true; clearTimeout(timer); });

const act = (ad, what, body = null, done = '') => run(async () => { const j = await ask(`/posts/ads/${ad.id}/${what}`, 'POST', body); confirming.value = ''; agreed.value = false; return j; }, done)
    .then(async (j) => { if (j?.id) put(j); else if (j) await load(); });
const turn = (a, on) => run(async () => { list.value.accounts = (await ask(`/posts/ads/accounts/${a.id}`, 'PUT', { owner: owner.value, on })).accounts; });
const remove = (ad) => run(async () => { await ask(`/posts/ads/${ad.id}`, 'DELETE'); removing.value = ''; list.value = await ask(withQuery('/posts/ads', { owner: owner.value })); }, t('c_outsocial.ad_removed'));
function saved(ad) { editing.value = null; if (ad?.id) put(ad); else load(); notice.value = t('c_outsocial.ad_saved'); }
function confirm(ad) { confirming.value = confirming.value === ad.id ? '' : ad.id; agreed.value = false; }
const web = (u) => /^https:\/\//.test(u || '');
const safe = (u) => web(u) || (typeof u === 'string' && u.startsWith('/') && !u.startsWith('//'));
</script>

<template>
    <MePage page="workspace-ads">
        <template #intro>{{ t('c_outsocial.ads_intro') }}</template>
        <template #actions>
            <Btn v-if="usable" variant="primary" size="sm" icon="plus" class="car-hide" @click="editing = 'new'">{{ t('c_outsocial.ad_new') }}</Btn>
            <Link href="/workspace/post-figures" class="btn btn--ghost btn--sm">{{ t('c_outsocial.fig_title') }}</Link>
        </template>
        <template v-if="owners.length > 1" #tabs><OwnerSelect v-model="owner" :owners="owners" :disabled="busy" @change="editing = null; load()" /></template>

        <PageSays :notice="notice" :error="error" :problems="problems" />
        <FlowLaunchCards surface="me.ads" :level="2" />
        <p v-if="!list && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>
        <section v-if="list && editing" class="frame-card car-hide" aria-labelledby="so-ad-form">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="so-ad-form">{{ editing === 'new' ? t('c_outsocial.ad_new') : t('c_outsocial.ad_change') }}</h2></div>
            <AdForm :key="editing === 'new' ? 'new' : editing.id" :owner="owner" :list="list" :ad="editing === 'new' ? null : editing" :start="start" @saved="saved" @close="editing = null" />
        </section>

        <section v-if="list" class="frame-card" aria-labelledby="so-ads">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="flag" size="sm" /></span><h2 id="so-ads">{{ t('c_outsocial.ads_list') }}</h2></div>
            <EmptyState v-if="!list.ads.length" icon="flag" :title="t('c_outsocial.ads_none')" :body="usable ? t('c_outsocial.ads_none_body') : t('c_outsocial.ads_need_account')" />
            <ul v-else class="frame-list">
                <li v-for="ad in list.ads" :key="ad.id" class="frame-row so-ad">
                    <article :aria-label="t('c_outsocial.ad_one', { name: ad.name })">
                        <div class="so-line"><span class="frame-chip frame-chip--warn">{{ t('c_outsocial.ad_mark') }}</span><h3>{{ ad.name }}</h3>
                            <span class="frame-chip" :class="`frame-chip--${CHIP[ad.state] || 'muted'}`" role="status">{{ ad.state_label }}</span></div>
                        <p class="frame-row-s">{{ t('c_outsocial.ad_on', { name: ad.platform_name, account: ad.ad_account_name || ad.ad_account }) }}</p>
                        <p v-if="ad.post.text" class="me-prose">{{ ad.post.text }}</p>
                        <p v-if="web(ad.post.url)"><a :href="ad.post.url" target="_blank" rel="noopener">{{ t('c_outsocial.see_post') }}</a></p>
                        <dl class="so-facts">
                            <div><dt>{{ t('c_outsocial.ad_total') }}</dt><dd>{{ ad.total_label }}</dd></div>
                            <div><dt>{{ t('c_outsocial.ad_time') }}</dt><dd>{{ ad.starts_at ? t('c_outsocial.ad_from_to', { from: fmt.dateTime(ad.starts_at), to: fmt.dateTime(ad.ends_at) }) : t('c_outsocial.ad_to', { to: fmt.dateTime(ad.ends_at) }) }}</dd></div>
                            <div><dt>{{ t('c_outsocial.ad_who') }}</dt><dd>{{ t('c_outsocial.ad_people', { places: listText(countryNames(ad.audience?.countries, locale)), min: ad.audience?.age_min ?? list.ages[0], max: ad.audience?.age_max ?? list.ages[1] }) }}</dd></div>
                            <div v-if="ad.confirmed_by"><dt>{{ t('c_outsocial.ad_confirmed') }}</dt><dd>{{ ad.confirmed_by }}</dd></div>
                            <template v-if="ad.results">
                                <div><dt>{{ t('c_outsocial.ad_spent') }}</dt><dd>{{ ad.results.spent_label }}</dd></div>
                                <div><dt>{{ t('c_outsocial.ad_left') }}</dt><dd>{{ ad.results.left_label }}</dd></div>
                                <div><dt>{{ t('c_outsocial.n_seen') }}</dt><dd>{{ fmt.number(ad.results.seen) }}</dd></div>
                                <div v-if="ad.results.reached !== undefined && ad.results.reached !== null"><dt>{{ t('c_outsocial.n_reached') }}</dt><dd>{{ fmt.number(ad.results.reached) }}</dd></div>
                                <div><dt>{{ t('c_outsocial.n_pressed') }}</dt><dd>{{ fmt.number(ad.results.pressed) }}</dd></div>
                            </template>
                        </dl>
                        <p v-if="ad.read_at" class="frame-row-s">{{ t('c_outsocial.read_at', { when: fmt.dateTime(ad.read_at) }) }}</p>
                        <p v-if="ad.end_label">{{ ad.end_label }}</p>
                        <p v-if="ad.message" class="field-error">{{ ad.message }}</p>
                        <div class="frame-card-foot">
                            <Btn v-if="ad.can.stop" variant="danger" size="sm" :aria-label="t('c_outsocial.ad_stop_one', { name: ad.name })" @click="act(ad, 'stop')">{{ t('c_outsocial.ad_stop') }}</Btn>
                            <Btn v-if="ad.can.start" variant="primary" size="sm" :disabled="busy" :aria-expanded="confirming === ad.id" @click="confirm(ad)">{{ t('c_outsocial.ad_start') }}</Btn>
                            <Btn v-if="ad.can.make" variant="secondary" size="sm" :disabled="busy" @click="act(ad, 'make')">{{ t('c_outsocial.ad_make') }}</Btn>
                            <Btn v-if="ad.can.change" variant="ghost" size="sm" :disabled="busy" class="car-hide" @click="editing = ad">{{ t('c_outsocial.ad_change') }}</Btn>
                            <a v-if="web(ad.manage)" :href="ad.manage" target="_blank" rel="noopener" class="btn btn--ghost btn--sm">{{ t('c_outsocial.at_service', { name: ad.platform_name }) }}</a>
                            <Btn v-if="ad.can.remove && removing !== ad.id" variant="ghost" size="sm" :disabled="busy" @click="removing = ad.id">{{ t('c_outsocial.remove') }}</Btn>
                            <template v-if="removing === ad.id"><Btn variant="danger" size="sm" :disabled="busy" @click="remove(ad)">{{ t('c_outsocial.ad_remove_do') }}</Btn><Btn variant="secondary" size="sm" @click="removing = ''">{{ t('c_outsocial.keep') }}</Btn></template>
                        </div>
                        <p v-if="ad.state === 'paused' && !ad.can.start && !list.can_confirm" class="frame-row-s">{{ t('c_outsocial.ad_needs_officer') }}</p>
                        <form v-if="confirming === ad.id" class="so-confirm" @submit.prevent="act(ad, 'start', { total: ad.total, currency: ad.currency })">
                            <p>{{ t('c_outsocial.ad_ask', { total: ad.total_label, name: ad.platform_name }) }}</p>
                            <CheckboxField v-model="agreed" required>{{ t('c_outsocial.ad_agree', { total: ad.total_label }) }}</CheckboxField>
                            <div class="frame-card-foot"><Btn type="submit" variant="primary" :disabled="busy || !agreed">{{ t('c_outsocial.ad_start_do', { total: ad.total_label }) }}</Btn><Btn variant="secondary" @click="confirming = ''">{{ t('c_outsocial.close') }}</Btn></div>
                        </form>
                    </article>
                </li>
            </ul>
        </section>

        <section v-if="list" class="frame-card" aria-labelledby="so-ad-acc">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="key" size="sm" /></span><h2 id="so-ad-acc">{{ t('c_outsocial.ads_accounts') }}</h2></div>
            <p class="muted">{{ t('c_outsocial.ads_accounts_intro') }}</p>
            <p v-if="!list.accounts.length">{{ t('c_outsocial.acc_none') }} <Link href="/connections/services">{{ t('c_outsocial.connect') }}</Link></p>
            <ul v-else class="frame-list">
                <li v-for="a in list.accounts" :key="a.id" class="frame-row so-ad-acc">
                    <span class="frame-row-main"><span class="frame-row-t">{{ [a.platform_name, a.name].filter(Boolean).join(' · ') }}</span>
                        <span v-if="!a.can" class="frame-row-s">{{ a.why || t('c_outsocial.ads_not_here') }}</span>
                        <span v-else-if="!a.connected" class="frame-row-s">{{ t('c_outsocial.acc_not_connected') }}</span>
                        <span v-else-if="a.on && a.permission" class="frame-row-s">{{ a.permission.how }}
                            <a v-if="safe(a.permission.sign_in)" :href="a.permission.sign_in">{{ t('c_outsocial.sign_in_again') }}</a>
                            <a v-if="web(a.permission.link)" :href="a.permission.link" target="_blank" rel="noopener">{{ t('c_outsocial.at_service', { name: a.platform_name }) }}</a></span></span>
                    <span v-if="a.can" class="frame-row-end"><span class="frame-chip" :class="a.on ? 'frame-chip--ok' : 'frame-chip--muted'">{{ a.on ? t('c_outsocial.is_on') : t('c_outsocial.is_off') }}</span>
                        <Btn variant="secondary" size="sm" :disabled="busy || (!a.on && !a.connected)" :aria-label="t(a.on ? 'c_outsocial.off_one' : 'c_outsocial.on_one', { name: a.platform_name })" @click="turn(a, !a.on)">{{ a.on ? t('c_outsocial.off') : t('c_outsocial.on') }}</Btn></span>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
.so-ad { display: block; padding-block: var(--space-3); }
.so-ad article { display: grid; gap: var(--space-2); min-inline-size: 0; }
.so-ad :is(p, h3) { margin: 0; }
.so-ad h3 { font-size: var(--text-lg); }
.so-line { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.so-facts { margin: 0; display: grid; gap: var(--space-2) var(--space-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr)); }
.so-facts dt { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.so-facts dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.so-confirm { display: grid; gap: var(--space-2); padding: var(--space-3); border: 2px solid var(--gov-gold); border-radius: var(--radius-lg); }
.so-check { display: flex; gap: var(--space-3); align-items: center; min-block-size: 2.75rem; }
.so-ad-acc { flex-wrap: wrap; }
.so-ad-acc .frame-row-main { flex: 1 1 16rem; }
</style>
