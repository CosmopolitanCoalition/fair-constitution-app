<script setup>
/**
 * Setup/SetupRow — the one compact setup row of the Me home (redesign polish).
 *
 * The Me home is for today: what is on now comes first, and setup is one row below it:
 * "Setup: 11 of 47 steps done · Continue". The count is the server's one count of setup progress
 * (GET /api/setup/steps, `progress`: the box half and the person half added together). The full list
 * of steps is the overview page (/setup/stage/all, Components/Setup/FinishCard with `all`).
 *
 * The row hides when every step is closed, when the person hides it on this device ("Hide", kept
 * per person), and while the About you notice of the frame shows on this page: the two never show
 * together (lib/finishStartedBar.js decides the notice; this row reads the same rule).
 */
import { computed, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { STEPS_URL, dismissed, noticeShows } from '@/lib/finishStartedBar.js';
import { setupRowTotals, setupRowHidden, rememberSetupRowHidden } from '@/lib/setupRow.js';

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const person = computed(() => String(page.props.auth?.user?.id ?? ''));
const answer = ref(null);
const hidden = ref(false);

onMounted(async () => {
    hidden.value = setupRowHidden(person.value);
    if (hidden.value) return;
    try {
        const r = await fetch(STEPS_URL, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) answer.value = await r.json();
    } catch { /* no row when the address does not answer; the overview page still lists every step */ }
});

const totals = computed(() => setupRowTotals(answer.value));
const aboutYou = computed(() => noticeShows(answer.value, page.url ?? '', 'me', dismissed(person.value)));
const show = computed(() => !hidden.value && totals.value.total > 0 && totals.value.done < totals.value.total && !aboutYou.value);
const continueHref = computed(() => answer.value?.continue || '/setup/stage/all');
function hide() { hidden.value = true; rememberSetupRowHidden(person.value); }
</script>

<template>
    <div v-if="show" class="setup-row frame-card" role="region" :aria-label="t('c_frame.setup_row_label')" data-setup-row>
        <span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span>
        <p class="setup-row-text">{{ t('c_frame.setup_row_text', { done: totals.done, total: totals.total }) }}</p>
        <Link :href="continueHref" class="btn btn--primary btn--sm">{{ t('c_frame.setup_row_continue') }}</Link>
        <Link href="/setup/stage/all" class="btn btn--ghost btn--sm">{{ t('c_frame.setup_row_all') }}</Link>
        <button type="button" class="btn btn--ghost btn--sm" @click="hide">{{ t('c_frame.setup_row_hide') }}</button>
    </div>
</template>

<style>
.setup-row { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); padding-block: var(--space-2); }
.setup-row-text { flex: 1 1 12rem; margin: 0; font-weight: 600; overflow-wrap: anywhere; }
</style>
