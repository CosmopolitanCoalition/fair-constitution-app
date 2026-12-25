<script setup>
/**
 * Signatures by phone on the page of one agreement, contract or document (row W-1115).
 *
 * It asks for the state of this one document. A person who is not a party gets nothing, and with no signing
 * program connected nothing shows, so the page stays as it was. `fold` puts it behind one line that asks only
 * when the person opens it: a list of documents then asks for the one that is opened.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SignatureCard from '@/Components/Signing/SignatureCard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    type: { type: String, required: true },
    id: { type: String, required: true },
    name: { type: String, default: '' },
    fold: { type: Boolean, default: false },
});
const { t } = useI18n({ useScope: 'global' });
const GUESTS = 5, PEOPLE = 10;
const JSON_HEADS = { Accept: 'application/json', 'Content-Type': 'application/json' };
const state = ref(null), loading = ref(false), refused = ref('');
const busy = ref(false), said = ref(''), error = ref('');
const guests = ref([]), members = ref([]), words = ref(''), found = ref(null);
const picks = computed(() => props.type === 'org_document');
const live = computed(() => (state.value?.requests ?? []).some((r) => r.status === 'open' || r.status === 'preparing'));
const shows = computed(() => !!state.value && (state.value.connected || state.value.requests.length > 0));
const ready = computed(() => !picks.value || members.value.length > 0 || guests.value.some((g) => g.name.trim()));

async function ask(url, init = {}) {
    const r = await csrfFetch(url, { headers: JSON_HEADS, ...init });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function load() {
    if (loading.value) return;
    loading.value = true; refused.value = '';
    try { state.value = await ask('/signatures/for/' + props.type + '/' + props.id); } catch (e) { refused.value = e.message; } finally { loading.value = false; }
}
function opened(e) { if (e.target?.open && !state.value) load(); }
async function search() {
    error.value = '';
    try { found.value = (await ask('/signatures/members/' + props.id + '?q=' + encodeURIComponent(words.value.trim()))).people; } catch (e) { error.value = e.message; }
}
const chosen = (id) => members.value.some((m) => m.id === id);
function pick(p) { if (!chosen(p.id) && members.value.length < PEOPLE) members.value.push(p); }
async function send() {
    if (busy.value || !ready.value) return;
    busy.value = true; error.value = ''; said.value = '';
    try {
        const j = await ask('/signatures', { method: 'POST', body: JSON.stringify({ type: props.type, id: props.id, members: members.value.map((m) => m.id),
            guests: guests.value.filter((g) => g.name.trim() || g.email.trim()).map((g) => ({ name: g.name.trim(), email: g.email.trim() || null })) }) });
        guests.value = []; members.value = []; found.value = null;
        said.value = j.said;
        await load();
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
function changed(request) {
    said.value = ''; // the card says what happened now
    const closed = request.status !== 'open';
    state.value.requests = state.value.requests.map((r) => (r.id === request.id ? request : r));
    // A closed request frees the document: ask again if it can go out now.
    if (closed) load();
}
onMounted(() => { if (!props.fold) load(); });
</script>

<template>
    <component :is="fold ? 'details' : 'section'" v-if="fold || shows" class="sgn-section" :class="{ 'frame-card': !fold }" :aria-label="t('c_personal.sgn_section')" @toggle="opened">
        <summary v-if="fold">{{ t('c_personal.sgn_section') }}<span v-if="name" class="sr-only"> {{ name }}</span></summary>
        <h2 v-else>{{ t('c_personal.sgn_section') }}</h2>

        <p v-if="fold && loading && !state" role="status">{{ t('c_personal.sgn_loading') }}</p>
        <p v-if="fold && refused" role="alert">{{ refused }}</p>
        <p v-if="fold && state && !shows">{{ t('c_personal.sgn_not_connected') }}</p>

        <template v-if="shows">
            <div aria-live="polite"><p v-if="said" class="settings-notice">{{ said }}</p></div>
            <SignatureCard v-for="r in state.requests" :key="r.id" :request="r" :named="false" @changed="changed" />

            <form v-if="state.can_send" class="sgn-form" novalidate @submit.prevent="send">
                <p>{{ picks ? t('c_personal.sgn_send_note_members') : t('c_personal.sgn_send_note') }}</p>
                <template v-if="picks">
                    <div class="sgn-search">
                        <Field :label="t('c_personal.sgn_find_member')">
                            <template #control="{ id: field }"><input :id="field" v-model="words" class="field-input" type="search" maxlength="120" autocomplete="off" @keydown.enter.prevent="search" /></template>
                        </Field>
                        <Btn variant="secondary" @click="search"><Icon name="search" size="sm" />{{ t('c_personal.sgn_find') }}</Btn>
                    </div>
                    <div aria-live="polite">
                        <p v-if="found && !found.length">{{ t('c_personal.sgn_find_none') }}</p>
                        <ul v-else-if="found" class="frame-list" :aria-label="t('c_personal.sgn_found')">
                            <li v-for="p in found" :key="p.id" class="frame-row">
                                <span class="frame-row-main">{{ p.name }}</span>
                                <Btn variant="ghost" size="sm" :disabled="chosen(p.id)" :aria-label="t('c_personal.sgn_add_name', { name: p.name })" @click="pick(p)">{{ chosen(p.id) ? t('c_personal.sgn_added') : t('c_personal.sgn_add') }}</Btn>
                            </li>
                        </ul>
                    </div>
                    <ul v-if="members.length" class="frame-list" :aria-label="t('c_personal.sgn_signers')">
                        <li v-for="m in members" :key="m.id" class="frame-row">
                            <span class="frame-row-main">{{ m.name }}</span>
                            <Btn variant="ghost" size="sm" :aria-label="t('c_personal.sgn_remove_name', { name: m.name })" @click="members = members.filter((x) => x.id !== m.id)">{{ t('c_personal.sgn_remove') }}</Btn>
                        </li>
                    </ul>
                </template>
                <fieldset v-for="(g, i) in guests" :key="i" class="sgn-guest">
                    <legend>{{ t('c_personal.sgn_guest_n', { n: i + 1 }) }}</legend>
                    <Field :label="t('c_personal.sgn_guest_name')">
                        <template #control="{ id: field }"><input :id="field" v-model="g.name" class="field-input" type="text" maxlength="120" autocomplete="off" /></template>
                    </Field>
                    <Field :label="t('c_personal.sgn_guest_mail')" :hint="t('c_personal.sgn_guest_mail_hint')">
                        <template #control="{ id: field, describedBy }"><input :id="field" v-model="g.email" class="field-input" type="email" maxlength="254" autocomplete="off" :aria-describedby="describedBy" /></template>
                    </Field>
                    <Btn variant="ghost" size="sm" :aria-label="t('c_personal.sgn_remove_guest_n', { n: i + 1 })" @click="guests.splice(i, 1)">{{ t('c_personal.sgn_remove') }}</Btn>
                </fieldset>
                <div class="sgn-acts">
                    <Btn type="submit" variant="primary" :disabled="busy || !ready">{{ busy ? t('c_personal.sgn_sending') : t('c_personal.sgn_send') }}</Btn>
                    <Btn v-if="guests.length < GUESTS" variant="ghost" @click="guests.push({ name: '', email: '' })">{{ t('c_personal.sgn_add_guest') }}</Btn>
                </div>
            </form>
            <p v-else-if="state.why_not && !live" class="muted">{{ state.why_not }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        </template>
    </component>
</template>

<style scoped>
.sgn-section { min-inline-size: 0; }
.sgn-section > summary { cursor: pointer; display: flex; align-items: center; min-block-size: 2.75rem; font-weight: 600; }
.sgn-section h2 { margin: 0 0 var(--space-2); }
.sgn-form { display: grid; gap: var(--space-3); max-inline-size: 40rem; margin-block-start: var(--space-3); }
.sgn-form p { margin: 0; }
.sgn-search { display: flex; flex-wrap: wrap; align-items: flex-end; gap: var(--space-2); }
.sgn-search > :first-child { flex: 1 1 14rem; }
.sgn-guest { display: grid; gap: var(--space-2); justify-items: stretch; min-inline-size: 0; margin: 0; padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); }
.sgn-acts { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-3); }
.sgn-section > .sgn-card + .sgn-card { margin-block-start: var(--space-3); padding-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); }
</style>
