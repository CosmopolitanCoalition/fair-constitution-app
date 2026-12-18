<script setup>
/**
 * Personal/DisplayPicker — the "who is using this display" page of a shared household display.
 * It lists the active members of the household. A member takes the display over with their own
 * passkey or their display PIN. "Guest" starts guest mode. Standalone, no shell: while the display
 * is locked or with a guest, no other page is reachable.
 *
 * It works by touch and by TV remote. The arrows move between the large tiles and the keys of the
 * PIN pad. OK presses the key in focus. Number keys on a remote or a keyboard type the PIN. Back
 * removes a digit, then returns to the list of people.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { passkeysSupported, unlockDisplayWithPasskey } from '@/lib/passkeys';
import { remoteKeys } from '@/lib/remoteKeys';
import { pinKey } from '@/lib/displayIdle';
import DisplayAlerts from '@/Components/Display/DisplayAlerts.vue';
import Btn from '@/Components/Ui/Btn.vue';
// Lane people-at-screen (W-0538): the question of who is speaking, and the person named in the address opens first.
import SpeakerPrompt from '@/Components/Display/SpeakerPrompt.vue';
const unlockFor = id => { const p = (props.people || []).find(x => x.user_id === id); if (p && !busy.value) pick(p); };

defineOptions({ layout: null });
// guests_allowed: setup flow S5.2a (W-0781). A household that answered No has no guest button. Absent means yes.
const props = defineProps({ kiosk: Boolean, mode: String, limited: Boolean, me: String, people: Array, guests_allowed: { type: Boolean, default: true } });
const { t } = useI18n();
const picked = ref(null); // the member being unlocked
const pin = ref('');
const busy = ref(false), error = ref('');
const tiles = ref(null), panel = ref(null);
const canPasskey = passkeysSupported();
const canUnlock = computed(() => props.people.some(p => p.has_pin || p.has_passkey));
/* The person who opened this display with a PIN picks their own name to sign in fully with a passkey. */
const isMe = computed(() => !!picked.value && picked.value.user_id === props.me);
const showPad = computed(() => !!picked.value?.has_pin && !isMe.value);
const PAD = ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'del', '0', 'ok'];
/* True after a digit came from a real key. Then Enter sends the PIN, whatever has the focus. */
let typed = false;

async function send(path, data) {
    const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function run(action) {
    busy.value = true; error.value = '';
    try { window.location.assign(await action()); } catch (e) { error.value = e.message; pin.value = ''; typed = false; } finally { busy.value = false; }
    // The keys were off during the call. The focus goes back to a known place.
    focusFirst(picked.value ? panel : tiles);
}
/* Put the focus on the first control of the list or the panel, so a remote starts from a known place. */
const focusFirst = el => nextTick(() => el.value?.querySelector('button:not([disabled]), a[href]')?.focus());
function pick(p) {
    if (p.user_id === props.me && !(props.limited && p.has_passkey && canPasskey)) { window.location.assign('/workspace'); return; }
    picked.value = p; pin.value = ''; error.value = ''; typed = false;
    focusFirst(panel);
}
function back() {
    picked.value = null; pin.value = ''; error.value = '';
    focusFirst(tiles);
}
const unlock = () => run(async () => (await send('/display/unlock', { user_id: picked.value.user_id, pin: pin.value })).redirect);
const usePasskey = () => run(() => unlockDisplayWithPasskey(picked.value.user_id));
const guest = () => run(async () => (await send('/display/guest')).redirect);
/* A key of the pad on the screen. */
function press(k) {
    typed = false;
    if (k === 'ok') { if (pin.value.length >= 4 && !busy.value) unlock(); return; }
    pin.value = k === 'del' ? pin.value.slice(0, -1) : (pin.value + k).slice(0, 8);
}
/* Keys of a remote or a keyboard. The arrows are left to the remote handler on the window. */
function onKey(e) {
    if (e.ctrlKey || e.altKey || e.metaKey) return;
    const leaves = ['Escape', 'BrowserBack', 'GoBack', 'Backspace'].includes(e.key);
    // While an unlock is on its way, the keys wait.
    if (busy.value) { if (leaves && (picked.value || props.mode)) e.preventDefault(); return; }
    if (!picked.value) {
        // A locked display or a guest display has no page to go back to.
        if (props.mode && leaves) e.preventDefault();
        return;
    }
    if (!showPad.value) {
        if (leaves) { e.preventDefault(); back(); }
        return;
    }
    // OK on a key of the pad presses that key, unless the digits came from number keys.
    if (e.key === 'Enter') {
        if (!typed) return;
        e.preventDefault();
        if (pin.value.length >= 4) unlock();
        return;
    }
    const k = pinKey(pin.value, e.key);
    if (!k.used) return;
    e.preventDefault();
    pin.value = k.pin;
    if (/^[0-9]$/.test(e.key)) typed = true;
    if (k.action === 'back') back();
}
onMounted(() => {
    if (!props.kiosk) return;
    window.addEventListener('keydown', remoteKeys);
    focusFirst(tiles);
    // Lane people-at-screen (W-0538): "/display?who=<id>" opens that person's PIN or passkey at once.
    const who = new URLSearchParams(window.location.search).get('who');
    if (who) unlockFor(who);
});
onBeforeUnmount(() => window.removeEventListener('keydown', remoteKeys));
</script>

<template>
    <Head :title="t('c_personal.gst_title')" />
    <main id="main" class="gst-page" @keydown="onKey">
        <!-- A locked display shows only the alerts raised for guests. The node decides. -->
        <DisplayAlerts />
        <SpeakerPrompt v-if="kiosk" :people="people" @unlock="unlockFor" /><!-- Lane people-at-screen (W-0538) -->
        <header>
            <p class="gst-eyebrow"><span aria-hidden="true"></span>{{ t('c_frame.space_household') }}</p>
            <h1>{{ t('c_personal.gst_title') }}</h1>
            <p v-if="!kiosk" class="page-intro">{{ t('c_personal.gst_not_display') }}</p>
            <p v-else-if="mode === 'locked'" class="page-intro">{{ t('c_personal.gst_locked') }}</p>
            <p v-else class="page-intro">{{ t('c_personal.gst_intro') }}</p>
            <p v-if="kiosk && !picked" class="muted">{{ t('c_personal.dsp_remote_hint') }}</p>
        </header>

        <template v-if="kiosk && !picked">
            <ul ref="tiles" class="gst-tiles">
                <li v-for="p in people" :key="p.user_id">
                    <button type="button" class="gst-tile" :disabled="busy" @click="pick(p)">
                        <span class="gst-initial" aria-hidden="true">{{ (p.name || '?').slice(0, 1).toUpperCase() }}</span>
                        <strong>{{ p.name }}</strong>
                        <small v-if="p.user_id === me && limited">{{ t('c_personal.dsp_limited_tile') }}</small>
                        <small v-else-if="p.user_id === me">{{ t('c_personal.gst_current') }}</small>
                        <small v-else-if="!p.has_pin && !p.has_passkey">{{ t('c_personal.gst_no_way') }}</small>
                    </button>
                </li>
                <li v-if="guests_allowed">
                    <button type="button" class="gst-tile" :disabled="busy || !canUnlock || mode === 'guest'" @click="guest">
                        <span class="gst-initial" aria-hidden="true">+</span>
                        <strong>{{ t('c_personal.gst_guest') }}</strong>
                        <small>{{ t('c_personal.gst_guest_hint') }}</small>
                    </button>
                </li>
            </ul>
            <p v-if="guests_allowed && !canUnlock" class="muted">{{ t('c_personal.gst_guest_needs_pin') }}</p>
            <p v-if="mode === 'guest'"><a class="btn btn--secondary dsp-big" href="/display/guest">{{ t('c_personal.gst_back_to_guest') }}</a></p>
            <p v-else-if="mode !== 'locked'"><a class="btn btn--secondary dsp-big" href="/workspace">{{ t('c_personal.gst_cancel') }}</a></p>
        </template>

        <section v-else-if="kiosk" ref="panel" class="gst-unlock" aria-labelledby="gst-who">
            <h2 id="gst-who">{{ t('c_personal.gst_unlock_for', { name: picked.name }) }}</h2>
            <p v-if="isMe" class="page-intro">{{ t('c_personal.dsp_limited_hint') }}</p>
            <div v-if="showPad" class="dsp-pad" role="group" :aria-label="t('c_personal.gst_pin')">
                <!-- The digits show as dots. There is no typing field, so a remote is never caught in one. -->
                <!-- The remove key stays enabled with no digits: a key that turns off while it has the focus would drop the remote's focus. -->
                <p class="dsp-dots">
                    <span aria-hidden="true">{{ '●'.repeat(pin.length) || '\u00a0' }}</span>
                    <span class="visually-hidden" aria-live="polite">{{ t('c_personal.dsp_pin_count', { n: pin.length }) }}</span>
                </p>
                <div class="dsp-keys">
                    <template v-for="k in PAD" :key="k">
                        <button v-if="k === 'del'" type="button" class="dsp-key" :disabled="busy" :aria-label="t('c_personal.dsp_pin_delete')" @click="press(k)">⌫</button>
                        <button v-else-if="k === 'ok'" type="button" class="dsp-key dsp-key--ok" :disabled="busy || pin.length < 4" @click="press(k)">{{ t('c_personal.gst_unlock') }}</button>
                        <button v-else type="button" class="dsp-key" :disabled="busy" @click="press(k)">{{ k }}</button>
                    </template>
                </div>
            </div>
            <p v-if="picked.has_passkey && canPasskey">
                <Btn variant="secondary" class="dsp-big" :disabled="busy" @click="usePasskey">{{ t('c_personal.gst_use_passkey') }}</Btn>
            </p>
            <p v-if="!picked.has_pin && !(picked.has_passkey && canPasskey)" class="muted">{{ t('c_personal.gst_no_way_long') }}</p>
            <p v-if="isMe"><a class="btn btn--ghost dsp-big" href="/workspace">{{ t('c_personal.gst_cancel') }}</a></p>
            <p><Btn variant="ghost" class="dsp-big" :disabled="busy" @click="back">{{ t('c_personal.gst_other_person') }}</Btn></p>
        </section>

        <p v-if="error" id="gst-error" role="alert" class="field-error">{{ error }}</p>
    </main>
</template>

<style scoped>
/* Lane R2: the locked screen keeps no frame (nothing else is reachable while it is locked), and draws
   with the frame's tokens: sizes follow the text size and the screen class, colours follow the theme. */
.gst-page { min-block-size: 100dvh; max-inline-size: 60rem; margin-inline: auto; padding: var(--space-7) var(--space-4); display: flex; flex-direction: column; gap: var(--space-4); overflow-wrap: anywhere; }
.gst-page h1 { margin: 0; font-size: var(--text-3xl); line-height: 1.2; }
[data-screen="tv"] .gst-page h1 { font-size: var(--text-4xl); }
.gst-tiles { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 11rem), 1fr)); gap: var(--space-4); }
[data-screen="tv"] .gst-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.gst-tile { display: flex; flex-direction: column; align-items: center; gap: var(--space-2); inline-size: 100%; min-block-size: calc(var(--frame-target, 3rem) * 3.4); padding: var(--space-4); font: inherit; font-size: var(--text-lg);
    cursor: pointer; border-radius: var(--radius-xl); border: 2px solid var(--gov-border); background: var(--gov-surface); color: var(--gov-fg); }
.gst-tile:hover:not(:disabled) { border-color: var(--gov-border-strong); }
.gst-tile:focus-visible { outline: 4px solid var(--gov-focus); outline-offset: 3px; border-color: var(--gov-gold); }
.gst-tile:disabled { opacity: 0.6; cursor: default; }
.gst-tile small { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.gst-initial { display: grid; place-items: center; inline-size: 4rem; block-size: 4rem; border-radius: var(--radius-full); font-size: var(--text-2xl); font-weight: 700;
    background: var(--sp-household, var(--gov-primary)); color: var(--brand-on-purple, var(--gov-primary-fg)); }
/* The PIN pad: large keys for a finger at arm's length and for a remote. */
.dsp-pad { inline-size: min(100%, 22rem); margin-block: var(--space-4); }
.dsp-dots { min-block-size: 3rem; margin: 0 0 var(--space-3); font-size: var(--text-3xl); letter-spacing: 0.4em; text-align: center;
    border-block-end: 2px solid var(--gov-border); }
.dsp-keys { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--space-3); }
.dsp-key { min-block-size: calc(var(--frame-target, 3rem) * 1.5); padding: var(--space-2); font: inherit; font-size: var(--text-3xl); font-weight: 600; cursor: pointer; border-radius: var(--radius-lg);
    border: 2px solid var(--gov-border); background: var(--gov-surface); color: var(--gov-fg); }
.dsp-key--ok { font-size: var(--text-lg); background: var(--gov-primary); color: var(--gov-primary-fg); border-color: var(--gov-primary); }
.dsp-key:focus-visible, .dsp-big:focus-visible { outline: 4px solid var(--gov-focus); outline-offset: 3px; }
.dsp-key:disabled { opacity: 0.5; cursor: default; }
.dsp-big { display: inline-flex; align-items: center; min-block-size: calc(var(--frame-target, 3rem) * 1.15); padding-inline: var(--space-5); font-size: var(--text-lg); }
.gst-eyebrow { display: flex; align-items: center; gap: var(--space-2); margin: 0; font-size: var(--text-xs); font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--gov-fg-muted); }
.gst-eyebrow span { inline-size: .7rem; block-size: .7rem; border-radius: var(--radius-full); background: var(--sp-household, var(--gov-gold)); }
</style>
