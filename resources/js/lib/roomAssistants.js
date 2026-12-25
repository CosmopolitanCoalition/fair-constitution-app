// W-1113, lane 4: the assistants of a private room, in the parts that need no screen.
import { listText } from '@/lib/listText.js';

const RUNS = Object.freeze({
    own_machine: 'c_assistants.room_runs_own_machine',
    own_account: 'c_assistants.room_runs_own_account',
    lent_household: 'c_assistants.room_runs_lent_household',
    lent_organization: 'c_assistants.room_runs_lent_organization',
    lent_operator: 'c_assistants.room_runs_lent_operator',
    this_box: 'c_assistants.room_runs_this_box',
});
const MODELS = Object.freeze({
    own_machine: 'c_assistants.room_model_own_machine',
    own_account: 'c_assistants.room_model_own_account',
    lent_household: 'c_assistants.room_model_lent_household',
    lent_organization: 'c_assistants.room_model_lent_organization',
    lent_operator: 'c_assistants.room_model_lent_operator',
    this_box: 'c_assistants.room_model_this_box',
});
const STATES = Object.freeze({
    ready: 'c_assistants.room_state_ready',
    gone: 'c_assistants.room_state_gone',
    person_left: 'c_assistants.room_state_person_left',
    no_model: 'c_assistants.room_state_no_model',
    changed: 'c_assistants.room_state_changed',
    waiting: 'c_assistants.room_state_waiting',
    limit: 'c_assistants.room_state_limit',
});

/** What the room is told about one assistant: who runs the model and how, where the messages go, what it looks up. */
export function roomTerms(seat, t) {
    const out = [];
    if (seat.runner && RUNS[seat.kind]) {
        out.push(t(RUNS[seat.kind], { runner: seat.runner, model: seat.model }));
        out.push(seat.host ? t('c_assistants.room_goes_host', { host: seat.host }) : t('c_assistants.room_goes_home'));
    }
    out.push(seat.tools.length ? t('c_assistants.room_tools', { tools: listText(seat.tools) }) : t('c_assistants.room_tools_none'));

    return out;
}

export const roomState = (state, t) => t(STATES[state] || STATES.gone);

/** The words of one model choice of the person who adds an assistant, with its public address. */
export function modelChoice(m, t) {
    const words = t(MODELS[m.kind] || MODELS.own_account, { model: m.model });

    return m.host ? `${words} (${m.host})` : words;
}

/** The message a person starts to write when they press "Ask <name>". What they wrote already stays. */
export function callOut(name, written) {
    const text = String(written || '');
    if (text.toLowerCase().includes(`@${name}`.toLowerCase())) return text;

    return `@${name} ${text}`;
}
