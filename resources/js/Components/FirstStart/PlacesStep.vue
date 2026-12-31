<script setup>
/**
 * FirstStart/PlacesStep - the screen "Your places". Shows each place with its chain from the
 * neighbourhood to the planet, adds more places (home, work, a second home) with WhereStep, removes
 * them, and saves the list through POST /first-start/places. The first fixed place is the home: its
 * residency is filed through the existing residency claim path on the server.
 *
 * Props
 *   places  the places so far: WhereStep results ({ label, mode, lat?, lng?, jurisdiction_id?, chain })
 * Emits
 *   done  { places: [{ id, label, mode, jurisdiction_id, is_home, chain }], residency, rule, unplaced }
 *         residency: 'confirmed' | 'waiting' | 'kept' | 'none' | 'not_recorded'
 *         rule: { instant, days } from the server (ResidencyService::rule), or null. instant means the
 *         person is verified. The page shows the rule as given and computes nothing.
 *         verified_via: 'first_start' | 'owner' | 'vouch' | null, from the server.
 *   done  { places: [], residency: 'none', unplaced: [], skipped: true } when skipped with no place
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PlaceCrumbs from './PlaceCrumbs.vue';
import WhereStep from './WhereStep.vue';
import { firstStartPost } from './firstStartApi.js';

const props = defineProps({
    places: { type: Array, default: () => [] },
    // flow.inside: the one Back of the page closes "add a place" first.
    inside: { type: Function, default: null },
});
const emit = defineEmits(['done']);
const { t } = useI18n();

const list = ref(props.places.filter((p) => p && !p.skipped));
const adding = ref(false);
const busy = ref(false);
const error = ref('');
const saved = ref(null);
const heading = ref(null);
const result = ref(null);

const homeIndex = computed(() => list.value.findIndex((p) => p.mode !== 'move'));
const homeName = computed(() => {
    const home = saved.value?.places.find((p) => p.is_home);
    return home?.chain?.[0]?.name || home?.label || '';
});

onMounted(focusHeading);
async function focusHeading() { await nextTick(); heading.value?.focus(); }

function added(place) {
    adding.value = false;
    saved.value = null;
    if (!place.skipped) list.value.push(place);
    focusHeading();
}

props.inside?.(() => {
    if (!adding.value) return false;
    added({ skipped: true });
    return true;
});

function remove(i) {
    list.value.splice(i, 1);
    saved.value = null;
}

async function save() {
    busy.value = true;
    error.value = '';
    try {
        const body = list.value.map((p) => ({
            label: p.label, mode: p.mode,
            ...(p.jurisdiction_id && p.mode === 'place' ? { jurisdiction_id: p.jurisdiction_id } : {}),
            ...(['current', 'coords', 'address'].includes(p.mode) ? { lat: p.lat, lng: p.lng } : {}),
        }));
        saved.value = await firstStartPost('places', { places: body, timezone: list.value.find((p) => p.timezone)?.timezone ?? null }, t);
        if (saved.value.residency === 'none' && !saved.value.unplaced.length) emit('done', saved.value);
        // The answer stands under the list. On a phone it was out of view, so Next seemed to do nothing.
        await nextTick();
        result.value?.scrollIntoView?.({ block: 'center' });
    } catch (e) {
        error.value = e.message === 'failed' ? t('c_firststart.error_generic') : e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <WhereStep v-if="adding" :first="false" @done="added" />
    <section v-else class="max-w-2xl mx-auto w-full grid gap-6">
        <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.places_title') }}</h1>
        <p class="text-lg text-gov-fg-muted">{{ t('c_firststart.places_intro') }}</p>
        <p data-places-rule class="text-gov-fg-muted">{{ t('c_firststart.places_rule') }}</p>
        <div v-if="error" role="alert" class="text-status-danger text-lg">{{ error }}</div>

        <p v-if="!list.length" class="text-gov-fg-muted">{{ t('c_firststart.places_empty') }}</p>
        <ul class="grid gap-3">
            <li v-for="(p, i) in list" :key="i" class="grid gap-2 rounded-xl border-2 border-gov-border bg-gov-surface p-4">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-xl font-semibold text-gov-fg grow basis-40 min-w-0 wrap-anywhere">
                        {{ p.label }}
                        <span v-if="i === homeIndex && p.label !== t('c_firststart.places_home')" class="ms-1 text-sm text-gov-fg-subtle">· {{ t('c_firststart.places_home') }}</span>
                    </h2>
                    <button type="button" class="btn min-h-12 max-w-full wrap-anywhere" :disabled="busy" @click="remove(i)">
                        {{ t('c_firststart.places_remove', { label: p.label }) }}
                    </button>
                </div>
                <PlaceCrumbs v-if="p.chain && p.chain.length" :chain="p.chain" :label="p.label" />
                <p v-else class="text-gov-fg-muted">{{ t('c_firststart.places_on_move') }}</p>
            </li>
        </ul>

        <button type="button" class="btn min-h-14 text-lg" :disabled="busy" @click="adding = true">{{ t('c_firststart.places_add') }}</button>

        <div v-if="saved" ref="result" role="status" class="grid gap-2 text-lg">
            <p v-if="saved.residency !== 'none'" :class="saved.residency === 'not_recorded' ? 'text-status-warning' : 'text-status-success'">
                {{ t('c_firststart.places_residency_' + saved.residency, { place: homeName }) }}
            </p>
            <p v-if="saved.rule && saved.residency !== 'not_recorded'" data-places-rule-status class="text-gov-fg-muted">
                {{ saved.rule.instant ? t(saved.verified_via ? 'c_firststart.places_rule_verified' : 'c_firststart.places_rule_declared') : t('c_firststart.places_rule_days', { days: saved.rule.days }) }}
            </p>
            <!-- W-1069: the first owner of the box is verified by the first start (the server says how). -->
            <p v-if="saved.rule && saved.rule.instant && saved.verified_via === 'first_start'" data-places-rule-first-owner class="text-gov-fg-muted">
                {{ t('c_firststart.places_rule_first_owner') }}
            </p>
            <p v-if="saved.unplaced.length" class="text-status-warning">{{ t('c_firststart.places_unplaced', { n: saved.unplaced.length }) }}</p>
            <button data-fs-next type="button" class="btn btn--primary min-h-14 text-lg" @click="emit('done', saved)">{{ t('c_firststart.continue') }}</button>
        </div>
        <div v-else class="flex flex-wrap gap-3">
            <button v-if="!list.length" type="button" class="btn min-h-14 text-lg"
                @click="emit('done', { places: [], residency: 'none', unplaced: [], skipped: true })">{{ t('c_firststart.skip') }}</button>
            <button data-fs-next type="button" class="btn btn--primary min-h-14 text-lg flex-1" :disabled="busy || !list.length" @click="save">
                {{ busy ? t('c_firststart.saving') : t('c_firststart.continue') }}
            </button>
        </div>
    </section>
</template>
