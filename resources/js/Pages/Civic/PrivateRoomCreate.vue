<script setup>
/**
 * Civic/PrivateRoomCreate — the "New message" page (mockups/v3/groups/group-create.html contract):
 * name a conversation and start it. Direct or group, it is just a conversation — talk, files, voice,
 * and video.
 *
 * A DELIBERATE, SETTLED divergence from the mockup's @handle people-picker: identities are
 * pseudonymous and there is NO user directory to pick from, so you cannot add people by handle here.
 * You start the conversation, then bring people in with an invite LINK (the "Bring people in" step
 * on the inbox). This is the same, honest arrival mechanism every private room uses. There is also
 * no persisted DM-vs-group kind — one field (a name) creates the room either way.
 */
import { Link, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

// One field creates the room; store() lands back on the inbox with the invite-link share step open.
// Work row W-1077: the person may name one of their households for the room.
const props = defineProps({ households: { type: Array, default: () => [] } });
const form = useForm({ name: '', household_id: null });
function start() {
    form.post('/civic/rooms');
}

/* The path of a new conversation: name it, start it, share the link. */
const steps = [
    { key: 'name', label: t('c_civic_frame.rb_prc_step_name') },
    { key: 'start', label: t('c_civic_frame.rb_prc_step_start') },
    { key: 'share', label: t('c_civic_frame.rb_prc_step_share') },
];
</script>

<template>
    <CivicPage :title="t('places.message_new.title', 'New message')" :area="t('c_community.messages', 'Messages')">
        <template #intro>{{ t('places.message_new.intro', 'Message one person directly, or start a group with a few. Either way it is just a conversation: talk, files, voice, and video.') }}</template>

        <FrameCard :title="t('places.message_new.name_label', 'Name this conversation')">
            <div class="civ-scroll prc-steps"><CivicSteps :steps="steps" current="name" :label="t('places.message_new.title', 'New message')" /></div>
            <form class="civ-form" @submit.prevent="start">
                <Field
                    :label="t('places.message_new.name_label', 'Name this conversation')"
                    :hint="t('places.message_new.name_hint', 'A friendly label so you can find it later. Direct or group, one field starts it.')"
                    :error="form.errors.name"
                >
                    <template #control="{ id, invalid, describedBy }">
                        <input
                            :id="id"
                            v-model="form.name"
                            type="text"
                            class="field-input"
                            maxlength="200"
                            :placeholder="t('places.message_new.name_placeholder', 'e.g. Saturday crew, or a friend’s name for a direct message')"
                            :aria-invalid="invalid ? 'true' : undefined"
                            :aria-describedby="describedBy"
                        />
                    </template>
                </Field>

                <Field
                    v-if="props.households.length"
                    :label="t('places.message_new.household_label', 'Household of this room')"
                    :hint="t('places.message_new.household_hint', 'A room of a household uses the transcript service that household chose. Leave it empty for a room of your own.')"
                    :error="form.errors.household_id"
                >
                    <template #control="{ id, invalid, describedBy }">
                        <select :id="id" v-model="form.household_id" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                            <option :value="null">{{ t('places.message_new.household_none', 'No household') }}</option>
                            <option v-for="h in props.households" :key="h.id" :value="h.id">{{ h.name }}</option>
                        </select>
                    </template>
                </Field>

                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="form.processing || !form.name.trim()">
                        <Icon name="message-square" size="sm" /> {{ t('places.message_new.submit', 'Start the conversation') }}
                    </button>
                    <Link href="/civic/rooms" class="btn btn--ghost">{{ t('places.message_new.cancel', 'Cancel') }}</Link>
                </div>
            </form>
        </FrameCard>

        <FrameCard :title="t('places.message_new.note_link_title', 'You add people with a link, not by searching for them.')">
            <p class="civ-note">{{ t('places.message_new.note_link_body', 'Names here are pseudonymous and there is no directory to look anyone up in, so once the conversation exists, you share a private invite link and whoever opens it lands inside. Nobody can be added without a link they chose to open.') }}</p>
        </FrameCard>

        <FrameCard :title="t('places.message_new.note_temp_title', 'A group message is temporary and private.')">
            <p class="civ-note">
                {{ t('places.message_new.note_temp_body', 'It grants no governance power, and it is private like a ballot. Only the people in it can read it. When everyone leaves, it is gone. If a group wants to last, it can become an') }}
                <Link href="/organizations" class="prose-link">{{ t('places.message_new.organization', 'organization') }}</Link>{{ t('places.message_new.note_temp_tail', ', but it never has to.') }}
            </p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.prc-steps { margin-block-end: var(--space-4); }
</style>
