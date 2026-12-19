<script setup>
/**
 * Error — a missing, closed or failed page, in plain words (polish lane two). bootstrap/app.php
 * draws it for 403, 404, 500 and 503 on a page request; the status code stays. A signed-in person
 * sees it inside the frame with a way back to the home of the space the address belongs to. A
 * guest sees a plain page with the same words, a way home and the sign-in link. Both forms hold a
 * focused Go back control and a Home control.
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import DeviceShell from '@/Layouts/DeviceShell.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { spaceById, spaceHome, spaceOfUrl } from '@/lib/spaces.js';
import { goBack } from '@/lib/tvInput.js';

/* In the frame for a signed-in person; a bare page for a guest. */
defineOptions({ layout: (h, page) => (page?.props?.auth?.user ? h(DeviceShell, () => page) : page) });

const props = defineProps({
    status: { type: Number, default: 404 },
    /** A 403 may say who may open the page, in words for a person. */
    reason: { type: String, default: '' },
});
const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
const kind = computed(() => ({ 403: 'closed', 404: 'missing', 500: 'broken', 503: 'busy' })[props.status] || 'missing');
const ICON = { closed: 'lock', missing: 'map-pin', broken: 'alert-triangle', busy: 'clock' };
const space = computed(() => {
    const id = spaceOfUrl(page.url || '/');
    return id === 'none' ? 'me' : id;
});
const homeHref = computed(() => (signedIn.value ? spaceHome(space.value) : '/'));
const homeName = computed(() => {
    const sp = spaceById(space.value);
    return signedIn.value && sp ? t(sp.labelKey, sp.label) : '';
});
const title = computed(() => t('c_errorpage.' + kind.value + '_title'));
const reload = () => window.location.reload();
/* Go back has the focus when the page opens (lane E1): a person with only a remote presses OK to
   leave. The one owner of "go back" is goBack in lib/tvInput.js. */
const backBtn = ref(null);
const back = () => goBack(window);
onMounted(() => nextTick(() => backBtn.value?.focus()));
</script>

<template>
    <Head :title="title" />
    <div v-if="signedIn" class="frame-page err-page">
        <header class="frame-page-head">
            <div class="frame-ph-text">
                <h1 tabindex="-1">{{ title }}</h1>
                <p class="frame-intro">{{ t('c_errorpage.' + kind + '_body') }}</p>
            </div>
        </header>
        <section class="frame-card">
            <div class="frame-empty">
                <span class="frame-empty-art" aria-hidden="true"><Icon :name="ICON[kind]" /></span>
                <div>
                    <p v-if="kind === 'closed'">{{ reason || t('c_errorpage.closed_who') }}</p>
                    <p v-else-if="kind === 'missing'">{{ t('c_errorpage.missing_next') }}</p>
                    <p v-else>{{ t('c_errorpage.try_again_note') }}</p>
                    <div class="frame-card-foot err-actions">
                        <button ref="backBtn" type="button" class="btn btn--primary" data-error-back @click="back"><Icon name="arrow-left" size="sm" />{{ t('c_errorpage.go_back') }}</button>
                        <Link :href="homeHref" class="btn btn--secondary" data-error-home><Icon name="home" size="sm" />{{ homeName ? t('c_errorpage.back_to', { name: homeName }) : t('c_errorpage.back_home') }}</Link>
                        <button v-if="status >= 500" type="button" class="btn btn--secondary" @click="reload"><Icon name="refresh-cw" size="sm" />{{ t('c_errorpage.try_again') }}</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
    <main v-else id="main" class="err-guest">
        <div class="err-guest-card">
            <span class="err-guest-mark" aria-hidden="true"><Icon :name="ICON[kind]" /></span>
            <h1 tabindex="-1">{{ title }}</h1>
            <p>{{ t('c_errorpage.' + kind + '_body') }}</p>
            <p v-if="kind === 'closed'">{{ reason || t('c_errorpage.closed_who') }}</p>
            <p v-else-if="kind === 'missing'">{{ t('c_errorpage.missing_next') }}</p>
            <p v-else>{{ t('c_errorpage.try_again_note') }}</p>
            <div class="err-actions">
                <button ref="backBtn" type="button" class="btn btn--primary" data-error-back @click="back"><Icon name="arrow-left" size="sm" />{{ t('c_errorpage.go_back') }}</button>
                <a href="/" class="btn btn--secondary" data-error-home><Icon name="home" size="sm" />{{ t('c_errorpage.back_home') }}</a>
                <a v-if="status === 403 || status === 404" href="/login" class="btn btn--secondary">{{ t('c_errorpage.sign_in') }}</a>
                <button v-if="status >= 500" type="button" class="btn btn--secondary" @click="reload"><Icon name="refresh-cw" size="sm" />{{ t('c_errorpage.try_again') }}</button>
            </div>
        </div>
    </main>
</template>

<style scoped>
.err-actions { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.err-guest { min-block-size: 100dvh; display: grid; place-items: center; padding: var(--space-5); background: var(--gov-bg); color: var(--gov-fg); }
.err-guest-card { max-inline-size: 36rem; display: flex; flex-direction: column; gap: var(--space-3); padding: var(--space-6, 2rem); border: 1px solid var(--gov-border); border-radius: var(--radius-lg, 12px); background: var(--gov-surface); }
.err-guest-card h1 { margin: 0; font-size: var(--text-2xl); }
.err-guest-card p { margin: 0; }
.err-guest-mark { inline-size: 3rem; block-size: 3rem; display: grid; place-items: center; border-radius: 50%; background: var(--gov-surface-2, var(--gov-bg)); color: var(--gov-fg-muted); }
</style>
