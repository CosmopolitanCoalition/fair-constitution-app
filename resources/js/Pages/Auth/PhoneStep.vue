<script setup>
/**
 * Work row W-1108. Auth/PhoneStep: the page of one connection step on a phone that a screen handed
 * over by a code (App\Http\Controllers\Auth\PhoneStepController). Standalone, no shell: this phone is
 * signed in for the one step and reaches nothing else (Http\Middleware\KeepPhoneStep).
 *
 * state  ask   the link of the code was opened: it says who is signed in here and for what; the person goes on
 *        open  the step waits: open the guide, or finish and sign out
 *        done  the connection is saved; the screen goes on by itself
 *        used  the link was used before, or is too old
 *        over  the time of the step ran out
 *        left  the person signed out on this phone
 * No key is typed or shown on this page.
 */
import { Head, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';

const props = defineProps({ state: { type: String, default: 'over' }, name: { type: String, default: null }, guide: { type: String, default: null }, person: { type: String, default: null }, go: { type: String, default: null } });
defineOptions({ layout: null });
const { t } = useI18n();
const form = useForm({});
const leave = () => form.post('/phone-step/leave');
const enter = () => form.post(props.go);
const inStep = () => props.state === 'open' || props.state === 'done';
// Only a path on this box opens.
const safe = (p) => typeof p === 'string' && p.startsWith('/') && !p.startsWith('//');
</script>

<template>
    <Head :title="t('c_connlist.ps_head')" />
    <main id="main" class="phone-step ndp">
        <div class="stack">
            <header>
                <h1>{{ t('c_connlist.ps_' + state + '_title', { name: name || '' }) }}</h1>
                <p class="page-intro" role="status">{{ t('c_connlist.ps_' + state + '_body', { person: person || '' }) }}</p>
            </header>
            <Card v-if="state === 'ask' && safe(go)" as="section">
                <Btn variant="primary" :disabled="form.processing" @click="enter">{{ t('c_connlist.ps_ask_btn') }}</Btn>
                <p class="phone-step-note">{{ t('c_connlist.ps_scope') }}</p>
            </Card>
            <Card v-if="inStep()" as="section">
                <div class="cluster">
                    <a v-if="safe(guide)" class="btn" :class="state === 'open' ? 'btn--primary' : 'btn--secondary'" :href="guide">{{ t(state === 'open' ? 'c_connlist.ps_open_btn' : 'c_connlist.ps_again_btn') }}</a>
                    <Btn :variant="state === 'done' ? 'primary' : 'secondary'" :disabled="form.processing" @click="leave">{{ t('c_connlist.ps_leave') }}</Btn>
                </div>
                <p class="phone-step-note">{{ t('c_connlist.ps_scope') }}</p>
            </Card>
        </div>
    </main>
</template>

<style scoped>
.phone-step { min-block-size: 100vh; max-inline-size: 30rem; margin-inline: auto; padding: var(--space-7) var(--space-4); }
.phone-step-note { margin-block: var(--space-4) 0; color: var(--gov-fg-muted); font-size: var(--text-sm); }
</style>
