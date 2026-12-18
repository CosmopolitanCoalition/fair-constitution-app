<script setup>
/**
 * Wizard/OwnerChoice (lane R5) — the first question of a connection wizard: who will own it.
 * One choice per card: me, a household, an organization or this box. A choice that this box
 * cannot hold is shown with the reason, never hidden and never a dead button. A choice that is
 * made on another page (an organization's account) is a link to that page.
 *
 * owners: [{ type, id, label, available, href, note }] from the server (ServicesController::ownerChoices
 * or the payment holders). note names the words c_boxspace.own_note_<note>.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { OWNER_ICON, OWNER_SPACE } from '@/lib/accountsKeys.js';

const model = defineModel({ type: String, default: '' });
defineProps({
    owners: { type: Array, required: true },
    label: { type: String, required: true },
});
const { t } = useI18n({ useScope: 'global' });
const keyOf = (o) => o.type + ':' + (o.id || '');
const word = (o) => (o.type === 'me' ? t('c_boxspace.own_me') : o.type === 'box' ? t('c_boxspace.own_box') : o.type === 'household' ? t('c_boxspace.own_household') : t('c_boxspace.own_organization'));
</script>

<template>
    <ul class="wz-owners" role="list" :aria-label="label">
        <li v-for="o in owners" :key="keyOf(o)">
            <Link v-if="o.available && o.href" :href="o.href" class="wz-owner" :class="'sp-' + OWNER_SPACE[o.type]">
                <span class="frame-mk" aria-hidden="true"><Icon :name="OWNER_ICON[o.type]" size="sm" /></span>
                <span class="wz-owner-text">
                    <strong>{{ o.label || word(o) }}</strong>
                    <small>{{ word(o) }} · {{ t('c_boxspace.own_note_' + o.note) }}</small>
                </span>
                <Icon name="arrow-right" size="sm" />
            </Link>
            <button v-else type="button" class="wz-owner" :class="'sp-' + OWNER_SPACE[o.type]" :disabled="!o.available"
                    :aria-pressed="o.available ? model === keyOf(o) : undefined" @click="model = keyOf(o)">
                <span class="frame-mk" aria-hidden="true"><Icon :name="OWNER_ICON[o.type]" size="sm" /></span>
                <span class="wz-owner-text">
                    <strong>{{ o.label || word(o) }}</strong>
                    <small>{{ o.label ? word(o) + ' · ' : '' }}{{ t('c_boxspace.own_note_' + o.note) }}</small>
                </span>
                <span v-if="model === keyOf(o)" class="wz-tick" aria-hidden="true">&#10003;</span>
            </button>
        </li>
    </ul>
</template>
