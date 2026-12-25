/* Lane guide-core: the state of the guided setup of one service, with no page and no words in it.

   One guide serves a person and an organization (App\Services\Integrations\ConnectGuideDesk). It is a
   row of full steps with one thing in each:
     owner      who will own it (only when there is a choice)
     ask        the one question that decides the steps after it (LinkedIn: the own profile, or a Page)
     need       what the person must have
     signup     the account at the provider, for a person who has none (only before the values are saved)
     provider   the numbered steps at the provider
     values     the values the person brings back; saving happens here
     uses       what an organization allows the account for
     sign_in    the sign-in at the provider
     choose     one choice from a list, for each thing the service needs
     test       one button and a plain answer
     done       what the person can do now

   A guide in two parts (a "save" on a provider step) has provider-2 and values-2 after the values: the box
   makes an address at the first save, and the provider needs that address.

   guide.kind says where the values go: nothing for a connected service, 'payments' for a payment provider of
   one holder, 'mailbox' for a stored mailbox password.

   The place is kept by its id, so the person comes back to the same step after the sign-in or on
   another day. No key is ever kept. */

const PART_2 = '-2';
/** An account of an organization has a name, its uses and its own addresses. Payments of an organization do not. */
export const isOrgAccount = (guide) => guide.owner?.type === 'organization' && guide.kind !== 'payments';
/** The fields and the provider steps of one part. */
export const partOf = (rows, step) => (rows || []).filter((r) => !!r.after === !!step?.after);
const secondSaved = (guide) => (guide.fields || []).every((f) => !f.after || f.kept || !!f.value);

/**
 * The guide for one answer to its first question. A step, a choice or a text that is for another answer goes.
 * Another answer than the saved one means another app at the provider: the values and the sign-in start again (`moved`).
 */
export function answered(guide, picks = {}) {
    const q = guide.ask;
    if (!q) return guide;
    const option = q.options.find((o) => o.value === (picks[q.field] || q.value)) || q.options[0];
    const mine = (x) => !x.for || x.for === option.value;
    const moved = !!guide.saved && option.value !== q.value;
    return {
        ...guide, ask: { ...q, answer: option.value },
        need: [...option.need, ...guide.need], provider_steps: guide.provider_steps.filter(mine), choose: guide.choose.filter(mine), done: [...option.done, ...guide.done],
        ...(moved ? { moved, secret_id: null, saved: false, signed_in: false, tested: false, fields: guide.fields.map((f) => ({ ...f, value: '', kept: false })) } : {}),
    };
}

/** The steps of this guide, in order. `owners` is the number of owners the person can choose from. */
export function guideSteps(guide, owners = 0) {
    const org = isOrgAccount(guide);
    const later = (rows) => (rows || []).some((r) => r.after);
    return [
        (guide.owner?.type || 'user') === 'user' && !guide.saved && !guide.moved && owners > 1 && { id: 'owner' },
        guide.ask && { id: 'ask' },
        (guide.need?.length || guide.note) && { id: 'need' },
        guide.signup && !guide.saved && !guide.moved && { id: 'signup' },
        guide.provider_steps?.length && { id: 'provider' },
        (guide.fields?.length || org) && { id: 'values' },
        later(guide.provider_steps) && { id: `provider${PART_2}`, after: true },
        later(guide.fields) && { id: `values${PART_2}`, after: true },
        org && guide.uses?.offered?.length > 1 && { id: 'uses' },
        guide.sign_in && { id: 'sign_in' },
        ...(guide.choose || []).map((c) => ({ id: `choose-${c.at}`, choice: c })),
        guide.testable && { id: 'test' },
        { id: 'done' },
    ].filter(Boolean).map((s) => ({ ...s, kind: s.id.split('-')[0] }));
}

/** Is this step finished? `ticks` are the ids of the steps the person passed on this device. */
export function stepDone(step, guide, ticks = []) {
    const ticked = ticks.includes(step.id);
    if (step.after) return (ticked && step.kind === 'provider') || (!!guide.saved && secondSaved(guide));
    switch (step.kind) {
        case 'owner': case 'ask': case 'need': case 'signup': case 'provider': return ticked || !!guide.saved;
        case 'values': return !!guide.saved;
        case 'uses': return ticked || (!!guide.saved && !!guide.signed_in);
        case 'sign_in': return !!guide.signed_in;
        // The service refused the chosen thing at the last test, so the choice is open again.
        case 'choose': return !step.choice.refused && (ticked || !!step.choice.value || (!step.choice.saves && !!guide.tested));
        case 'test': return ticked || !!guide.tested;
        default: return false;
    }
}

/** What must come before this step: '' (it can open), 'save', 'save_2' (the second part) or 'sign_in'. */
export function stepWaits(step, guide) {
    if (step.after) return guide.saved ? '' : 'save';
    if (!['uses', 'sign_in', 'choose', 'test', 'done'].includes(step.kind)) return '';
    if (!guide.saved) return 'save';
    if (!secondSaved(guide)) return 'save_2';
    return guide.sign_in && !guide.signed_in && ['choose', 'test', 'done'].includes(step.kind) ? 'sign_in' : '';
}

/** The place of the first step that is not finished. */
export function firstOpen(steps, guide, ticks = []) {
    const i = steps.findIndex((s) => !stepDone(s, guide, ticks));
    return i < 0 ? steps.length - 1 : i;
}

/**
 * The place to open. `asked` is a step the address names (?at=values); "choose" is the first choice.
 * `kept` is the step the person left. The sign-in leaves the page, so a finished sign-in opens the step after it.
 */
export function resumeAt(steps, guide, { asked = '', kept = '', ticks = [] } = {}) {
    const place = (id) => steps.findIndex((s) => s.id === id || (id === 'choose' && s.kind === 'choose'));
    const open = (i) => i >= 0 && stepWaits(steps[i], guide) === '';
    // A service with nothing to choose has its settings in its first question, or else in the values.
    const want = asked === 'choose' && place(asked) < 0 ? (place('ask') < 0 ? 'values' : 'ask') : asked;
    if (want && open(place(want))) return place(want);
    const at = place(kept);
    if (!kept || !open(at)) return firstOpen(steps, guide, ticks);
    return steps[at].id === 'sign_in' && guide.signed_in ? Math.min(at + 1, steps.length - 1) : at;
}

/** The choices that are kept as a setting and are not made yet, or that the service refused. The test and the last step name them. */
export const openChoices = (guide) => (guide.choose || []).filter((c) => c.saves && (c.refused || (!c.optional && !c.value)));

/** The name of the place in the browser store. An account that is not added yet has its own place. */
export const guideKey = (guide) => `cg_${guide.owner?.type || 'user'}_${guide.owner?.id || ''}_${guide.account?.id || guide.service}`;

/* The place and the ticks stay on this device. The plain values that are not saved yet stay in this tab.
   A key is left out. A browser with no store works, and forgets. */
const read = (store, key) => { try { return JSON.parse(store().getItem(key) || 'null') || {}; } catch { return {}; } };
const write = (store, key, value) => { try { store().setItem(key, JSON.stringify(value)); } catch { /* no store */ } };
const local = () => localStorage;
const tab = () => sessionStorage;
export const keptPlace = (guide) => { const k = read(local, guideKey(guide)); return { step: typeof k.step === 'string' ? k.step : '', ticks: Array.isArray(k.ticks) ? k.ticks : [], picks: k.picks && typeof k.picks === 'object' && !Array.isArray(k.picks) ? k.picks : {} }; };
export const keepPlace = (guide, step, ticks, picks = {}) => write(local, guideKey(guide), { step, ticks, picks });
export const keptDraft = (guide) => read(tab, guideKey(guide));
export function keepDraft(guide, values) {
    const secret = new Set((guide.fields || []).filter((f) => f.secret).map((f) => f.key));
    write(tab, guideKey(guide), Object.fromEntries(Object.entries(values).filter(([k]) => !secret.has(k))));
}
export function forgetPlace(guide) {
    for (const s of [local, tab]) { try { s().removeItem(guideKey(guide)); } catch { /* no store */ } }
}

/** Who owns the payments, as each call of the payments page names it. */
const holder = (guide) => ({ owner_type: guide.owner.type, owner_id: guide.owner.id });

/** The answer to the first question, as a setting. */
const askedBody = (guide) => (guide.ask ? { [guide.ask.field]: guide.ask.answer ?? guide.ask.value } : {});

/** What to send to save the values. A setting the person chooses later keeps the value it has. `secretId` is a stored key the person picked. */
export function saveBody(guide, values, name = '', { step = null, secretId = guide.secret_id } = {}) {
    if (guide.kind === 'payments') {
        return { ...holder(guide), ...Object.fromEntries(partOf(guide.fields, step).map((f) => [f.key, String(values[f.key] ?? '').trim() || null])) };
    }
    const plain = { ...askedBody(guide), ...Object.fromEntries((guide.fields || []).filter((f) => !f.secret).map((f) => [f.key, String(values[f.key] ?? '').trim()])) };
    const secret = String(values.secret ?? '').trim();
    if (isOrgAccount(guide)) {
        return { ...(guide.account ? {} : { service: guide.service }), name: name.trim(), config: plain, client_secret: secret || null };
    }
    const chosen = Object.fromEntries((guide.choose || []).filter((c) => c.saves && c.value).map((c) => [c.field, c.value]));
    return { config: { ...chosen, ...plain }, secret_id: secretId || null, secret_value: secret || null };
}

/** What to send to keep one choice. The other settings and the key stay. The name of the thing is kept too, so a post can say where it goes. */
export function choiceBody(guide, field, value, name = '') {
    if (isOrgAccount(guide)) return { config: { [field]: value }, names: { [field]: name } };
    const now = Object.fromEntries((guide.fields || []).filter((f) => !f.secret).map((f) => [f.key, f.value]));
    const others = Object.fromEntries((guide.choose || []).filter((c) => c.saves && c.value).map((c) => [c.field, c.value]));
    return { config: { ...askedBody(guide), ...now, ...others, [field]: value }, secret_id: guide.secret_id || null, ...(name ? { names: { [field]: name } } : {}) };
}

/** The fields of this step that are empty and must be filled in. A stored key the person picked fills the box of the key. */
export const missing = (guide, values, { step = null, secretId = '' } = {}) => partOf(guide.fields, step).filter((f) => f.required && !f.kept && !(f.key === 'secret' && secretId) && String(values[f.key] ?? '').trim() === '').map((f) => f.key);

/** The addresses of a guide: save, sign in, test and lists. */
export function guideUrls(guide) {
    if (guide.kind === 'payments') {
        const one = `/connections/payments/accounts/${guide.service}`;
        return { save: one, method: 'PUT', test: `${one}/check` };
    }
    if (guide.kind === 'mailbox') {
        const one = `/connections/setup/${guide.service}`;
        return { save: one, method: 'PUT', test: `${one}/check` };
    }
    if (isOrgAccount(guide)) {
        const all = `/organizations/${guide.owner.id}/accounts`, one = guide.account ? `${all}/${guide.account.id}` : '';
        return { save: one || all, method: one ? 'PATCH' : 'POST', signIn: one && `${one}/connect?from=guide`, test: one && `${one}/check`, choices: one && `${one}/choices` };
    }
    const one = `/connections/services/${guide.service}`;
    return { save: one, method: 'PUT', signIn: `${one}/oauth/start`, test: `${one}/setup/check`, choices: `${one}/setup/choices` };
}

/** What the test sends. */
export const testBody = (guide) => (guide.kind === 'payments' ? { ...holder(guide), guide: true } : guide.kind === 'mailbox' ? { secret_id: guide.secret_id } : {});

/** The words of a good test: the sentence of the guide, or the answer itself when it says more. '' for the plain sentence of the page. */
export const goodWords = (guide, r) => (r.reason === 'no_test' || (guide.kind === 'payments' && !r.fix) ? r.message : guide.test_ok || '');

/** The page of a guide with the account or the stored password that a save made. */
export const accountPage = (guide, id) => (guide.kind === 'mailbox' ? `/connections/setup/${guide.service}?mailbox=${id}`
    : `/connections/services/${guide.service}/setup?owner=organization&id=${guide.owner.id}&account=${id}`);

/** The address of the lists for one choice, with the choices before it. */
export function choicesUrl(guide, choice, picks) {
    const q = new URLSearchParams({ choice: String(choice.at) });
    for (const [k, v] of Object.entries(picks)) if (v) q.set(`picks[${k}]`, v);
    return `${guideUrls(guide).choices}?${q}`;
}

/** The services of an organization in groups, in the order of the groups. A search keeps the services whose name or text holds the words. */
export function serviceGroups(services, groups, words = '') {
    const w = words.trim().toLowerCase();
    const hit = (s) => !w || `${s.name} ${s.does}`.toLowerCase().includes(w);
    return Object.entries(groups).map(([id, label]) => ({ id, label, services: services.filter((s) => s.group === id && hit(s)) })).filter((g) => g.services.length);
}
