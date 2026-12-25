<script setup>
/**
 * Connect/SignupStep (W-1120): the step "I have no account yet" of a guided setup. The person makes the
 * account at the provider in a new tab, and says who gets the credit when the provider pays one.
 *
 * The links, the receivers and every sentence beside a link come from the server
 * (App\Services\Integrations\SignupCredits). This page makes no address and records no click.
 * The sentences stand above the button and are always on the page. The choice is kept for the next time.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    /** ConnectGuideDesk::signup: text, name, href, says, receivers [{ key, label, href, paid, says, selected }], terms. */
    offer: { type: Object, required: true },
});
defineEmits(['next']);
const { t } = useI18n({ useScope: 'global' });

const receivers = computed(() => props.offer.receivers || []);
const chosen = ref(receivers.value.find((r) => r.selected)?.key ?? '');
/** What the button opens: the link of the chosen receiver, or the plain link of a service that pays nobody. */
const now = computed(() => receivers.value.find((r) => r.key === chosen.value) || { href: props.offer.href, paid: false, says: [] });
const kept = ref(''), failed = ref('');

let last = 0;
async function choose(key) {
    chosen.value = key; // the link and its sentences change at once
    kept.value = ''; failed.value = '';
    const mine = ++last;
    try {
        const r = await csrfFetch('/settings/sign-up-credits/choice', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ receiver: key }) }, t);
        if (!r.ok) throw new Error('refused');
        if (mine === last) kept.value = t('c_connectguide.credit_kept');
    } catch { if (mine === last) failed.value = t('c_connectguide.credit_not_kept'); }
}
</script>

<template>
    <p v-if="offer.text">{{ offer.text }}</p>
    <fieldset v-if="receivers.length" class="cg-receivers">
        <legend>{{ t('c_connectguide.credit_who', { name: offer.name }) }}</legend>
        <label v-for="r in receivers" :key="r.key" class="cg-receiver"><input type="radio" name="cg-credit" :value="r.key" :checked="r.key === chosen" @change="choose(r.key)"><span>{{ r.label }}</span></label>
    </fieldset>
    <p v-if="now.says.length" id="cg-credit-says" class="cg-says" :class="{ 'is-paid': now.paid }"><Icon name="info" size="sm" /><span>{{ now.says.join(' ') }}</span></p>
    <p v-if="kept" role="status">{{ kept }}</p>
    <p v-if="failed" role="alert">{{ failed }}</p>
    <div class="wz-actions">
        <a class="btn btn--secondary" :href="now.href" target="_blank" :rel="now.paid ? 'noopener noreferrer sponsored' : 'noopener noreferrer'" :aria-describedby="now.says.length ? 'cg-credit-says' : undefined">{{ t('c_connectguide.signup_open', { name: offer.name }) }}<Icon name="external-link" size="sm" /><span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
        <Btn variant="primary" @click="$emit('next')">{{ t('c_connectguide.signup_have') }}</Btn>
    </div>
    <p v-if="receivers.length" class="cg-more">
        <a href="/settings/sign-up-credits">{{ t('c_connectguide.credit_settings') }}</a>
        <a v-if="offer.terms" :href="offer.terms" target="_blank" rel="noopener noreferrer">{{ t('c_connectguide.credit_terms', { name: offer.name }) }}<span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
    </p>
</template>

<style scoped>
.cg-receivers { border: 0; margin: 0; padding: 0; min-inline-size: 0; display: grid; gap: var(--space-2); }
.cg-receivers legend { padding: 0; margin-block-end: var(--space-2); font-weight: 700; }
.cg-receiver { display: flex; gap: var(--space-3); align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-lg); cursor: pointer; overflow-wrap: anywhere; }
.cg-receiver:has(input:checked) { border-color: var(--gov-gold); box-shadow: inset 0 0 0 1px var(--gov-gold); }
.cg-receiver > span { display: block; min-inline-size: 0; }
.cg-receiver > span::first-letter { text-transform: uppercase; }
.cg-says { display: flex; gap: var(--space-2); align-items: flex-start; margin: 0; min-inline-size: 0; }
.cg-says.is-paid { padding: var(--space-3); border-inline-start: 4px solid var(--gov-gold); background: var(--gov-surface-2, var(--gov-surface)); }
.cg-more { display: flex; flex-wrap: wrap; column-gap: var(--space-4); margin: 0; font-size: var(--text-base); }
.cg-more a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); }
.btn { max-inline-size: 100%; white-space: normal; min-block-size: var(--frame-target, 2.75rem); }
</style>
