<script setup>
/*
 * Continue watching (W-0594). The films and long sound files the person began and did not finish,
 * the latest first. One press goes on from the kept position in the player of the display.
 * The list is the person's own. It is asked once when the card opens, and never in a loop.
 * With nobody signed in, the list comes from this device only.
 */
import { computed, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { forgetPosition, loadContinue, playItem } from '@/lib/player';
import { clockText } from '@/lib/playPosition';

const props = defineProps({ limit: { type: Number, default: 6 } });
const { t } = useI18n();
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
const items = ref([]);
const shown = computed(() => items.value.slice(0, props.limit));

const share = it => (it.length ? Math.min(100, Math.round((it.position / it.length) * 100)) : 0);
const where = it => (it.length ? t('c_personal.plf_at_of', { time: clockText(it.position), length: clockText(it.length) }) : t('c_personal.plf_at', { time: clockText(it.position) }));

function go(it) {
    playItem({ path: it.path, kind: it.kind, name: it.name, dir: false }, [], it.position);
}
async function remove(it) {
    items.value = items.value.filter(x => x.path !== it.path);
    await forgetPosition(it, signedIn.value);
}
onMounted(async () => { items.value = await loadContinue(signedIn.value); });
</script>

<template>
    <section v-if="shown.length" class="app-setting-card plf" aria-labelledby="plf-title">
        <h2 id="plf-title">{{ t('c_personal.plf_continue_title') }}</h2>
        <ul>
            <li v-for="it in shown" :key="it.path">
                <button type="button" class="plf-go" @click="go(it)">
                    <strong>{{ it.name }}</strong>
                    <span>{{ where(it) }}</span>
                    <progress v-if="it.length" :value="share(it)" max="100" :aria-label="t('c_personal.plf_progress', { n: share(it) })"></progress>
                </button>
                <button type="button" class="plf-drop" :aria-label="t('c_personal.plf_remove_named', { name: it.name })" @click="remove(it)">{{ t('c_personal.plf_remove') }}</button>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.plf ul { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); gap: 0.75rem; }
.plf li { display: flex; gap: 0.4rem; align-items: stretch; }
.plf-go { flex: 1; min-width: 0; min-height: 4rem; display: grid; gap: 0.2rem; padding: 0.6rem 0.8rem; text-align: start; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor);
    background: var(--gov-surface, Canvas); color: inherit; font: inherit; cursor: pointer; }
.plf-go strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.plf-go span { font-size: 0.9rem; opacity: 0.85; }
.plf-go progress { width: 100%; height: 0.4rem; }
.plf-drop { min-height: 2.75rem; padding: 0.3rem 0.7rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; font: inherit; cursor: pointer; }
.plf-go:hover, .plf-drop:hover { border-color: var(--gov-primary, currentColor); }
.plf-go:focus-visible, .plf-drop:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
</style>
