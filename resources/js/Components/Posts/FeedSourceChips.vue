<script setup>
/**
 * Lane feed-sources (W-0752): the sources of the feed as chips.
 *
 * The sources are the places the person lives in (each level), their households, their
 * organizations, the circles of friends they made, the writers they follow, and posts for everyone.
 * The server reads them from the person's groups each time, with the person's own names for them.
 *
 * No chip chosen means every source. The page keeps the person's last choice on the server.
 * The parent reads the feed again when the choice changes.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { sourceLabelKey, toggleSource } from '@/lib/feedSources';

const props = defineProps({ modelValue: { type: Array, default: () => [] } });
const emit = defineEmits(['update:modelValue', 'loaded']);
const { t } = useI18n();

const list = ref([]);
const error = ref('');
const chosen = computed(() => props.modelValue || []);

/** The words on one chip: the person's own name for the group, or a plain word. */
function label(s) {
    const key = sourceLabelKey(s);
    return s.name ? t(key, { name: s.name }) : t(key);
}

function pick(key) {
    emit('update:modelValue', toggleSource(chosen.value, key));
}

function every() {
    emit('update:modelValue', []);
}

onMounted(async () => {
    try {
        const r = await csrfFetch('/posts/sources', { headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        list.value = j.data || [];
        emit('loaded', { choice: j.choice || { sources: [], view: 'all' }, sources: list.value, newDays: j.new_days || 7 });
    } catch (e) { error.value = e.message; }
});

</script>

<template>
    <section class="frame-card" aria-labelledby="fsr-sources">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="fsr-sources">{{ t('c_personal.fsr_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.fsr_hint') }}</p>
        <p v-if="error" role="alert"><span class="frame-chip frame-chip--danger"><Icon name="alert-triangle" size="sm" />{{ error }}</span></p>
        <div class="cluster" role="group" :aria-label="t('c_personal.fsr_title')">
            <Btn :variant="chosen.length ? 'secondary' : 'primary'" :pressed="!chosen.length" @click="every">{{ t('c_personal.fsr_every') }}</Btn>
            <Btn v-for="s in list" :key="s.key" :variant="chosen.includes(s.key) ? 'primary' : 'secondary'" :pressed="chosen.includes(s.key)" @click="pick(s.key)">
                {{ label(s) }}
            </Btn>
        </div>
    </section>
</template>
