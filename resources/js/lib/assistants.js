// W-1113, lane 3: the parts of the Assistants page that need no screen.
//
// A conversation of a named, shared or saved assistant lives under /assistant-conversations. The
// conversation of the assistant button (the "main" one) has no assistant and lives under
// /conversations, whose messages carry the text in "body". These functions give the page one form.

/** The address of a conversation in the workspace API. */
export const threadPath = (main, id) => `${main ? '/conversations' : '/assistant-conversations'}/${id}`;

/** One answer of either address as the page holds it. */
export function asThread(main, out) {
    return {
        main,
        assistant: main ? null : out.assistant,
        conversation: main ? { id: out.data.id, title: out.data.title, can_talk: true, can_manage: true, started_by_me: true } : out.data,
        messages: asMessages(out.messages),
        older: !!out.older,
        meter: out.meter || null,
        brain: (main ? out.data.brain : out.brain) || '',
        directive: main ? out.data.role_text || '' : out.assistant?.directive || '',
    };
}

export const asMessages = (list) => (list || []).map((m) => ({ ...m, text: m.text ?? m.body ?? '' }));

/** The kind of owner, and the name line under an assistant. Empty for a personal one. */
export function ownerLine(owner, t) {
    if (!owner || owner.kind === 'person' || !owner.name) return '';
    const key = { household: 'c_assistants.owner_household', organization: 'c_assistants.owner_organization', community: 'c_assistants.owner_community' }[owner.kind];

    return key ? t(key, { name: owner.name }) : '';
}

/** The icon of a row: the one of its template, else the one of its owner. */
export function rowIcon(a, templates) {
    const of = (templates || []).find((x) => x.id === a?.template);
    if (of) return of.icon;

    return { household: 'home', organization: 'building', community: 'landmark' }[a?.owner?.kind] || (a?.name ? 'sparkles' : 'message-square');
}

/** The model choices of a shared assistant, in the words of the page. */
export function sharedBrainChoices(keys, t) {
    const named = { local: 'c_assistants.model_local', rules: 'c_assistants.model_rules', owner: 'c_assistants.model_owner' };

    return (keys || []).filter((k) => named[k]).map((k) => ({ key: k, label: t(named[k]) }));
}

/** The words of a group of people ("officers", "members"). */
export function groupLabel(group, t) {
    const named = { officers: 'c_assistants.group_officers', members: 'c_assistants.group_members', everyone: 'c_assistants.group_everyone', nobody: 'c_assistants.group_nobody' };

    return named[group] ? t(named[group]) : String(group || '');
}

/** The form of the setup panel for an assistant. "tools" is empty and "every" is true when it has no tool list. */
export const setupForm = (a, brain) => ({
    name: a.name || '', subject: a.subject || '', directive: a.directive || '',
    every: a.tool_groups === null || a.tool_groups === undefined, tools: [...(a.tool_groups || [])],
    brain: (brain === undefined ? a.brain : brain) || '', may_read: a.may_read, may_talk: a.may_talk,
});

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/** Only what the person changed goes to the box, so a value the box no longer offers stays as it is. */
export function setupChanges(a, form, brain) {
    const was = setupForm(a, brain);
    const out = {};
    for (const k of ['name', 'subject', 'directive']) if (form[k].trim() !== was[k]) out[k] = form[k].trim() || null;
    if (out.name === null) delete out.name;
    if (form.brain !== was.brain) out.brain = form.brain || null;
    const tools = (f) => (f.every ? null : [...f.tools].sort());
    if (!same(tools(form), tools(was))) out.tool_groups = form.every ? null : form.tools;
    if (a.owner?.kind !== 'person') for (const k of ['may_read', 'may_talk']) if (form[k] !== was[k]) out[k] = form[k];

    return out;
}

/** The share of the limit that a conversation fills, 0 to 100. */
export const meterShare = (m) => (m && m.limit_tokens ? Math.min(100, Math.round((m.size_tokens / m.limit_tokens) * 100)) : 0);
