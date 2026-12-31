import './bootstrap';
import { registerAppWorker } from './lib/installedApp.js';
import { createApp, h } from 'vue';
import { createInertiaApp, router, usePage } from '@inertiajs/vue3';
import { startPhoneApp } from './lib/phoneApp.js';
import { startScreenActs } from './lib/screenActs.js';
import { startBuildWatch } from './lib/buildWatch.js';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import DeviceShell from '@/Layouts/DeviceShell.vue';
import NavigationProgress from '@/Components/Shell/NavigationProgress.vue';
import BoxAway from '@/Components/Shell/BoxAway.vue';
import VolumeLevel from '@/Components/Shell/VolumeLevel.vue';
import PowerMenu from '@/Components/Shell/PowerMenu.vue';
import RootTvKeyboard from '@/Components/Display/RootTvKeyboard.vue';
import { i18n, loadLocale } from '@/i18n/index.js';
import { startAppearance, syncAppearance } from '@/composables/useAppearance.js';
import { showStartFailure } from '@/lib/startFailure.js';
import { setTranslator } from '@/lib/say.js';
import { startTimeStyle } from '@/lib/timeStyle.js';

/* The catalogs are fetched, not bundled (see i18n/index.js). Load English (the
   fallback) and the page's locale BEFORE the first paint so a French reader
   never sees a flash of English or of raw keys; a failed fetch is logged and
   the app mounts anyway. The initial locale is read from the Inertia root
   element, the same data-page createInertiaApp reads. */
function initialLocaleFromPage() {
    try {
        const page = JSON.parse(document.getElementById('app')?.dataset?.page ?? '{}');
        return page?.props?.locale || null;
    } catch {
        return null;
    }
}

// Modules that are not components read their words through lib/say.js.
setTranslator((...args) => i18n.global.t(...args));

startTimeStyle();
const bootLocale = initialLocaleFromPage();
registerAppWorker();
await Promise.all([loadLocale('en'), bootLocale && bootLocale !== 'en' ? loadLocale(bootLocale) : null]);

// A page that stays open (a room display, a car screen) reloads itself after a new build.
startBuildWatch();

createInertiaApp({
    // One accessible indicator handles both Inertia and ordinary page links.
    progress: false,
    resolve: async (name) => {
        const page = await resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue'));
        /* AppShellV2 — the v3 shell — is the DEFAULT persistent layout
           (V3_SYNTHESIS_PLAN §2 S1; the mockups are the spec, operator ruling
           2026-07-28). It is the only shell. Pages may override with a layout
           wrapper function or opt out entirely with
           `defineOptions({ layout: null })` — auth and setup pages do. A
           presence check (not `??=`) so an explicit `layout: null` keeps the
           page bare. */
        /* DeviceShell is AppShellV2 for every session but one: a screen paired
           with the car layout gets the car frame (W-0549). */
        if (!('layout' in page.default)) {
            page.default.layout = DeviceShell;
        }
        /* A page that names AppShellV2 gets the same frame. Two different frames would be built anew on the way
           from one page to the other, and the player in the frame would stop and start again (operator, 2026-12-31). */
        if (page.default.layout === AppShellV2) {
            page.default.layout = DeviceShell;
        }
        return page;
    },
    setup({ el, App, props, plugin }) {
        /* Chrome-only i18n (§C6): locale follows the shared `locale` prop on
           first paint; the header locale select switches it client-side. */
        const initialLocale = props.initialPage?.props?.locale;
        if (initialLocale && i18n.global.availableLocales.includes(initialLocale)) {
            i18n.global.locale.value = initialLocale;
        }

        /* The last part is the on-screen keyboard of a page with no frame on a television (W-0582). */
        createApp({ render: () => [h(NavigationProgress), h(App, props), h(BoxAway), h(VolumeLevel), h(PowerMenu), h(RootTvKeyboard)] })
            .use(plugin)
            .use(i18n)
            .mount(el);

        /* How the app looks (W-0583 theme, lane A0 contrast, colour scheme, text size,
           screen class). The server wrote the values on the root element before the
           first paint, and the inline script in app.blade.php added the copy this
           browser keeps. This keeps them right after that: a page change carries the
           `appearance` prop again, so sign-in, sign-out and a choice made on another
           device show with no reload. It also starts the device mode and TV focus. */
        startAppearance(props.initialPage?.props);
        router.on('success', (event) => syncAppearance(event.detail.page?.props));

        document.getElementById('initial-page-loading')?.remove();
        // The phone app (W-0548): the badge, a tapped notification and sign-out. The signed-in person is read from the page each time.
        const shown = usePage();
        startPhoneApp({ signedIn: () => Boolean(shown.props?.auth?.user), router });
        // Send to screen (W-0591): after the assistant answers "show a page", this screen opens the page.
        startScreenActs({ axios: window.axios, router });
    },
}).catch((error) => {
    // No part of the shell is there. The notice gets Go back (focused), Home and Refresh, and hears the Back key.
    showStartFailure(document.getElementById('initial-page-loading'), {
        failed: i18n.global.t('c_loading.start_failed'),
        back: i18n.global.t('c_loading.go_back'),
        home: i18n.global.t('c_loading.home'),
        refresh: i18n.global.t('c_loading.refresh'),
    });
    console.error('Unable to open the application', error);
});
