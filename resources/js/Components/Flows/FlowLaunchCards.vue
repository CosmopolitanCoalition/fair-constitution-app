<script setup>
/**
 * Flows/FlowLaunchCards — the launch cards of one place on a page (lane GF4).
 *
 *   <FlowLaunchCards surface="legislature.session.open-vote" :subject="'vote:' + id" />
 *
 * It asks GET /api/flows?surface=&subject= once and shows a FlowCard for each flow whose `launch`
 * names the place (resources/flows/<id>.json). A page with the cards in its props passes them in
 * `cards` and no request is made. No answer, or an empty one, shows nothing: the page stands as before.
 *
 * Lane GF13: while it is on the page, its cards are the page's guides (flows/find.js): the Learn
 * menu lists them under "Guides for this page", and the finder ranks them higher. No page is edited.
 */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import FlowCard from '@/Components/Flows/FlowCard.vue';
import { dropPlace, placeKey, registerPlace } from '@/flows/find.js';

const props = defineProps({
    /** The dotted place name of the flow files' launch entries. */
    surface: { type: String, required: true },
    /** The page's subject: <kind>:<uuid> (vote:..., case:...). */
    subject: { type: String, default: '' },
    /** The cards from the page's props (FlowLaunch::forPage); null: ask the server. */
    cards: { type: Array, default: null },
    level: { type: Number, default: 3 },
});

const list = ref(props.cards || []);
const key = placeKey();
watch(list, (cards) => registerPlace(key, props.surface, cards), { immediate: true });
onBeforeUnmount(() => dropPlace(key));

async function load() {
    if (props.cards) { list.value = props.cards; return; }
    if (typeof fetch !== 'function') return;
    try {
        const q = 'surface=' + encodeURIComponent(props.surface) + (props.subject ? '&subject=' + encodeURIComponent(props.subject) : '');
        const r = await fetch('/api/flows?' + q, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        const body = await r.json();
        list.value = Array.isArray(body?.flows) ? body.flows : [];
    } catch {
        /* No answer: no card. The act on the page stands. */
    }
}

onMounted(load);
watch(() => [props.surface, props.subject], load);
</script>

<template>
    <div v-if="list.length" class="flow-launch" :data-surface="surface">
        <FlowCard v-for="c in list" :key="c.id + c.subject" :card="c" :level="level" />
    </div>
</template>

<style scoped>
.flow-launch { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); margin-block-start: var(--space-3); }
</style>
