<script setup>
/* Lane GF1: the citation panel slot of a flow step. A step names its citations in `cite` (text
 * ids). GF3 resolves the ids to the constitution text and the code; until then the panel renders
 * nothing, so no raw id ever shows to a person. */
defineProps({
    cite: { type: Array, default: () => [] },
    t: { type: Function, required: true },
    // GF3: (id) => { title, text, href } | null. Absent: the panel stays empty.
    resolve: { type: Function, default: null },
})
</script>

<template>
    <aside v-if="resolve && cite.length" class="fs-note" :aria-label="t('cite_panel')">
        <ul>
            <li v-for="id in cite" :key="id">
                <template v-if="resolve(id)">
                    <a v-if="resolve(id).href" :href="resolve(id).href">{{ resolve(id).title }}</a>
                    <span v-else>{{ resolve(id).title }}</span>
                </template>
            </li>
        </ul>
    </aside>
</template>
