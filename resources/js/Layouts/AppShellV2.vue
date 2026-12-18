<script setup>
/**
 * Layouts/AppShellV2 — the v3 player chrome (Phase 1 of
 * docs/archive/2026-07/plans/mockups-v3-wiring/MASTER_PLAN.md), ported from mockups/v3
 * shell-v2.js. It is the only shell and the default frame of every page
 * (app.js sets it through DeviceShell). The v1 AppShell is removed.
 *
 * Anatomy (all styling from cga/components-v2.css, scoped .app-shell--v2):
 *   • floating header — the chrome row (wordmark → Home · jurisdiction ·
 *     locale · auth) plus the guided-tour strip beneath it when the tour
 *     mode is armed; slides away on scroll-down, returns on scroll-up;
 *   • main — same default/wide/flush variant contract the v1 shell had;
 *   • footer — reused AppFooter (citation · instance · audit seq);
 *   • bottom command bar — Menu (two-tier player nav) + Learn flyouts.
 *   • the shell menu (MenuNav, placement "shell"): the main pages, always in sight.
 *
 * ONE SHELL, FIVE DEVICE MODES. The shell starts the device mode (lib/deviceMode.js), so
 * the root element of every page carries data-device. The mode sets the form of the shell
 * menu: a bar along the bottom on a phone, a rail down the side on a tablet and a desktop,
 * a large bar on a television, a very large bar in a car. Sizes per mode are in
 * cga/device-modes.css. A screen paired with the car layout gets the lean car form: the
 * page, the bar with its short set of pages, the Navigation link and the voice button.
 *
 * The tour is a MODE (useTour): session-persistent, follows navigation,
 * Exit ends it — operator-settled semantics, verified in the mockups.
 */
import { computed, onBeforeUnmount, onMounted, provide, useId, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppFooter from '@/Components/Shell/AppFooter.vue';
import JarvisBar from '@/Components/Jarvis/JarvisBar.vue';
import JarvisOverlay from '@/Components/Jarvis/JarvisOverlay.vue';
import DisplayAlerts from '@/Components/Display/DisplayAlerts.vue';
import OnScreenKeyboard from '@/Components/Display/OnScreenKeyboard.vue';
import TvInputHost from '@/Components/Display/TvInputHost.vue';
import Player from '@/Components/Jarvis/Player.vue';
import DockHost from '@/Components/Shell/DockHost.vue';
import DemoSessionBanner from '@/Components/ShellV2/DemoSessionBanner.vue';
import EmergencyBanner from '@/Components/Shell/EmergencyBanner.vue';
import JurisdictionSwitcher from '@/Components/Shell/JurisdictionSwitcher.vue';
import WhichBox from '@/Components/Node/WhichBox.vue';
import SchemaUpdateBanner from '@/Components/SchemaUpdateBanner.vue';
import SimulationBanner from '@/Components/Shell/SimulationBanner.vue';
import DemoDisplayBanner from '@/Components/Shell/DemoDisplayBanner.vue';
// BackgroundJobsWidget: hidden (operator ruling 2026-09-02). The background-jobs
// strip was built so play could continue while maps generate, but it saw little
// development and showed stale piles as live work. The component stays in
// resources/js/Components for the day it returns.
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CmdBar from '@/Components/ShellV2/CmdBar.vue';
import AssistantDrawer from '@/Components/Node/AssistantDrawer.vue';
import MenuNav from '@/Components/ShellV2/MenuNav.vue';
import TourBar from '@/Components/ShellV2/TourBar.vue';
// Setup flow S1.5 (W-0776): the 'Finish getting started' bar on every signed-in page.
import FinishStartedBar from '@/Components/Setup/FinishStartedBar.vue';
import { useCarVoice } from '@/Layouts/carVoice.js';
import { isBarForm, menuForm } from '@/Layouts/shellMenu.js';
import { pairedScreenTitle } from '@/Layouts/pairedScreen.js';
import { startDeviceMode, useDeviceMode } from '@/lib/deviceMode.js';
import { PLAYER_NAV, SITEMAP } from '@/registry/surfaces.js';
import { startContinue } from '@/composables/useContinue';
import { LOCALES, persistLocale, setLocale } from '@/i18n/index.js';
import { highestRole } from '@/lib/roles.js';
import BackToFirstStart from '@/Components/FirstStart/BackToFirstStart.vue';
import { observePseudoDom, syncPseudoDom } from '@/lib/pseudoDom.js';

const props = defineProps({
    compactFooter: { type: Boolean, default: false },
    /** Main width contract: 'default' (56rem) | 'wide' (96rem) | 'flush'. */
    variant: {
        type: String,
        default: 'default',
        validator: (v) => ['default', 'wide', 'flush'].includes(v),
    },
});

const page = usePage();
startContinue(page);
const { t, locale } = useI18n({ useScope: 'global' });

/* ------------------------------------------------------------ device mode
   Started here, once per shell, so every page has data-device on the root.
   `car` is the value the node shares on a screen paired with the car layout
   (and on the car home page): that screen is a car whatever its size. */
const carSession = computed(() => !!page.props.car);
startDeviceMode({ car: carSession.value });
watch(carSession, (car) => startDeviceMode({ car }));
const { mode, isCar } = useDeviceMode();
const menuIsBar = computed(() => isBarForm(menuForm(mode.value)));
/* The lean form: a paired car screen shows the page and the bar, nothing else. */
const lean = carSession;

/* Lane layouts-undo (W-0734): a page shown in a tile of the screens page is framed. The screens page
   itself follows spoken screen commands and reports what the screen shows; a tile does neither. */
const framed = (() => { try { return typeof window !== 'undefined' && window.self !== window.top; } catch { return true; } })();

/* The car bar: the Navigation link out and the voice button. */
const pagePath = computed(() => (page.url ?? '/').split('?')[0]);
const navOut = computed(() => (carSession.value ? page.props.car?.navigation_url || '' : ''));
const navIsWeb = computed(() => /^https?:/i.test(navOut.value));
const voice = useCarVoice(pagePath, () => t('c_personal.dvs_car_thinking'));
const { listening: voiceListening, speechSupported: voiceSupported, heard: voiceHeard, lastReply: voiceReply, showReply: voiceShown } = voice;

/* ---------------------------------------------- shared props (defensive) */
const auth = computed(() => page.props.auth ?? {});
const user = computed(() => auth.value.user ?? null);
const roles = computed(() => auth.value.roles ?? ['R-00']);
const instance = computed(() => page.props.shellInstance ?? page.props.instance ?? {});
/* The header chain shows the VIEWED place when the page provides one
   (App\Support\JurisdictionContext::for -> `jurisdictionContext`), else the
   viewer's home chain (`homeJurisdiction`); the legacy `jurisdiction` shared
   prop is read last because a page's own `jurisdiction` model prop shadows
   it (operator 2026-09-10: the chain vanished on every place page). */
const jurisdiction = computed(() => {
    const ctx = page.props.jurisdictionContext;
    if (ctx?.current) return ctx;
    const home = page.props.homeJurisdiction;
    if (home?.current) return home;
    const legacy = page.props.jurisdiction;
    return legacy?.current ? legacy : null;
});
/* The viewer's own place when the chain is showing somewhere else. */
const homeAway = computed(() => {
    const ctx = page.props.jurisdictionContext;
    const home = page.props.homeJurisdiction?.current;
    if (!ctx?.current || !home?.slug) return null;
    return ctx.current.id === home.id ? null : home;
});
// Shared by HandleInertiaRequests as auth.impersonating (not a top-level prop).
const impersonation = computed(() => auth.value.impersonating ?? null);
const surface = computed(() => page.props.surface ?? null);
/* The voice button shows in car mode, for a paired car screen or a signed-in person. */
const showVoice = computed(() => isCar.value && (carSession.value || user.value !== null));
const activeEmergencies = computed(() => page.props.app?.activeEmergencies ?? []);

// Setup still running — the shell locks the menus that cannot work yet
// (operator ruling, rubric `setup-shell-menus` = A). Server-provided flag;
// never inferred from the URL.
const setupIncomplete = computed(() => instance.value.setupComplete === false);

provide('cga:surface', surface);
provide('cga:learn-target', '#learn-content-' + useId());

const continueHref = computed(() => '/continue?to=' + encodeURIComponent(page.url ?? '/'));

const mainClass = computed(() => ({
    'main--wide': props.variant === 'wide',
    'main--flush': props.variant === 'flush',
}));

/* --------------------------------------------------------------- identity */
const appName = computed(() => instance.value.name || t('app.name'));
/* A screen paired to this node names itself with the node: "Discovery, a screen of Voyager". */
const headerName = computed(() => pairedScreenTitle(page.props.pairedScreen, appName.value, t) || appName.value);

const initials = computed(() => {
    const name = user.value?.display_name || user.value?.name || '';
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0].toUpperCase())
        .join('');
});

/* The role label on the user chip — v1 had it, V2 dropped it (a regression
   against the spec: the mockup chip reads "Amara Okafor · voter"). Plain
   label in the chrome; the R-xx code stays in the tooltip (V3 synthesis S4). */
const role = computed(() => highestRole(roles.value));

/* ------------------------------------------------------------- navigation */
const currentNavId = computed(() => {
    if (surface.value?.nav) return surface.value.nav;
    const path = (page.url ?? '/').split('?')[0];
    let best = null;
    let bestLen = -1;
    const scan = (items) => {
        for (const item of items) {
            if (!item.href || item.href.startsWith('tour:')) continue;
            const href = item.href.split('?')[0];
            const match = href === '/' ? path === '/' : path === href || path.startsWith(`${href}/`);
            if (match && href.length > bestLen) {
                best = item.id;
                bestLen = href.length;
            }
        }
    };
    scan(PLAYER_NAV);
    for (const section of SITEMAP) scan(section.items);
    return best;
});

function onSwitchJurisdiction(id) {
    const target = (jurisdiction.value?.chain ?? []).find((j) => j.id === id);
    if (target?.slug) router.visit(`/jurisdictions/${target.slug}`);
}

/* ----------------------------------------------------------------- footer */
const footerInstance = computed(() => ({
    host: instance.value.host ?? (typeof window !== 'undefined' ? window.location.host : ''),
    authoritativeFor: instance.value.authoritativeFor ?? instance.value.name ?? '—',
}));
const auditSeq = computed(() => {
    const n = instance.value.auditSeq;
    return typeof n === 'number' ? n : null;
});

/* ----------------------------------------------------------------- locale */
function applyDir(code) {
    if (typeof document === 'undefined') return;
    const meta = LOCALES.find((l) => l.code === code);
    document.documentElement.lang = code;
    document.documentElement.dir = meta?.dir ?? 'ltr';
}
function onLocaleChange(event) {
    const code = event.target.value;
    /* The catalog is fetched on first use (i18n/index.js): setLocale loads
       the bundle, then flips the locale, so the switch never paints raw keys. */
    setLocale(code);
    /* Persist the choice. Signed in: through the SAME F-IND-002 endpoint the
       settings panel uses, so the user row updates and server-rendered PHP
       follows on the next request. Guest: recorded server-side through
       POST /locale (session), so SetLocale resolves it on the next request and
       the choice survives a full reload; also mirrored to localStorage. */
    persistLocale(code, { authenticated: user.value !== null, router });
}
/* S9 — whole-DOM pseudo-localization parity: vue-i18n's postTranslation only
   reaches t()-routed strings; server-data text escapes the en-XA padding. The
   walk (lib/pseudoDom.js, the mockup shell's pseudoTransformMain) covers the
   rest, and the observer keeps it alive across renders and navigations. */
watch(locale, (code) => {
    applyDir(code);
    syncPseudoDom(code === 'en-XA');
});

/* ------------------------------------------------- floating-header scroll
   Port of initHeaderScroll: hide on scroll-down, show the moment the player
   scrolls up (and always near the top). */
let lastY = 0;
let headerEl = null;
function onScroll() {
    if (!headerEl) headerEl = document.querySelector('.app-shell--v2 > .app-header');
    if (!headerEl) return;
    const y = window.scrollY || 0;
    const h = headerEl.offsetHeight || 0;
    if (y <= h || y < lastY - 2) headerEl.classList.remove('app-header--hidden');
    else if (y > lastY + 2) headerEl.classList.add('app-header--hidden');
    lastY = y;
}

/* -------------------------------------------------------------- demo mode */
// The Demo flyout (dock, third slot) renders only when the WORLD is in
// sandbox game mode (or impersonation is already active / an explicit devBar
// prop) — not keyed on import.meta.env.DEV. Successor of the DevBar strip,
// retired from this shell by V3 synthesis S3: the dock is Demo's one home.
const demoOn = computed(
    () => page.props.devBar === true || impersonation.value?.active === true || instance.value.sandbox === true || instance.value.demo === true,
);
const impersonatingUser = computed(() =>
    impersonation.value?.active ? (user.value ? { name: user.value.display_name || user.value.name } : null) : null,
);
const realUser = computed(() => impersonation.value?.realUser ?? (impersonation.value?.realName ? { name: impersonation.value.realName } : null));

function logout() {
    router.post('/logout');
}

/* Header popovers (<details class="popover">): Escape closes + focus
   restore; outside click closes — same contract as AppShell. */
function onKeydown(ev) {
    if (ev.key !== 'Escape') return;
    document.querySelectorAll('details.popover[open]').forEach((d) => {
        d.removeAttribute('open');
        const sum = d.querySelector('summary');
        if (sum && (d.contains(document.activeElement) || document.activeElement === document.body)) {
            sum.focus();
        }
    });
}
function onDocClick(ev) {
    document.querySelectorAll('details.popover[open]').forEach((d) => {
        if (!d.contains(ev.target)) d.removeAttribute('open');
    });
}
let stopPseudoDom = null;
onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('click', onDocClick);
    window.addEventListener('scroll', onScroll, { passive: true });
    applyDir(locale.value);
    lastY = window.scrollY || 0;
    stopPseudoDom = observePseudoDom(() => locale.value === 'en-XA');
    syncPseudoDom(locale.value === 'en-XA');
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('click', onDocClick);
    window.removeEventListener('scroll', onScroll);
    stopPseudoDom?.();
});
</script>

<template>
    <div class="app-shell app-shell--v2"
         :class="{ 'app-shell--flush': variant === 'flush', 'app-shell--bar': menuIsBar, 'app-shell--rail': !menuIsBar, 'app-shell--lean': lean }">
        <a class="skip-link" href="#main">{{ t('app.skip') }}</a>

        <!-- Persistent polite live region (WCAG 4.1.3); written via useAnnounce(). -->
        <div id="cga-live" class="visually-hidden" role="status" aria-live="polite"></div>

        <header v-if="!lean" class="app-header">
            <div class="hdr-row">
                <a class="wordmark" href="/workspace">
                    <span>{{ headerName }}</span>
                </a>

                <JurisdictionSwitcher
                    v-if="jurisdiction?.current"
                    :current="jurisdiction.current"
                    :chain="jurisdiction.chain ?? [jurisdiction.current]"
                    :cosmic-prefix="jurisdiction.cosmicPrefix ?? ''"
                    @switch="onSwitchJurisdiction"
                />

                <!-- The chain shows the VIEWED place; this is the way back to
                     the viewer's own place when they differ (design panel graft,
                     2026-09-10). -->
                <Link
                    v-if="homeAway"
                    :href="`/jurisdictions/${homeAway.slug}`"
                    class="btn btn--ghost btn--sm"
                    :title="t('c_gap_shell_operator.app_shell_v2.back_home', { name: homeAway.name })"
                >
                    <Icon name="home" size="sm" />
                    <span>{{ homeAway.name }}</span>
                </Link>

                <span class="header-spacer"></span>

                <!-- Fleet 7 (W-0500): which box serves this page. It asks the node only when opened. -->
                <WhichBox />

                <label style="display: inline-flex; align-items: center; gap: var(--space-1)">
                    <span class="visually-hidden">{{ t('header.language') }}</span>
                    <Icon name="languages" size="sm" />
                    <select
                        class="select"
                        style="inline-size: auto"
                        :value="locale"
                        @change="onLocaleChange"
                    >
                        <option v-for="l in LOCALES" :key="l.code" :value="l.code">{{ l.name }}</option>
                        <!-- present only while the QA pseudo-locale is active (Demo
                             flyout toggle), so the select never shows a blank value -->
                        <option v-if="locale === 'en-XA'" value="en-XA" data-no-i18n>Pseudo (en-XA)</option>
                    </select>
                </label>

                <details v-if="user" class="popover">
                    <summary :title="`${t('header.persona')} — ${role.id}`">
                        <span class="role-badge">
                            <span class="avatar" aria-hidden="true">{{ initials }}</span>
                            <span>{{ user.display_name || user.name }}</span>
                            <span class="citation">{{ role.label }}</span>
                        </span>
                    </summary>
                    <div class="popover-panel">
                        <span class="eyebrow">{{ user.display_name || user.name }}</span>
                        <p class="citation" style="margin-block: var(--space-1) var(--space-2)">
                            {{ user.email }}
                        </p>
                        <Btn
                            as="a"
                            href="/settings"
                            variant="ghost"
                            size="sm"
                            style="inline-size: 100%; justify-content: flex-start"
                            icon="sliders"
                        >
                            {{ t('c_gap_shell_operator.app_shell_v2.settings', 'Settings') }}
                        </Btn>
                        <Btn
                            variant="ghost"
                            size="sm"
                            style="inline-size: 100%; justify-content: flex-start"
                            icon="x"
                            @click="logout"
                        >
                            {{ t('c_gap_shell_operator.app_shell_v2.log_out', 'Log out') }}
                        </Btn>
                    </div>
                </details>
                <span v-else class="cluster" style="gap: var(--space-2)">
                    <!-- No guest badge (operator, 2026-08-04): "the fact that
                         there's a login and register just makes its point on
                         its own". The full banner still renders on document
                         surfaces, where there is room to say more; on a flush
                         tool surface these two buttons ARE the signal. -->
                    <Btn as="a" href="/login" variant="ghost" size="sm">{{ t('c_gap_shell_operator.app_shell_v2.log_in', 'Log in') }}</Btn>
                    <Btn as="a" href="/register" variant="primary" size="sm">{{ t('c_gap_shell_operator.app_shell_v2.register', 'Register') }}</Btn>
                </span>
            </div>

            <!-- the guided-tour strip rides the floating header (tour-as-a-mode) -->
            <TourBar />
        </header>

        <main id="main" class="main-content" :class="mainClass">
            <template v-if="!lean">
                <JarvisBar v-if="page.props.jarvis" />
                <JarvisOverlay v-if="page.props.jarvis && !framed" />
                <!-- The display shell: alerts on a display, and the on-screen keyboard on a TV kiosk only. -->
                <DisplayAlerts v-if="page.props.jarvis || page.props.auth?.user" />
                <OnScreenKeyboard v-if="page.props.kiosk" />
                <TvInputHost />
            </template>
            <Player />
            <div v-if="!lean" class="shell-banners" style="flex-shrink: 0">
                <SchemaUpdateBanner />
                <BackToFirstStart v-if="user" :url="page.url" />
                <FinishStartedBar v-if="user" :url="page.url" :person="String(user.id)" />
                <DemoSessionBanner />
                <SimulationBanner />
                <DemoDisplayBanner />
                <EmergencyBanner :emergencies="activeEmergencies" />
                <!-- The guest notice is a full-width banner on document
                     surfaces, but on a FLUSH tool surface it is pure cost: it
                     eats the fold above a map that is meant to fill the screen,
                     and the height it takes is height the tool does not get.
                     Operator ruled it into the header there (rubric
                     `guest-banner` = B) — see the badge beside Log in /
                     Register. Same information, no vertical tax. -->
                <Banner v-if="!user && surface && variant !== 'flush'"
                        tone="info" :title="t('c_gap_shell_operator.app_shell_v2.guest_title', 'You’re viewing as a guest')">
                    {{ t('c_gap_shell_operator.app_shell_v2.guest_public', 'These proceedings are public record (Art. II §2).') }}
                    <a :href="continueHref"><strong>{{ t('c_gap_shell_operator.app_shell_v2.guest_signup', 'Sign up to take part') }}</strong></a> {{ t('c_gap_shell_operator.app_shell_v2.guest_after', '— speak, vote, and stand for office once your residency is confirmed.') }}
                </Banner>
            </div>

            <slot />
        </main>

        <!-- B4 (2026-08-29): floating background-job monitor — self-hides
             when the box carries no long-running workstreams. -->
        <!-- BackgroundJobsWidget hidden (operator ruling 2026-09-02); see the script note. -->

        <template v-if="!lean">
            <AppFooter
                :collapse-on-mobile="compactFooter"
                :citation="surface?.citation ?? null"
                :instance="footerInstance"
                :audit-seq="auditSeq"
            />

            <DockHost />

            <!-- The assistant drawer: on every page, opened from the menu. -->
            <AssistantDrawer />
        </template>

        <!-- Car mode: what the assistant heard and said, above the bar. -->
        <p v-if="showVoice && voiceShown && (voiceListening || voiceHeard || voiceReply) && pagePath !== '/car'"
           class="shell-reply" role="status" :aria-label="t('c_personal.shm_reply')" @click="voiceShown = false">
            <template v-if="voiceListening">{{ voiceHeard || t('c_personal.dvs_car_listening') }}</template>
            <template v-else>{{ voiceReply }}</template>
        </p>

        <!-- The shell menu and the command bar. In a bar mode they share one row along the
             bottom. In a rail mode the menu is the rail and the command bar keeps its own bar. -->
        <div class="shell-dock">
            <MenuNav placement="shell" :roles="roles" :current-nav-id="currentNavId" :setup-incomplete="setupIncomplete">
                <a v-if="navOut" class="shell-menu-item" :href="navOut" :target="navIsWeb ? '_blank' : undefined" rel="noopener noreferrer">
                    <span class="shell-menu-glyph" aria-hidden="true">➤</span>
                    <span class="shell-menu-lbl">{{ t('c_personal.dvs_car_navigation') }}</span>
                </a>
                <button v-if="showVoice" type="button" class="shell-menu-item shell-menu-voice" :aria-pressed="voiceListening" @click="voice.talk">
                    <span class="shell-menu-glyph" aria-hidden="true">●</span>
                    <span class="shell-menu-lbl">{{ voiceListening ? t('c_personal.dvs_car_voice_stop') : voiceSupported ? t('c_personal.dvs_car_voice') : t('c_personal.dvs_car_voice_type') }}</span>
                </button>
            </MenuNav>

            <CmdBar
                v-if="!lean"
                :roles="roles"
                :current-nav-id="currentNavId"
                :demo="demoOn"
                :impersonating="impersonatingUser"
                :real-user="realUser"
                :setup-incomplete="setupIncomplete"
            />
        </div>
    </div>
</template>
