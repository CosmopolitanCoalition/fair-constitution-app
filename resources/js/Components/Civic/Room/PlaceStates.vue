<script setup>
/**
 * W-0543: for the person who broadcasts, each place with its state: the box waits, the service took
 * the stream, or the service did not take it. The state is a word and a sign, never a colour alone.
 * The stream server of the box reports it. A line for a refused place says what to do next.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({ broadcast: { type: Object, required: true } });
const { t } = useI18n();
const ICONS = { accepted: 'check', refused: 'alert-triangle', waiting: 'clock' };
const places = computed(() => (props.broadcast.targets ?? []).map((x, i) => ({ name: x.name, state: props.broadcast.place_states?.[i] ?? 'waiting' })));
const refused = computed(() => places.value.some((p) => p.state === 'refused'));
</script>

<template>
    <div v-if="places.length" class="place-states" data-section="place-states" aria-live="polite">
        <ul>
            <li v-for="(p, i) in places" :key="i" :data-state="p.state">
                <Icon :name="ICONS[p.state] ?? 'clock'" size="sm" />
                <span>{{ t(`c_zq_connect.bp_${ICONS[p.state] ? p.state : 'waiting'}`, { name: p.name }) }}</span>
            </li>
        </ul>
        <p v-if="refused">{{ t('c_zq_connect.bp_help') }}</p>
    </div>
</template>

<style scoped>
.place-states { font-size: var(--text-sm, 0.875rem); }
.place-states ul { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-1, 0.25rem); }
.place-states li { display: flex; align-items: center; gap: var(--space-2, 0.5rem); overflow-wrap: anywhere; }
.place-states li[data-state='refused'] { font-weight: 600; }
</style>
