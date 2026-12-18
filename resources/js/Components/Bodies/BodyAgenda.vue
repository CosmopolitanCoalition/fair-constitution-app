<script setup>
/**
 * Lane body-homes (W-0624): what a household holds, on its home page. The coming events of each
 * shared calendar, the open tasks of each shared task list, and the shared notes.
 * The node sends only what the person may read. A person outside the household gets nothing.
 */
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import { pageHref } from '@/registry/surfaces.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({ src: { type: String, required: true } });
const { t } = useI18n();
const view = ref(null), failed = ref(false);
const when = v => (v ? lf.dateTime(parseTs(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');
// The pages where a member adds to a calendar, a task list or the notes.
const calendarHref = pageHref('workspace-calendar'), tasksHref = pageHref('workspace-tasks'), notesHref = pageHref('workspace-notes');

onMounted(async () => {
    try {
        const r = await csrfFetch(props.src, { headers: { Accept: 'application/json' } });
        if (!r.ok) { failed.value = true; return; }
        view.value = await r.json();
    } catch { failed.value = true; }
});
</script>

<template>
    <div class="body-agenda" data-section="body-agenda">
        <p v-if="failed" class="muted">{{ t('c_personal.bhm_agenda_failed') }}</p>
        <p v-else-if="!view" class="muted" role="status">{{ t('c_personal.bhm_loading') }}</p>
        <template v-else>
            <h4>{{ t('c_personal.bhm_calendar') }}</h4>
            <p v-if="!view.calendars.length" class="muted">{{ t('c_personal.bhm_no_calendar') }}</p>
            <div v-for="c in view.calendars" :key="c.id">
                <p><strong>{{ c.name }}</strong></p>
                <ul class="settings-list">
                    <li v-for="e in c.items" :key="e.id">{{ e.title }} <span class="muted">· {{ when(e.starts_at) }}<template v-if="e.location"> · {{ e.location }}</template></span></li>
                    <li v-if="!c.items.length" class="muted">{{ t('c_personal.oas_no_events') }}</li>
                </ul>
            </div>
            <p v-if="view.calendars.length"><Link :href="calendarHref">{{ t('c_personal.bhm_open_calendar') }}</Link></p>

            <h4>{{ t('c_personal.bhm_tasks') }}</h4>
            <p v-if="!view.task_lists.length" class="muted">{{ t('c_personal.bhm_no_tasks') }}</p>
            <div v-for="l in view.task_lists" :key="l.id">
                <p><strong>{{ l.name }}</strong></p>
                <ul class="settings-list">
                    <li v-for="k in l.items" :key="k.id">{{ k.title }}<span v-if="k.due_at" class="muted"> · {{ t('c_personal.oas_due_on', { when: when(k.due_at) }) }}</span></li>
                    <li v-if="!l.items.length" class="muted">{{ t('c_personal.oas_no_tasks') }}</li>
                </ul>
            </div>
            <p v-if="view.task_lists.length"><Link :href="tasksHref">{{ t('c_personal.bhm_open_tasks') }}</Link></p>

            <h4>{{ t('c_personal.bhm_notes') }}</h4>
            <p v-if="!view.notes.length" class="muted">{{ t('c_personal.bhm_no_notes') }}</p>
            <ul v-else class="settings-list">
                <li v-for="n in view.notes" :key="n.id"><strong v-if="n.title">{{ n.title }}. </strong>{{ n.body }}</li>
            </ul>
            <p v-if="view.notes.length"><Link :href="notesHref">{{ t('c_personal.bhm_open_notes') }}</Link></p>
        </template>
    </div>
</template>
