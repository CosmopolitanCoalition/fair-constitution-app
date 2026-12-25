<script setup>
/*
 * Lane GF7: a flow the box runs before any account belongs to the one device that started it
 * (App\Services\Flows\BoxClaim). This page is what any other device sees in the meantime. It shows
 * nothing of the run. It asks again by itself, so it opens the flow when the other screen is done
 * or has been away long enough.
 */
import { onBeforeUnmount, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'

defineOptions({ layout: null })
defineProps({ minutes: { type: Number, default: 10 } })

const { t } = useI18n()
let timer = null
const again = () => window.location.reload()

onMounted(() => {
    document.documentElement.classList.add('fs-on')
    timer = setInterval(() => { if (document.visibilityState !== 'hidden') again() }, 30000)
})
onBeforeUnmount(() => {
    document.documentElement.classList.remove('fs-on')
    clearInterval(timer)
})
</script>

<template>
    <Head :title="t('c_flow.held_title')" />
    <div class="fs fs-hero">
        <div class="fs-aura" aria-hidden="true" />
        <header class="fs-top">
            <div class="fs-brand"><StatecraftLogo /></div>
        </header>
        <div class="fs-stage-wrap">
            <!-- Lane F29-W5: the text may scroll on a small screen; the arrows of a remote and the keys stop on it. -->
            <main class="fs-stage" tabindex="0" aria-labelledby="fs-h">
                <section class="fs-screen" aria-labelledby="fs-h">
                    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ t('c_flow.held_title') }}</h1>
                    <p class="fs-lede">{{ t('c_flow.held_lede') }}</p>
                    <p class="fs-lede">{{ t('c_flow.held_wait', { n: minutes }) }}</p>
                </section>
            </main>
        </div>
        <footer class="fs-nav">
            <button type="button" class="fs-btn fs-btn--primary" @click="again">{{ t('c_flow.held_again') }}</button>
        </footer>
    </div>
</template>
