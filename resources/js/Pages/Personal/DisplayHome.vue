<script setup>
/**
 * Personal/DisplayHome — the home of a display (W-0555): the app launcher, the person's tab groups
 * on this display, the device panel and the alerts. The node decides what the launcher shows:
 * a page of a kit that is switched off, or a tool that is switched off, is not sent to this page.
 */
import { computed, onMounted, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import DevicePanel from '@/Components/Display/DevicePanel.vue';
import { csrfFetch } from '@/lib/csrf';
import { useDisplayShell } from '@/composables/useDisplayShell';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({
    kiosk: Boolean, guest: Boolean, display_key: String,
    groups: { type: Array, default: () => [] },
    launcher: { type: Object, default: () => ({ pages: [], tools: [] }) },
    households: { type: Array, default: () => [] },
    can_alert_node: Boolean,
    levels: { type: Array, default: () => ['info', 'warning', 'urgent'] },
});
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
</script>

<template>
    <PageScaffold :title="t('c_personal.scp_home_title')">
        <template #intro>{{ t('c_personal.scp_home_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="scp-launch">
            <h2 id="scp-launch">{{ t('c_personal.scp_launcher_title') }}</h2>
            <p v-if="!shell.launcher.value.pages.length" class="muted">{{ t('c_personal.scp_launcher_none') }}</p>
            <div v-for="g in pageGroups" :key="g.id" class="scp-group">
                <h3>{{ t(`c_personal.scp_grp_${g.id}`) }}</h3>
                <ul class="scp-grid">
                    <li v-for="p in g.pages" :key="p.id">
                        <Link :href="p.href" class="scp-tile"><span class="scp-glyph" aria-hidden="true">{{ p.glyph }}</span><span>{{ pageLabel(p) }}</span></Link>
                    </li>
                </ul>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="scp-tools">
            <h2 id="scp-tools">{{ t('c_personal.scp_tools_title') }}</h2>
            <p class="muted">{{ t('c_personal.scp_tools_note') }}</p>
            <p v-if="!shell.launcher.value.tools.length" class="muted">{{ t('c_personal.scp_tools_none') }}</p>
            <ul class="scp-grid">
                <li v-for="tool in shell.launcher.value.tools" :key="tool.id">
                    <component :is="tool.href ? Link : 'div'" :href="tool.href || undefined" class="scp-tile scp-tool">
                        <strong>{{ tool.name }}</strong>
                        <span class="muted">{{ tool.does }}</span>
                        <span v-if="tool.phrase">{{ t('c_personal.scp_tools_say', { phrase: tool.phrase }) }}</span>
                        <span v-if="tool.needs_approval" class="muted">{{ t('c_personal.scp_tools_asks') }}</span>
                    </component>
                </li>
            </ul>
        </section>

        <section v-if="!guest" class="app-setting-card" aria-labelledby="scp-groups">
            <h2 id="scp-groups">{{ t('c_personal.scp_groups_title') }}</h2>
            <p class="muted">{{ kiosk ? t('c_personal.scp_groups_note_display') : t('c_personal.scp_groups_note_own') }}</p>
            <p v-if="shell.error.value" role="alert" class="field-error">{{ shell.error.value }}</p>
            <form class="scp-line" @submit.prevent="create">
                <Field :label="t('c_personal.scp_group_new')"><template #control="{ id }"><input :id="id" v-model="newName" type="text" maxlength="60" autocomplete="off" class="field-input"></template></Field>
                <Btn variant="primary" type="submit" :disabled="!newName.trim()">{{ t('c_personal.scp_group_add') }}</Btn>
            </form>
            <p v-if="!shell.groups.value.length" class="muted">{{ t('c_personal.scp_groups_none') }}</p>
            <ul class="scp-groups">
                <li v-for="(g, i) in shell.groups.value" :key="g.id" class="scp-groupcard">
                    <div class="scp-line">
                        <Field :label="t('c_personal.scp_group_name')"><template #control="{ id }"><input :id="id" type="text" maxlength="60" autocomplete="off" :value="names[g.id] ?? g.name" @input="names[g.id] = $event.target.value" @keydown.enter.prevent="rename(g)" class="field-input"></template></Field>
                        <Btn variant="secondary" @click="rename(g)">{{ t('c_personal.scp_group_rename') }}</Btn>
                        <Btn variant="secondary" :disabled="i === 0" :aria-label="t('c_personal.scp_group_up', { name: g.name })" @click="shell.move(g.id, -1)">↑</Btn>
                        <Btn variant="secondary" :disabled="i === shell.groups.value.length - 1" :aria-label="t('c_personal.scp_group_down', { name: g.name })" @click="shell.move(g.id, 1)">↓</Btn>
                        <Btn variant="secondary" @click="shell.close(g.id)">{{ t('c_personal.scp_group_close') }}</Btn>
                    </div>
                    <ul class="scp-tabs">
                        <li v-for="tab in g.tabs" :key="tab.href">
                            <Link :href="tab.href">{{ tab.label }}</Link>
                            <Btn variant="secondary" :aria-label="t('c_personal.scp_tab_remove', { name: tab.label })" @click="shell.removeTab(g, tab.href)">×</Btn>
                        </li>
                    </ul>
                    <div class="scp-line">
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
        </section>

        <section v-if="!guest" class="app-setting-card" aria-labelledby="scp-devices">
            <h2 id="scp-devices">{{ t('c_personal.scp_dev_title') }}</h2>
            <DevicePanel />
        </section>

        <section v-if="!guest" class="app-setting-card" aria-labelledby="scp-alerts">
            <h2 id="scp-alerts">{{ t('c_personal.scp_alert_title') }}</h2>
            <form class="scp-form" @submit.prevent="sendAlert">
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
                <Field :label="t('c_personal.scp_alert_text')"><template #control="{ id }"><input :id="id" v-model="form.title" type="text" maxlength="120" required autocomplete="off" class="field-input"></template></Field>
                <Field :label="t('c_personal.scp_alert_more_text')"><template #control="{ id }"><textarea :id="id" v-model="form.body" rows="2" maxlength="2000" class="field-input"></textarea></template></Field>
                <CheckboxField v-model="form.full">{{ t('c_personal.scp_alert_full') }}</CheckboxField>
                <Btn variant="primary" type="submit" :disabled="sending || !form.title.trim()">{{ t('c_personal.scp_alert_send') }}</Btn>
                <p v-if="alertError" role="alert" class="field-error">{{ alertError }}</p>
                <p v-if="alertSent" role="status">{{ t('c_personal.scp_alert_sent') }}</p>
            </form>
            <h3>{{ t('c_personal.scp_alert_history') }}</h3>
            <p v-if="!history.length" class="muted">{{ t('c_personal.scp_alert_history_none') }}</p>
            <ul class="scp-history">
                <li v-for="a in history" :key="a.id">
                    <strong>{{ t(`c_personal.scp_level_${levels.includes(a.level) ? a.level : 'info'}`) }}.</strong> {{ a.title }}
                    <span class="muted">· {{ when(a.at) }} · {{ a.dismissed_at ? t('c_personal.scp_alert_was_dismissed') : (a.ended ? t('c_personal.scp_alert_ended') : t('c_personal.scp_alert_waiting')) }}</span>
                    <span v-if="a.body" class="scp-hbody">{{ a.body }}</span>
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>

<style scoped>
.scp-grid { list-style: none; padding: 0; margin: 0 0 1rem; display: grid; gap: 0.75rem; grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr)); }
.scp-tile { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.4rem; min-height: 7rem; padding: 0.9rem; border-radius: 1rem;
    border: 1px solid var(--gov-border, currentColor); color: inherit; text-decoration: none; text-align: center; font-size: 1.1rem; overflow-wrap: anywhere; }
.scp-tile:hover { border-color: var(--gov-border-strong, currentColor); }
.scp-tile:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.scp-glyph { font-size: 2rem; line-height: 1; }
.scp-tool { align-items: flex-start; text-align: start; font-size: 1rem; }
.scp-line { display: flex; flex-wrap: wrap; align-items: end; gap: 0.5rem; margin-block: 0.5rem; }
.scp-groups, .scp-tabs, .scp-history { list-style: none; padding: 0; margin: 0; }
.scp-groupcard { border-top: 1px solid var(--gov-border, currentColor); padding-block: 0.75rem; }
.scp-tabs { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.scp-tabs li { display: inline-flex; align-items: center; gap: 0.35rem; }
.scp-form { display: grid; gap: 0.6rem; max-width: 36rem; }
.scp-history li { margin-block: 0.6rem; overflow-wrap: anywhere; }
.scp-hbody { display: block; white-space: pre-line; }
</style>
