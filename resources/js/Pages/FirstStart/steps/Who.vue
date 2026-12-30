<script setup>
/* Lane S5, step "who": your name, are you the first person, the box name, how you sign in next time.
 * WhoStep (lane S4) makes the first person and owner through POST /first-start/who (OwnerAccount, the
 * one maker, which also gives the owner the answers of the earlier screens). After that the person
 * is signed in and the flow goes on as theirs. On a box that already has an owner, the person signs in. */
import { useI18n } from 'vue-i18n'
import WhoStep from '@/Components/FirstStart/WhoStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()

async function done(v) {
    if (v.has_owner) {
        window.location.assign('/login')
        return
    }
    props.flow.signIn()
    try {
        await props.flow.answer({ user_id: v.user_id, name: v.name, box_name: v.box_name, sign_in: v.sign_in,
            passkey_added: Boolean(v.passkey_added), placeholder_email: Boolean(v.placeholder_email) })
    } catch { /* the error line shows; the account exists */ }
    props.flow.next()
}
</script>

<template>
    <div v-if="flow.mine?.user_id" class="fs-recap">
        <h1 id="fs-h" class="fs-h" tabindex="-1">{{ t('c_firststart.who_done_title', { name: flow.mine.name }) }}</h1>
        <p v-if="flow.mine.box_name" class="fs-lede">{{ t('c_firststart.who_done_box', { box: flow.mine.box_name }) }}</p>
        <div class="fs-row"><button data-fs-next type="button" class="fs-btn fs-btn--primary" @click="flow.next()">{{ t('c_firststart.btn_next') }}</button></div>
    </div>
    <WhoStep v-else :has-owner="flow.signedIn ? true : null" :inside="flow.inside" @done="done" />
</template>
