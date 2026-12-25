<script setup>
/**
 * W-1114: the plan of a Discord server: what each role and each channel becomes here. The officer
 * changes a line, and the box answers with the new plan. Nothing is made until the officer presses
 * "Make this". The box refuses when the plan changed since it was shown.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({ plan: { type: Object, required: true }, busy: { type: Boolean, default: false } });
const emit = defineEmits(['choose', 'apply', 'close']);
const { t } = useI18n();
const sure = ref(false);
const nothing = computed(() => props.plan.ends + props.plan.makes.levels + props.plan.makes.groups + props.plan.makes.rooms === 0
    && ![...props.plan.roles, ...props.plan.channels].some((x) => x.state === 'links'));
const value = (x) => (x.to === 'skip' ? 'skip' : x.target_id ? `${x.to}:${x.target_id}` : `new_${x.to}`);
const roleChoices = computed(() => [['skip', t('c_outsocial.ds_skip')], ['new_group', t('c_outsocial.ds_new_group')], ['new_level', t('c_outsocial.ds_new_level')],
    ...props.plan.groups.map((g) => [`group:${g.id}`, t('c_outsocial.rm_group', { name: g.name })]), ...props.plan.levels.map((l) => [`level:${l.id}`, t('c_outsocial.rm_level', { name: l.name })])]);
const channelChoices = computed(() => [['skip', t('c_outsocial.ds_skip')], ['new_room', t('c_outsocial.ds_new_room')], ...props.plan.rooms.map((r) => [`room:${r.id}`, r.name])]);
function pick(what, x, v) {
    const [to, id] = v.split(':');
    emit('choose', { [what]: { [x.id]: { to, ...(id ? { id } : {}) } } });
}
const FOR = ['discord', 'members', 'officers', 'keep'];
const forWhom = (c, v) => emit('choose', { channels: { [c.id]: { to: c.target_id ? 'room' : 'new_room', ...(c.target_id ? { id: c.target_id } : { name: c.name }), for: v } } });
const CHIP = { new: 'info', links: 'info', linked: 'ok', ends: 'warn', left: 'muted' };
</script>

<template>
    <div class="so-plan">
        <p>{{ t('c_outsocial.ds_plan', { name: plan.server.name, levels: plan.makes.levels, groups: plan.makes.groups, rooms: plan.makes.rooms }) }}</p>
        <p v-if="plan.ends" class="frame-chip frame-chip--warn">{{ t('c_outsocial.ds_ends', { n: plan.ends }) }}</p>
        <div v-if="plan.problems.length" role="alert" class="field-error"><ul><li v-for="p in plan.problems" :key="p">{{ p }}</li></ul></div>
        <section v-for="part in [{ key: 'roles', rows: plan.roles, choices: roleChoices }, { key: 'channels', rows: plan.channels, choices: channelChoices }]" :key="part.key" :aria-label="t(`c_outsocial.ds_${part.key}`)">
            <h3>{{ t(`c_outsocial.ds_${part.key}`) }}</h3>
            <p v-if="!part.rows.length" class="muted">{{ t('c_outsocial.ds_nothing') }}</p>
            <ul class="frame-list">
                <li v-for="x in part.rows" :key="x.id" class="frame-row so-line">
                    <span class="frame-row-main"><span class="frame-row-t">{{ x.discord_name }}</span>
                        <span v-if="x.section || x.voice" class="frame-row-s">{{ [x.section, x.voice ? t('c_outsocial.ds_voice') : ''].filter(Boolean).join(' · ') }}</span>
                        <span v-if="part.key === 'channels' && x.to !== 'skip' && x.for === 'discord'" class="frame-row-s">{{ x.everyone ? t('c_outsocial.rm_members') : x.seen_by_names.length ? t('c_outsocial.ds_seen', { who: listText(x.seen_by_names) }) : t('c_outsocial.rm_officers') }}</span>
                        <span v-for="n in x.notes" :key="n" class="frame-row-s">{{ n }}</span></span>
                    <span class="so-picks">
                        <span class="frame-chip" :class="`frame-chip--${CHIP[x.state]}`">{{ t(`c_outsocial.ds_state_${x.state}`) }}</span>
                        <select class="select" :value="value(x)" :disabled="busy" :aria-label="t('c_outsocial.ds_becomes', { name: x.discord_name })" @change="pick(part.key, x, $event.target.value)"><option v-for="[v, label] in part.choices" :key="v" :value="v">{{ label }}</option></select>
                        <select v-if="part.key === 'channels' && x.to !== 'skip'" class="select" :value="x.for" :disabled="busy" :aria-label="t('c_outsocial.ds_for_whom', { name: x.discord_name })" @change="forWhom(x, $event.target.value)">
                            <option v-for="f in x.target_id ? FOR : FOR.slice(0, 3)" :key="f" :value="f">{{ t(`c_outsocial.ds_for_${f}`) }}</option></select>
                    </span>
                </li>
            </ul>
        </section>
        <label v-if="plan.ends" class="checkbox so-check"><input v-model="sure" type="checkbox"> <span>{{ t('c_outsocial.ds_sure', { n: plan.ends }) }}</span></label>
        <p v-if="nothing" class="muted">{{ t('c_outsocial.ds_all_linked') }}</p>
        <div class="frame-card-foot"><Btn variant="primary" :disabled="busy || plan.problems.length > 0 || (plan.ends > 0 && !sure)" @click="emit('apply', plan.stamp)">{{ t('c_outsocial.ds_apply') }}</Btn>
            <Btn variant="ghost" @click="emit('close')">{{ t('c_outsocial.close') }}</Btn></div>
    </div>
</template>

<style scoped>
.so-plan { display: grid; gap: var(--space-3); min-inline-size: 0; }
.so-plan :is(p, h3) { margin: 0; }
.so-line { flex-wrap: wrap; align-items: flex-start; }
.so-line .frame-row-main { flex: 1 1 14rem; gap: var(--space-1); }
.so-picks { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; min-inline-size: 0; }
.so-picks .select { inline-size: auto; max-inline-size: 100%; }
.so-check { display: flex; gap: var(--space-3); align-items: center; min-block-size: 2.75rem; }
</style>
