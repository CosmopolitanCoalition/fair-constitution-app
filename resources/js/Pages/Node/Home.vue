<script setup>
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import PreviewBanner from '@/Components/Node/PreviewBanner.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { useNodeChoices } from '@/lib/nodeChoices.js';
import { csrfFetch } from '@/lib/csrf';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';

const props = defineProps({ node: Object, kits: Array, counts: Object, can_switch: Boolean, community: { type: Object, default: () => ({ on: false, mode: null }) }, demo_display: { type: Object, default: () => ({ on: false, active: false, government: false }) }, node_kind: { type: String, default: 'full' } });
const { t } = useI18n();
const kitBusy = ref(false), kitError = ref(''), kitNotice = ref('');

/* The node operator switches a kit for the whole node. The node saves it, then the page and
   the menu are read again so both show the new state. */
async function setKit(kit, event) {
    const on = event.target.checked;
    kitBusy.value = true; kitError.value = ''; kitNotice.value = '';
    try {
        const r = await csrfFetch('/node/kits', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ kit: kit.id, on }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || '');
        kitNotice.value = t('c_personal.kit_saved');
        router.reload();
    } catch (e) {
        event.target.checked = kit.on;
        kitError.value = e.message || t('c_personal.kit_failed');
    } finally {
        kitBusy.value = false;
    }
}
/* The node operator chooses how the Community kit runs. The node saves the choice, then the page
   is read again. Nothing is deleted when the choice changes. */
const modeBusy = ref(false), modeError = ref(''), modeNotice = ref(''), modeDraw = ref(0);
async function setMode(mode) {
    if (mode === props.community.mode) return;
    modeBusy.value = true; modeError.value = ''; modeNotice.value = '';
    try {
        const r = await csrfFetch('/node/community-mode', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ mode }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || '');
        modeNotice.value = t('c_personal.cmo_saved');
        router.reload();
    } catch (e) {
        modeError.value = e.message || t('c_personal.cmo_failed');
        // The choice was not saved, so the buttons are drawn again from the saved mode.
        modeDraw.value += 1;
    } finally {
        modeBusy.value = false;
    }
}
/* W-0828: the node operator turns the display-only demo on or off. The node refuses "on" while
   a real government stands. The page is read again after a save. */
const demoBusy = ref(false), demoError = ref(''), demoNotice = ref(''), demoDraw = ref(0);
async function setDemo(event) {
    const on = event.target.checked;
    demoBusy.value = true; demoError.value = ''; demoNotice.value = '';
    try {
        const r = await csrfFetch('/node/community-demo', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ on }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || '');
        demoNotice.value = on ? t('c_personal.demo_display_saved_on') : t('c_personal.demo_display_saved_off');
        router.reload();
    } catch (e) {
        demoError.value = e.message || t('c_personal.demo_display_failed');
        // The choice was not saved, so the control is drawn again from the saved state.
        demoDraw.value += 1;
    } finally {
        demoBusy.value = false;
    }
}
const reach = useNodeChoices('reach', { value: 'tunnel' });
const REACH = [
    ['own', 'c_pagewords.reach_own', 'Own router and equipment'],
    ['relay', 'c_pagewords.reach_relay', 'A community relay'],
    ['tunnel', 'c_pagewords.reach_tunnel', 'A cloud tunnel'],
    ['lan', 'c_pagewords.reach_lan', 'LAN only, behind my own VPN'],
];
const reachOptions = computed(() => REACH.map(([value, key, english]) => ({ value, label: t(key, english) })));
const cards = computed(() => [
    { href: '/node/data', title: t('c_pagewords.node_card_data_title', 'Datastores and permissions'), body: t('c_pagewords.node_card_data', 'Who may see each store, where copies live, what the assistant may do.') },
    { href: '/settings/sharing?part=links', title: t('c_pagewords.node_card_links_title', 'Links and peers'), body: t('c_pagewords.node_card_links', 'Links to other households and organizations, and the resources you lend.') },
    { href: '/node/bundles', title: t('c_pagewords.node_card_tools_title', 'Tools to add'), body: t('c_pagewords.node_card_tools', 'Self-hosted tools that work with the app, and outside services to connect.') },
    { href: '/settings/tools', title: t('c_pagewords.node_card_assistant_title', 'Assistant'), body: t('c_pagewords.node_card_assistant', 'Its brain, its rights, its tools and the places you can reach it.') },
]);
</script>

<template>
    <NodeFrame page="node-home" :title="t('c_node.home.title', 'This node')">
        <template #intro>{{ t('c_node.home.intro', 'What this box hosts, where it lives, and how people reach it. Everyone starts in a household of one.') }}</template>
        <PreviewBanner />

        <section class="app-setting-card" aria-labelledby="node-id">
            <h2 id="node-id">{{ t('c_node.home.identity', 'Identity') }}</h2>
            <dl>
                <dt>{{ t('c_node.home.name', 'Name') }}</dt><dd>{{ node.name || t('c_node.home.unnamed', 'Not named yet') }}</dd>
                <dt>{{ t('c_node.home.host', 'Served as') }}</dt><dd><code>{{ node.host }}</code></dd>
                <dt>{{ t('c_node.home.map', 'Map') }}</dt><dd>{{ node.map_mode || '-' }}</dd>
                <dt>{{ t('c_node.home.fed', 'Federation') }}</dt>
                <dd><StatusBadge :tone="node.federation ? 'success' : 'neutral'">{{ node.federation ? t('c_node.on', 'On') : t('c_node.off', 'Off') }}</StatusBadge></dd>
            </dl>
        </section>

        <!-- Lane satellite-node (travel-box-shape): the kind of this node, read only. It is chosen at the first setup (operator correction 2026-12-14). -->
        <section class="app-setting-card" aria-labelledby="node-kind">
            <h2 id="node-kind">{{ t('c_personal.sat_kind_title') }}</h2>
            <p><StatusBadge :tone="node_kind === 'satellite' ? 'info' : 'success'">{{ node_kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</StatusBadge></p>
            <p>{{ node_kind === 'satellite' ? t('c_personal.sat_kind_satellite_note') : t('c_personal.sat_kind_full_note') }}</p>
            <p class="muted">{{ t('c_personal.sat_kind_fixed') }}</p>
            <p><Link href="/node/kind">{{ t('c_personal.sat_open_kind') }}</Link></p>
        </section>

        <section class="app-setting-card" aria-labelledby="node-kits">
            <h2 id="node-kits">{{ t('c_node.home.kits', 'Kits on this box') }}</h2>
            <p>{{ t('c_node.home.kits_body', 'One box can run any mix. The individual kit is always on.') }}</p>
            <p>{{ t('c_personal.kit_effect') }}</p>
            <p v-if="!can_switch" class="muted">{{ t('c_personal.kit_only_operator') }}</p>
            <p v-if="kitError" role="alert">{{ kitError }}</p>
            <p v-if="kitNotice" role="status">{{ kitNotice }}</p>
            <ul>
                <li v-for="k in kits" :key="k.id">
                    <CheckboxField :model-value="k.on" :disabled="k.locked || !can_switch || kitBusy" @change="setKit(k, $event)"><strong>{{ k.label }}</strong></CheckboxField>
                    <span class="muted"> {{ k.note }}</span>
                    <!-- Lane light-install (W-0722): on a light install the community part is dormant; this opens how to wake it. -->
                    <Link v-if="k.dormant && k.wake_href" :href="k.wake_href"> {{ t('c_personal.lin_wake_link') }}</Link>
                    <!-- A kit that needs its own container: the state the node can see, and the step for the operator. -->
                    <div v-if="k.on && k.services && k.services.length">
                        <p class="muted">{{ t('c_personal.kit_services_title') }}</p>
                        <ul>
                            <li v-for="s in k.services" :key="s.id">
                                <strong>{{ t('c_personal.kit_service_' + s.id) }}</strong>.
                                {{ s.ready ? t('c_personal.kit_service_ready') : t('c_personal.kit_service_missing') }}
                                <code>{{ s.step }}</code>
                            </li>
                        </ul>
                    </div>
                </li>
            </ul>
        </section>

        <!-- W-0494: shown while the Community kit is on. Everyone reads the mode. Only the operator changes it. -->
        <section v-if="community.on" class="app-setting-card" aria-labelledby="node-community-mode">
            <h2 id="node-community-mode">{{ t('c_personal.cmo_title') }}</h2>
            <p>{{ t('c_personal.cmo_body') }}</p>
            <p v-if="!can_switch" class="muted">{{ t('c_personal.cmo_only_operator') }}</p>
            <p v-if="modeError" role="alert">{{ modeError }}</p>
            <p v-if="modeNotice" role="status">{{ modeNotice }}</p>
            <fieldset :key="modeDraw" :disabled="!can_switch || modeBusy">
                <legend>{{ t('c_personal.cmo_legend') }}</legend>
                <label class="radio">
                    <input type="radio" name="community-mode" value="simulation" :checked="community.mode === 'simulation'" @change="setMode('simulation')">
                    <strong>{{ t('c_personal.cmo_simulation') }}</strong>
                    <span class="muted"> {{ t('c_personal.cmo_simulation_note') }}</span>
                </label>
                <label class="radio">
                    <input type="radio" name="community-mode" value="real" :checked="community.mode === 'real'" @change="setMode('real')">
                    <strong>{{ t('c_personal.cmo_real') }}</strong>
                    <span class="muted"> {{ t('c_personal.cmo_real_note') }}</span>
                </label>
            </fieldset>
            <p class="muted">{{ t('c_personal.cmo_keeps_data') }}</p>
        </section>

        <!-- W-0828: shown while the Community kit is on. Everyone reads the state. Only the operator changes it. -->
        <section v-if="community.on" id="node-community-demo" class="app-setting-card" aria-labelledby="node-community-demo-title">
            <h2 id="node-community-demo-title">{{ t('c_personal.demo_display_title') }}</h2>
            <p>{{ t('c_personal.demo_display_body') }}</p>
            <p v-if="!can_switch" class="muted">{{ t('c_personal.demo_display_only_operator') }}</p>
            <p v-if="demo_display.government" class="muted">{{ t('c_personal.demo_display_refused') }}</p>
            <p v-if="demoError" role="alert">{{ demoError }}</p>
            <p v-if="demoNotice" role="status">{{ demoNotice }}</p>
            <CheckboxField :key="demoDraw" :model-value="demo_display.on" :disabled="!can_switch || demoBusy || (demo_display.government && !demo_display.on)" @change="setDemo($event)">
                <strong>{{ t('c_personal.demo_display_toggle') }}</strong>
            </CheckboxField>
            <p class="muted">{{ demo_display.active ? t('c_personal.demo_display_state_active') : t('c_personal.demo_display_state_off') }}</p>
            <p class="muted">{{ t('c_personal.demo_display_keeps_nothing') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="node-reach">
            <h2 id="node-reach">{{ t('c_node.home.reach', 'How people reach this box') }}</h2>
            <fieldset>
                <legend>{{ t('c_node.home.reach_legend', 'Choose one. You can change it later.') }}</legend>
                <RadioGroup v-model="reach.value" name="reach" :label="t('c_node.home.reach', 'How people reach this box')" :options="reachOptions" />
            </fieldset>
        </section>

        <section class="app-setting-card" aria-labelledby="node-counts">
            <h2 id="node-counts">{{ t('c_node.home.yours', 'What you keep here') }}</h2>
            <ul>
                <li>{{ t('c_node.home.events', 'Calendar events') }}: {{ counts.personal_events ?? '-' }}</li>
                <li>{{ t('c_node.home.tasks', 'Tasks') }}: {{ counts.personal_tasks ?? '-' }}</li>
                <li>{{ t('c_node.home.contacts', 'Contacts') }}: {{ counts.crm_contacts ?? '-' }}</li>
                <li>{{ t('c_node.home.mail', 'Mail messages') }}: {{ counts.mail_messages ?? '-' }}</li>
                <li>{{ t('c_node.home.keys', 'Active API keys') }}: {{ counts.api_keys ?? '-' }}; {{ t('c_node.home.secrets', 'vault secrets') }}: {{ counts.user_secrets ?? '-' }}</li>
            </ul>
        </section>

        <section aria-labelledby="node-go">
            <h2 id="node-go">{{ t('c_node.home.go', 'Manage') }}</h2>
            <div class="grid">
                <article v-for="c in cards" :key="c.href" class="app-setting-card">
                    <h3><Link :href="c.href">{{ c.title }}</Link></h3>
                    <p>{{ c.body }}</p>
                </article>
            </div>
        </section>
    </NodeFrame>
</template>
