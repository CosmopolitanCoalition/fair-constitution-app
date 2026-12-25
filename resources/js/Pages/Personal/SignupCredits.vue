<script setup>
/**
 * W-1120: Settings, Sign-up credits. Some outside services pay the owner of a code when a new user signs
 * up. The person chooses here who gets that credit, or nobody. The owner of the box also writes the
 * codes of the box, sets its default and decides which organizations everybody may see.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import SignupCodes from '@/Components/Settings/SignupCodes.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ credits: { type: Object, required: true } });
const { t } = useI18n();
const view = ref(props.credits);
const mine = ref(props.credits.choice ?? '');
const box = ref(props.credits.owner?.default ?? '');
const busy = ref(false), error = ref(''), notice = ref('');
/** The software names its own receiver, so "no choice of the box" is the same as that one. */
const boxChoices = computed(() => (view.value.owner?.defaults || []).map((r) => (r.key === 'default' ? { ...r, key: '' } : r)));

async function send(path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/settings/sign-up-credits/' + path, { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        view.value = j;
        notice.value = done;
    } catch (e) { error.value = e.message; } finally {
        // The buttons show what is kept, also after a refusal.
        mine.value = view.value.choice ?? ''; box.value = view.value.owner?.default ?? '';
        busy.value = false;
    }
}
const saveMine = () => send('choice', { receiver: mine.value || null }, t('c_personal.suc_saved'));
const saveBox = () => send('default', { receiver: box.value || null }, t('c_personal.suc_saved'));
const saveCode = (line) => send('code', line, line.code ? t('c_personal.suc_saved') : t('c_personal.suc_removed'));
const show = (o, on) => send('organizations/' + o.id, { everybody: on }, t('c_personal.suc_saved'));
</script>

<template>
    <SettingsShell current="signup-credits" :title="t('c_personal.suc_title')">
        <template #intro>{{ t('c_personal.suc_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="!view.ready" role="status">{{ t('c_personal.suc_not_ready') }}</p>

        <FrameCard :title="t('c_personal.suc_mine')">
            <form class="suc-form" @submit.prevent="saveMine">
                <p>{{ t('c_personal.suc_mine_body') }}</p>
                <p v-if="view.receivers.length < 2">{{ t('c_personal.suc_no_code_yet') }}</p>
                <fieldset class="suc-choices">
                    <legend>{{ t('c_personal.suc_mine_q') }}</legend>
                    <label class="suc-choice"><input v-model="mine" type="radio" name="suc-mine" value=""><span>{{ t('c_personal.suc_box_default', { receiver: view.default_label }) }}</span></label>
                    <label v-for="r in view.receivers" :key="r.key" class="suc-choice"><input v-model="mine" type="radio" name="suc-mine" :value="r.key"><span class="suc-name">{{ r.label }}</span></label>
                </fieldset>
                <div><Btn type="submit" variant="primary" :disabled="busy || !view.ready">{{ t('c_personal.suc_save') }}</Btn></div>
                <p>{{ t('c_personal.suc_no_record') }}</p>
            </form>
        </FrameCard>

        <FrameCard :title="t('c_personal.suc_services')">
            <p v-if="!view.programmes.length">{{ t('c_personal.suc_no_programme') }}</p>
            <ul v-else class="frame-list">
                <li v-for="p in view.programmes" :key="p.service" class="frame-row"><span class="frame-row-main">
                    <span class="frame-row-t">{{ p.name }}</span>
                    <span v-if="p.receiver" class="frame-row-s">{{ t('c_personal.suc_pays', { gift: p.receiver }) }}</span>
                    <span v-if="p.new_user" class="frame-row-s">{{ t('c_personal.suc_you_get', { gift: p.new_user }) }}</span>
                    <a class="suc-link" :href="p.terms" target="_blank" rel="noopener noreferrer">{{ t('c_personal.suc_terms', { name: p.name }) }}<span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
                </span></li>
            </ul>
            <p>{{ t('c_personal.suc_others') }}</p>
        </FrameCard>

        <template v-if="view.owner">
            <FrameCard :title="t('c_personal.suc_box')">
                <form class="suc-form" @submit.prevent="saveBox">
                    <p>{{ t('c_personal.suc_box_body') }}</p>
                    <fieldset class="suc-choices">
                        <legend>{{ t('c_personal.suc_box_q') }}</legend>
                        <label v-for="r in boxChoices" :key="r.key" class="suc-choice"><input v-model="box" type="radio" name="suc-box" :value="r.key"><span class="suc-name">{{ r.label }}</span></label>
                    </fieldset>
                    <div><Btn type="submit" variant="primary" :disabled="busy || !view.ready">{{ t('c_personal.suc_save') }}</Btn></div>
                </form>
            </FrameCard>
            <FrameCard :title="t('c_personal.suc_box_codes')">
                <SignupCodes :codes="view.owner.codes || []" :busy="busy || !view.ready" @save="saveCode" />
            </FrameCard>
            <FrameCard :title="t('c_personal.suc_orgs')">
                <p>{{ t('c_personal.suc_orgs_body') }}</p>
                <p v-if="!view.owner.organizations?.length">{{ t('c_personal.suc_orgs_none') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="o in view.owner.organizations" :key="o.id" class="frame-row suc-org">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ o.name }}</span>
                            <span class="frame-row-s">{{ o.services.join(', ') }}</span>
                            <span class="frame-row-s">{{ o.everybody ? t('c_personal.suc_org_everybody') : t('c_personal.suc_org_members') }}</span>
                        </span>
                        <Btn variant="secondary" :disabled="busy" @click="show(o, !o.everybody)">{{ t(o.everybody ? 'c_personal.suc_org_hide' : 'c_personal.suc_org_show', { name: o.name }) }}</Btn>
                    </li>
                </ul>
            </FrameCard>
        </template>
    </SettingsShell>
</template>

<style scoped>
.suc-form { display: grid; gap: var(--space-3); min-inline-size: 0; }
.suc-form p { margin: 0; }
.suc-choices { border: 0; margin: 0; padding: 0; min-inline-size: 0; display: grid; gap: var(--space-2); }
.suc-choices legend { padding: 0; margin-block-end: var(--space-2); font-weight: 700; }
.suc-choice { display: flex; gap: var(--space-3); align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-lg); cursor: pointer; overflow-wrap: anywhere; }
.suc-choice:has(input:checked) { border-color: var(--gov-gold); box-shadow: inset 0 0 0 1px var(--gov-gold); }
.suc-choice > span { display: block; min-inline-size: 0; }
.suc-name::first-letter { text-transform: uppercase; }
.suc-org { flex-wrap: wrap; gap: var(--space-2); }
.suc-org .btn { max-inline-size: 100%; white-space: normal; }
.suc-link { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); }
</style>
