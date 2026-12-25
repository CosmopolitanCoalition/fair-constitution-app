<script setup>
/**
 * Lane which-box (W-0550). The notice a page shows when this box does not run the part the page
 * needs. The server fills `source` with App\Services\Node\PageSource.
 *
 * linked: the page shows data from a linked node. The notice names the node, says the data is a
 *         read-only copy, and names a node that did not answer.
 * none:   the notice names what is missing and where to turn it on or ask to join a node.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({ source: { type: Object, required: true } });
const { t } = useI18n();

const what = computed(() => t(`c_personal.ncp_feature_${props.source.feature}`));
const kit = computed(() => t(`c_personal.ncp_kit_${props.source.kit}`));
const answered = computed(() => (props.source.answers || []).filter(a => a.ok).map(a => a.name));
const silent = computed(() => (props.source.answers || []).filter(a => !a.ok));
// A refused answer and an answer that did not arrive get different words. A refused answer is never shown.
const refused = reason => ['signature', 'wrong_box', 'mismatch', 'stale', 'malformed', 'too_large'].includes(reason);
const from = computed(() => listText((answered.value.length ? answered.value : (props.source.nodes || []).map(n => n.name))));
const readAt = computed(() => (props.source.read_at ? lf.dateTime(new Date(props.source.read_at * 1000)) : null));

const why = computed(() => {
    const w = props.source.why;
    if (!props.source.signed_in) return t('c_personal.wbx_why_guest');
    if (w === 'not_built') return t('c_personal.wbx_why_not_built');
    if (w === 'no_read') return t('c_personal.wbx_why_no_read');
    if (w === 'kit_off') return t(props.source.can_switch_kits ? 'c_personal.wbx_why_kit_off_owner' : 'c_personal.wbx_why_kit_off', { kit: kit.value });
    return t('c_personal.wbx_why_no_node');
});
</script>

<template>
    <section class="node-source" :class="`node-source--${source.state}`" role="status" :aria-label="t('c_personal.wbx_notice_label')">
        <template v-if="source.state === 'linked'">
            <p><strong>{{ t('c_personal.wbx_linked_title', { what }) }}</strong></p>
            <p>{{ t('c_personal.wbx_linked_from', { node: from }) }}</p>
            <p class="muted">{{ t('c_personal.wbx_linked_read_only') }}<template v-if="readAt"> {{ t('c_personal.wbx_linked_read_at', { time: readAt }) }}</template></p>
            <p v-for="a in silent" :key="a.server_id" class="muted">
                {{ refused(a.reason) ? t('c_personal.wbx_node_refused', { node: a.name }) : t('c_personal.wbx_node_silent', { node: a.name }) }}
            </p>
        </template>
        <template v-else>
            <p><strong>{{ t('c_personal.wbx_none_title', { what }) }}</strong></p>
            <p>{{ why }}</p>
            <p class="node-source__links">
                <Link v-if="source.can_switch_kits && source.why === 'kit_off'" :href="source.places.kit">{{ t('c_personal.wbx_turn_on', { kit }) }}</Link>
                <Link v-if="source.signed_in" :href="source.places.join">{{ t('c_personal.wbx_ask_join') }}</Link>
                <Link v-if="source.signed_in" :href="source.places.map">{{ t('c_personal.wbx_see_map') }}</Link>
                <Link v-else href="/login">{{ t('c_personal.wbx_sign_in') }}</Link>
            </p>
        </template>
    </section>
</template>

<style scoped>
.node-source { display: grid; gap: var(--space-2); padding: var(--space-4); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface); }
.node-source p { margin: 0; }
.node-source--none { border-style: dashed; }
.node-source__links { display: flex; flex-wrap: wrap; gap: var(--space-4); }
</style>
