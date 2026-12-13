<script setup>
/**
 * The page of one project (W-0604): the notes, tasks, contacts, mail and media under it, together.
 * The server reads each kind with its own limit and with the owner rule of that kind, so the page
 * shows only what the person already sees elsewhere. The page also opens for a label or a tag.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { readProject } from '@/lib/labels';
import { parseTs } from '@/lib/workspaceApi';
import { playItem } from '@/lib/player';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ label: { type: Object, required: true } });
const { t, locale } = useI18n();
const error = ref(''), loaded = ref(false);
const label = ref(props.label);
const items = ref({ notes: [], tasks: [], contacts: [], mail: [], media: [] });
const page = ref(50);

onMounted(async () => {
    try {
        const out = await readProject(props.label.id);
        label.value = out.label; items.value = out.items; page.value = out.page;
    } catch (e) { error.value = e.message; } finally { loaded.value = true; }
});

const day = d => (d ? new Date(`${d}T00:00`).toLocaleDateString(locale.value === 'en-XA' ? 'en' : locale.value, { dateStyle: 'medium' }) : '');
const stamp = v => (v ? parseTs(v).toLocaleDateString(locale.value === 'en-XA' ? 'en' : locale.value, { dateStyle: 'medium' }) : '');
const dates = computed(() => {
    const l = label.value;
    if (l.starts_on && l.ends_on) return t('c_personal.lbl_from_to', { from: day(l.starts_on), to: day(l.ends_on) });
    if (l.starts_on) return t('c_personal.lbl_from', { from: day(l.starts_on) });
    if (l.ends_on) return t('c_personal.lbl_until', { to: day(l.ends_on) });
    return '';
});
// The five kinds in the order the page shows them, each with the list page it comes from.
const SECTIONS = [
    { key: 'notes', href: '/workspace/notes' },
    { key: 'tasks', href: '/workspace/tasks' },
    { key: 'contacts', href: '/workspace/contacts' },
    { key: 'mail', href: '/workspace/inbox' },
    { key: 'media', href: '/workspace/media' },
];
const empty = computed(() => loaded.value && SECTIONS.every(s => !items.value[s.key].length));
</script>

<template>
    <PageScaffold :title="label.name">
        <template #intro>{{ t(`c_personal.lbl_kind_${label.kind}`) }}<template v-if="dates"> · {{ dates }}</template></template>

        <p v-if="label.description" class="lbl-desc">{{ label.description }}</p>
        <p><a href="/labels">{{ t('c_personal.lbl_manage') }}</a></p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="empty && !error" class="muted">{{ t('c_personal.lbl_project_empty') }}</p>

        <section v-for="s in SECTIONS" :key="s.key" class="app-setting-card" :aria-labelledby="`lbl-sec-${s.key}`">
            <h2 :id="`lbl-sec-${s.key}`">{{ t(`c_personal.lbl_sec_${s.key}`) }} ({{ items[s.key].length }})</h2>
            <p v-if="loaded && !items[s.key].length" class="muted">{{ t('c_personal.lbl_sec_none') }}</p>
            <ul class="ws-list">
                <template v-if="s.key === 'notes'">
                    <li v-for="n in items.notes" :key="n.id"><strong v-if="n.title">{{ n.title }}</strong><span class="muted"> {{ stamp(n.updated_at) }}</span><p class="lbl-desc">{{ n.body }}</p></li>
                </template>
                <template v-else-if="s.key === 'tasks'">
                    <li v-for="k in items.tasks" :key="k.id"><span :class="{ 'lbl-done': k.status !== 'open' }">{{ k.title }}</span><span v-if="k.due_at" class="muted"> · {{ t('c_personal.tasks_due_on', { date: stamp(k.due_at) }) }}</span></li>
                </template>
                <template v-else-if="s.key === 'contacts'">
                    <li v-for="c in items.contacts" :key="c.id"><strong>{{ c.name }}</strong><span class="muted"> {{ [c.organization, c.phone, c.email].filter(Boolean).join(' · ') }}</span></li>
                </template>
                <template v-else-if="s.key === 'mail'">
                    <li v-for="m in items.mail" :key="m.id"><strong>{{ m.subject || t('c_personal.mail_no_subject') }}</strong><span class="muted"> {{ m.from_name || m.from_email }} · {{ stamp(m.received_at) }}</span><p class="muted">{{ m.preview }}</p></li>
                </template>
                <template v-else>
                    <li v-for="f in items.media" :key="f.path"><Btn variant="secondary" @click="playItem(f, items.media)">{{ f.name }}</Btn></li>
                </template>
            </ul>
            <p v-if="items[s.key].length >= page" class="muted">{{ t('c_personal.lbl_first_n', { n: page }) }}</p>
            <p><a :href="s.href">{{ t('c_personal.lbl_open_list') }}</a></p>
        </section>
    </PageScaffold>
</template>

<style scoped>
.lbl-desc { white-space: pre-wrap; }
.lbl-done { text-decoration: line-through; }
</style>
