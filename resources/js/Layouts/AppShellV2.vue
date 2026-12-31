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
 * THE ONE FRAME (lane F1, design public/design/frame). One navigation of five spaces (Me,
 * Household, Organizations, Community, This box) replaces the shell menu and the screen bar.
 * The route-to-space map is lib/spaces.js. The header shows the space, the page and the person
 * (name and initials), never a role: offices show in the Community space. The key button opens
 * Accounts and keys (/keys). The notice slot shows one notice at a time. Learn and Demo sit in
 * the header. A paired car screen keeps the lean car form with its own bar (MenuNav).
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
import { computed, onBeforeUnmount, onMounted, provide, ref, useId, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppFooter from '@/Components/Shell/AppFooter.vue';
import JarvisOverlay from '@/Components/Jarvis/JarvisOverlay.vue';
import DisplayAlerts from '@/Components/Display/DisplayAlerts.vue';
import OnScreenKeyboard from '@/Components/Display/OnScreenKeyboard.vue';
import { useScrollStop } from '@/lib/scrollStop.js';
import TvInputHost from '@/Components/Display/TvInputHost.vue';
import RemoteButtons from '@/Components/Shell/RemoteButtons.vue';
import ConnectionLine from '@/Components/Frame/ConnectionLine.vue';
import FrameSearch from '@/Components/Frame/FrameSearch.vue';
import ShortcutsCard from '@/Components/Frame/ShortcutsCard.vue';
import { SHORTCUTS_EVENT } from '@/lib/shortcuts.js';
// Lane V1 (W-0973): the voice contract of the page in front, derived from its labelled controls.
import PageVoice from '@/Components/Shell/PageVoice.vue';
import Player from '@/Components/Jarvis/Player.vue';
import { boxScreen } from '@/lib/boxScreen.js';
import DockHost from '@/Components/Shell/DockHost.vue';
import DemoSessionBanner from '@/Components/ShellV2/DemoSessionBanner.vue';
import EmergencyBanner from '@/Components/Shell/EmergencyBanner.vue';
import WhichBox from '@/Components/Node/WhichBox.vue';
import SchemaUpdateBanner from '@/Components/SchemaUpdateBanner.vue';
import SimulationBanner from '@/Components/Shell/SimulationBanner.vue';
import DemoDisplayBanner from '@/Components/Shell/DemoDisplayBanner.vue';
import PlaceRow from '@/Components/Community/PlaceRow.vue';
// BackgroundJobsWidget: hidden (operator ruling 2026-09-02). The background-jobs
// strip was built so play could continue while maps generate, but it saw little
// development and showed stale piles as live work. The component stays in
// resources/js/Components for the day it returns.
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CmdBar from '@/Components/ShellV2/CmdBar.vue';
import AssistantDrawer from '@/Components/Node/AssistantDrawer.vue';
import PhoneHandoff from '@/Components/Frame/PhoneHandoff.vue'; // Work row W-0922
import MenuNav from '@/Components/ShellV2/MenuNav.vue';
import TourBar from '@/Components/ShellV2/TourBar.vue';
// Lane F1 (the one frame): the five spaces, the account notice, the kiosk parts and the device controls.
import SpaceNav from '@/Components/Frame/SpaceNav.vue';
import AccountNotice from '@/Components/Frame/AccountNotice.vue';
import KioskHost from '@/Components/Frame/KioskHost.vue';
import TabGroupBar from '@/Components/Display/TabGroupBar.vue';
import DeviceControls from '@/Components/Jarvis/DeviceControls.vue';
import StatusCorner from '@/Components/Shell/StatusCorner.vue';
import PrivateMark from '@/Components/Shell/PrivateMark.vue';
import { OWN_TITLE_KEY } from '@/lib/frameTitle.js';
import { LEARN_FALLBACK_HREF, openLearnDrawer } from '@/lib/learnDrawer.js';
import { spaceById, spaceHome, spaceOfUrl, pathOf, initialsOf, OWN_PLACE_ROW_PAGES } from '@/lib/spaces.js';
import { useFrameNotices } from '@/lib/frameNotices.js';
import { useAssistant } from '@/composables/useAssistant';
// Lane F2: Messages opens from the header, so no button floats over the page.
import * as messenger from '@/lib/messengerStore.js';
// Setup flow S1.5 (W-0776): the 'Finish getting started' bar on every signed-in page.
import FinishStartedBar from '@/Components/Setup/FinishStartedBar.vue';
import { useCarVoice } from '@/Layouts/carVoice.js';
import { isBarForm, menuForm } from '@/Layouts/shellMenu.js';
import { pairedScreenTitle } from '@/Layouts/pairedScreen.js';
import { startDeviceMode, useDeviceMode } from '@/lib/deviceMode.js';
import { TALK_EVENT, startCarMotion, stopCarMotion, useCarMotion } from '@/lib/carMotion.js';
import { PAGES, PLAYER_NAV, SITEMAP } from '@/registry/surfaces.js';
import { startContinue } from '@/composables/useContinue';
import { LOCALES, persistLocale, setLocale } from '@/i18n/index.js';
import BackToFirstStart from '@/Components/FirstStart/BackToFirstStart.vue';
import { observePseudoDom, syncPseudoDom } from '@/lib/pseudoDom.js';
import { tail } from '@/lib/joinText.js';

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
/* Work row W-0925, the driving rule: a paired car screen follows the speed. While it moves the car
   pages show no typing field and no message body. A page presses the voice button with "car:talk". */
const { moving: carMoving } = useCarMotion();
const startMotion = () => startCarMotion({ car: carSession.value, ...(page.props.car?.motion ?? {}) });
const pressVoice = () => voice.talk();
onMounted(() => { startMotion(); window.addEventListener(TALK_EVENT, pressVoice); });
watch(() => [carSession.value, page.props.car?.motion?.source], startMotion);
onBeforeUnmount(() => { stopCarMotion(); window.removeEventListener(TALK_EVENT, pressVoice); });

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

/* Row W-1110: a page of words alone is a stop for the keyboard, so it scrolls with no pointer. */
const [mainEl, mainStop] = useScrollStop();
const mainClass = computed(() => ({
    'main--wide': props.variant === 'wide',
    'main--flush': props.variant === 'flush',
}));

/* --------------------------------------------------------------- identity */
const appName = computed(() => instance.value.name || t('app.name'));
/* A screen paired to this node names itself with the node: "Discovery, a screen of Voyager". */
/* Lane F2: the header shows the logo and the box name. The name of a paired screen is long, so it
   sits in the person menu (and the logo's title), never in the header row beside the page title. */
const pairedName = computed(() => pairedScreenTitle(page.props.pairedScreen, appName.value, t));
const headerName = computed(() => pairedName.value || appName.value);
const messagesOpen = messenger.panelOpen;
const messagesUnread = messenger.unreadTotal;

/* The person in the header (lane F1): the name and the initials from the shared `frame` prop.
   No role badge: a civic office shows in the Community space, under "Your offices". */
const person = computed(() => page.props.frame?.person ?? (user.value ? { name: user.value.display_name || user.value.name, initials: '' } : null));
const initials = computed(() => person.value?.initials || initialsOf(person.value?.name));

/* ----------------------------------------------------------------- spaces
   The space of this page from the one owner file. An address outside the frame reads as Me. */
const spaceId = computed(() => {
    const id = spaceOfUrl(page.url ?? '/');
    return id === 'none' ? 'me' : id;
});
const space = computed(() => spaceById(spaceId.value));
/* The page title: the title the page head claims (lib/frameTitle.js), else the registry row whose
   address is the longest match, else the space. */
const ownTitle = ref(null);
provide(OWN_TITLE_KEY, ownTitle);
const pageTitle = computed(() => {
    if (ownTitle.value?.title) return ownTitle.value.title;
    const here = pathOf(page.url ?? '/');
    let best = null;
    for (const row of PAGES) {
        if (!row.href || row.href.startsWith('tour:')) continue;
        const href = pathOf(row.href);
        const hit = here === href || (href !== '/' && here.startsWith(href + '/'));
        if (hit && (!best || href.length > pathOf(best.href).length)) best = row;
    }
    if (best) return t(best.labelKey, best.label);
    return space.value ? t(space.value.labelKey, space.value.label) : '';
});
/* The page name, for a page head whose page gives no title of its own (MePage, CivicPage, NodeFrame). */
provide('cga:page-title', pageTitle);
/* The place row shows on a Community page with a place, unless the page draws its own. */
const showPlaceRow = computed(() => !lean.value && spaceId.value === 'community' && !!jurisdiction.value?.current
    && !OWN_PLACE_ROW_PAGES.includes(page.component));
const atSpaceHome = computed(() => pathOf(page.url ?? '/') === pathOf(spaceHome(spaceId.value)));
function goBack() {
    if (typeof window !== 'undefined' && window.history.length > 1) window.history.back();
    else router.visit(spaceHome(spaceId.value));
}

/* The assistant button and the notices of the frame. */
const { isOpen: assistantOpen, toggle: toggleAssistant, listening: assistantListening } = useAssistant();
const { items: noticeItems, needs: noticeNeeds, refresh: refreshNotices } = useFrameNotices();
watch(() => page.url, () => { if (user.value) refreshNotices(); });
const unread = computed(() => noticeItems.value.filter((i) => !i.closed).length);
function onBell(ev) {
    if (ev.target.open) refreshNotices({ force: true });
}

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


/* ----------------------------------------------------------------- footer */
const footerInstance = computed(() => ({
    host: instance.value.host ?? (typeof window !== 'undefined' ? window.location.host : ''),
    authoritativeFor: instance.value.authoritativeFor ?? instance.value.name ?? noneWord(),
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

/* Lane F29-W1: on a narrow phone the header lets the bell, Demo and Learn give way so the page title
   keeps its line (frame.css). The person menu then holds them. A flyout of the command bar opens
   after this click has gone through, as the command bar closes its flyouts on an outside click. */
function closePersonMenu() {
    if (typeof document !== 'undefined') document.querySelector('.frame-person-menu[open]')?.removeAttribute('open');
}
function openLearnFromMenu() {
    closePersonMenu();
    setTimeout(() => { if (!openLearnDrawer()) router.visit(LEARN_FALLBACK_HREF); }, 0);
}
function openShortcutsFromMenu() {
    closePersonMenu();
    setTimeout(() => window.dispatchEvent(new CustomEvent(SHORTCUTS_EVENT)), 0);
}
function openDemoFromMenu() {
    closePersonMenu();
    setTimeout(() => { const d = document.getElementById('cmd-demo'); if (d) d.open = true; }, 0);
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
    if (user.value) refreshNotices();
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
         :class="{ 'app-shell--flush': variant === 'flush', 'app-shell--bar': menuIsBar, 'app-shell--rail': !menuIsBar, 'app-shell--lean': lean, 'app-shell--frame': !lean && !!user, ['app-shell--sp-' + spaceId]: !lean }">
        <a class="skip-link" href="#main">{{ t('app.skip') }}</a>

        <!-- Persistent polite live region (WCAG 4.1.3); written via useAnnounce(). -->
        <div id="cga-live" class="visually-hidden" role="status" aria-live="polite"></div>

        <header v-if="!lean" class="app-header frame-head">
            <div class="hdr-row" :class="{ 'hdr-row--guest': !user }">
                <button v-if="!atSpaceHome" type="button" class="frame-icon-btn frame-back" :aria-label="t('c_frame.back')" :title="t('c_frame.back')" @click="goBack">
                    <Icon name="arrow-left" size="sm" />
                </button>

                <a class="wordmark" href="/workspace" :aria-label="headerName" :title="headerName">
                    <StatecraftLogo class="frame-logo" />
                    <span class="frame-boxname">{{ appName }}</span>
                </a>

                <!-- Where the person is: the space and the page. -->
                <div v-if="space" class="frame-crumb" :class="'sp-' + spaceId">
                    <span class="frame-mk" aria-hidden="true"><Icon :name="space.icon" size="sm" /></span>
                    <span class="frame-where">
                        <span class="frame-space-name">{{ t(space.labelKey, space.label) }}</span>
                        <span class="frame-page-name" :title="pageTitle">{{ pageTitle }}</span>
                    </span>
                </div>

                <!-- The place chain is in the page, below the notices, never in the header. -->

                <span class="header-spacer"></span>

                <div class="frame-tools">
                    <!-- Learn and Demo. The menu is the space navigation. -->
                    <CmdBar
                        :menu="false"
                        :roles="roles"
                        :current-nav-id="currentNavId"
                        :demo="demoOn"
                        :impersonating="impersonatingUser"
                        :real-user="realUser"
                        :setup-incomplete="setupIncomplete"
                    />

                    <!-- Fleet 7 (W-0500): which box serves this page. It asks the node only when opened. -->
                    <WhichBox v-if="spaceId === 'box'" />

                    <template v-if="user">
                        <!-- Work row W-0922: on a TV or a tablet, continue the page in front on the person's own phone. -->
                        <PhoneHandoff />
                        <!-- Work row W-0930: the search of the frame: pages, bills, cases, organizations and places. -->
                        <FrameSearch />
                        <!-- The notifications: the latest from the notifier, and the accounts that need the person. -->
                        <details class="popover frame-bell" @toggle="onBell">
                            <summary class="frame-icon-btn" :aria-label="t('c_frame.bell')" :title="t('c_frame.bell')">
                                <Icon name="bell" size="sm" />
                                <span v-if="unread + noticeNeeds > 0" class="frame-dot">{{ unread + noticeNeeds }}</span>
                            </summary>
                            <div class="popover-panel frame-bell-panel">
                                <p class="eyebrow">{{ t('c_frame.bell') }}</p>
                                <Link v-if="noticeNeeds > 0" href="/keys" class="frame-bell-needs">
                                    <Icon name="alert-triangle" size="sm" />
                                    <span>{{ t('c_frame.bell_needs', { n: noticeNeeds }) }}</span>
                                </Link>
                                <ul v-if="noticeItems.length" class="frame-bell-list">
                                    <li v-for="item in noticeItems" :key="item.id" :class="{ 'is-closed': item.closed }">
                                        <span class="frame-bell-title">{{ item.title }}</span>
                                    </li>
                                </ul>
                                <p v-else-if="noticeNeeds === 0" class="citation">{{ t('c_frame.bell_empty') }}</p>
                                <Link href="/settings/notifier" class="btn btn--ghost btn--sm">{{ t('c_frame.bell_all') }}</Link>
                            </div>
                        </details>

                        <!-- Messages: the conversations and the call window open from the frame, never from a button over the page. -->
                        <button type="button" class="frame-icon-btn frame-messages" :aria-pressed="messagesOpen" :aria-label="t('c_frame.messages')" :title="t('c_frame.messages')" @click="messenger.togglePanel()">
                            <Icon name="message-square" size="sm" />
                            <span v-if="messagesUnread > 0" class="frame-dot">{{ messagesUnread }}</span>
                        </button>

                        <!-- Accounts and keys: every outside account and key in one place. -->
                        <Link href="/keys" class="frame-icon-btn frame-keys" :aria-label="t('c_frame.pg_keys')" :title="t('c_frame.pg_keys')"
                              :aria-current="pathOf(page.url ?? '/') === '/keys' ? 'page' : undefined">
                            <Icon name="key" size="sm" />
                        </Link>

                        <!-- The assistant: opens the drawer on every page. -->
                        <button type="button" class="frame-icon-btn frame-orb" :data-state="assistantListening ? 'listening' : null"
                                :aria-pressed="assistantOpen" :aria-label="t('c_frame.assistant')" :title="t('c_frame.assistant')" @click="toggleAssistant">
                            <span class="frame-ring" aria-hidden="true"></span>
                            <Icon name="sparkles" size="sm" />
                        </button>

                        <PrivateMark />

                        <!-- The screen of a box: microphone, sound, network, date and time, as the corner of a desktop. -->
                        <StatusCorner v-if="boxScreen() !== null" />

                        <!-- The person: name and initials. No role. -->
                        <details class="popover frame-person-menu">
                            <summary class="frame-person" :title="t('header.persona')">
                                <span class="avatar" aria-hidden="true">{{ initials }}</span>
                                <span class="frame-pname">{{ person?.name }}</span>
                                <!-- On a phone the messages and the bell are in this menu, so what waits shows here (W-0548). -->
                                <span v-if="messagesUnread + unread + noticeNeeds > 0" class="frame-dot frame-narrow-dot">{{ messagesUnread + unread + noticeNeeds }}</span>
                            </summary>
                            <div class="popover-panel">
                                <span class="eyebrow">{{ person?.name }}</span>
                                <p v-if="pairedName" class="citation frame-paired" data-paired-screen>
                                    {{ pairedName }}
                                </p>
                                <p v-if="user.email" class="citation" style="margin-block: var(--space-1) var(--space-2)">
                                    {{ user.email }}
                                </p>
                                <label class="frame-lang">
                                    <Icon name="languages" size="sm" />
                                    <span>{{ t('header.language') }}</span>
                                    <select class="select" :value="locale" @change="onLocaleChange">
                                        <option v-for="l in LOCALES" :key="l.code" :value="l.code">{{ l.name }}</option>
                                        <option v-if="locale === 'en-XA'" value="en-XA" data-no-i18n>Pseudo (en-XA)</option>
                                    </select>
                                </label>
                                <DeviceControls v-if="page.props.roomControls" />
                                <!-- The mode of a shared display (Jarvis/ModeChip) is drawn here, not over the page. -->
                                <div id="frame-mode-slot" class="frame-mode-slot"></div>
                                <Btn as="a" href="/settings" variant="ghost" size="sm" style="inline-size: 100%; justify-content: flex-start" icon="sliders">
                                    {{ t('c_gap_shell_operator.app_shell_v2.settings', 'Settings') }}
                                </Btn>
                                <Btn variant="ghost" size="sm" style="inline-size: 100%; justify-content: flex-start" icon="message-square" @click="messenger.togglePanel()">
                                    {{ t('c_frame.messages') }}<template v-if="messagesUnread > 0"> ({{ messagesUnread }})</template>
                                </Btn>
                                <Btn as="a" href="/keys" variant="ghost" size="sm" style="inline-size: 100%; justify-content: flex-start" icon="key">
                                    {{ t('c_frame.pg_keys') }}
                                </Btn>
                                <!-- Work row W-0929: the help card that lists the keyboard shortcuts of the frame. -->
                                <Btn variant="ghost" size="sm" style="inline-size: 100%; justify-content: flex-start" icon="list-checks" data-shortcuts-help @click="openShortcutsFromMenu">
                                    {{ t('c_frame.sc_menu') }}
                                </Btn>
                                <!-- On a narrow phone these leave the header row (frame.css); here they stay in reach. -->
                                <Btn as="a" href="/settings/notifier" variant="ghost" size="sm" class="frame-narrow-only" style="inline-size: 100%; justify-content: flex-start" icon="bell">
                                    {{ t('c_frame.bell') }}<template v-if="unread + noticeNeeds > 0"> ({{ unread + noticeNeeds }})</template>
                                </Btn>
                                <Btn variant="ghost" size="sm" class="frame-narrow-only" style="inline-size: 100%; justify-content: flex-start" icon="graduation-cap" @click="openLearnFromMenu">
                                    {{ t('c_shell_components.cmd_bar.learn', 'Learn') }}
                                </Btn>
                                <Btn v-if="demoOn" variant="ghost" size="sm" class="frame-narrow-only" style="inline-size: 100%; justify-content: flex-start" icon="sliders" @click="openDemoFromMenu">
                                    {{ t('c_shell_components.cmd_bar.demo', 'Demo') }}
                                </Btn>
                                <Btn v-if="page.props.kiosk" as="a" href="/display" variant="ghost" size="sm" style="inline-size: 100%; justify-content: flex-start" icon="users">
                                    {{ t('c_personal.gst_switch') }}
                                </Btn>
                                <Btn variant="ghost" size="sm" style="inline-size: 100%; justify-content: flex-start" icon="log-out" @click="logout">
                                    {{ t('c_gap_shell_operator.app_shell_v2.log_out', 'Log out') }}
                                </Btn>
                            </div>
                        </details>
                    </template>
                    <!-- A guest: the language, Log in and Register. On a phone the language is a round button and the group goes under the title when the row is full (cga/frame.css). -->
                    <span v-else class="frame-guest">
                        <label class="frame-guest-lang" :title="t('header.language')">
                            <span class="visually-hidden">{{ t('header.language') }}</span>
                            <Icon name="languages" size="sm" />
                            <select class="select" :value="locale" @change="onLocaleChange">
                                <option v-for="l in LOCALES" :key="l.code" :value="l.code">{{ l.name }}</option>
                                <option v-if="locale === 'en-XA'" value="en-XA" data-no-i18n>Pseudo (en-XA)</option>
                            </select>
                        </label>
                        <!-- No guest badge (operator, 2026-08-04): "the fact that
                             there's a login and register just makes its point on
                             its own". -->
                        <Btn as="a" href="/login" variant="ghost" size="sm">{{ t('c_gap_shell_operator.app_shell_v2.log_in', 'Log in') }}</Btn>
                        <Btn as="a" href="/register" variant="primary" size="sm">{{ t('c_gap_shell_operator.app_shell_v2.register', 'Register') }}</Btn>
                    </span>
                </div>
            </div>

            <!-- the guided-tour strip rides the floating header (tour-as-a-mode) -->
            <TourBar />
            <!-- W-0740: the open apps of the person on a shared display. A long press on one gives Close. -->
            <TabGroupBar v-if="page.props.kiosk && user" />
        </header>

        <!-- Lane V1: every page in the shell takes voice commands by the names of its own controls. -->
        <PageVoice />
        <main id="main" ref="mainEl" class="main-content" :class="mainClass" :tabindex="mainStop ? 0 : undefined">
            <template v-if="!lean">
                <JarvisOverlay v-if="(page.props.jarvis || (boxScreen() !== null && page.props.auth?.user)) && !framed" />
                <!-- The display parts of a shared screen. The old screen bar was a second menu; the frame has one. -->
                <KioskHost v-if="page.props.jarvis" />
                <!-- The display shell: alerts on a display, and the on-screen keyboard on a TV kiosk only. -->
                <DisplayAlerts v-if="page.props.jarvis || page.props.auth?.user" />
                <OnScreenKeyboard v-if="page.props.kiosk" />
                <TvInputHost />
            </template>
            <Player />
            <RemoteButtons v-if="boxScreen() !== null" />
            <!-- Work row W-0928: no connection, and a send that did not reach the node. Shown in every device mode. -->
            <ConnectionLine />
            <!-- The notice slot: one notice at a time, the most urgent first (cga/frame.css). -->
            <div v-if="!lean" class="shell-banners frame-notice-slot" style="flex-shrink: 0">
                <EmergencyBanner :emergencies="activeEmergencies" />
                <SchemaUpdateBanner />
                <BackToFirstStart v-if="user" :url="page.url" />
                <AccountNotice v-if="user" />
                <FinishStartedBar v-if="user" :url="page.url" :person="String(user.id)" :space="spaceId" />
                <DemoSessionBanner />
                <SimulationBanner />
                <DemoDisplayBanner />
                <!-- The guest notice is a full-width banner on document
                     surfaces, but on a FLUSH tool surface it is pure cost
                     (rubric `guest-banner` = B). -->
                <Banner v-if="!user && surface && variant !== 'flush'"
                        tone="info" :title="t('c_gap_shell_operator.app_shell_v2.guest_title', 'You’re viewing as a guest')">
                    {{ t('c_gap_shell_operator.app_shell_v2.guest_public', 'These proceedings are public record (Art. II §2).') }}
                    <a :href="continueHref"><strong>{{ t('c_gap_shell_operator.app_shell_v2.guest_signup', 'Sign up to take part') }}</strong></a>{{ tail(t('c_gap_shell_operator.app_shell_v2.guest_after', 'and speak, vote, and stand for office once your residency is confirmed.')) }}
                </Banner>
            </div>

            <!-- The one place row of a Community page: planet first, the cosmic levels behind More. -->
            <PlaceRow v-if="showPlaceRow"
                      :current="jurisdiction.current"
                      :chain="jurisdiction.chain ?? [jurisdiction.current]"
                      :cosmic-prefix="jurisdiction.cosmicPrefix ?? ''"
                      :home="homeAway" />

            <slot />
        </main>

        <!-- BackgroundJobsWidget hidden (operator ruling 2026-09-02); see the script note. -->

        <template v-if="!lean">
            <AppFooter
                :collapse-on-mobile="compactFooter"
                :citation="surface?.citation ?? null"
                :instance="footerInstance"
                :audit-seq="auditSeq"
            />

            <DockHost header-launch />

            <!-- The assistant drawer: on every page, opened from the header. -->
            <AssistantDrawer />
            <!-- Work row W-0929: the keyboard shortcuts of the frame and their help card. -->
            <ShortcutsCard v-if="user" :setup-incomplete="setupIncomplete" />
        </template>

        <!-- Car mode: what the assistant heard and said, above the bar. -->
        <p v-if="showVoice && voiceShown && (voiceListening || (!carMoving && (voiceHeard || voiceReply))) && pagePath !== '/car'"
           class="shell-reply" role="status" :aria-label="t('c_personal.shm_reply')" @click="voiceShown = false">
            <template v-if="voiceListening">{{ (!carMoving && voiceHeard) || t('c_personal.dvs_car_listening') }}</template>
            <template v-else>{{ voiceReply }}</template>
        </p>

        <!-- The one navigation. The frame: the five spaces (a rail on a computer, a bar on a touch
             screen, a row on a TV). A paired car screen: the lean car bar. -->
        <div class="shell-dock">
            <SpaceNav v-if="!lean && user" :current="spaceId" :setup-incomplete="setupIncomplete" />
            <MenuNav placement="shell" v-else :omit-learn="!lean" :roles="roles" :current-nav-id="currentNavId" :setup-incomplete="setupIncomplete">
                <a v-if="navOut" class="shell-menu-item" :href="navOut" :target="navIsWeb ? '_blank' : undefined" rel="noopener noreferrer">
                    <span class="shell-menu-glyph" aria-hidden="true">➤</span>
                    <span class="shell-menu-lbl">{{ t('c_personal.dvs_car_navigation') }}</span>
                </a>
                <button v-if="showVoice" type="button" class="shell-menu-item shell-menu-voice" :aria-pressed="voiceListening" @click="voice.talk">
                    <span class="shell-menu-glyph" aria-hidden="true">●</span>
                    <span class="shell-menu-lbl">{{ voiceListening ? t('c_personal.dvs_car_voice_stop') : voiceSupported ? t('c_personal.dvs_car_voice') : t('c_personal.dvs_car_voice_type') }}</span>
                </button>
            </MenuNav>
        </div>
    </div>
</template>
