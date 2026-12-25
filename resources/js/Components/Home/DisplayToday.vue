<script setup>
/**
 * Home/DisplayToday: the home of a display (W-0555), the screen part of the one start page
 * (/workspace?part=display, work row W-0579; the old address /display/home leads there): the app launcher, the person's tab groups
 * on this display, the device panel and the alerts. The node decides what the launcher shows:
 * a page of a kit that is switched off, or a tool that is switched off, is not sent to this page.
 * Lane R2: the page sits in the one frame (Household space): launcher tiles, then cards with rows.
 */
import { computed, onMounted, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';
import DevicePanel from '@/Components/Display/DevicePanel.vue';
import { csrfFetch } from '@/lib/csrf';
import { useDisplayShell } from '@/composables/useDisplayShell';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { apart } from '@/lib/bidi.js';

const props = defineProps({
    kiosk: Boolean, guest: Boolean, display_key: String,
    groups: { type: Array, default: () => [] },
    launcher: { type: Object, default: () => ({ pages: [], tools: [] }) },
    households: { type: Array, default: () => [] },
    can_alert_node: Boolean,
    levels: { type: Array, default: () => ['info', 'warning', 'urgent'] },
});
defineOptions({ inheritAttrs: false }); // the start page hands over every page value; the undeclared ones stay off the page
const { t, locale } = useI18n();
const shell = useDisplayShell(t('c_personal.failed'));
shell.load({ groups: props.groups, launcher: props.launcher, guest: props.guest });

/* The launcher pages, by group, in the order the node sent them. */
const pageGroups = computed(() => {
    const out = [];
    for (const p of shell.launcher.value.pages) {
        let g = out.find(x => x.id === p.group);
        if (!g) out.push(g = { id: p.group, pages: [] });
        g.pages.push(p);
    }
    return out;
});
const pageLabel = p => t(`c_personal.scp_page_${p.id}`);

/* Tab groups. */
const newName = ref('');
const names = reactive({}); // the name being typed, by group
const adding = reactive({}); // the page picked to add, by group
async function create() {
    const name = newName.value.trim();
    if (name && await shell.create(name)) newName.value = '';
}
const rename = g => { const name = (names[g.id] ?? g.name).trim(); if (name && name !== g.name) shell.rename(g.id, name); };
function addPage(g) {
    const p = shell.launcher.value.pages.find(x => x.href === adding[g.id]);
    if (p) shell.addTab(g, { label: pageLabel(p), href: p.href });
    adding[g.id] = '';
}

/* Alerts: the history, and the form that sends one. */
const history = ref([]);
const alertError = ref(''), alertSent = ref(false), sending = ref(false);
const form = reactive({ to: 'person', title: '', body: '', level: 'info', full: false });
const when = v => new Date(String(v).replace(' ', 'T')).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
async function loadHistory() {
    try {
        const r = await fetch('/display/shell/alerts/history', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) history.value = (await r.json()).alerts || [];
    } catch { /* The list stays as it is. */ }
}
onMounted(() => { if (!props.guest) loadHistory(); });
async function sendAlert() {
    alertError.value = ''; alertSent.value = false; sending.value = true;
    /* "household:<id>" is the members only. "guests:<id>" is the members and the guests at the display. */
    const [audience, household] = form.to.split(':');
    try {
        const r = await csrfFetch('/display/shell/alerts', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ audience, household_id: household || null, title: form.title, body: form.body, level: form.level, presentation: form.full ? 'full' : null }) });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
        form.title = ''; form.body = ''; alertSent.value = true;
        await loadHistory();
    } catch (e) { alertError.value = e.message; } finally { sending.value = false; }
}
const alertState = a => (a.dismissed_at ? ['check', 'muted', t('c_personal.scp_alert_was_dismissed')] : a.ended ? ['check', 'muted', t('c_personal.scp_alert_ended')] : ['clock', 'info', t('c_personal.scp_alert_waiting')]);
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.scp_home_title')" :intro="t('c_personal.scp_home_intro')" />
        <slot name="parts" />

        <FrameCard :title="t('c_personal.scp_launcher_title')">
            <EmptyState v-if="!shell.launcher.value.pages.length" icon="home" :title="t('c_personal.scp_launcher_none')" />
            <section v-for="g in pageGroups" :key="g.id" class="scp-group" :aria-labelledby="`scp-g-${g.id}`">
                <h3 :id="`scp-g-${g.id}`">{{ t(`c_personal.scp_grp_${g.id}`) }}</h3>
                <ul class="hh-tiles">
                    <li v-for="p in g.pages" :key="p.id">
                        <Link :href="p.href" class="hh-tile"><span class="hh-glyph" aria-hidden="true">{{ p.glyph }}</span><span>{{ pageLabel(p) }}</span></Link>
                    </li>
                </ul>
            </section>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.scp_tools_title')">
                <p class="hh-note">{{ t('c_personal.scp_tools_note') }}</p>
                <EmptyState v-if="!shell.launcher.value.tools.length" icon="sparkles" :title="t('c_personal.scp_tools_none')" />
                <ul v-else class="frame-list">
                    <li v-for="tool in shell.launcher.value.tools" :key="tool.id">
                        <component :is="tool.href ? Link : 'div'" :href="tool.href || undefined" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ tool.name }}</span>
                                <span class="frame-row-s">{{ tool.does }}</span>
                                <span v-if="tool.phrase" class="frame-row-s">{{ t('c_personal.scp_tools_say', { phrase: apart(tool.phrase) }) }}</span>
                            </span>
                            <span v-if="tool.needs_approval" class="frame-chip frame-chip--info"><Icon name="shield" size="sm" />{{ t('c_personal.scp_tools_asks') }}</span>
                            <Icon v-if="tool.href" name="chevron-right" />
                        </component>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard v-if="!guest" :title="t('c_personal.scp_dev_title')">
                <DevicePanel />
            </FrameCard>
        </div>

        <FrameCard v-if="!guest" :title="t('c_personal.scp_groups_title')">
            <p class="hh-note">{{ kiosk ? t('c_personal.scp_groups_note_display') : t('c_personal.scp_groups_note_own') }}</p>
            <HhStatus :error="shell.error.value" />
            <EmptyState v-if="!shell.groups.value.length" icon="list-checks" :title="t('c_personal.scp_groups_none')" />
            <ul v-else class="frame-list">
                <li v-for="(g, i) in shell.groups.value" :key="g.id" class="frame-row scp-groupcard">
                    <div class="hh-form hh-full">
                        <Field :label="t('c_personal.scp_group_name')"><template #control="{ id }"><input :id="id" type="text" maxlength="60" autocomplete="off" :value="names[g.id] ?? g.name" @input="names[g.id] = $event.target.value" @keydown.enter.prevent="rename(g)" class="field-input"></template></Field>
                        <div class="hh-actions">
                            <Btn variant="secondary" @click="rename(g)">{{ t('c_personal.scp_group_rename') }}</Btn>
                            <Btn variant="secondary" :disabled="i === 0" :aria-label="t('c_personal.scp_group_up', { name: g.name })" @click="shell.move(g.id, -1)"><Icon name="arrow-up" /><span>{{ t('c_frame.move_up') }}</span></Btn>
                            <Btn variant="secondary" :disabled="i === shell.groups.value.length - 1" :aria-label="t('c_personal.scp_group_down', { name: g.name })" @click="shell.move(g.id, 1)"><Icon name="arrow-down" /><span>{{ t('c_frame.move_down') }}</span></Btn>
                            <Btn variant="ghost" @click="shell.close(g.id)">{{ t('c_personal.scp_group_close') }}</Btn>
                        </div>
                    </div>
                    <ul v-if="g.tabs.length" class="hh-chips hh-full">
                        <li v-for="tab in g.tabs" :key="tab.href" class="hh-chiprow">
                            <Link :href="tab.href">{{ tab.label }}</Link>
                            <Btn variant="ghost" size="sm" :aria-label="t('c_personal.scp_tab_remove', { name: tab.label })" @click="shell.removeTab(g, tab.href)"><Icon name="x" size="sm" /></Btn>
                        </li>
                    </ul>
                    <div class="hh-form hh-full">
                        <Field :label="t('c_personal.scp_tab_add')"><template #control="{ id }">
                            <select :id="id" v-model="adding[g.id]" class="select">
                                <option value="">{{ t('c_personal.scp_tab_pick') }}</option>
                                <option v-for="p in shell.launcher.value.pages" :key="p.id" :value="p.href" :disabled="g.tabs.some(x => x.href === p.href)">{{ pageLabel(p) }}</option>
                            </select>
                        </template></Field>
                        <Btn variant="secondary" :disabled="!adding[g.id]" @click="addPage(g)">{{ t('c_personal.scp_group_add') }}</Btn>
                    </div>
                </li>
            </ul>
            <form class="hh-form" @submit.prevent="create">
                <Field :label="t('c_personal.scp_group_new')"><template #control="{ id }"><input :id="id" v-model="newName" type="text" maxlength="60" autocomplete="off" class="field-input"></template></Field>
                <Btn variant="primary" type="submit" :disabled="!newName.trim()">{{ t('c_personal.scp_group_add') }}</Btn>
            </form>
        </FrameCard>

        <FrameCard v-if="!guest" :title="t('c_personal.scp_alert_title')">
            <form class="hh-form" @submit.prevent="sendAlert">
                <Field :label="t('c_personal.scp_alert_to')"><template #control="{ id }">
                    <select :id="id" v-model="form.to" class="select">
                        <option value="person">{{ t('c_personal.scp_alert_to_me') }}</option>
                        <template v-for="h in households" :key="h.id">
                            <option :value="`household:${h.id}`">{{ t('c_personal.scp_alert_to_household', { name: h.name }) }}</option>
                            <option :value="`guests:${h.id}`">{{ t('c_personal.scp_alert_to_guests', { name: h.name }) }}</option>
                        </template>
                        <option v-if="can_alert_node" value="node">{{ t('c_personal.scp_alert_to_node') }}</option>
                    </select>
                </template></Field>
                <Field :label="t('c_personal.scp_alert_level')"><template #control="{ id }">
                    <select :id="id" v-model="form.level" class="select"><option v-for="l in levels" :key="l" :value="l">{{ t(`c_personal.scp_level_${l}`) }}</option></select>
                </template></Field>
                <Field class="hh-wide" :label="t('c_personal.scp_alert_text')"><template #control="{ id }"><input :id="id" v-model="form.title" type="text" maxlength="120" required autocomplete="off" class="field-input"></template></Field>
                <Field class="hh-wide" :label="t('c_personal.scp_alert_more_text')"><template #control="{ id }"><textarea :id="id" v-model="form.body" rows="2" maxlength="2000" class="field-input"></textarea></template></Field>
                <CheckboxField v-model="form.full" class="hh-wide">{{ t('c_personal.scp_alert_full') }}</CheckboxField>
                <Btn variant="primary" type="submit" :disabled="sending || !form.title.trim()">{{ t('c_personal.scp_alert_send') }}</Btn>
            </form>
            <HhStatus :error="alertError" :notice="alertSent ? t('c_personal.scp_alert_sent') : ''" />
            <h3>{{ t('c_personal.scp_alert_history') }}</h3>
            <p v-if="!history.length" class="hh-note">{{ t('c_personal.scp_alert_history_none') }}</p>
            <ul v-else class="frame-list">
                <li v-for="a in history" :key="a.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ a.title }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.scp_level_${levels.includes(a.level) ? a.level : 'info'}`) }} · {{ when(a.at) }}</span>
                        <span v-if="a.body" class="scp-hbody">{{ a.body }}</span>
                    </span>
                    <span class="frame-chip" :class="`frame-chip--${alertState(a)[1]}`"><Icon :name="alertState(a)[0]" size="sm" />{{ alertState(a)[2] }}</span>
                </li>
            </ul>
        </FrameCard>
    </div>
</template>

<style scoped>
.scp-group + .scp-group { margin-block-start: var(--space-4); }
.scp-hbody { display: block; white-space: pre-line; overflow-wrap: anywhere; }
.hh-chips { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--space-2); }
.hh-chiprow { display: inline-flex; align-items: center; gap: var(--space-1); padding-inline-start: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-full); }
.scp-groupcard { align-items: stretch; }
</style>
