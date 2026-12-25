<script setup>
/**
 * Setup/StepFrame (lane R5b) — one setup step of the checklist, in the pattern of the first start
 * inside the one frame. One question or one act per screen: the page head (Box setup as the eyebrow,
 * a link back to the checklist, then the one h1 and the lede), one card with the question, and the
 * nav row in the same place on every step: Back at the start, the checklist link, the main act at
 * the end. It works with a finger (large targets), a TV remote (arrows and Enter, a strong focus
 * ring) and a 360-wide phone (the nav wraps, nothing is cut off).
 *
 * Props: title (the h1), setup (SetupRun::props: back_url and the rehearsal mode), error.
 * Slots: default (the question), next (the main act: a submit button or a link), lede.
 */
import { computed } from 'vue';
import { claimFrameTitle } from '@/lib/frameTitle.js';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import '../../../css/cga/box-space.css';

const props = defineProps({
    title: { type: String, required: true },
    setup: { type: Object, default: null },
    error: { type: String, default: '' },
    /** The address of Back. Left out, the step's own back_url. */
    back: { type: String, default: null },
});
const { t } = useI18n({ useScope: 'global' });
claimFrameTitle(() => props.title);
const backUrl = computed(() => props.back ?? props.setup?.back_url ?? null);
const rehearsal = computed(() => props.setup?.mode === 'rehearsal');
const page = usePage();
/* The setup list links only from a step opened from it (/setup/walk, /setup/stage). The first run of a
   new box (/setup/personal) comes before the list exists for its owner. */
const fromList = computed(() => !rehearsal.value && /^\/setup\/(walk|stage)\//.test(page.url || ''));
</script>

<template>
    <Head :title="title" />
    <div class="frame-page bx-page st-page sp-box">
        <header class="frame-page-head">
            <div class="frame-ph-text">
                <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span><Link v-if="fromList" href="/spaces/box/setup">{{ t('c_frame.pg_box_setup') }}</Link><template v-else>{{ t('c_frame.pg_box_setup') }}</template></p>
                <h1>{{ title }}</h1>
                <p v-if="$slots.lede" class="frame-intro"><slot name="lede" /></p>
            </div>
        </header>
        <!-- No name of its own: the h1 names the step, and a second landmark with that name only repeats it. -->
        <section class="wz-card is-now st-card">
            <slot />
            <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
            <nav class="wz-actions st-nav" :aria-label="t('c_boxpages.st_nav')">
                <a v-if="backUrl" class="btn btn--ghost" :href="backUrl"><Icon name="chevron-left" size="sm" />{{ t('c_boxpages.st_back') }}</a>
                <Link v-if="fromList" href="/spaces/box/setup" class="btn btn--ghost">{{ t('c_boxpages.st_checklist') }}</Link>
                <span class="wz-grow"></span>
                <slot name="next" />
            </nav>
        </section>
    </div>
</template>
