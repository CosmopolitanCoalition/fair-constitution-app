<script setup>
/**
 * FirstStart/WhoStep - the screens "Your name" and "First person", then the box name and how the
 * person signs in next time. Makes the first person and owner through POST /first-start/who.
 *
 * Props
 *   hasOwner  true, false, or null to ask the server (POST /first-start/who/state)
 * Emits
 *   done  { user_id, name, box_name, sign_in: 'passkey'|'pair'|'password', passkey_added: boolean,
 *           placeholder_email: boolean }
 *   done  { has_owner: true } when someone else looks after the box (the engine sends the person to sign in)
 *
 * Sign-in ways, in the order offered: a passkey (the device's lock), this device stays signed in
 * and other screens pair by code, and an email with a password as the last choice.
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ChoiceTiles from './ChoiceTiles.vue';
import { firstStartPost } from './firstStartApi.js';
import { addPasskey, deviceLockAvailable, passkeysSupported } from '@/lib/passkeys';

const props = defineProps({
    hasOwner: { type: Boolean, default: null },
    // flow.inside: the one Back of the page goes one question back here first.
    inside: { type: Function, default: null },
});
const emit = defineEmits(['done']);
const { t } = useI18n();

const known = ref(null); // the person of a linked box: { name, box }
const part = ref('name'); // known | name | first | owned | box | way | passkey
const owned = ref(props.hasOwner);
const name = ref('');
const first = ref(null);
const boxName = ref('');
// The lock of the device is offered, and preselected, only when the device has one. A new PC with no
// fingerprint reader asked its first person for a security key (virtual PC, 2026-12-26).
const lock = ref(false);
const way = ref('pair');
const email = ref('');
const password = ref('');
const passwordAgain = ref('');
const timezone = (() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch { return ''; } })();
const busy = ref(false);
const error = ref('');
const made = ref(null);
const heading = ref(null);

const ways = computed(() => [
    lock.value
        ? { value: 'passkey', title: t('c_firststart.who_way_passkey'), desc: t('c_firststart.who_way_passkey_desc'), icon: 'lock' }
        : null,
    { value: 'pair', title: t('c_firststart.who_way_pair'), desc: t('c_firststart.who_way_pair_desc'), icon: 'user' },
    { value: 'password', title: t('c_firststart.who_way_password'), desc: t('c_firststart.who_way_password_desc'), icon: 'file-text' },
].filter(Boolean));

const firstOptions = computed(() => [
    { value: 'yes', title: t('c_firststart.who_first_yes'), desc: t('c_firststart.who_first_yes_desc'), icon: 'user' },
    { value: 'no', title: t('c_firststart.who_first_no'), desc: t('c_firststart.who_first_no_desc'), icon: 'users' },
]);

onMounted(async () => {
    deviceLockAvailable().then((yes) => { if (yes && part.value !== 'way') { lock.value = true; way.value = 'passkey'; } });
    if (owned.value === null) {
        try {
            const state = await firstStartPost('who/state', {}, t);
            owned.value = Boolean(state.has_owner);
            if (state.box_name) boxName.value = state.box_name;
            known.value = state.known ?? null;
        } catch {
            owned.value = false;
        }
    }
    if (owned.value) part.value = 'owned';
    else if (known.value) part.value = 'known';
    focusHeading();
});

async function focusHeading() {
    await nextTick();
    heading.value?.focus();
}

function go(next) {
    error.value = '';
    part.value = next;
    focusHeading();
}

/** One question back. False on the first question and after the account exists: the page goes back then. */
function goBack() {
    const to = { name: known.value ? 'known' : null, knownBox: 'known', first: 'name', box: 'first', way: 'box', owned: first.value === 'no' && !owned.value ? 'first' : null }[part.value];
    if (busy.value) return true;
    if (!to) return false;
    go(to);
    return true;
}
props.inside?.(goBack);

function nextFromName() {
    if (!name.value.trim()) { error.value = t('c_firststart.who_name_need'); return; }
    go('first');
}

/** The person of the linked box goes on here. The server asks that box again and makes the account. */
async function goOnAs() {
    if (!boxName.value.trim()) { error.value = t('c_firststart.who_box_need'); return; }
    busy.value = true;
    error.value = '';
    try {
        made.value = await firstStartPost('who', { known: true, box_name: boxName.value.trim(), timezone }, t);
        emit('done', { ...made.value, passkey_added: false });
    } catch (e) {
        error.value = e.message === 'failed' ? t('c_firststart.error_generic') : e.message;
    } finally {
        busy.value = false;
    }
}

function nextFromFirst() {
    if (first.value === null) return;
    go(first.value === 'yes' ? 'box' : 'owned');
}

function nextFromBox() {
    if (!boxName.value.trim()) { error.value = t('c_firststart.who_box_need'); return; }
    go('way');
}

async function create() {
    busy.value = true;
    error.value = '';
    try {
        const body = { name: name.value.trim(), box_name: boxName.value.trim(), sign_in: way.value, timezone };
        if (way.value === 'password') Object.assign(body, { email: email.value.trim(), password: password.value, password_confirmation: passwordAgain.value });
        made.value = await firstStartPost('who', body, t);
        if (way.value === 'passkey') {
            go('passkey');
            await makePasskey();
        } else {
            emit('done', { ...made.value, passkey_added: false });
        }
    } catch (e) {
        if (e.status === 409) { owned.value = true; go('owned'); }
        error.value = e.message === 'failed' ? t('c_firststart.error_generic') : e.message;
    } finally {
        busy.value = false;
    }
}

/** The owner exists now. The passkey goes through the existing passkey path of the signed-in person. */
async function makePasskey() {
    busy.value = true;
    error.value = '';
    try {
        await addPasskey(boxName.value.trim() || name.value.trim());
        emit('done', { ...made.value, sign_in: 'passkey', passkey_added: true });
    } catch {
        error.value = t('c_firststart.who_passkey_failed');
    } finally {
        busy.value = false;
    }
}

function pairInstead() {
    emit('done', { ...made.value, sign_in: 'pair', passkey_added: false });
}
</script>

<template>
    <section class="max-w-2xl mx-auto w-full grid gap-6">
        <div v-if="error" role="alert" class="text-status-danger text-lg">{{ error }}</div>

        <!-- The person of a linked box -->
        <div v-if="part === 'known'" class="grid gap-6">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_known_title', { name: known.name }) }}</h1>
            <p class="text-lg text-gov-fg-muted">{{ t('c_firststart.who_known_body', { box: known.box }) }}</p>
            <div class="flex flex-wrap gap-3">
                <button data-fs-next type="button" class="btn btn--primary min-h-14 text-lg flex-1" @click="go('knownBox')">{{ t('c_firststart.who_known_yes', { name: known.name }) }}</button>
                <button type="button" class="btn min-h-14 text-lg" @click="go('name')">{{ t('c_firststart.who_known_no') }}</button>
            </div>
        </div>
        <form v-else-if="part === 'knownBox'" class="grid gap-6" @submit.prevent="goOnAs">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_box_title') }}</h1>
            <label class="grid gap-2">
                <span class="text-lg text-gov-fg">{{ t('c_firststart.who_box_label') }}</span>
                <input v-model="boxName" type="text" autocomplete="off" maxlength="120"
                    class="min-h-14 text-2xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
                <small class="text-gov-fg-muted">{{ t('c_firststart.who_box_hint') }}</small>
            </label>
            <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg" :disabled="busy">{{ busy ? t('c_firststart.saving') : t('c_firststart.continue') }}</button>
        </form>

        <!-- Your name -->
        <form v-else-if="part === 'name'" class="grid gap-6" @submit.prevent="nextFromName">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_title') }}</h1>
            <label class="grid gap-2">
                <span class="text-lg text-gov-fg">{{ t('c_firststart.who_name_label') }}</span>
                <input v-model="name" type="text" autocomplete="given-name" maxlength="255" autofocus
                    class="min-h-14 text-2xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
                <small class="text-gov-fg-muted">{{ t('c_firststart.who_name_hint') }}</small>
            </label>
            <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg">{{ t('c_firststart.continue') }}</button>
        </form>

        <!-- First person -->
        <div v-else-if="part === 'first'" class="grid gap-6">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_first_title') }}</h1>
            <ChoiceTiles v-model="first" :options="firstOptions" :label="t('c_firststart.who_first_title')" />
            <div class="flex flex-wrap gap-3">
                <button data-fs-next type="button" class="btn btn--primary min-h-14 text-lg flex-1" :disabled="first === null" @click="nextFromFirst">{{ t('c_firststart.continue') }}</button>
            </div>
        </div>

        <!-- Someone else looks after this box -->
        <div v-else-if="part === 'owned'" class="grid gap-6">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_has_owner_title') }}</h1>
            <p class="text-lg text-gov-fg-muted">{{ t('c_firststart.who_has_owner_body') }}</p>
            <a href="/login" class="btn btn--primary min-h-14 text-lg" @click="emit('done', { has_owner: true })">{{ t('c_firststart.who_sign_in_link') }}</a>
        </div>

        <!-- Name this box -->
        <form v-else-if="part === 'box'" class="grid gap-6" @submit.prevent="nextFromBox">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_box_title') }}</h1>
            <label class="grid gap-2">
                <span class="text-lg text-gov-fg">{{ t('c_firststart.who_box_label') }}</span>
                <input v-model="boxName" type="text" autocomplete="off" maxlength="120"
                    class="min-h-14 text-2xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
                <small class="text-gov-fg-muted">{{ t('c_firststart.who_box_hint') }}</small>
            </label>
            <div class="flex flex-wrap gap-3">
                <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg flex-1">{{ t('c_firststart.continue') }}</button>
            </div>
        </form>

        <!-- How to sign in next time -->
        <form v-else-if="part === 'way'" class="grid gap-6" @submit.prevent="create">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_signin_title') }}</h1>
            <p class="text-lg text-gov-fg-muted">{{ t('c_firststart.who_signin_intro') }}</p>
            <ChoiceTiles v-model="way" :options="ways" :label="t('c_firststart.who_signin_title')" />
            <p v-if="!passkeysSupported()" class="text-gov-fg-subtle">{{ t('c_firststart.who_way_passkey_unsupported') }}</p>
            <div v-if="way === 'password'" class="grid gap-4">
                <label class="grid gap-2">
                    <span class="text-lg text-gov-fg">{{ t('c_firststart.who_email_label') }}</span>
                    <input v-model="email" type="email" autocomplete="email" required maxlength="255"
                        class="min-h-14 text-xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
                </label>
                <label class="grid gap-2">
                    <span class="text-lg text-gov-fg">{{ t('c_firststart.who_password_label') }}</span>
                    <input v-model="password" type="password" autocomplete="new-password" required minlength="8"
                        class="min-h-14 text-xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
                    <small class="text-gov-fg-muted">{{ t('c_firststart.who_password_hint') }}</small>
                </label>
                <label class="grid gap-2">
                    <span class="text-lg text-gov-fg">{{ t('c_firststart.who_password_confirm_label') }}</span>
                    <input v-model="passwordAgain" type="password" autocomplete="new-password" required minlength="8"
                        class="min-h-14 text-xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
                </label>
            </div>
            <div class="flex flex-wrap gap-3">
                <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg flex-1" :disabled="busy">
                    {{ busy ? t('c_firststart.saving') : t('c_firststart.who_create') }}
                </button>
            </div>
        </form>

        <!-- The passkey, after the account exists -->
        <div v-else-if="part === 'passkey'" class="grid gap-6">
            <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.who_way_passkey') }}</h1>
            <p class="text-lg text-gov-fg-muted" role="status">{{ busy ? t('c_firststart.who_passkey_prompt') : '' }}</p>
            <div v-if="error && !busy" class="grid gap-3">
                <button type="button" class="btn btn--primary min-h-14 text-lg" @click="makePasskey">{{ t('c_firststart.who_passkey_retry') }}</button>
                <button type="button" class="btn min-h-14 text-lg" @click="pairInstead">{{ t('c_firststart.who_use_pair_instead') }}</button>
            </div>
        </div>
    </section>
</template>
