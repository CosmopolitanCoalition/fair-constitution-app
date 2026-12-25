<script setup>
/**
 * Mesh/AttentionList - W-1116. The one list of things that need attention. Each entry has a mark, a
 * word for how serious it is, one sentence that says what to do, and one link. The server writes the
 * sentences. An entry goes by itself when its cause goes.
 */
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { PAGE, toneLook } from '@/lib/meshStatus.js';

const props = defineProps({
    /** { entries: [{kind, tone, title, text, at, href}], count } */
    attention: { type: Object, required: true },
    /** True on the mesh page itself: a link to a part of that page then moves the page and does not load it again. */
    onPage: { type: Boolean, default: false },
});
const { t } = useI18n();
const fmt = useLocaleFormat();
const part = (href) => (props.onPage && href.startsWith(PAGE + '#') ? href.slice(PAGE.length) : null);
</script>

<template>
    <div class="mesh-attention">
        <p role="status" class="frame-row-s">{{ attention.count ? t('c_personal.mst_attention_count', { n: attention.count }) : '' }}</p>
        <EmptyState v-if="!attention.count" icon="check" :title="t('c_personal.mst_attention_none')" />
        <ul v-else class="frame-list" :aria-label="t('c_personal.mst_attention_title')">
            <li v-for="(e, i) in attention.entries" :key="`${e.kind}-${e.server_id}-${i}`" class="frame-row mesh-attention-row">
                <span class="frame-row-main">
                    <span class="frame-chip" :class="'frame-chip--' + toneLook(e.tone).tone"><Icon :name="toneLook(e.tone).icon" size="sm" />{{ t(toneLook(e.tone).key) }}</span>
                    <span class="frame-row-t" dir="auto">{{ e.title }}</span>
                    <span class="frame-row-s" dir="auto">{{ e.text }}</span>
                    <span v-if="e.at" class="frame-row-s">{{ t(`c_personal.mst_at_${['no_contact', 'certificate', 'domain', 'waiting', 'join'].includes(e.kind) ? e.kind : 'other'}`, { at: fmt.dateTime(new Date(e.at)) }) }}</span>
                </span>
                <a v-if="part(e.href)" :href="part(e.href)" class="btn btn--secondary btn--sm" :aria-label="t('c_personal.mst_open_named', { what: e.title })">{{ t('c_personal.mst_open') }}</a>
                <Link v-else :href="e.href" class="btn btn--secondary btn--sm" :aria-label="t('c_personal.mst_open_named', { what: e.title })">{{ t('c_personal.mst_open') }}</Link>
            </li>
        </ul>
        <p v-if="attention.count > attention.entries.length" class="frame-row-s">{{ t('c_personal.mst_attention_more', { n: attention.count - attention.entries.length }) }}</p>
    </div>
</template>

<style scoped>
.mesh-attention { display: grid; gap: var(--space-2); min-inline-size: 0; }
.mesh-attention-row { flex-wrap: wrap; align-items: flex-start; gap: var(--space-2); }
.mesh-attention-row .frame-row-main { display: grid; justify-items: start; gap: var(--space-1); flex: 1 1 14rem; min-inline-size: 0; overflow-wrap: anywhere; }
.mesh-attention-row .btn { min-block-size: var(--target-min, 2.75rem); }
</style>
