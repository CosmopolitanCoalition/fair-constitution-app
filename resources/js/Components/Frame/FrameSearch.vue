<script setup>
/**
 * Frame/FrameSearch — the search field of the frame (work row W-0930). It finds the pages of the
 * page registry and the items a person can read: bills, cases, organizations and places.
 *
 * Keyboard: type and press Enter for the search page, or step to a result with Tab. The shortcut
 * "/" puts the focus here (lib/shortcuts.js). TV: OK on the field opens the on-screen keyboard, and
 * its Enter sends the form. Voice: "search for ..." opens the search page with the words.
 */
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import SearchResults from '@/Components/Frame/SearchResults.vue';
import { SEARCH_EVENT, SEARCH_MAX, canSearch, liveSearch, loadSearch, resultRows, searchHref } from '@/lib/frameSearch.js';

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const box = ref(null);
const field = ref(null);
const q = ref('');
const results = ref(null);
const state = ref('short'); // short | loading | done | failed
const live = liveSearch({ load: words => loadSearch(words), show: (r, s) => { results.value = r; state.value = s; } });
watch(q, value => live.ask(value));

function go() {
    if (!canSearch(q.value)) return;
    live.stop();
    close();
    router.visit(searchHref(q.value));
}
function close() { box.value?.removeAttribute('open'); }
async function focusField() {
    if (!box.value) return;
    box.value.setAttribute('open', '');
    await nextTick();
    field.value?.focus();
    field.value?.select?.();
}
function onToggle() { if (box.value?.open) nextTick(() => field.value?.focus()); }
/* The shortcut and the menu ask for the field. The message is taken, so the sender knows a field is here. */
function onAsk(e) { e.preventDefault(); focusField(); }
onMounted(() => window.addEventListener(SEARCH_EVENT, onAsk));
onBeforeUnmount(() => { window.removeEventListener(SEARCH_EVENT, onAsk); live.stop(); });
watch(() => page.url, close);
</script>

<template>
    <details ref="box" class="popover frame-search" @toggle="onToggle">
        <summary class="frame-icon-btn" :aria-label="t('c_frame.search_open')" :title="t('c_frame.search_open')">
            <Icon name="search" size="sm" />
        </summary>
        <div class="popover-panel frame-search-panel">
            <form role="search" class="frame-search-form" @submit.prevent="go">
                <label class="frame-search-label" for="frame-search-input">{{ t('c_frame.search_label') }}</label>
                <div class="frame-search-row">
                    <input id="frame-search-input" ref="field" v-model="q" type="search" class="field-input" autocomplete="off" enterkeyhint="search" :maxlength="SEARCH_MAX">
                    <Btn type="submit" variant="primary" size="sm" :disabled="!canSearch(q)">{{ t('c_frame.search_go') }}</Btn>
                </div>
            </form>
            <p class="frame-search-status" role="status" aria-live="polite">
                <template v-if="state === 'loading'">{{ t('c_frame.search_loading') }}</template>
                <template v-else-if="state === 'failed'">{{ t('c_frame.search_failed') }}</template>
                <template v-else-if="state === 'done' && !resultRows(results).length">{{ t('c_frame.search_none', { q: results?.q ?? q }) }}</template>
                <template v-else-if="state === 'short'">{{ t('c_frame.search_hint') }}</template>
            </p>
            <SearchResults v-if="state === 'done'" :results="results" @picked="close" />
        </div>
    </details>
</template>
