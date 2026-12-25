<script setup>
/**
 * Settings: who sees what (W-0504).
 *
 * Three parts. The kinds of things a person owns, each with one "Who can see this" control for
 * the whole kind. The fields of the person's own profile. What other people let the person see.
 * The server decides who sees a thing at each read. This page only sets and shows the choices.
 *
 * Lane R1b: the page in the Me pattern. Each kind, each field and each person is a row; the state
 * is a chip with an icon and a word; the "Who can see this" control sits at the row end.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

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
    return listText(rings.map((r) => t(`c_personal.aud_ring_${r}`)));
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
    return `${lf.dateTime(span.starts_at, opts)} - ${lf.dateTime(span.ends_at, opts)}`;
}
/* The pages where each own item carries its own "Who can see this" line. */
const ITEM_PAGES = [
    { href: '/workspace/calendar', icon: 'clock', key: 'aud_open_calendar' },
    { href: '/workspace/tasks', icon: 'list-checks', key: 'aud_open_tasks' },
    { href: '/workspace/notes', icon: 'file-text', key: 'aud_open_notes' },
    { href: '/workspace/contacts', icon: 'users', key: 'aud_open_contacts' },
];
</script>

<template>
    <MePage settings :title="t('c_personal.aur_page_title')">
        <template #intro>{{ t('c_personal.aur_page_intro') }}</template>

        <FrameCard :title="t('c_personal.aud_classes_title')" mark="shield" space="me">
            <p>{{ t('c_personal.aud_classes_body') }}</p>
            <EmptyState v-if="!classes.length" icon="shield" :title="t('c_me.aud_classes_none')" />
            <ul v-else class="frame-list">
                <li v-for="c in classes" :key="c.class" class="frame-row aud-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(`c_personal.aud_class_${c.class}`) }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.aud_hint_${c.class}`) }}</span>
                        <span v-if="!c.fixed" class="frame-row-s">{{ t('c_personal.aud_limit', { rings: ringNames(c.rings) }) }}</span>
                    </span>
                    <span v-if="!c.fixed" class="frame-row-end">
                        <span v-if="open[c.class]" class="frame-chip frame-chip--info"><Icon name="users" size="sm" />{{ t('c_personal.aud_shared_now') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.aud_only_you') }}</span>
                        <WhoCanSee kind="data_class" :id="c.id" @saved="(data) => saved(c.class, data)" />
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.aur_fields_title')" mark="user" space="me">
            <p>{{ t('c_personal.aur_fields_body') }}</p>
            <EmptyState v-if="!fields.length" icon="user" :title="t('c_me.aud_fields_none')" />
            <ul v-else class="frame-list">
                <li v-for="f in fields" :key="f.field" class="frame-row aud-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(`c_personal.aur_field_${f.field}`) }}</span>
                        <span class="frame-row-s">{{ f.value || t('c_personal.aur_field_empty') }}</span>
                    </span>
                    <span class="frame-row-end"><WhoCanSee kind="profile_field" :id="f.id" /></span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.aur_items_title')" mark="folder" space="me">
            <p>{{ t('c_personal.aur_items_body') }}</p>
            <ul class="frame-list">
                <li v-for="p in ITEM_PAGES" :key="p.href" class="frame-row">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="p.icon" size="sm" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_me.' + p.key) }}</span></span>
                    <span class="frame-row-end"><Link :href="p.href" class="btn btn--ghost btn--sm">{{ t('c_me.aud_open') }}<Icon name="arrow-right" size="sm" /></Link></span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.aud_shared_title')" mark="users" space="me">
            <p>{{ t('c_personal.aud_shared_body') }}</p>
            <EmptyState v-if="!shared.length" icon="users" :title="t('c_personal.aud_shared_none')" :body="t('c_me.aud_shared_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="p in shared" :key="p.id" class="frame-row aud-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span class="frame-row-s">{{ listText(p.classes.map((c) => t(`c_personal.aud_class_${c}`))) }}</span>
                        <span v-if="busyState[p.id] === 'failed'" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ t('c_personal.aud_busy_failed') }}</span>
                        <span v-if="busyState[p.id] === 'done'" role="status" class="aud-busy">
                            <span v-if="!busy[p.id].length" class="frame-row-s">{{ t('c_personal.aud_busy_none') }}</span>
                            <template v-else>
                                <span class="frame-row-s">{{ t('c_personal.aud_busy_title', { name: p.name }) }}</span>
                                <ul class="aud-spans"><li v-for="(s, i) in busy[p.id]" :key="i"><Icon name="clock" size="sm" /> {{ when(s) }}</li></ul>
                            </template>
                        </span>
                    </span>
                    <span v-if="p.classes.includes('free_busy')" class="frame-row-end">
                        <Btn variant="ghost" size="sm" :disabled="busyState[p.id] === 'loading'" @click="showBusy(p)"><Icon name="clock" size="sm" />{{ t('c_personal.aud_busy_show') }}</Btn>
                    </span>
                </li>
            </ul>
        </FrameCard>
    </MePage>
</template>

<style scoped>
.aud-row { flex-wrap: wrap; }
.aud-busy { display: grid; gap: var(--space-1); }
.aud-spans { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-1); }
.aud-spans li { display: flex; align-items: center; gap: var(--space-2); }
</style>
