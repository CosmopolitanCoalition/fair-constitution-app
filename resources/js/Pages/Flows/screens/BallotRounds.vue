<script setup>
import { listText } from '@/lib/listText.js';
import { fixedText } from '@/lib/numberText.js';
/* Lane GF3-B: the rounds of a count, as the civic flows show them (BallotCount, BoardResult). It
 * reads the display shape of App\Services\Flows\Civic\CivicFiling::display: each round elects a
 * candidate or puts one out, with the votes at its start and the votes that move. Not a step
 * screen by itself. */
defineProps({
    count: { type: Object, required: true },
    w: { type: Function, required: true },
    quota: { type: Boolean, default: true },
    // A single winner by majority (a board chair): an elect round names the majority winner.
    majority: { type: Boolean, default: false },
})
const fmt = (v) => (Number.isInteger(v) ? String(v) : fixedText(Number(v), 2))
</script>

<template>
    <div class="bro">
        <template v-if="quota">
            <p class="fs-lede">{{ w('count_quota', { total: count.total, seats: count.seats, quota: count.quota, count: count.quota }) }}</p>
            <p class="fs-note">{{ w('count_quota_how') }}</p>
        </template>
        <ol class="bro-rounds">
            <li v-for="r in count.rounds" :key="r.n" class="bro-round">
                <h2 class="fs-h2">{{ w('count_round', { n: r.n }) }}</h2>
                <p class="fs-cap-who">{{ w('count_start') }}</p>
                <ul class="bro-tallies">
                    <li v-for="t in r.tallies" :key="t.name">{{ w('count_tally', { name: t.name, votes: fmt(t.votes) }) }}</li>
                </ul>
                <p class="fs-lede">
                    {{ r.action !== 'elect' ? w('count_eliminate', { name: r.who })
                        : majority ? w('count_elect_majority', { name: r.who })
                            : r.transfer ? w('count_elect', { name: r.who }) : w('count_elect_fill', { name: r.who }) }}
                </p>
                <template v-if="r.transfer">
                    <p class="fs-note">{{ r.transfer.kind === 'surplus' ? w('count_surplus') : w('count_moved') }}</p>
                    <ul class="bro-tallies">
                        <li v-for="m in r.transfer.to" :key="m.name">{{ w('count_to', { name: m.name, votes: fmt(m.votes) }) }}</li>
                        <li v-if="r.transfer.exhausted">{{ w('count_exhausted', { votes: fmt(r.transfer.exhausted) }) }}</li>
                    </ul>
                </template>
            </li>
        </ol>
        <p v-if="count.elected && count.elected.length" class="fs-h2" role="status">{{ w('count_elected', { names: listText(count.elected) }) }}</p>
    </div>
</template>

<style scoped>
.bro-rounds { list-style: none; margin: 0; padding: 0; display: grid; gap: 1rem; }
.bro-round { border-inline-start: 3px solid var(--gov-gold, currentColor); padding-inline-start: .75rem; }
.bro-tallies { margin: .25rem 0 .5rem; padding-inline-start: 1.25rem; }
</style>
