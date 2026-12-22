<script setup>
/**
 * Assistant/BallotCards — the ballot cards of the assistant (W-0602).
 *
 * A card shows the race and every choice in order. The person can move a choice up or down,
 * take one off, or add a name from the ballot. Nothing is cast before the person approves.
 * The choices are read from the node for this screen only. They are kept in this component's
 * memory and nowhere else: not in the stored thread and not in the browser's storage.
 * After the person approves, the card says only that the ballot was cast. A ranked ballot also
 * shows its receipt once, the same receipt the ballot page shows.
 *
 * A referendum card (ruling 2026-12-19, `voice-ballot-kinds`) shows the question and the yes or
 * no the person said. The person can change the choice on the card before they approve.
 *
 * A board chair card (W-0911) shows the board and the ranking in order, as a ranked ballot does.
 * It says one more thing: a board vote is public, so the ranking is published after the cast.
 */
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';

/* `turn` is the id of the newest line of the thread. When it changes, the waiting cards are read again. */
const props = defineProps({ turn: { type: String, default: '' } });
const { t } = useI18n();
const cards = ref([]);
const busy = ref(false);
const failed = ref('');
const done = ref(null); // { ok, text, receipt } of the card decided last on this screen
const adding = ref({}); // card id -> the id picked in the "add a name" list

/* A ranked card keeps an order: an election ballot and a board chair ballot. */
const ordered = card => card.kind === 'ranked' || card.kind === 'board_chair';
const head = card => (card.kind === 'board_chair' ? t('c_personal.blt_card_chair') : (ordered(card) ? t('c_personal.blt_card') : t('c_personal.blt_card_approval')));
const intro = card => (card.kind === 'board_chair' ? t('c_personal.blt_chair_intro') : (ordered(card) ? t('c_personal.blt_order_intro', { seats: card.race.seats }) : t('c_personal.blt_approval_intro')));
/* Each card gets its own lists to change. `others` holds the names not chosen yet. A card the person already changed keeps its changes. */
const hold = list => {
    cards.value = (list || []).map(c => cards.value.find(old => old.id === c.id && old.changed) || { ...c, choices: [...c.choices], others: [...c.others], changed: false });
};

async function post(path, body) {
    const { data } = await window.axios.post(`/assistant-ballot-cards${path}`, body ?? {});
    return data;
}
async function load() {
    try {
        const before = cards.value.map(c => c.id);
        hold((await post('')).cards);
        // A card that was not here before replaces the answer of the card decided last.
        if (cards.value.some(c => !before.includes(c.id))) done.value = null;
    } catch { /* No card shows. The assistant's words still tell the person what waits. */ }
}
function move(card, i, by) {
    const j = i + by;
    if (j < 0 || j >= card.choices.length) return;
    const [one] = card.choices.splice(i, 1);
    card.choices.splice(j, 0, one);
    card.changed = true;
}
function takeOff(card, i) {
    if (card.choices.length < 2) return;
    card.others.push(...card.choices.splice(i, 1));
    card.changed = true;
}
function add(card) {
    const at = card.others.findIndex(o => o.id === adding.value[card.id]);
    if (at < 0) return;
    card.choices.push(...card.others.splice(at, 1));
    adding.value[card.id] = '';
    card.changed = true;
}
async function decide(card, approve) {
    if (busy.value) return;
    busy.value = true; failed.value = '';
    try {
        // The order goes with the yes only when the person changed it on the card.
        const changed = card.kind === 'referendum' ? { choice: card.choice } : { rankings: card.choices.map(c => c.id) };
        const data = await post(`/${card.id}/${approve ? 'approve' : 'refuse'}`, approve && card.changed ? changed : {});
        done.value = approve ? { ok: data.ok, text: data.text, receipt: data.receipt || null } : { ok: true, text: t('c_personal.blt_refused'), receipt: null };
        hold(data.cards);
    } catch (e) {
        failed.value = e?.response?.data?.message || t('c_personal.blt_gone');
        hold(e?.response?.data?.cards);
    } finally { busy.value = false; }
}
onMounted(load);
watch(() => props.turn, load);
</script>

<template>
    <div class="ballot-cards">
        <section v-for="card in cards.filter(c => c.kind === 'referendum')" :key="card.id" class="ballot-card" :aria-label="t('c_personal.blt_card_referendum')">
            <p class="ballot-card-head">{{ t('c_personal.blt_card_referendum') }}</p>
            <p v-if="card.place" class="muted">{{ card.place }}</p>
            <strong>{{ card.race.label }}</strong>
            <fieldset class="ballot-card-choice">
                <legend>{{ t('c_personal.blt_referendum_intro') }}</legend>
                <label v-for="one in ['yes', 'no']" :key="one">
                    <input v-model="card.choice" type="radio" :name="'blt-ref-' + card.id" :value="one" :disabled="busy" @change="card.changed = true">
                    {{ one === 'yes' ? t('c_personal.blt_referendum_yes') : t('c_personal.blt_referendum_no') }}
                </label>
            </fieldset>
            <p class="muted">{{ t('c_personal.blt_kept') }}</p>
            <div class="ballot-card-row">
                <Btn variant="primary" size="sm" :disabled="busy" @click="decide(card, true)">{{ t('c_personal.blt_approve') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="busy" @click="decide(card, false)">{{ t('c_personal.blt_refuse') }}</Btn>
            </div>
        </section>
        <section v-for="card in cards.filter(c => c.kind !== 'referendum')" :key="card.id" class="ballot-card" :aria-label="head(card)">
            <p class="ballot-card-head">{{ head(card) }}</p>
            <strong>{{ card.race.label }}</strong>
            <p class="muted">{{ intro(card) }}</p>
            <p v-if="card.kind === 'board_chair'"><strong>{{ t('c_personal.blt_chair_public') }}</strong></p>
            <component :is="ordered(card) ? 'ol' : 'ul'" class="ballot-card-list">
                <li v-for="(c, i) in card.choices" :key="c.id">
                    <span class="ballot-card-name">{{ c.name || t('c_personal.blt_no_name') }}</span>
                    <span class="ballot-card-acts">
                        <Btn v-if="ordered(card)" variant="ghost" size="sm" :disabled="busy || i === 0" :aria-label="t('c_personal.blt_up', { name: c.name })" @click="move(card, i, -1)">{{ t('c_personal.blt_up_short') }}</Btn>
                        <Btn v-if="ordered(card)" variant="ghost" size="sm" :disabled="busy || i === card.choices.length - 1" :aria-label="t('c_personal.blt_down', { name: c.name })" @click="move(card, i, 1)">{{ t('c_personal.blt_down_short') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy || card.choices.length < 2" :aria-label="t('c_personal.blt_off', { name: c.name })" @click="takeOff(card, i)">{{ t('c_personal.blt_off_short') }}</Btn>
                    </span>
                </li>
            </component>
            <div v-if="card.others.length" class="ballot-card-add">
                <label :for="'blt-add-' + card.id">{{ t('c_personal.blt_add') }}</label>
                <select :id="'blt-add-' + card.id" v-model="adding[card.id]" :disabled="busy">
                    <option value="">{{ t('c_personal.blt_add_pick') }}</option>
                    <option v-for="o in card.others" :key="o.id" :value="o.id">{{ o.name }}</option>
                </select>
                <Btn variant="secondary" size="sm" :disabled="busy || !adding[card.id]" @click="add(card)">{{ t('c_personal.blt_add_do') }}</Btn>
            </div>
            <p class="muted">{{ t('c_personal.blt_kept') }}</p>
            <div class="ballot-card-row">
                <Btn variant="primary" size="sm" :disabled="busy" @click="decide(card, true)">{{ ordered(card) ? t('c_personal.blt_approve') : t('c_personal.blt_approve_approval') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="busy" @click="decide(card, false)">{{ t('c_personal.blt_refuse') }}</Btn>
            </div>
        </section>
        <p v-if="failed" class="field-error" role="alert">{{ failed }}</p>
        <section v-if="done" class="ballot-card" role="status">
            <p>{{ done.text }}</p>
            <template v-if="done.receipt">
                <p class="muted">{{ t('c_personal.blt_receipt_intro') }}</p>
                <p class="ballot-card-receipt"><span>{{ t('c_personal.blt_receipt_hash') }}</span> <code>{{ done.receipt.hash }}</code></p>
                <p class="ballot-card-receipt"><span>{{ t('c_personal.blt_receipt_salt') }}</span> <code>{{ done.receipt.salt }}</code></p>
            </template>
        </section>
    </div>
</template>

<style scoped>
.ballot-cards { display: flex; flex-direction: column; gap: .5rem; }
.ballot-card { padding: .5rem .6rem; border: 1px solid var(--gov-border); border-radius: var(--radius-sm); background: var(--gov-surface); display: flex; flex-direction: column; gap: .35rem; }
.ballot-card-head { font-size: var(--text-sm); font-weight: 600; }
.ballot-card-list { margin: 0; padding-inline-start: 1.4rem; display: flex; flex-direction: column; gap: .2rem; }
.ballot-card-list li { display: list-item; }
.ballot-card-name { overflow-wrap: anywhere; }
.ballot-card-acts { display: inline-flex; flex-wrap: wrap; gap: .2rem; margin-inline-start: .4rem; }
.ballot-card-add, .ballot-card-row { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
.ballot-card-choice { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .8rem; }
.ballot-card-choice legend { padding: 0; font-size: var(--text-sm); }
.ballot-card-receipt code { overflow-wrap: anywhere; font-size: var(--text-sm); }
</style>
