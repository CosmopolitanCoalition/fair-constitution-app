<script setup>
/**
 * Lane which-box (W-0500, W-0550). A small indicator for the shell. It shows which box serves
 * this page and, when the page shows data from a linked node, which node that is. The person
 * opens it to see the boxes that answer, pick another one or let the app choose. The pick is
 * kept in this browser only, so each device keeps its own pick.
 *
 * The list, the order, the fallback and the saved pick come from useNearestBox. The indicator
 * asks the node for the list only when the person opens it and the saved list is empty or old.
 */
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useNearestBox } from '@/composables/useNearestBox';
import { indicator, needsRefresh, openHref } from '@/lib/whichBox.js';

const page = usePage();
const { t } = useI18n();
const personId = page.props.auth?.user?.id || null;
const box = useNearestBox(personId);
const open = ref(false);
const error = ref('');

const view = computed(() => indicator(box.state.value, page.props.node_source || null));
const boxName = b => b?.name || (b?.tier === 'this_box' ? t('c_personal.wbx_this_box') : t('c_personal.wbx_unnamed'));
const label = computed(() => (view.value.onThisBox ? (view.value.thisBox?.name || t('c_personal.wbx_this_box')) : boxName(view.value.box)));
const here = () => (typeof window !== 'undefined' ? window.location : null);
const elsewhere = computed(() => (view.value.onThisBox ? null : openHref(view.value.box, here())));
const timing = b => box.state.value.timings[b.server_id];

async function toggle() {
    open.value = !open.value;
    if (!open.value || !personId || !needsRefresh(box.state.value)) return;
    error.value = '';
    try {
        await box.refresh();
        await box.measureAll();
    } catch { error.value = t('c_personal.wbx_list_failed'); }
}
</script>

<template>
    <div v-if="personId || view.source || view.missing" class="which-box">
        <button type="button" class="which-box__chip" :aria-expanded="open ? 'true' : 'false'" aria-controls="which-box-panel" @click="toggle">
            <span>{{ t('c_personal.wbx_served_by', { box: label }) }}</span>
            <span v-if="view.source" class="which-box__data">{{ t('c_personal.wbx_data_from', { node: view.source.name }) }}</span>
            <span v-else-if="view.missing" class="which-box__data">{{ t('c_personal.wbx_data_missing') }}</span>
        </button>
        <div v-if="open" id="which-box-panel" class="which-box__panel" role="region" :aria-label="t('c_personal.wbx_panel_label')">
            <p v-if="view.source" class="muted">{{ t('c_personal.wbx_source_note', { node: view.source.name }) }}</p>
            <p v-if="view.pickFailed" role="status" class="muted">{{ t('c_personal.wbx_pick_failed') }}</p>
            <p v-if="error" role="alert" class="muted">{{ error }}</p>
            <template v-if="personId">
                <p v-if="box.busy.value" class="muted">{{ t('c_personal.wbx_measuring') }}</p>
                <p v-else-if="view.ordered.length === 0" class="muted">{{ t('c_personal.wbx_list_empty') }}</p>
                <ul class="which-box__list">
                    <li v-for="b in view.ordered" :key="b.server_id">
                        <span>
                            <strong>{{ boxName(b) }}</strong>
                            <span v-if="view.box?.server_id === b.server_id" class="settings-pill">{{ t('c_personal.wbx_in_use') }}</span>
                            <small v-if="timing(b)?.failed" class="muted"> {{ t('c_personal.wbx_no_answer') }}</small>
                            <small v-else-if="timing(b)" class="muted"> {{ t('c_personal.wbx_answer_ms', { ms: timing(b).ms }) }}</small>
                        </span>
                        <button v-if="box.state.value.pick !== b.server_id" type="button" class="btn btn--secondary btn--sm" :disabled="timing(b)?.failed" @click="box.choose(b.server_id)">{{ t('c_personal.wbx_use_this') }}</button>
                    </li>
                </ul>
                <p class="cluster">
                    <button v-if="box.state.value.pick" type="button" class="btn btn--ghost btn--sm" @click="box.choose(null)">{{ t('c_personal.wbx_choose_for_me') }}</button>
                    <a v-if="elsewhere" :href="elsewhere" class="btn btn--secondary btn--sm">{{ t('c_personal.wbx_open_there', { box: label }) }}</a>
                    <a href="/settings/boxes">{{ t('c_personal.wbx_all_boxes') }}</a>
                </p>
                <p class="muted">{{ t('c_personal.wbx_device_note') }}</p>
            </template>
        </div>
    </div>
</template>

<style scoped>
/* The header decides when this chip shows (cga/frame.css, layer components). A display here has no layer and would win over
   every rule of the header, so there is none. */
.which-box { position: relative; font-size: var(--text-sm); }
.which-box__chip { display: inline-flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; padding: var(--space-1) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-md); background: var(--gov-surface); color: var(--gov-fg); cursor: pointer; }
.which-box__data { color: var(--gov-fg-muted); }
.which-box__panel { position: absolute; z-index: 40; inset-inline-end: 0; margin-block-start: var(--space-2); min-inline-size: min(22rem, 90vw); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface); display: grid; gap: var(--space-2); }
.which-box__list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2); }
.which-box__list li { display: flex; justify-content: space-between; align-items: center; gap: var(--space-2); }
</style>
