<script setup>
/**
 * "This" (W-0598): a detail page puts this in its template to state the one item it has in front.
 *
 *   <ThisItemInFront item-kind="bill" :item-id="bill.id" :item-title="bill.title" />
 *
 * It shows nothing. The assistant drawer sends the kind and the id with a turn, so "what is this?"
 * means that item, and the Continue record keeps it for the person's other screens.
 * The kinds are: election, race, bill, petition, case, organization, place.
 * A page never passes a ballot, a ranking, a password or a key here.
 */
import { useThisItem } from '@/composables/useThisItem';

const props = defineProps({
    itemKind: { type: String, required: true },
    itemId: { type: String, default: null },
    itemTitle: { type: String, default: null },
});

useThisItem(() => (props.itemId ? { kind: props.itemKind, id: props.itemId, title: props.itemTitle } : null));
</script>

<template>
    <slot />
</template>
