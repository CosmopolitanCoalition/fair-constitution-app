<script setup>
/**
 * Layouts/AppShell — the ported mockup chrome as the app's persistent Inertia
 * layout (DESIGN_frontend_port.md §C1). Registered as the DEFAULT layout in
 * app.js (`page.default.layout ??= AppShell`); pages opt out with
 * `defineOptions({ layout: null })` (auth) or override the variant/chrome via
 * a layout wrapper function.
 *
 * Grid: .app-shell → skip link · #cga-live · AppHeader · AppSidebar ·
 * main#main (banners region + page slot) · AppFooter · DevBar (dev only).
 *
 * Variants (main#main):
 *   default → constrained .main-content (56rem)
 *   wide    → .main--wide (96rem)
 *   flush   → .main--flush (no padding/max-width, flex column, overflow
 *             hidden — the Leaflet contract the map tools size against)
 *
 * Chrome modes:
 *   full    → header + sidebar + footer
 *   minimal → header + footer only (setup wizard pages pass this explicitly).
 *             NOTE: minimal is NOT forced pre-setup anymore — the design
 *             system's intent is the full constitutional sitemap visible from
 *             day one (unbuilt items render "Planned · Phase X"), and hiding
 *             the sidebar left the app un-navigable on instances that never
 *             clicked the final setup confirm (operator report 2026-06-14).
 *
 * Shared-prop consumption is DEFENSIVE: `jurisdiction`, `impersonation`,
 * `app.phasesLive` and `devBar` ship from a parallel work item — every read
 * has a null fallback so the shell renders before and after they land.
 */
import { computed, onBeforeUnmount, onMounted, provide, useId, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppHeader from '@/Components/Shell/AppHeader.vue';
import AppSidebar from '@/Components/Shell/AppSidebar.vue';
import AppFooter from '@/Components/Shell/AppFooter.vue';
import DockHost from '@/Components/Shell/DockHost.vue';
import DevBar from '@/Components/Shell/DevBar.vue';
import DevPersonaSwitcher from '@/Components/Shell/DevPersonaSwitcher.vue';
import EmergencyBanner from '@/Components/Shell/EmergencyBanner.vue';
import JurisdictionSwitcher from '@/Components/Shell/JurisdictionSwitcher.vue';
import SchemaUpdateBanner from '@/Components/SchemaUpdateBanner.vue';
import SimulationBanner from '@/Components/Shell/SimulationBanner.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CmdBar from '@/Components/ShellV2/CmdBar.vue';
import { NAV } from '@/Navigation/nav.js';
import { LOCALES, persistLocale, setLocale } from '@/i18n/index.js';

const props = defineProps({
    /** Main width contract: 'default' (56rem) | 'wide' (96rem) | 'flush'. */
    variant: {
        type: String,
        default: 'default',
        validator: (v) => ['default', 'wide', 'flush'].includes(v),
    },
    /** 'full' (header+sidebar+footer) | 'minimal' (header+footer — setup). */
    chrome: {
        type: String,
        default: 'full',
        validator: (v) => ['full', 'minimal'].includes(v),
    },
});

const page = usePage();
const { t, locale } = useI18n({ useScope: 'global' });

/* ------------------------------------------------------- shared props (defensive) */
const auth = computed(() => page.props.auth ?? {});
const user = computed(() => auth.value.user ?? null);
const roles = computed(() => auth.value.roles ?? ['R-00']);
const instance = computed(() => page.props.instance ?? {});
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
const impersonation = computed(() => page.props.impersonation ?? null);
const surface = computed(() => page.props.surface ?? null);
const phasesLive = computed(() => page.props.app?.phasesLive ?? ['A']);
/* FE-C1 (PHASE_C_DESIGN_frontend.md §A.8): active emergency powers whose
   area covers the viewer's association chain. Shared by
   HandleInertiaRequests when the C-EMERGENCY backend lands — defensive
   null fallback so the shell renders before and after. */
const activeEmergencies = computed(() => page.props.app?.activeEmergencies ?? []);

/* Guest "sign up to take part" CTA target — only shown on a content page (a public proceeding a
   visitor reached without a session). Carries the current URL so signup/login continues right back. */
const continueHref = computed(() => '/continue?to=' + encodeURIComponent(page.url ?? '/'));

/* Pages below (PageScaffold, AboutSurface consumers) can inject the surface
   without re-reading page props. */
provide('cga:surface', surface);
provide('cga:learn-target', '#learn-content-' + useId());

/* ------------------------------------------------------------------ chrome */
const minimal = computed(() => props.chrome === 'minimal');

/* The ported .app-shell grid reserves a 15rem sidebar column; in minimal
   chrome the sidebar is absent, so collapse to a single column (inline style
   — keeps cga/components.css byte-diffable against the mockups). */
const shellStyle = computed(() =>
    minimal.value
        ? {
              gridTemplateColumns: 'minmax(0, 1fr)',
              gridTemplateAreas: '"header" "main" "footer" "devbar"',
              gridTemplateRows: 'auto 1fr auto auto',
          }
        : undefined,
);

const mainClass = computed(() => ({
    'main--wide': props.variant === 'wide',
    'main--flush': props.variant === 'flush',
}));

/* --------------------------------------------------------------- identity */
const appName = computed(() => instance.value.name || t('app.name'));

const roleLabels = computed(() => ({
    'R-00': t('c_gap_shell_operator.app_shell.role_r00', 'Visitor'),
    'R-01': t('c_gap_shell_operator.app_shell.role_r01', 'Individual'),
    'R-02': t('c_gap_shell_operator.app_shell.role_r02', 'Resident'),
    'R-03': t('c_gap_shell_operator.app_shell.role_r03', 'Jurisdictionally Associated'),
    'R-04': t('c_gap_shell_operator.app_shell.role_r04', 'Voter'),
    'R-05': t('c_gap_shell_operator.app_shell.role_r05', 'Petitioner'),
}));

const highestRole = computed(() => {
    const sorted = [...roles.value].sort(
        (a, b) => (parseInt(a.slice(2), 10) || 0) - (parseInt(b.slice(2), 10) || 0),
    );
    const id = sorted[sorted.length - 1] ?? 'R-00';
    return { id, label: roleLabels.value[id] ?? id };
});

const initials = computed(() => {
    const name = user.value?.display_name || user.value?.name || '';
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0].toUpperCase())
        .join('');
});

/* ------------------------------------------------------------- navigation */
const currentNavId = computed(() => {
    if (surface.value?.nav) return surface.value.nav;
    /* URL-prefix fallback: longest nav href that prefixes the current path. */
    const path = (page.url ?? '/').split('?')[0];
    let best = null;
    let bestLen = -1;
    for (const section of NAV) {
        for (const item of section.items) {
            const href = item.href;
            const match = href === '/' ? path === '/' : path === href || path.startsWith(`${href}/`);
            if (match && href.length > bestLen) {
                best = item.id;
                bestLen = href.length;
            }
        }
    }
    return best;
});

function onSwitchJurisdiction(id) {
    /* Phase A: navigate to the jurisdiction's viewer page. The session
       view-context endpoint ships with the dev-impersonation work item. */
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
watch(locale, (code) => applyDir(code));

/* ---------------------------------------------------------------- dev bar */
// DevBar shows only when the WORLD is in sandbox game mode (or an
// impersonation is already active / an explicit devBar prop). No longer keyed
// on import.meta.env.DEV — that leaked the bar into every dev-server boot
// before the operator had chosen a mode.
const devBarOn = computed(
    () => page.props.devBar === true || impersonation.value?.active === true || instance.value.sandbox === true,
);
const impersonatingUser = computed(() =>
    impersonation.value?.active ? (user.value ? { name: user.value.display_name || user.value.name } : null) : null,
);
const realUser = computed(() => impersonation.value?.realUser ?? null);

const rtlFlipped = computed(
    () => typeof document !== 'undefined' && document.documentElement.dir === 'rtl',
);
function onRtlFlip(event) {
    if (typeof document === 'undefined') return;
    if (event.target.checked) {
        document.documentElement.dir = 'rtl';
    } else {
        applyDir(locale.value);
    }
}
const pseudoOn = computed(() => locale.value === 'en-XA');
function onPseudoToggle(event) {
    locale.value = event.target.checked ? 'en-XA' : 'en';
}

function logout() {
    router.post('/logout');
}

/* Header popovers (<details class="popover">): Escape closes + restores
   focus to the trigger; clicking outside closes — ported from shell.js. */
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
onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('click', onDocClick);
    applyDir(locale.value);
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('click', onDocClick);
});
</script>

<template>
    <div class="app-shell" :class="{ 'app-shell--flush': variant === 'flush' }" :style="shellStyle">
        <a class="skip-link" href="#main">{{ t('app.skip') }}</a>

        <!-- Persistent polite live region (WCAG 4.1.3); written via useAnnounce(). -->
        <div id="cga-live" class="visually-hidden" role="status" aria-live="polite"></div>

        <AppHeader :app-name="appName" home-href="/">
            <template #switcher>
                <JurisdictionSwitcher
                    v-if="jurisdiction?.current"
                    :current="jurisdiction.current"
                    :chain="jurisdiction.chain ?? [jurisdiction.current]"
                    :cosmic-prefix="jurisdiction.cosmicPrefix ?? ''"
                    @switch="onSwitchJurisdiction"
                />
            </template>

            <template #search>
                <form class="global-search" role="search" action="/jurisdictions" method="get">
                    <Icon name="search" size="sm" />
                    <input
                        type="search"
                        name="search"
                        :aria-label="`${t('header.search')} — ${t('nav.jurisdictions')}`"
                        :placeholder="t('header.search')"
                    />
                </form>
            </template>

            <template #actions>
                <details class="popover">
                    <summary :aria-label="t('header.notifications')">
                        <Icon name="bell" />
                    </summary>
                    <div class="popover-panel">
                        <span class="eyebrow">{{ t('header.notifications') }}</span>
                        <p>{{ t('common.notifications.empty') }}</p>
                    </div>
                </details>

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
                        <option v-if="pseudoOn" value="en-XA" data-no-i18n>Pseudo (en-XA)</option>
                    </select>
                </label>
            </template>

            <template #auth>
                <details v-if="user" class="popover">
                    <summary :title="t('header.persona')">
                        <span class="role-badge">
                            <span class="avatar" aria-hidden="true">{{ initials }}</span>
                            <span>{{ user.display_name || user.name }}</span>
                            <span class="citation">{{ highestRole.id }} · {{ highestRole.label }}</span>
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
                            {{ t('c_gap_shell_operator.app_shell.settings', 'Settings') }}
                        </Btn>
                        <Btn
                            variant="ghost"
                            size="sm"
                            style="inline-size: 100%; justify-content: flex-start"
                            icon="x"
                            @click="logout"
                        >
                            {{ t('c_gap_shell_operator.app_shell.log_out', 'Log out') }}
                        </Btn>
                    </div>
                </details>
                <!-- Login/Register only once setup is complete — during founding
                     there is no world to log into yet, so they'd be premature. -->
                <span v-else-if="instance.setupComplete !== false" class="cluster" style="gap: var(--space-2)">
                    <Btn as="a" href="/login" variant="ghost" size="sm">{{ t('c_gap_shell_operator.app_shell.log_in', 'Log in') }}</Btn>
                    <Btn as="a" href="/register" variant="primary" size="sm">{{ t('c_gap_shell_operator.app_shell.register', 'Register') }}</Btn>
                </span>
            </template>
        </AppHeader>

        <AppSidebar
            v-if="!minimal"
            :nav="NAV"
            :roles="roles"
            :current-nav-id="currentNavId"
            :phases-live="phasesLive"
            :sandbox="instance.sandbox === true"
        />

        <main id="main" class="main-content" :class="mainClass">
            <!-- Banners region: system-required alerts render on every chrome
                 mode, above the page content (the constitutional banners —
                 emergency powers etc. — mount here in their shipping phase). -->
            <div class="shell-banners" style="flex-shrink: 0">
                <SchemaUpdateBanner />
                <!-- Art. II §7 · CLK-03 — renders nothing when no power is
                     active; every page gets the banner for free. -->
                <SimulationBanner />
                <EmergencyBanner :emergencies="activeEmergencies" />
                <Banner v-if="!user && surface" tone="info" :title="t('c_gap_shell_operator.app_shell.guest_title', 'You’re viewing as a guest')">
                    {{ t('c_gap_shell_operator.app_shell.guest_public', 'These proceedings are public record (Art. II §2).') }}
                    <a :href="continueHref"><strong>{{ t('c_gap_shell_operator.app_shell.guest_signup', 'Sign up to take part') }}</strong></a> {{ t('c_gap_shell_operator.app_shell.guest_after', '— speak, vote, and stand for office once your residency is confirmed.') }}
                </Banner>
            </div>

            <slot />
        </main>

        <AppFooter
            :citation="surface?.citation ?? null"
            :instance="footerInstance"
            :audit-seq="auditSeq"
        />

        <DockHost />

        <CmdBar learn-only />

        <DevBar
            v-if="devBarOn"
            data-no-i18n
            :impersonating="impersonatingUser"
            :real-user="realUser"
        >
            <DevPersonaSwitcher :impersonating="impersonatingUser" />
            <span class="dev-control">
                Roles (derived): <span class="citation">{{ roles.join(' · ') }}</span>
            </span>
            <label class="dev-control">
                <input type="checkbox" :checked="rtlFlipped" @change="onRtlFlip" />
                {{ t('demo.rtl') }}
            </label>
            <label class="dev-control">
                <input type="checkbox" :checked="pseudoOn" @change="onPseudoToggle" />
                {{ t('demo.pseudo') }}
            </label>
        </DevBar>
    </div>
</template>

<style scoped>
/* Keep legacy footers and dev controls above the shared fixed Learn bar. */
.app-shell { padding-block-end: calc(var(--cmdbar-h) + var(--space-2)); }
.app-shell :deep(.dev-bar) { inset-block-end: calc(var(--cmdbar-h) + var(--space-2)); }
</style>
