<script setup>
/**
 * The signing program (row W-1115): DocuSeal on this box. The owner turns it on, gives it a name of its own,
 * opens it, connects its key in the guided setup and tests it. Everyone else reads whether they can use it.
 * No key is ever on this page. Signing inside the app does not need any of this.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    can_manage: Boolean, can_open: Boolean, connected: Boolean, own: Boolean, running: Boolean,
    program: { type: Object, default: null }, address: { type: String, default: null }, suggestion: { type: String, default: null },
    checked: { type: Object, default: null }, api_address: { type: String, default: '' }, service_address: { type: String, default: '' },
    connection: { type: Object, default: null }, webhook: { type: Object, default: null },
});
const { t } = useI18n();
const lf = useLocaleFormat();
const s = ref({ ...props });
const name = ref(props.address || props.suggestion || '');
const secret = ref('');
const busy = ref(''), error = ref(''), said = ref('');
const SETUP = '/connections/services/docuseal/setup';

async function act(what, body = {}, words = '') {
    busy.value = what; error.value = ''; said.value = '';
    try {
        const r = await csrfFetch('/node/signing/' + what, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.webhook_secret) { secret.value = j.webhook_secret; delete j.webhook_secret; }
        s.value = j;
        if (j.tested && !j.tested.ok) throw new Error(j.tested.words);
        said.value = j.said || j.tested?.words || words;
    } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
async function refresh() {
    busy.value = 'data'; error.value = '';
    try {
        const r = await csrfFetch('/node/signing/data', { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error(t('c_personal.failed'));
        s.value = await r.json();
    } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
/* A state is a mark, a tone and words, never a colour alone. */
const programChip = computed(() => {
    if (s.value.program?.waiting === 'start') return ['refresh-cw', 'warn', 'c_personal.sgp_starting'];
    if (s.value.program?.waiting === 'stop') return ['refresh-cw', 'warn', 'c_personal.sgp_stopping'];
    return s.value.running ? (s.value.program?.state === 'unhealthy' ? ['alert-triangle', 'warn', 'c_personal.sgp_unwell'] : ['check', 'ok', 'c_personal.sgp_runs']) : ['circle', '', 'c_personal.sgp_is_off'];
});
const connectionChip = computed(() => {
    const c = s.value.connection;
    if (!c) return ['circle', '', 'c_personal.sgp_not_connected'];
    if (c.status === 'failed') return ['alert-triangle', 'warn', 'c_personal.sgp_test_failed'];
    return c.serves ? ['check', 'ok', 'c_personal.sgp_serves'] : ['alert-triangle', 'warn', 'c_personal.sgp_press_test'];
});
const mineChip = computed(() => (s.value.connected ? ['check', 'ok', s.value.own ? 'c_personal.sgp_ready_own' : 'c_personal.sgp_ready_box'] : ['circle', '', 'c_personal.sgp_not_ready']));
</script>

<template>
    <NodeFrame page="node-signing" :title="t('c_personal.sgp_title')">
        <template #intro>{{ t('c_personal.sgp_intro') }}</template>
        <div aria-live="polite"><p v-if="said" class="settings-notice">{{ said }}</p></div>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="sgp-first">
            <h2 id="sgp-first">{{ t('c_personal.sgp_first_title') }}</h2>
            <p>{{ t('c_personal.sgp_first_note') }}</p>
            <FlowStart surface="node.signing" flow="signing-program" :may="!!s.can_manage" :label="t('c_personal.sgp_start')" />
            <template v-if="!s.can_manage">
                <p><span class="frame-chip" :class="mineChip[1] && 'frame-chip--' + mineChip[1]"><Icon :name="mineChip[0]" size="sm" />{{ t(mineChip[2]) }}</span></p>
                <p class="muted">{{ t('c_personal.sgp_owner_only') }}</p>
                <p><a :href="SETUP">{{ t('c_personal.sgp_own_key') }}</a></p>
            </template>
        </section>

        <template v-if="s.can_manage">
            <section class="app-setting-card" aria-labelledby="sgp-on">
                <h2 id="sgp-on">{{ t('c_personal.sgp_on_title') }}</h2>
                <p><span class="frame-chip" :class="programChip[1] && 'frame-chip--' + programChip[1]"><Icon :name="programChip[0]" size="sm" />{{ t(programChip[2]) }}</span></p>
                <p class="muted">{{ t('c_personal.sgp_on_note') }}</p>
                <div class="sgp-row">
                    <Btn v-if="!s.running" variant="primary" :disabled="!!busy" @click="act('program', { action: 'start' }, t('c_personal.sgp_asked_start'))">{{ t('c_personal.sgp_turn_on') }}</Btn>
                    <Btn v-else variant="secondary" :disabled="!!busy" @click="act('program', { action: 'stop' }, t('c_personal.sgp_asked_stop'))">{{ t('c_personal.sgp_turn_off') }}</Btn>
                    <Btn variant="secondary" :disabled="!!busy" @click="refresh"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.sgp_look_again') }}</Btn>
                </div>
                <details v-if="s.program?.lines?.length">
                    <summary>{{ t('c_personal.sgp_report') }}</summary>
                    <ul><li v-for="(l, i) in s.program.lines" :key="i">{{ l }}</li></ul>
                    <p><a href="/node/bundles">{{ t('c_personal.sgp_bundles') }}</a></p>
                </details>
            </section>

            <section class="app-setting-card" aria-labelledby="sgp-name">
                <h2 id="sgp-name">{{ t('c_personal.sgp_name_title') }}</h2>
                <p>{{ t('c_personal.sgp_name_note') }}</p>
                <form class="sgp-form" @submit.prevent="act('address', { address: name }, t('c_personal.sgp_name_saved'))">
                    <Field :label="t('c_personal.sgp_name_label')" :hint="t('c_personal.sgp_name_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="name" class="field-input" :aria-describedby="describedBy" type="text" inputmode="url" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="253" /></template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="!!busy">{{ t('c_personal.sgp_name_save') }}</Btn>
                </form>
                <template v-if="s.address">
                    <div class="sgp-row">
                        <Btn variant="secondary" :disabled="!!busy" @click="act('tunnel')">{{ t('c_personal.sgp_tunnel') }}</Btn>
                        <Btn variant="secondary" :disabled="!!busy" @click="act('check')"><Icon name="refresh-cw" size="sm" />{{ busy === 'check' ? t('c_personal.sgp_checking') : t('c_personal.sgp_check') }}</Btn>
                    </div>
                    <p v-if="s.checked" role="status">{{ s.checked.words }} <span class="muted">{{ lf.dateTime(s.checked.at) }}</span></p>
                    <details>
                        <summary>{{ t('c_personal.sgp_by_hand') }}</summary>
                        <p class="muted">{{ t('c_personal.sgp_by_hand_note') }}</p>
                        <div class="sgp-fields">
                            <CopyValue :label="t('c_personal.sgp_f_name')" :value="s.address" />
                            <CopyValue :label="t('c_personal.sgp_f_service')" :value="s.service_address" />
                        </div>
                    </details>
                </template>
            </section>

            <section class="app-setting-card" aria-labelledby="sgp-open">
                <h2 id="sgp-open">{{ t('c_personal.sgp_open_title') }}</h2>
                <p>{{ t('c_personal.sgp_open_note') }}</p>
                <p v-if="s.can_open && s.running"><a class="btn btn--primary" href="/node/signing/open" target="_blank" rel="noopener"><Icon name="external-link" size="sm" />{{ t('c_personal.sgp_open') }}<span class="sr-only"> {{ t('c_personal.sgp_new_tab') }}</span></a></p>
                <p v-else class="muted">{{ s.running ? t('c_personal.sgp_open_needs_name') : t('c_personal.sgp_open_needs_on') }}</p>
                <CopyValue v-if="s.address" :label="t('c_personal.sgp_app_url')" :value="'https://' + s.address" />
            </section>

            <section class="app-setting-card" aria-labelledby="sgp-connect">
                <h2 id="sgp-connect">{{ t('c_personal.sgp_connect_title') }}</h2>
                <p><span class="frame-chip" :class="connectionChip[1] && 'frame-chip--' + connectionChip[1]"><Icon :name="connectionChip[0]" size="sm" />{{ t(connectionChip[2]) }}</span></p>
                <p class="muted">{{ t('c_personal.sgp_connect_note') }}</p>
                <CopyValue :label="t('c_personal.sgp_f_api')" :value="s.api_address" />
                <ul v-if="s.connection" class="sgp-facts">
                    <li>{{ s.connection.here ? t('c_personal.sgp_fact_here') : t('c_personal.sgp_fact_other') }}</li>
                    <li>{{ s.connection.paid ? t('c_personal.sgp_fact_paid') : t('c_personal.sgp_fact_free') }}</li>
                    <li v-if="!s.connection.paid">{{ s.connection.sheet ? t('c_personal.sgp_fact_sheet') : t('c_personal.sgp_fact_no_sheet') }}</li>
                    <li v-if="s.connection.checked_at">{{ t('c_personal.sgp_fact_tested', { when: lf.dateTime(s.connection.checked_at) }) }}</li>
                </ul>
                <div class="sgp-row">
                    <a class="btn" :class="s.connection ? 'btn--secondary' : 'btn--primary'" :href="SETUP">{{ s.connection?.mine ? t('c_personal.sgp_change_key') : t('c_personal.sgp_paste_key') }}</a>
                    <Btn v-if="s.connection" variant="primary" :disabled="!!busy" @click="act('test')"><Icon name="refresh-cw" size="sm" />{{ busy === 'test' ? t('c_personal.sgp_testing') : t('c_personal.sgp_test') }}</Btn>
                </div>
            </section>

            <section v-if="!s.connection?.paid" class="app-setting-card" aria-labelledby="sgp-sheet">
                <h2 id="sgp-sheet">{{ t('c_personal.sgp_sheet_title') }}</h2>
                <p>{{ t('c_personal.sgp_sheet_note') }}</p>
                <div class="sgp-row">
                    <a class="btn btn--secondary" href="/signatures/sheet.pdf" download><Icon name="download" size="sm" />{{ t('c_personal.sgp_sheet_get') }}</a>
                    <Btn v-if="s.connection?.sheet" variant="primary" :disabled="!!busy" @click="act('sheet')">{{ busy === 'sheet' ? t('c_personal.sgp_sheet_setting') : t('c_personal.sgp_sheet_set') }}</Btn>
                </div>
            </section>

            <section v-if="s.connection && s.webhook" class="app-setting-card" aria-labelledby="sgp-hook">
                <h2 id="sgp-hook">{{ t('c_personal.sgp_hook_title') }}</h2>
                <p>{{ t('c_personal.sgp_hook_note') }}</p>
                <div class="sgp-fields">
                    <CopyValue :label="t('c_personal.sgp_hook_url')" :value="s.webhook.url" />
                    <CopyValue :label="t('c_personal.sgp_hook_name')" :value="s.webhook.header" />
                    <CopyValue v-if="secret" :label="t('c_personal.sgp_hook_value')" :value="secret" />
                </div>
                <div aria-live="polite"><p v-if="secret" class="settings-notice">{{ t('c_personal.sgp_hook_once') }}</p></div>
                <p v-if="!secret && s.webhook.made_at" class="muted">{{ t('c_personal.sgp_hook_made', { when: lf.dateTime(s.webhook.made_at) }) }}</p>
                <div class="sgp-row"><Btn variant="secondary" :disabled="!!busy" @click="act('webhook')">{{ busy === 'webhook' ? t('c_personal.sgp_hook_making') : s.webhook.made_at ? t('c_personal.sgp_hook_again') : t('c_personal.sgp_hook_make') }}</Btn></div>
            </section>
        </template>
    </NodeFrame>
</template>

<style scoped>
.sgp-row { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-3); margin-block: var(--space-3); }
.sgp-form { display: grid; gap: var(--space-3); justify-items: start; max-inline-size: 40rem; }
.sgp-form > :first-child { inline-size: 100%; }
.sgp-fields { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(16rem, 100%), 1fr)); }
.sgp-facts { display: grid; gap: var(--space-1); margin-block: var(--space-3); padding-inline-start: var(--space-5); }
</style>
