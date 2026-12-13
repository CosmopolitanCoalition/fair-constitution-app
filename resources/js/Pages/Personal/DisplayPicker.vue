<script setup>
/**
 * Personal/DisplayPicker — the "who is using this display" page of a shared household display.
 * It lists the active members of the household. A member takes the display over with their own
 * passkey or their display PIN. "Guest" starts guest mode. Standalone, no shell: while the display
 * is locked or with a guest, no other page is reachable.
 */
import { computed, nextTick, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { passkeysSupported, unlockDisplayWithPasskey } from '@/lib/passkeys';

defineOptions({ layout: null });
const props = defineProps({ kiosk: Boolean, mode: String, me: String, people: Array });
const { t } = useI18n();
const picked = ref(null); // the member being unlocked
const pin = ref('');
const busy = ref(false), error = ref('');
const pinInput = ref(null);
const canPasskey = passkeysSupported();
const canUnlock = computed(() => props.people.some(p => p.has_pin || p.has_passkey));

async function send(path, data) {
    const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function run(action) {
    busy.value = true; error.value = '';
    try { window.location.assign(await action()); } catch (e) { error.value = e.message; pin.value = ''; } finally { busy.value = false; }
}
function pick(p) {
    if (p.user_id === props.me) { window.location.assign('/workspace'); return; }
    picked.value = p; pin.value = ''; error.value = '';
    nextTick(() => pinInput.value?.focus());
}
const unlock = () => run(async () => (await send('/display/unlock', { user_id: picked.value.user_id, pin: pin.value })).redirect);
const usePasskey = () => run(() => unlockDisplayWithPasskey(picked.value.user_id));
const guest = () => run(async () => (await send('/display/guest')).redirect);
/* Digits only, eight at most. */
const onPin = e => { pin.value = e.target.value.replace(/\D/g, '').slice(0, 8); e.target.value = pin.value; };
</script>

<template>
    <Head :title="t('c_personal.gst_title')" />
    <main id="main" class="gst-page">
        <header>
            <h1>{{ t('c_personal.gst_title') }}</h1>
            <p v-if="!kiosk" class="page-intro">{{ t('c_personal.gst_not_display') }}</p>
            <p v-else-if="mode === 'locked'" class="page-intro">{{ t('c_personal.gst_locked') }}</p>
            <p v-else class="page-intro">{{ t('c_personal.gst_intro') }}</p>
        </header>

        <template v-if="kiosk && !picked">
            <ul class="gst-tiles">
                <li v-for="p in people" :key="p.user_id">
                    <button type="button" class="gst-tile" :disabled="busy" @click="pick(p)">
                        <span class="gst-initial" aria-hidden="true">{{ (p.name || '?').slice(0, 1).toUpperCase() }}</span>
                        <strong>{{ p.name }}</strong>
                        <small v-if="p.user_id === me">{{ t('c_personal.gst_current') }}</small>
                        <small v-else-if="!p.has_pin && !p.has_passkey">{{ t('c_personal.gst_no_way') }}</small>
                    </button>
                </li>
                <li>
                    <button type="button" class="gst-tile" :disabled="busy || !canUnlock || mode === 'guest'" @click="guest">
                        <span class="gst-initial" aria-hidden="true">+</span>
                        <strong>{{ t('c_personal.gst_guest') }}</strong>
                        <small>{{ t('c_personal.gst_guest_hint') }}</small>
                    </button>
                </li>
            </ul>
            <p v-if="!canUnlock" class="muted">{{ t('c_personal.gst_guest_needs_pin') }}</p>
            <p v-if="mode === 'guest'"><a class="btn btn--secondary" href="/display/guest">{{ t('c_personal.gst_back_to_guest') }}</a></p>
            <p v-else-if="mode !== 'locked'"><a class="btn btn--secondary" href="/workspace">{{ t('c_personal.gst_cancel') }}</a></p>
        </template>

        <section v-else-if="kiosk" class="gst-unlock" aria-labelledby="gst-who">
            <h2 id="gst-who">{{ t('c_personal.gst_unlock_for', { name: picked.name }) }}</h2>
            <form v-if="picked.has_pin" @submit.prevent="unlock">
                <label for="gst-pin">{{ t('c_personal.gst_pin') }}</label>
                <!-- Not a password field: a plain numeric field with masked digits, so no browser offers to save it. -->
                <input id="gst-pin" ref="pinInput" :value="pin" class="gst-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off"
                       maxlength="8" required :aria-describedby="error ? 'gst-error' : undefined" @input="onPin">
                <button class="btn btn--primary" :disabled="busy || pin.length < 4">{{ t('c_personal.gst_unlock') }}</button>
            </form>
            <p v-if="picked.has_passkey && canPasskey">
                <button type="button" class="btn btn--secondary" :disabled="busy" @click="usePasskey">{{ t('c_personal.gst_use_passkey') }}</button>
            </p>
            <p v-if="!picked.has_pin && !(picked.has_passkey && canPasskey)" class="muted">{{ t('c_personal.gst_no_way_long') }}</p>
            <p><button type="button" class="btn btn--ghost" :disabled="busy" @click="picked = null; error = ''">{{ t('c_personal.gst_other_person') }}</button></p>
        </section>

        <p v-if="error" id="gst-error" role="alert" class="field-error">{{ error }}</p>
    </main>
</template>

<style scoped>
.gst-page { min-height: 100vh; max-inline-size: 60rem; margin-inline: auto; padding: var(--space-7, 3rem) var(--space-4, 1rem); }
.gst-tiles { list-style: none; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr)); gap: 1rem; }
.gst-tile { display: flex; flex-direction: column; align-items: center; gap: 0.4rem; inline-size: 100%; min-block-size: 10rem; padding: 1rem; font: inherit; font-size: 1.15rem;
    cursor: pointer; border-radius: 1rem; border: 2px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); }
.gst-tile:hover:not(:disabled) { border-color: var(--gov-border-strong, currentColor); }
.gst-tile:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.gst-tile:disabled { opacity: 0.6; cursor: default; }
.gst-tile small { opacity: 0.8; }
.gst-initial { display: grid; place-items: center; inline-size: 4rem; block-size: 4rem; border-radius: 50%; font-size: 1.8rem; font-weight: 700;
    background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.gst-unlock form { display: flex; flex-wrap: wrap; align-items: end; gap: 0.75rem; margin-block: 1rem; }
.gst-unlock label { flex: 1 1 100%; }
/* The digits show as dots. The field stays a text field. */
.gst-pin { font-size: 1.8rem; letter-spacing: 0.4em; inline-size: 12rem; padding: 0.5rem 0.75rem; -webkit-text-security: disc; }
</style>
