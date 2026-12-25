<script setup>
/**
 * Sharing/LinkedShares - lane linked-shares (W-0617).
 *
 * Shows the calendars, events, notes and files that people on linked nodes share with me. Each
 * item names the node it came from and who shares it. The items are read-only here. The list is
 * read from the other nodes when the page opens; "Read again" asks them now.
 *
 * With `manage`, it also offers a form to share one of my own calendars, notes or household
 * files with the other side of a link. Ending a share is done in the lists above it.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({
    kinds: { type: Array, default: () => ['calendar', 'event', 'note', 'file'] },
    manage: { type: Boolean, default: false },
});
const emit = defineEmits(['shared']);
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const items = ref([]);
const failed = ref([]);
const loaded = ref(false);
const busy = ref(false), error = ref(''), notice = ref('');
const pick = ref(null); // what I can share: links and items
const DAYS = [1, 7, 30, 365];
const blank = () => ({ link_id: '', kind: 'calendar', item_id: '', days: '' });
const draft = ref(blank());
const uid = `lsh-${Math.random().toString(36).slice(2, 9)}`;

const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.dateTime(d); };
const size = n => (n == null ? '' : n < 1024 ? t('c_personal.lsh_bytes', { n }) : n < 1048576 ? t('c_personal.lsh_kb', { n: Math.round(n / 1024) }) : t('c_personal.lsh_mb', { n: fixedText(n / 1048576, 1) }));
const calendarName = id => items.value.find(i => i.kind === 'calendar' && i.source_id === id)?.title || '';
const shown = computed(() => items.value.filter(i => props.kinds.includes(i.kind)));
const link = computed(() => pick.value?.links.find(l => l.id === draft.value.link_id));
// A household link offers the things of that household. Any other link offers my own things.
const choices = computed(() => (pick.value?.items[draft.value.kind] || []).filter(i => (link.value?.household ? i.household === link.value.household : !i.household)));

async function read(force = false) {
    busy.value = true; error.value = '';
    try {
        const q = new URLSearchParams({ kinds: props.kinds.join(',') });
        const r = force
            ? await csrfFetch(`/workspace/linked-shares/refresh?${q}`, { method: 'POST', headers: { Accept: 'application/json' } })
            : await fetch(`/workspace/linked-shares?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.lsh_failed'));
        items.value = j.items || [];
        failed.value = j.failed || [];
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
}
async function loadPick() {
    try {
        const r = await fetch('/settings/linked-shares', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) pick.value = await r.json();
    } catch { /* the form stays hidden */ }
}
async function share() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/settings/linked-shares', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ link_id: draft.value.link_id, kind: draft.value.kind, item_id: draft.value.item_id, days: draft.value.days || null }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.lsh_failed'));
        pick.value = j;
        draft.value = blank();
        notice.value = t('c_personal.lsh_shared_done');
        emit('shared');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

onMounted(() => { read(); if (props.manage) loadPick(); });
</script>

<template>
    <section class="app-setting-card" :aria-labelledby="`${uid}-title`">
        <h3 :id="`${uid}-title`">{{ t('c_personal.lsh_title') }}</h3>
        <p class="muted">{{ t('c_personal.lsh_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-for="f in failed" :key="f.node + f.reason" class="muted">{{ t('c_personal.lsh_not_reached', { node: f.node || t('c_personal.lsh_a_node') }) }}</p>
        <p v-if="loaded && !shown.length" class="muted">{{ t('c_personal.lsh_none') }}</p>
        <ul class="settings-list">
            <li v-for="i in shown" :key="i.id">
                <p>
                    <strong>{{ i.title || t(`c_personal.lsh_kind_${i.kind}`) }}</strong>
                    <span class="settings-pill">{{ t('c_personal.lsh_from_node', { node: i.node || t('c_personal.lsh_a_node') }) }}</span>
                    <span class="settings-pill">{{ t('c_personal.lsh_read_only') }}</span>
                </p>
                <p class="muted">
                    {{ t(`c_personal.lsh_kind_${i.kind}`) }}
                    <template v-if="i.owner"> · {{ t('c_personal.lsh_shared_by', { name: i.owner }) }}</template>
                    <template v-if="i.kind === 'event' && calendarName(i.parent)"> · {{ calendarName(i.parent) }}</template>
                </p>
                <p v-if="i.kind === 'event'">
                    {{ when(i.starts_at) }} - {{ when(i.ends_at) }}<template v-if="i.location"> · {{ i.location }}</template>
                    <template v-if="i.status === 'cancelled'"> · {{ t('c_personal.lsh_cancelled') }}</template>
                </p>
                <p v-if="i.body" class="lsh-body">{{ i.body }}</p>
                <p v-if="i.kind === 'file'">
                    <span class="muted">{{ size(i.bytes) }}</span>
                    <a :href="`/workspace/linked-shares/files/${i.id}`">{{ t('c_personal.lsh_open_file') }}</a>
                </p>
            </li>
        </ul>
        <Btn variant="secondary" size="sm" :disabled="busy" @click="read(true)">{{ t('c_personal.lsh_read_again') }}</Btn>

        <form v-if="manage && pick && pick.links.length" class="lsh-form" @submit.prevent="share">
            <h4>{{ t('c_personal.lsh_share_title') }}</h4>
            <p class="muted">{{ t('c_personal.lsh_share_note') }}</p>
            <Field :label="t('c_personal.lsh_with')"><template #control="{ id }">
                <select :id="id" v-model="draft.link_id" class="select" @change="draft.item_id = ''">
                    <option value="" disabled>{{ t('c_personal.lsh_choose') }}</option>
                    <option v-for="l in pick.links" :key="l.id" :value="l.id">{{ l.with }}{{ l.node ? ` (${l.node})` : '' }}</option>
                </select>
            </template></Field>
            <Field :label="t('c_personal.lsh_kind')"><template #control="{ id }">
                <select :id="id" v-model="draft.kind" class="select" @change="draft.item_id = ''">
                    <option v-for="k in ['calendar', 'note', 'file']" :key="k" :value="k">{{ t(`c_personal.lsh_kind_${k}`) }}</option>
                </select>
            </template></Field>
            <Field :label="t('c_personal.lsh_item')"><template #control="{ id }">
                <select :id="id" v-model="draft.item_id" class="select" :disabled="!choices.length">
                    <option value="" disabled>{{ choices.length ? t('c_personal.lsh_choose') : t('c_personal.lsh_nothing_here') }}</option>
                    <option v-for="c in choices" :key="c.id" :value="c.id">{{ c.name || t(`c_personal.lsh_kind_${draft.kind}`) }}</option>
                </select>
            </template></Field>
            <Field :label="t('c_personal.lsh_how_long')"><template #control="{ id }">
                <select :id="id" v-model="draft.days" class="select">
                    <option value="">{{ t('c_personal.lsh_days_none') }}</option>
                    <option v-for="d in DAYS" :key="d" :value="d">{{ t('c_personal.lsh_days', { n: d }) }}</option>
                </select>
            </template></Field>
            <Btn variant="primary" type="submit" :disabled="busy || !draft.link_id || !draft.item_id">{{ t('c_personal.lsh_share') }}</Btn>
        </form>
    </section>
</template>

<style scoped>
.lsh-body { white-space: pre-wrap; margin-block: 0.25rem; }
.lsh-form { margin-block-start: 1rem; }
</style>
