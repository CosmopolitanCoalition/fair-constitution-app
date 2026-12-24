<script setup>
/**
 * Names at home (W-0673, W-0824). The DNS server of the home network can answer the name of a box with its
 * home address. Then every device at home goes straight to the box, also without the internet, and linked
 * boxes find each other by name. The page gives the exact entries for a pfSense firewall (Services, DNS
 * Resolver, Host Overrides), ready to copy, and tests them. The addresses are for the node operator;
 * everyone else reads how it works.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    can_manage: Boolean, name: { type: String, default: null }, home_address: { type: String, default: null },
    entries: { type: Array, default: () => [] }, lines: { type: String, default: null },
    unknown: { type: Array, default: () => [] }, last_check: { type: Object, default: null },
});
const { t } = useI18n();
const lf = useLocaleFormat();
const state = ref({ ...props });
const busy = ref(false), error = ref('');

async function check() {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch('/node/local-names/check', { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
/* The result of one name: a mark, a tone and words, never a colour alone. */
const RESULT = {
    home: ['check', 'ok', 'c_personal.lcn_dns_home'], other: ['alert-triangle', 'warn', 'c_personal.lcn_dns_other'],
    none: ['alert-triangle', 'warn', 'c_personal.lcn_dns_none'], silent: ['alert-triangle', 'warn', 'c_personal.lcn_dns_silent'],
};
const result = n => RESULT[n.dns === 'home' && n.box === false ? 'silent' : n.dns] || RESULT.none;
const STEPS = ['c_personal.lcn_step_open', 'c_personal.lcn_step_add', 'c_personal.lcn_step_fields', 'c_personal.lcn_step_save', 'c_personal.lcn_step_apply'];
</script>

<template>
    <NodeFrame page="node-local-names" :title="t('c_personal.lcn_title')">
        <template #intro>{{ t('c_personal.lcn_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="lcn-first">
            <h2 id="lcn-first">{{ t('c_personal.lcn_first_title') }}</h2>
            <p>{{ t('c_personal.lcn_first_note') }}</p>
            <FlowStart surface="node.local-names" flow="home-names" :may="!!state.can_manage" :label="t('c_personal.lcn_start')" />
            <p v-if="!state.can_manage" class="muted">{{ t('c_personal.lcn_operator_only') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="lcn-steps">
            <h2 id="lcn-steps">{{ t('c_personal.lcn_steps_title') }}</h2>
            <ol class="lcn-steps"><li v-for="k in STEPS" :key="k">{{ t(k) }}</li></ol>
            <p class="muted">{{ t('c_personal.lcn_other_router') }}</p>
        </section>

        <section v-if="state.can_manage" class="app-setting-card" aria-labelledby="lcn-entries">
            <h2 id="lcn-entries">{{ t('c_personal.lcn_entries_title') }}</h2>
            <p v-if="!state.name">{{ t('c_personal.lcn_no_name') }} <a href="/node/zone">{{ t('c_personal.znr_nav') }}</a></p>
            <p v-if="!state.home_address">{{ t('c_personal.lcn_no_home') }} <a href="/node/zone">{{ t('c_personal.znr_nav') }}</a></p>
            <ul class="lcn-list">
                <li v-for="e in state.entries" :key="e.name" :data-entry="e.about">
                    <h3 data-no-i18n>{{ e.name }}</h3>
                    <div class="lcn-fields">
                        <CopyValue :label="t('c_personal.lcn_f_host')" :value="e.host" />
                        <CopyValue :label="t('c_personal.lcn_f_parent')" :value="e.parent" />
                        <CopyValue :label="t('c_personal.lcn_f_ip')" :value="e.ip" />
                        <CopyValue :label="t('c_personal.lcn_f_note')" :value="e.note" />
                    </div>
                </li>
            </ul>
            <p v-for="u in state.unknown" :key="u.name">{{ t('c_personal.lcn_unknown', { box: u.label, name: u.name }) }}</p>
            <details v-if="state.lines">
                <summary>{{ t('c_personal.lcn_all_title') }}</summary>
                <p class="muted">{{ t('c_personal.lcn_all_note') }}</p>
                <CopyValue class="lcn-lines" :label="t('c_personal.lcn_f_custom')" :value="state.lines" />
            </details>
        </section>

        <section v-if="state.can_manage" class="app-setting-card" aria-labelledby="lcn-test">
            <h2 id="lcn-test">{{ t('c_personal.lcn_test_title') }}</h2>
            <p class="muted">{{ t('c_personal.lcn_test_note') }}</p>
            <Btn variant="primary" :disabled="busy || !state.entries.length" @click="check"><Icon name="refresh-cw" size="sm" />{{ busy ? t('c_personal.lcn_testing') : t('c_personal.lcn_test') }}</Btn>
            <div role="status">
                <template v-if="state.last_check">
                    <p>{{ state.last_check.ok ? t('c_personal.lcn_all_good') : t('c_personal.lcn_not_good') }} <span class="muted">{{ lf.dateTime(state.last_check.at) }}</span></p>
                    <ul class="lcn-list">
                        <li v-for="n in state.last_check.names" :key="n.name" class="lcn-result">
                            <span class="frame-chip" :class="'frame-chip--' + result(n)[1]"><Icon :name="result(n)[0]" size="sm" />{{ t(result(n)[2]) }}</span>
                            <span data-no-i18n>{{ n.name }}</span>
                        </li>
                    </ul>
                </template>
            </div>
        </section>
    </NodeFrame>
</template>

<style scoped>
.lcn-steps { display: grid; gap: var(--space-2); margin: 0; padding-inline-start: var(--space-5); }
.lcn-list { display: grid; gap: var(--space-4); margin: var(--space-3) 0; padding: 0; list-style: none; }
.lcn-list h3 { margin: 0 0 var(--space-2); overflow-wrap: anywhere; }
.lcn-fields { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(16rem, 100%), 1fr)); }
.lcn-result { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); overflow-wrap: anywhere; }
.lcn-lines :deep(code) { white-space: pre-wrap; }
</style>
