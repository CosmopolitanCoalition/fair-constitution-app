<script setup>
/**
 * Settings/AppearanceSettings (lane A0) - the "Seeing and hearing" section of Settings.
 *
 * Light or dark, high contrast, the colour scheme, the text size and the screen class of this
 * device. Each change shows at once (useAppearance applies the root attributes) and is saved for
 * the signed-in person. The screen class is kept on this device only. The owner can make the
 * present choices the box default, used for people with no choice and on shared displays.
 *
 * Built for touch and TV: every option is a large button, the arrow keys move between the options
 * of a group (on a TV the spatial focus of lib/tvFocus.js moves instead), Enter or Space chooses,
 * and the focus ring is the shared one.
 */
import { computed, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useAppearance } from '@/composables/useAppearance.js';
import ClockZone from '@/Components/Settings/ClockZone.vue';

const { t } = useI18n();
const page = usePage();
const look = useAppearance();
const notice = ref('');
const owner = computed(() => !!page.props.auth?.user?.is_operator && !look.sharedDisplay.value);

/* Each swatch shows the scheme's own action, mark and state colours (the dark set). */
const groups = computed(() => [
    {
        field: 'theme', title: t('c_personal.apc_theme_title'), value: look.theme.value,
        options: [
            { value: 'dark', title: t('c_personal.apc_theme_dark'), desc: t('c_personal.apc_theme_dark_desc') },
            { value: 'light', title: t('c_personal.apc_theme_light'), desc: t('c_personal.apc_theme_light_desc') },
            { value: 'device', title: t('c_personal.apc_theme_device'), desc: t('c_personal.apc_theme_device_desc') },
        ],
    },
    {
        field: 'contrast', title: t('c_personal.apc_contrast_title'), value: look.contrast.value,
        options: [
            { value: 'normal', title: t('c_personal.apc_contrast_normal'), desc: t('c_personal.apc_contrast_normal_desc') },
            { value: 'high', title: t('c_personal.apc_contrast_high'), desc: t('c_personal.apc_contrast_high_desc') },
        ],
    },
    {
        field: 'scheme', title: t('c_personal.apc_scheme_title'), hint: t('c_personal.apc_scheme_hint'), value: look.scheme.value,
        options: [
            { value: 'standard', title: t('c_personal.apc_scheme_standard'), desc: t('c_personal.apc_scheme_standard_desc'), swatch: ['#643264', '#d69d36', '#3fb27f'] },
            { value: 'blue-orange', title: t('c_personal.apc_scheme_blue_orange'), desc: t('c_personal.apc_scheme_blue_orange_desc'), swatch: ['#0072b2', '#e69f00', '#56b4e9'] },
            { value: 'magenta-teal', title: t('c_personal.apc_scheme_magenta_teal'), desc: t('c_personal.apc_scheme_magenta_teal_desc'), swatch: ['#9a3492', '#4fd1b8', '#ff7aa8'] },
            { value: 'shades', title: t('c_personal.apc_scheme_shades'), desc: t('c_personal.apc_scheme_shades_desc'), swatch: ['#1c1c20', '#8a8a94', '#e9e9ec'] },
        ],
    },
    {
        field: 'textSize', title: t('c_personal.apc_text_title'), value: look.textSize.value,
        options: [
            { value: 'normal', title: t('c_personal.apc_text_normal'), sample: 1 },
            { value: 'large', title: t('c_personal.apc_text_large'), sample: 1.15 },
            { value: 'largest', title: t('c_personal.apc_text_largest'), sample: 1.3 },
        ],
    },
    {
        field: 'clock', title: t('c_personal.apc_clock_title'), value: look.clock.value,
        options: [
            { value: 'language', title: t('c_personal.apc_clock_language'), desc: t('c_personal.apc_clock_language_desc') },
            { value: 'iso', title: t('c_personal.apc_clock_iso'), desc: t('c_personal.apc_clock_iso_desc') },
        ],
    },
    {
        field: 'units', title: t('c_personal.apc_units_title'), value: look.units.value,
        options: [
            { value: 'metric', title: t('c_personal.apc_units_metric'), desc: t('c_personal.apc_units_metric_desc') },
            { value: 'imperial', title: t('c_personal.apc_units_imperial'), desc: t('c_personal.apc_units_imperial_desc') },
        ],
    },
    {
        field: 'screenClass', title: t('c_personal.apc_screen_title'), hint: t('c_personal.apc_screen_hint'), value: look.screenChoice.value,
        options: [
            { value: 'auto', title: t('c_personal.apc_screen_auto'), desc: t('c_personal.apc_screen_auto_desc', { now: t(`c_personal.apc_screen_${look.screenClass.value}`) }) },
            { value: 'touch', title: t('c_personal.apc_screen_touch'), desc: t('c_personal.apc_screen_touch_desc') },
            { value: 'monitor', title: t('c_personal.apc_screen_monitor'), desc: t('c_personal.apc_screen_monitor_desc') },
            { value: 'tv', title: t('c_personal.apc_screen_tv'), desc: t('c_personal.apc_screen_tv_desc') },
        ],
    },
]);

async function choose(field, value) {
    notice.value = '';
    await look.set({ [field]: value }, t);
    if (!look.error.value) notice.value = field === 'screenClass' ? t('c_personal.apc_saved_device') : (look.signedIn.value ? t('c_personal.apc_saved') : t('c_personal.apc_saved_device'));
}

/* Arrow keys move between the options of one group and choose. On a TV the spatial focus moves instead. */
function onKey(e, group, index) {
    if (document.documentElement.dataset.screen === 'tv') return;
    const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
    if (!step) return;
    e.preventDefault();
    const rtl = document.documentElement.dir === 'rtl' && (e.key === 'ArrowLeft' || e.key === 'ArrowRight');
    const n = group.options.length;
    const next = (index + (rtl ? -step : step) + n) % n;
    const buttons = e.currentTarget.parentElement.querySelectorAll('[role="radio"]');
    buttons[next]?.focus();
    choose(group.field, group.options[next].value);
}

async function makeBoxDefault() {
    notice.value = '';
    const saved = await look.setBox({ theme: look.theme.value, contrast: look.contrast.value, scheme: look.scheme.value, textSize: look.textSize.value, clock: look.clock.value, units: look.units.value }, t);
    if (saved) notice.value = t('c_personal.apc_box_saved');
}
async function clearBoxDefault() {
    notice.value = '';
    const saved = await look.setBox({ theme: null, contrast: null, scheme: null, textSize: null, clock: null, units: null }, t);
    if (saved) notice.value = t('c_personal.apc_box_cleared');
}
</script>

<template>
    <section id="seeing-and-hearing" class="app-setting-card look-settings" aria-labelledby="apc-title">
        <h2 id="apc-title">{{ t('c_personal.apc_title') }}</h2>
        <p>{{ look.signedIn.value ? t('c_personal.apc_body') : t('c_personal.apc_body_guest') }}</p>

        <div v-for="group in groups" :key="group.field" class="look-group">
            <h3 :id="`apc-${group.field}`">{{ group.title }}</h3>
            <p v-if="group.hint" class="muted">{{ group.hint }}</p>
            <div class="look-options" role="radiogroup" :aria-labelledby="`apc-${group.field}`">
                <button
                    v-for="(option, index) in group.options"
                    :key="option.value"
                    type="button"
                    role="radio"
                    class="look-opt"
                    :aria-checked="group.value === option.value ? 'true' : 'false'"
                    :disabled="look.saving.value || undefined"
                    @click="choose(group.field, option.value)"
                    @keydown="onKey($event, group, index)"
                >
                    <span v-if="option.swatch" class="look-swatch" aria-hidden="true"><i v-for="c in option.swatch" :key="c" :style="{ background: c }" /></span>
                    <span v-if="option.sample" class="look-sample" aria-hidden="true" data-no-i18n :style="{ fontSize: `${1 + (option.sample - 1) * 2.2}em` }">Aa</span>
                    <span class="look-opt-text">
                        <span class="look-opt-title">{{ option.title }}</span>
                        <span v-if="option.desc" class="look-opt-desc">{{ option.desc }}</span>
                    </span>
                    <!-- The chosen option shows a check mark as well as its colour. -->
                    <span class="look-check" aria-hidden="true">{{ group.value === option.value ? '✓' : '' }}</span>
                </button>
            </div>
        </div>

        <ClockZone v-if="look.signedIn.value && !look.sharedDisplay.value" />

        <div class="look-group">
            <h3>{{ t('c_personal.apc_hearing_title') }}</h3>
            <p>{{ t('c_personal.apc_hearing_body') }}</p>
            <p><Link href="/settings/voice-sounds" class="btn">{{ t('c_personal.apc_hearing_open') }}</Link></p>
        </div>

        <div v-if="owner" class="look-group">
            <h3>{{ t('c_personal.apc_box_title') }}</h3>
            <p>{{ t('c_personal.apc_box_body') }}</p>
            <div class="cluster">
                <button type="button" class="btn" :disabled="look.saving.value || undefined" @click="makeBoxDefault">{{ t('c_personal.apc_box_use_mine') }}</button>
                <button type="button" class="btn btn--ghost" :disabled="look.saving.value || !Object.keys(look.box.value).length || undefined" @click="clearBoxDefault">{{ t('c_personal.apc_box_clear') }}</button>
            </div>
        </div>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="look.error.value" role="alert" class="field-error">{{ look.error.value }}</p>
    </section>
</template>
