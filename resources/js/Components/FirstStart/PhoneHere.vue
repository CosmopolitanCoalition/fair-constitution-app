<script setup>
/* "Go on with your phone": the QR code of the hand-over, with the same address as text (flows/handover.js,
 * App\Services\Flows\BoxClaim). It shows only while the box has a home-network address and this screen may
 * offer the run; else nothing shows. It holds no control, so the focus order of the screen stays as it is. */
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import QrCode from '@/Components/Sharing/QrCode.vue'
import { createOffer, offersPhone } from '@/flows/handover.js'
import { useDeviceMode } from '@/lib/deviceMode.js'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const { mode } = useDeviceMode()
const url = ref(null)
let timer = null, gone = false

onMounted(() => {
    if (!props.flow.offerPhone || props.flow.signedIn || !offersPhone(mode.value, window.location?.hostname)) return
    const offer = createOffer({ ask: props.flow.offerPhone, onUrl: (u) => { url.value = u } })
    const look = async () => {
        await offer.check()
        if (gone) return
        timer = setTimeout(look, 5000)
        // In a test under Node the pause never holds the process open. A browser has no unref.
        timer?.unref?.()
    }
    look()
})
onBeforeUnmount(() => { gone = true; clearTimeout(timer) })
</script>

<template>
    <section v-if="url" class="fs-phone" :aria-label="t('c_firststart.phone_title')" data-phone-here>
        <!-- secret: the words beside the code say how to scan it, and the address stands there once. -->
        <QrCode :value="url" secret :label="t('c_firststart.phone_qr_label')" size="8.5rem" />
        <div class="fs-phone-tx">
            <p class="fs-phone-t">{{ t('c_firststart.phone_title') }}</p>
            <p>{{ t('c_firststart.phone_how') }}</p>
            <p>{{ t('c_firststart.phone_type') }} <span class="fs-phone-url" dir="ltr">{{ url }}</span></p>
        </div>
    </section>
</template>

<style scoped>
.fs-phone { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; margin-block: 1rem; text-align: start; cursor: auto; }
.fs-phone-tx { flex: 1 1 16rem; max-width: 26rem; }
.fs-phone-tx p { margin: 0 0 .35rem; font-size: 1rem; line-height: 1.4; }
.fs-phone-tx .fs-phone-t { font-weight: 700; font-size: 1.125rem; }
.fs-phone-url { font-weight: 700; overflow-wrap: anywhere; user-select: all; }
:root[data-screen='tv'] .fs-phone-tx p { font-size: 1.375rem; }
</style>
