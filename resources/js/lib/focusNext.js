import { nextTick } from 'vue';

/**
 * Puts the keyboard and the screen reader on one element after the page changed. For a button that is
 * replaced by a question: without this the focus falls to the start of the page.
 */
export const focusNext = id => nextTick(() => document.getElementById(id)?.focus?.());
