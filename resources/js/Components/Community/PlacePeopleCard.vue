<script setup>
/**
 * Community/PlacePeopleCard — W-1094 (ruling chamber-size-few-residents, 2026-12-20).
 *
 * The place page shows two numbers: the people in the map data and the people on the mesh.
 * A place with no active government shows its maps marked as a simulation. A government that
 * forms sees its notices here (more seats, districts, a panel), each with the suggested
 * founding map and the two answers. Every word comes from the server (FoundingNotices).
 */
import { ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { noneWord } from '@/lib/emptyValue.js';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';

const props = defineProps({
    people: { type: Object, required: true },
});

const localeFmt = useLocaleFormat();
const busy = ref('');
const said = ref({}); // notice id -> { ok, text }
const num = (n) => (n === null || n === undefined ? noneWord() : localeFmt.number(Number(n)));

async function answer(notice, url) {
    if (busy.value) return;
    busy.value = notice.id;
    try {
        const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        said.value = { ...said.value, [notice.id]: { ok: r.ok, text: j.message || props.people.fail_label } };
        if (r.ok) router.reload({ only: ['place_people'], preserveScroll: true });
    } catch {
        said.value = { ...said.value, [notice.id]: { ok: false, text: props.people.fail_label } };
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <FrameCard :title="people.title" data-test="place-people">
        <dl class="civ-stats">
            <div data-test="place-people-map"><dt>{{ people.map_label }}</dt><dd>{{ num(people.map_population) }}</dd></div>
            <div data-test="place-people-mesh"><dt>{{ people.mesh_label }}</dt><dd>{{ num(people.mesh_people) }}</dd></div>
        </dl>

        <p v-if="people.simulation" class="banner banner--info place-sim" role="note" data-test="place-simulation">
            <CivicChip tone="info" icon="map">{{ people.simulation.mark }}</CivicChip>
            <span class="place-sim-text">
                {{ people.simulation.text }}
                <Link v-if="people.simulation.map_href" :href="people.simulation.map_href" class="link">{{ people.simulation.map_label }}</Link>
            </span>
        </p>

        <template v-if="people.notices && people.notices.length">
            <h3 class="frame-card-foot">{{ people.notices_title }}</h3>
            <ul class="frame-list">
                <li v-for="n in people.notices" :key="n.id" class="frame-row" :data-test="`founding-notice-${n.need}`">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ n.title }}</span>
                        <span class="frame-row-s">{{ n.text }}</span>
                        <span v-if="n.answer" class="frame-row-s" role="status">{{ n.answer }}</span>
                        <span v-if="said[n.id]" class="frame-row-s" :role="said[n.id].ok ? 'status' : 'alert'">{{ said[n.id].text }}</span>
                        <span class="frame-row-s">
                            <Link v-if="n.map_href" :href="n.map_href" class="btn btn--secondary btn--sm">{{ people.open_map_label }}</Link>
                            <button v-if="n.can_accept" type="button" class="btn btn--primary btn--sm" :disabled="busy === n.id" @click="answer(n, n.accept_url)">{{ people.accept_label }}</button>
                            <button v-if="n.can_own" type="button" class="btn btn--secondary btn--sm" :disabled="busy === n.id" @click="answer(n, n.own_url)">{{ people.own_label }}</button>
                        </span>
                    </span>
                </li>
            </ul>
        </template>
    </FrameCard>
</template>

<style scoped>
/* The mark stands beside the sentence, and above it on a narrow screen. The link stays in the sentence. */
.place-sim { flex-wrap: wrap; }
.place-sim-text { flex: 1 1 14rem; min-inline-size: 0; overflow-wrap: anywhere; }
</style>
