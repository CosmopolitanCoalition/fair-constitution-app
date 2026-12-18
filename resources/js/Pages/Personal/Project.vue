<script setup>
/**
 * The page of one project (W-0604): the notes, tasks, contacts, mail and media under it, together.
 * The server reads each kind with its own limit and with the owner rule of that kind, so the page
 * shows only what the person already sees elsewhere. The page also opens for a label or a tag.
 *
 * Lane R1 redesign: one head (MePage), one card per kind with its rows, the action at the row end.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { readProject } from '@/lib/labels';
import { parseTs } from '@/lib/workspaceApi';
import { playItem } from '@/lib/player';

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

const lang = () => (locale.value === 'en-XA' ? 'en' : locale.value);
const day = d => (d ? new Date(`${d}T00:00`).toLocaleDateString(lang(), { dateStyle: 'medium' }) : '');
const stamp = v => (v ? parseTs(v).toLocaleDateString(lang(), { dateStyle: 'medium' }) : '');
const dates = computed(() => {
    const l = label.value;
    if (l.starts_on && l.ends_on) return t('c_personal.lbl_from_to', { from: day(l.starts_on), to: day(l.ends_on) });
    if (l.starts_on) return t('c_personal.lbl_from', { from: day(l.starts_on) });
    if (l.ends_on) return t('c_personal.lbl_until', { to: day(l.ends_on) });
    return '';
});
// The five kinds in the order the page shows them, each with the list page it comes from and its mark.
const SECTIONS = [
    { key: 'notes', href: '/workspace/notes', icon: 'file-text' },
    { key: 'tasks', href: '/workspace/tasks', icon: 'list-checks' },
    { key: 'contacts', href: '/workspace/contacts', icon: 'users' },
    { key: 'mail', href: '/workspace/inbox', icon: 'mail' },
    { key: 'media', href: '/workspace/media', icon: 'play' },
];
const empty = computed(() => loaded.value && SECTIONS.every(s => !items.value[s.key].length));
const shown = computed(() => SECTIONS.filter(s => !loaded.value || items.value[s.key].length));
</script>

<template>
    <MePage :title="label.name">
        <template #intro>{{ t(`c_personal.lbl_kind_${label.kind}`) }}<template v-if="dates"> · {{ dates }}</template></template>
        <template #actions>
            <Link href="/labels" class="btn btn--ghost btn--sm"><Icon name="flag" size="sm" />{{ t('c_personal.lbl_manage') }}</Link>
        </template>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!loaded" role="status" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_me_routines.loading') }}</p>

        <section v-if="label.description" class="frame-card" aria-labelledby="lbl-about">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="info" size="sm" /></span><h2 id="lbl-about">{{ t('c_personal.lbl_description') }}</h2></div>
            <p class="me-prose">{{ label.description }}</p>
        </section>

        <section v-if="empty && !error" class="frame-card" aria-labelledby="lbl-empty">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="lbl-empty">{{ t('c_me_routines.prj_items') }}</h2></div>
            <EmptyState icon="folder" :title="t('c_personal.lbl_sec_none')" :body="t('c_personal.lbl_project_empty')">
                <Link v-for="s in SECTIONS" :key="s.key" :href="s.href" class="btn btn--ghost btn--sm"><Icon :name="s.icon" size="sm" />{{ t(`c_personal.lbl_sec_${s.key}`) }}</Link>
            </EmptyState>
        </section>

        <div v-else class="frame-grid">
            <section v-for="s in shown" :key="s.key" class="frame-card" :aria-labelledby="`lbl-sec-${s.key}`">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="s.icon" size="sm" /></span>
                    <h2 :id="`lbl-sec-${s.key}`">{{ t(`c_personal.lbl_sec_${s.key}`) }} ({{ items[s.key].length }})</h2>
                    <Link :href="s.href" class="frame-card-more">{{ t('c_personal.lbl_open_list') }}</Link>
                </div>
                <ul class="frame-list">
                    <template v-if="s.key === 'notes'">
                        <li v-for="n in items.notes" :key="n.id" class="frame-row prj-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ n.title || stamp(n.updated_at) }}</span>
                                <span v-if="n.title" class="frame-row-s">{{ stamp(n.updated_at) }}</span>
                                <span v-if="n.body" class="me-prose prj-body">{{ n.body }}</span>
                            </span>
                        </li>
                    </template>
                    <template v-else-if="s.key === 'tasks'">
                        <li v-for="k in items.tasks" :key="k.id" class="frame-row" :class="{ 'is-done': k.status !== 'open' }">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ k.title }}</span>
                                <span v-if="k.due_at" class="frame-row-s">{{ t('c_personal.tasks_due_on', { date: stamp(k.due_at) }) }}</span>
                            </span>
                            <span class="frame-row-end">
                                <span v-if="k.status !== 'open'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.tasks_done') }}</span>
                                <span v-else class="frame-chip frame-chip--muted"><Icon name="clock" size="sm" />{{ t('c_personal.tasks_open') }}</span>
                            </span>
                        </li>
                    </template>
                    <template v-else-if="s.key === 'contacts'">
                        <li v-for="c in items.contacts" :key="c.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ c.name }}</span>
                                <span v-if="c.organization || c.phone || c.email" class="frame-row-s">{{ [c.organization, c.phone, c.email].filter(Boolean).join(' · ') }}</span>
                            </span>
                        </li>
                    </template>
                    <template v-else-if="s.key === 'mail'">
                        <li v-for="m in items.mail" :key="m.id" class="frame-row prj-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ m.subject || t('c_personal.mail_no_subject') }}</span>
                                <span class="frame-row-s">{{ m.from_name || m.from_email }} · {{ stamp(m.received_at) }}</span>
                                <span v-if="m.preview" class="frame-row-s prj-body">{{ m.preview }}</span>
                            </span>
                        </li>
                    </template>
                    <template v-else>
                        <li v-for="f in items.media" :key="f.path" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ f.name }}</span></span>
                            <span class="frame-row-end">
                                <Btn variant="secondary" size="sm" :aria-label="t('c_personal.mus_play_one', { name: f.name })" @click="playItem(f, items.media)"><Icon name="play" size="sm" />{{ t('c_personal.mus_play') }}</Btn>
                            </span>
                        </li>
                    </template>
                </ul>
                <p v-if="items[s.key].length >= page" class="frame-row-s">{{ t('c_personal.lbl_first_n', { n: page }) }}</p>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.prj-row { align-items: flex-start; }
.prj-body { margin-block-start: var(--space-1); }
</style>
