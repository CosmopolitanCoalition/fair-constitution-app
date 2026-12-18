<script setup>
/*
 * Lane S5: the way back to the first start. A page the first start opened (a "connect now" link
 * of the accounts step, an organization page) carries ?from=first-start. The mark is kept in this
 * tab (sessionStorage), so it also survives a sign-in round trip at an outside service. The first
 * start clears it when it opens again. Nothing else is stored.
 */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({ url: { type: String, default: '' } })
const { t } = useI18n()
const KEY = 'fs-return'
const marked = ref(false)

function read() {
    try {
        const here = new URL(props.url || window.location.href, window.location.origin)
        if (here.searchParams.get('from') === 'first-start') sessionStorage.setItem(KEY, '1')
        marked.value = sessionStorage.getItem(KEY) === '1' && !here.pathname.startsWith('/first-start')
    } catch {
        marked.value = false
    }
}
onMounted(read)
const show = computed(() => { read(); return marked.value })
</script>

<template>
    <div v-if="show" class="fs-return-bar" role="region" :aria-label="t('c_firststart.first_start_back', 'Back to getting started')">
        <a class="btn btn--primary" href="/first-start">{{ t('c_firststart.first_start_back', 'Back to getting started') }}</a>
    </div>
</template>

<style scoped>
.fs-return-bar { display: flex; justify-content: flex-end; padding: .5rem 1rem; border-bottom: 1px solid var(--gov-border); background: var(--gov-surface); }
</style>
