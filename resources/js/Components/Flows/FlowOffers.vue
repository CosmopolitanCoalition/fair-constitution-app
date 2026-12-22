<script setup>
/**
 * Flows/FlowOffers — "Learn by doing": the guides the box offers the person now (lane GF8).
 *
 *   <FlowOffers />                 the Today page: at most three, most relevant first
 *   <FlowOffers space="community" />   the Community home: the guides of that space, an office first
 *   <FlowOffers :max="10" :seed="offers" />   the Learn by doing page, from its props
 *
 * Each offer says why in one plain line ("You became Speaker of the chamber of Riverton."), and has
 * Practice, Do it now (only when the act may start from here), Not now and Do not show again.
 * The server decides every offer from the person's own facts (App\Services\Flows\Offers\FlowOffers).
 * An offer shows as new once: the strip marks what it showed. The words: the flow's own catalogue
 * (title, reason) and c_flow_launch. No offer: nothing is drawn.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { dismissOffer, loadOffers, markSeen, offerState } from '@/flows/offerStore.js';
import { spaceOffers, todayOffers } from '@/flows/offers.js';

const props = defineProps({
    /** The most offers shown. */
    max: { type: Number, default: 3 },
    /** The offers from the page's props; null: ask the server. */
    seed: { type: Array, default: null },
    /** The heading id; two strips on one page need two ids. */
    headingId: { type: String, default: 'flow-offers-h' },
    /** False on a page that has its own link to all guides. */
    moreLink: { type: Boolean, default: true },
    /** Only the guides of this space ('community'); '' shows all. */
    space: { type: String, default: '' },
});

const { t, locale } = useI18n({ useScope: 'global' });
const w = (key, args) => t('c_flow_launch.' + key, args || {});
const own = (o, key) => (key ? t(o.catalogue + '.' + key, { place: o.place || w('offer_place_any') }) : '');
const list = computed(() => (props.space ? spaceOffers(offerState.offers, props.space, props.max) : todayOffers(offerState.offers, props.max)));
/* The offers that were new when the strip first showed them keep their "New" mark on this visit. */
const shownNew = ref(new Set());

function day(v) {
    const d = new Date(String(v).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return String(v);
    try {
        return d.toLocaleDateString(locale.value, { weekday: 'long', day: 'numeric', month: 'long' });
    } catch {
        return d.toDateString();
    }
}

onMounted(async () => {
    if (Array.isArray(props.seed)) {
        offerState.offers = props.seed;
        offerState.fresh = props.seed.filter((o) => o && o.new).length;
        offerState.loaded = true;
    } else {
        await loadOffers();
    }
    const shown = list.value.filter((o) => o.new).map((o) => o.flow);
    shownNew.value = new Set(shown);
    if (shown.length) markSeen(shown);
});
</script>

<template>
    <section v-if="list.length" class="frame-card flow-offers" :aria-labelledby="headingId" data-home-slot="offers">
        <div class="frame-card-head">
            <h2 :id="headingId">{{ w('offers_title') }}</h2>
            <a v-if="moreLink" href="/learn/flows" class="frame-card-more">{{ w('offers_more') }}</a>
        </div>
        <p class="flow-offers-intro">{{ w('offers_intro') }}</p>
        <ul class="flow-offers-list">
            <li v-for="o in list" :key="o.flow" class="flow-offer" :class="{ 'is-new': shownNew.has(o.flow) }" :data-flow="o.flow">
                <p class="flow-offer-name">
                    <span v-if="shownNew.has(o.flow)" class="frame-chip frame-chip--info flow-offer-new">{{ w('offer_new') }}</span>
                    <strong>{{ own(o, o.title) }}</strong>
                </p>
                <p class="flow-offer-reason">{{ own(o, o.reason) }}</p>
                <p v-if="o.since" class="flow-offer-since">{{ w('offer_since', { day: day(o.since) }) }}</p>
                <div class="flow-offer-acts">
                    <a v-if="o.start_href" :href="o.start_href" class="btn btn--primary btn--sm flow-offer-start">{{ w('offer_start') }}</a>
                    <a v-if="o.practice_href" :href="o.practice_href" class="btn btn--secondary btn--sm flow-offer-practice">{{ w('offer_practice') }}</a>
                    <button type="button" class="btn btn--ghost btn--sm flow-offer-later" @click="dismissOffer(o.flow, false)">{{ w('offer_not_now') }}</button>
                    <button type="button" class="btn btn--ghost btn--sm flow-offer-never" @click="dismissOffer(o.flow, true)">{{ w('offer_never') }}</button>
                </div>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.flow-offers-intro { margin: 0 0 var(--space-2); }
.flow-offers-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); }
.flow-offer { display: flex; flex-direction: column; gap: var(--space-1); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-md, .5rem); min-width: 0; }
.flow-offer.is-new { border-width: 2px; border-color: var(--gov-primary); }
.flow-offer-name, .flow-offer-reason, .flow-offer-since { margin: 0; overflow-wrap: anywhere; }
.flow-offer-name { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); font-size: var(--text-lg, 1.125rem); }
.flow-offer-since { font-size: var(--text-sm, .875rem); color: var(--gov-fg-muted, inherit); }
.flow-offer-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: auto; padding-block-start: var(--space-2); }
/* Touch and TV: the buttons keep a large target. */
.flow-offer-acts .btn { min-block-size: 2.75rem; }
:root[data-screen='tv'] .flow-offer-acts .btn { min-block-size: 3.5rem; font-size: 1.25rem; }
</style>
