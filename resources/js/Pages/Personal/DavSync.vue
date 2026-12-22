<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * Lane dav-sync (W-0680): calendar and contact sync with phone and desktop apps.
 *
 * The page shows the server address and the user name, the steps for an iPhone, an Android phone
 * and a desktop app, and the two DNS records a domain owner may add. The person makes an app
 * password for each app. A new password is shown once. The list shows when each was last used,
 * and each one can be revoked.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useAnswerInView } from '@/composables/useAnswerInView.js';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ view: Object });
const { t } = useI18n();
const fmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const answers = useAnswerInView([error, notice]); // W-0548: seen on a phone, also when the button is far below
const appName = ref('');
const fresh = ref(null); // { name, password } shown once
const copied = ref('');

const when = iso => { if (!iso) return t('c_personal.dav_never'); const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : fmt.dateTime(d); };

async function call(url, method, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.view) state.value = j.view;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function make() {
    const name = appName.value.trim();
    if (!name) return;
    const j = await call('/settings/calendar-sync/passwords', 'POST', { name });
    if (j && j.password) { fresh.value = { name, password: j.password }; appName.value = ''; }
}

async function revoke(p) {
    if (!window.confirm(t('c_personal.dav_revoke_confirm', { name: p.name }))) return;
    const j = await call(`/settings/calendar-sync/passwords/${p.id}`, 'DELETE');
    if (j) notice.value = t('c_personal.dav_revoked');
}

// Lane R1b: the steps for each kind of app, one group each.
const STEP_GROUPS = [
    { key: 'iphone', icon: 'phone', steps: ['dav_iphone_1', 'dav_iphone_2', 'dav_iphone_3', 'dav_iphone_4'] },
    { key: 'android', icon: 'phone', steps: ['dav_android_1', 'dav_android_2', 'dav_android_3', 'dav_android_4'] },
    { key: 'desktop', icon: 'monitor', steps: ['dav_desktop_1', 'dav_desktop_2', 'dav_desktop_3'] },
];

async function copy(text, what) {
    try { await navigator.clipboard.writeText(text); copied.value = what; } catch { copied.value = ''; }
}
</script>

<template>
    <MePage settings :title="t('c_personal.dav_title')">
        <template #intro>{{ t('c_personal.dav_intro') }}</template>
        <template #actions>
            <a href="#dav-app-name" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.dav_make') }}</a>
        </template>

        <div ref="answers" class="page-answers">
            <p v-if="error" role="alert" class="field-error">{{ error }}</p>
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        </div>

        <section class="frame-card" aria-labelledby="dav-where">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="dav-where">{{ t('c_personal.dav_where_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.dav_where_intro') }}</p>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-s">{{ t('c_personal.dav_server') }}</span><span class="frame-row-t dav-value">{{ state.server }}</span></span>
                    <span class="frame-row-end"><Btn variant="ghost" size="sm" type="button" @click="copy(state.server, 'server')"><Icon :name="copied === 'server' ? 'check' : 'copy'" size="sm" />{{ copied === 'server' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn></span>
                </li>
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-s">{{ t('c_personal.dav_full_address') }}</span><span class="frame-row-t dav-value">{{ state.address }}</span></span>
                    <span class="frame-row-end"><Btn variant="ghost" size="sm" type="button" @click="copy(state.address, 'address')"><Icon :name="copied === 'address' ? 'check' : 'copy'" size="sm" />{{ copied === 'address' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn></span>
                </li>
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-s">{{ t('c_personal.dav_user_name') }}</span><span class="frame-row-t dav-value">{{ state.user_name }}</span></span>
                    <span class="frame-row-end"><Btn variant="ghost" size="sm" type="button" @click="copy(state.user_name, 'user')"><Icon :name="copied === 'user' ? 'check' : 'copy'" size="sm" />{{ copied === 'user' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn></span>
                </li>
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-s">{{ t('c_personal.dav_password') }}</span><span class="frame-row-t">{{ t('c_personal.dav_password_is_app') }}</span></span>
                </li>
            </ul>
            <p v-if="!state.secure" class="settings-notice"><span class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_me.dav_not_secure_chip') }}</span> {{ t('c_personal.dav_not_secure') }}</p>
        </section>

        <section class="frame-card" aria-labelledby="dav-pw">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="key" size="sm" /></span><h2 id="dav-pw">{{ t('c_personal.dav_passwords_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.dav_passwords_intro') }}</p>
            <div v-if="fresh" class="settings-notice me-form" role="status">
                <p><strong>{{ t('c_personal.dav_fresh', { name: fresh.name }) }}</strong></p>
                <Field id="dav-fresh" :label="t('c_personal.dav_password')" :hint="t('c_me.dav_fresh_once')">
                    <template #control="{ id, describedBy }"><input :id="id" :value="fresh.password" type="text" readonly autocomplete="off" spellcheck="false" class="field-input" :aria-describedby="describedBy" @focus="$event.target.select()"></template>
                </Field>
                <div class="frame-card-foot">
                    <Btn variant="primary" type="button" @click="copy(fresh.password, 'fresh')"><Icon :name="copied === 'fresh' ? 'check' : 'copy'" size="sm" />{{ copied === 'fresh' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn>
                    <Btn variant="ghost" type="button" @click="fresh = null">{{ t('c_personal.dav_done') }}</Btn>
                </div>
            </div>
            <EmptyState v-if="!state.passwords.length" icon="key" :title="t('c_personal.dav_none')" :body="t('c_me.dav_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="p in state.passwords" :key="p.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span class="frame-row-s">{{ t('c_personal.dav_made', { when: when(p.created_at) }) }} · {{ t('c_personal.dav_last_used', { when: when(p.last_used_at) }) }}</span>
                    </span>
                    <span class="frame-row-end"><Btn variant="ghost" size="sm" type="button" :disabled="busy" @click="revoke(p)">{{ t('c_personal.dav_revoke') }}</Btn></span>
                </li>
            </ul>
            <form class="me-form" @submit.prevent="make">
                <Field id="dav-app-name" :label="t('c_personal.dav_app_name')" :hint="t('c_personal.dav_app_name_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="appName" type="text" maxlength="60" required autocomplete="off" class="field-input" :aria-describedby="describedBy"></template>
                </Field>
                <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.dav_make') }}</Btn></div>
            </form>
        </section>

        <section class="frame-card" aria-labelledby="dav-steps">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="dav-steps">{{ t('c_personal.dav_steps_title') }}</h2></div>
            <details v-for="g in STEP_GROUPS" :key="g.key" class="dav-steps">
                <summary><Icon :name="g.icon" size="sm" /> {{ t(`c_personal.dav_${g.key}`) }}</summary>
                <ol>
                    <li v-for="k in g.steps" :key="k">{{ t(`c_personal.${k}`, { server: state.server, address: state.address }) }}</li>
                </ol>
            </details>
        </section>

        <section class="frame-card" aria-labelledby="dav-dns">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="dav-dns">{{ t('c_personal.dav_dns_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.dav_dns_intro') }}</p>
            <SortedRows :rows="state.records" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="me-table">
                <thead><tr><SortTh :sort="tableSort" col="name" scope="col">{{ t('c_me.dav_rec_name') }}</SortTh><SortTh :sort="tableSort" col="type" scope="col">{{ t('c_me.dav_rec_type') }}</SortTh><SortTh :sort="tableSort" col="value" scope="col">{{ t('c_me.dav_rec_value') }}</SortTh></tr></thead>
                <tbody>
                    <tr v-for="(rec, i) in sortedRows" :key="i">
                        <td :data-label="t('c_me.dav_rec_name')"><code>{{ rec.name }}</code></td>
                        <td :data-label="t('c_me.dav_rec_type')"><code>{{ rec.type }}</code></td>
                        <td :data-label="t('c_me.dav_rec_value')"><code>{{ rec.value }}</code></td>
                    </tr>
                </tbody>
            </table></SortedRows>
            <p>
                <span v-if="state.zone.calendar && state.zone.contacts" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.dav_zone_chip_on') }}</span>
                <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.dav_zone_chip_off') }}</span>
                {{ t(state.zone.calendar && state.zone.contacts ? 'c_personal.dav_zone_on' : 'c_personal.dav_zone_off') }}
            </p>
        </section>
    </MePage>
</template>

<style scoped>
/* An address wraps at any point, so a long one is read whole on a phone. */
.dav-value { overflow-wrap: anywhere; font-family: var(--font-mono, monospace); }
.dav-steps { border-block-start: 1px solid var(--gov-border); padding-block: var(--space-2); }
.dav-steps summary { display: flex; align-items: center; gap: var(--space-2); font-weight: 600; cursor: pointer; min-block-size: var(--frame-target); }
.dav-steps ol { margin: var(--space-2) 0 0; padding-inline-start: var(--space-5); display: grid; gap: var(--space-1); }
</style>
