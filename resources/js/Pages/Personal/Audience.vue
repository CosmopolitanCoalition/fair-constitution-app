<script setup>
/**
 * Settings: who sees what (W-0504).
 *
 * Three parts. The kinds of things a person owns, each with one "Who can see this" control for
 * the whole kind. The fields of the person's own profile. What other people let the person see.
 * The server decides who sees a thing at each read. This page only sets and shows the choices.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';

const props = defineProps({
    fields: { type: Array, default: () => [] },
    classes: { type: Array, default: () => [] },
    shared: { type: Array, default: () => [] },
});
const { t } = useI18n();

// Whether a ring is set on each kind now. A save in the control updates it.
const open = ref(Object.fromEntries(props.classes.map((c) => [c.class, !!c.shared])));
function saved(name, data) {
    open.value[name] = (data?.rings || []).length > 0;
}
function ringNames(rings) {
    return rings.map((r) => t(`c_personal.aud_ring_${r}`)).join(', ');
}

// The busy times of one person who opened them to the reader. Start and end only.
const busy = ref({}), busyState = ref({});
async function showBusy(person) {
    busyState.value = { ...busyState.value, [person.id]: 'loading' };
    try {
        const res = await fetch(`/settings/audience/person/${person.id}/busy`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) throw new Error('refused');
        const body = await res.json();
        busy.value = { ...busy.value, [person.id]: body.data || [] };
        busyState.value = { ...busyState.value, [person.id]: 'done' };
    } catch {
        busyState.value = { ...busyState.value, [person.id]: 'failed' };
    }
}
function when(span) {
    const opts = { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' };
    return `${new Date(span.starts_at).toLocaleString(undefined, opts)} - ${new Date(span.ends_at).toLocaleString(undefined, opts)}`;
}
</script>

<template>
    <SettingsShell current="audience" :title="t('c_personal.aur_page_title')">
        <template #intro>{{ t('c_personal.aur_page_intro') }}</template>
        <section class="app-setting-card" aria-labelledby="aud-classes">
            <h2 id="aud-classes">{{ t('c_personal.aud_classes_title') }}</h2>
            <p>{{ t('c_personal.aud_classes_body') }}</p>
            <ul class="aur-fields">
                <li v-for="c in classes" :key="c.class">
                    <strong>{{ t(`c_personal.aud_class_${c.class}`) }}</strong>
                    <span v-if="!c.fixed" class="muted"> · {{ open[c.class] ? t('c_personal.aud_shared_now') : t('c_personal.aud_only_you') }}</span>
                    <p class="muted">{{ t(`c_personal.aud_hint_${c.class}`) }}</p>
                    <template v-if="!c.fixed">
                        <p class="muted">{{ t('c_personal.aud_limit', { rings: ringNames(c.rings) }) }}</p>
                        <WhoCanSee kind="data_class" :id="c.id" @saved="(data) => saved(c.class, data)" />
                    </template>
                </li>
            </ul>
        </section>
        <section class="app-setting-card" aria-labelledby="aur-fields">
            <h2 id="aur-fields">{{ t('c_personal.aur_fields_title') }}</h2>
            <p>{{ t('c_personal.aur_fields_body') }}</p>
            <ul class="aur-fields">
                <li v-for="f in fields" :key="f.field">
                    <strong>{{ t(`c_personal.aur_field_${f.field}`) }}</strong>
                    <span class="muted"> · {{ f.value || t('c_personal.aur_field_empty') }}</span>
                    <WhoCanSee kind="profile_field" :id="f.id" />
                </li>
            </ul>
        </section>
        <section class="app-setting-card" aria-labelledby="aur-items">
            <h2 id="aur-items">{{ t('c_personal.aur_items_title') }}</h2>
            <p>{{ t('c_personal.aur_items_body') }}</p>
        </section>
        <section class="app-setting-card" aria-labelledby="aud-shared">
            <h2 id="aud-shared">{{ t('c_personal.aud_shared_title') }}</h2>
            <p>{{ t('c_personal.aud_shared_body') }}</p>
            <p v-if="!shared.length" class="muted">{{ t('c_personal.aud_shared_none') }}</p>
            <ul v-else class="aur-fields">
                <li v-for="p in shared" :key="p.id">
                    <strong>{{ p.name }}</strong>
                    <span class="muted"> · {{ p.classes.map((c) => t(`c_personal.aud_class_${c}`)).join(', ') }}</span>
                    <div v-if="p.classes.includes('free_busy')" class="app-setting-actions">
                        <button type="button" class="btn btn--secondary" :disabled="busyState[p.id] === 'loading'" @click="showBusy(p)">{{ t('c_personal.aud_busy_show') }}</button>
                    </div>
                    <p v-if="busyState[p.id] === 'failed'" role="alert" class="field-error">{{ t('c_personal.aud_busy_failed') }}</p>
                    <div v-if="busyState[p.id] === 'done'" role="status">
                        <p v-if="!busy[p.id].length">{{ t('c_personal.aud_busy_none') }}</p>
                        <template v-else>
                            <p>{{ t('c_personal.aud_busy_title', { name: p.name }) }}</p>
                            <ul><li v-for="(s, i) in busy[p.id]" :key="i">{{ when(s) }}</li></ul>
                        </template>
                    </div>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>

<style scoped>
.aur-fields { list-style: none; padding: 0; }
.aur-fields li { margin-block: 1rem; overflow-wrap: anywhere; }
</style>
