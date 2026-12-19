/**
 * Lane xf-gaps: the draft of a budget on the public finance page (Pages/PublicFinance/Show.vue).
 *
 * MONEY IS A STRING (lib/money.js). The total of the lines is added in whole millionths with
 * BigInt, never with a JS number, so no amount loses a digit. The server holds every rule
 * (Handlers\BudgetAct, BudgetService). These checks only say early what the server would refuse.
 */

/** A new empty line of a draft. */
export const newLine = () => ({ line: '', amount: '', department_id: '' });

/** A new empty draft: a period and one line. */
export const newDraft = () => ({ fiscal_label: '', lines: [newLine()] });

const AMOUNT = /^(\d{1,18})(?:\.(\d{1,6}))?$/;

/** The amount in millionths, or null when the text is not an amount the server takes. */
export function microOf(text) {
    const m = AMOUNT.exec(String(text ?? '').trim());
    return m ? BigInt(m[1]) * 1000000n + BigInt((m[2] || '').padEnd(6, '0')) : null;
}

/** The sum of the amounts as a decimal string. A line with no valid amount adds nothing. */
export function sumAmounts(lines) {
    let sum = 0n;
    for (const l of lines || []) sum += microOf(l?.amount) ?? 0n;
    const fraction = String(sum % 1000000n).padStart(6, '0').replace(/0+$/, '');
    return fraction ? `${sum / 1000000n}.${fraction}` : `${sum / 1000000n}`;
}

/** True when a line has a purpose and an amount above zero. */
export const lineReady = (l) => String(l?.line ?? '').trim() !== '' && (microOf(l?.amount) ?? 0n) > 0n;

/** True when the draft has a period and every line is ready. */
export const draftReady = (d) => String(d?.fiscal_label ?? '').trim() !== '' && (d?.lines || []).length > 0 && d.lines.every(lineReady);

/** The body the draft door takes (POST /legislatures/{legislature}/budgets). */
export function draftBody(d, currencyId = null) {
    return {
        fiscal_label: String(d.fiscal_label).trim(),
        lines: d.lines.map((l) => ({ line: String(l.line).trim(), amount: String(l.amount).trim(), department_id: l.department_id || null })),
        currency_id: currencyId || null,
    };
}

/** True when a member of this chamber may move this budget to a vote now. */
export const mayMove = (budget, legislatureId, hasExecutive) => !!legislatureId && !!hasExecutive
    && budget.legislature_id === legislatureId && (budget.state === 'draft' || budget.state === 'vote_failed');
