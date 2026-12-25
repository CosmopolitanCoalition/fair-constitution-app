<script setup>
/**
 * The list way to change a district map (work row W-0931). It lists each district with its child
 * places. A person picks a place, picks the district it moves to, reads the seats of both districts
 * now and after, and files the move. Every step is a button, so a keyboard, a finger and the remote
 * of a television all work. No pointer and no map are needed.
 *
 * It decides nothing and saves nothing itself. It asks the page to file the move, and the page files
 * the same act as the desktop editor. The node checks who may change the map and works out the seats.
 */
import { computed, nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { editableDistricts, moveEffect, moveTargets, nextMoveIndex } from '@/lib/districtMoves.js';

const props = defineProps({
    // [{ id, name, seats, members: [{ id, name, population, fractional_seats }] }]
    districts: { type: Array, default: () => [] },
    // { floor, ceiling, giant_threshold } of this legislature.
    limits: { type: Object, default: () => ({}) },
    // A move is being filed: the buttons wait.
    busy: { type: Boolean, default: false },
    // The dark side bar of the desktop editor.
    dark: { type: Boolean, default: false },
});
const emit = defineEmits(['move', 'show']);
const { t } = useI18n({ useScope: 'global' });

const root = ref(null);
const picked = ref(null);   // { placeId, fromId }
const targetId = ref(null);
const rows = computed(() => editableDistricts(props.districts));
const targets = computed(() => (picked.value ? moveTargets(props.districts, picked.value.fromId) : []));
const pickedPlace = computed(() => rows.value.find(d => d.id === picked.value?.fromId)?.members.find(m => m.id === picked.value?.placeId) ?? null);
const effect = computed(() => (picked.value && targetId.value
    ? moveEffect(props.districts, picked.value.placeId, picked.value.fromId, targetId.value, props.limits) : null));
const name = d => d?.name || t('c_personal.mro_unnamed');

async function focusOn(selector) {
    await nextTick();
    root.value?.querySelector(selector)?.focus();
}
function pick(district, place) {
    picked.value = { placeId: place.id, fromId: district.id };
    targetId.value = null;
    emit('show', district.id);
    focusOn('.dle-target');
}
function choose(district) {
    targetId.value = district.id;
    emit('show', district.id);
    focusOn('.dle-confirm, .dle-cancel');
}
function cancel() {
    const back = picked.value ? `[data-place="${picked.value.placeId}"]` : '.dle-place';
    picked.value = null;
    targetId.value = null;
    focusOn(back);
}
function confirm() {
    if (!effect.value?.ok || props.busy) return;
    emit('move', { placeId: picked.value.placeId, fromId: picked.value.fromId, toId: targetId.value });
    picked.value = null;
    targetId.value = null;
}
// Up, down, Home and End move between the buttons of the list. Escape leaves a move that is not filed.
function onKeydown(event) {
    if (event.key === 'Escape' && picked.value) { event.preventDefault(); event.stopPropagation(); cancel(); return; }
    const buttons = root.value ? Array.from(root.value.querySelectorAll('button:not([disabled])')) : [];
    const at = buttons.indexOf(event.target?.closest?.('button'));
    if (at < 0) return;
    const next = nextMoveIndex(at, event.key, buttons.length);
    if (next === at || next < 0) return;
    event.preventDefault();
    buttons[next].focus();
    buttons[next].scrollIntoView?.({ block: 'nearest' });
}
</script>

<template>
    <section ref="root" class="dle" :class="{ 'dle--dark': dark }" :aria-label="t('c_personal.dle_title')" @keydown="onKeydown">
        <h2 class="dle-title">{{ t('c_personal.dle_title') }}</h2>
        <p class="dle-lead">{{ t('c_personal.dle_lead') }}</p>
        <p v-if="rows.length < 2" class="dle-note">{{ t('c_personal.dle_none') }}</p>

        <!-- Step 2 and 3: where the place goes, the seat effect, and the button that files the move. -->
        <div v-if="picked && pickedPlace" class="dle-move" role="group" :aria-label="t('c_personal.dle_moving', { place: pickedPlace.name })">
            <h3 class="dle-step">{{ t('c_personal.dle_moving', { place: pickedPlace.name }) }}</h3>
            <p class="dle-note">{{ t('c_personal.dle_pick_target') }}</p>
            <ul class="dle-targets" role="list">
                <li v-for="d in targets" :key="d.id">
                    <button type="button" class="dle-btn dle-target" :aria-pressed="d.id === targetId" :disabled="busy" @click="choose(d)">
                        {{ t('c_personal.dle_to', { district: name(d), seats: d.seats, count: d.seats }) }}
                    </button>
                </li>
            </ul>
            <div v-if="effect && effect.from" class="dle-effect" role="status" aria-live="polite">
                <p class="dle-effect-title">{{ t('c_personal.dle_effect') }}</p>
                <p>{{ t('c_personal.dle_effect_line', { district: name(effect.from), now: effect.from.seatsNow, count: effect.from.seatsNow, after: effect.from.seatsAfter }) }}</p>
                <p>{{ t('c_personal.dle_effect_line', { district: name(effect.to), now: effect.to.seatsNow, count: effect.to.seatsNow, after: effect.to.seatsAfter }) }}</p>
                <p v-if="effect.reason === 'last-place'" class="dle-warn">{{ t('c_personal.dle_last_place') }}</p>
                <p v-else-if="effect.reason === 'too-large'" class="dle-warn">{{ t('c_personal.dle_too_large') }}</p>
                <p v-else class="dle-note">{{ t('c_personal.dle_node_decides') }}</p>
            </div>
            <div class="dle-acts">
                <button v-if="effect && effect.ok" type="button" class="dle-btn dle-btn--go dle-confirm" :disabled="busy" @click="confirm">
                    {{ t('c_personal.dle_confirm', { place: pickedPlace.name, district: name(effect.to) }) }}
                </button>
                <button type="button" class="dle-btn dle-cancel" @click="cancel">{{ t('c_personal.dle_cancel') }}</button>
            </div>
        </div>

        <!-- Step 1: the districts and their places. -->
        <ul v-else class="dle-districts" role="list">
            <li v-for="d in rows" :key="d.id" class="dle-district">
                <h3 class="dle-district-name">{{ t('c_personal.dle_district', { district: name(d), seats: d.seats, count: d.seats }) }}</h3>
                <ul class="dle-places" role="list">
                    <li v-for="m in d.members" :key="m.id">
                        <button type="button" class="dle-btn dle-place" :data-place="m.id" :disabled="busy || rows.length < 2" @click="pick(d, m)">
                            {{ t('c_personal.dle_move', { place: m.name }) }}
                        </button>
                    </li>
                </ul>
            </li>
        </ul>
    </section>
</template>

<style scoped>
/* Light by default (the panel beside the map on a tablet and a television). The desktop side bar is dark. */
.dle { --dle-fg: var(--gov-fg, #111827); --dle-muted: var(--gov-fg-muted, #4b5563); --dle-bg: var(--gov-surface-subtle, #f3f4f6);
       --dle-line: var(--gov-border-strong, #6b7280); --dle-on: var(--gov-surface, #ffffff); --dle-warn: #991b1b;
       display: flex; flex-direction: column; gap: 0.5rem; padding: 0.75rem; color: var(--dle-fg); }
.dle--dark { --dle-fg: #f1f5f9; --dle-muted: #cbd5e1; --dle-bg: #1f2937; --dle-line: #94a3b8; --dle-on: #334155; --dle-warn: #fde68a; }
.dle-title { font-size: 1rem; font-weight: 700; margin: 0; }
.dle-lead, .dle-note { font-size: 0.85rem; margin: 0; color: var(--dle-muted); }
.dle-step, .dle-district-name { font-size: 0.9rem; font-weight: 600; margin: 0.5rem 0 0.25rem; }
.dle-districts, .dle-places, .dle-targets { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.25rem; }
.dle-btn { display: block; inline-size: 100%; min-block-size: 2.75rem; padding: 0.4rem 0.75rem; text-align: start; font: inherit;
           color: var(--dle-fg); background: var(--dle-bg); border: 1px solid var(--dle-line); border-radius: 0.4rem; cursor: pointer; }
.dle-btn:hover:not(:disabled) { background: var(--dle-on); }
.dle-btn:focus-visible { outline: 3px solid var(--gov-focus, #1d4ed8); outline-offset: 2px; }
.dle--dark .dle-btn:focus-visible { outline-color: #fbbf24; }
.dle-btn:disabled { opacity: 0.6; cursor: default; }
.dle-btn[aria-pressed="true"] { border-width: 3px; background: var(--dle-on); font-weight: 600; }
.dle-btn--go, .dle-btn--go:hover:not(:disabled) { background: #1d4ed8; border-color: #1e3a8a; color: #ffffff; font-weight: 600; }
.dle-effect { border: 1px solid var(--dle-line); border-radius: 0.4rem; padding: 0.5rem 0.75rem; display: flex; flex-direction: column; gap: 0.2rem; font-size: 0.9rem; }
.dle-effect p { margin: 0; }
.dle-effect-title { font-weight: 600; }
.dle-warn { color: var(--dle-warn); font-weight: 600; }
.dle-acts { display: flex; flex-direction: column; gap: 0.25rem; margin-block-start: 0.25rem; }
:global([data-device="tv"] .dle-btn) { min-block-size: 3.5rem; font-size: 1.15rem; }
:global([data-device="tv"] .dle-lead), :global([data-device="tv"] .dle-note), :global([data-device="tv"] .dle-effect) { font-size: 1.05rem; }
</style>
