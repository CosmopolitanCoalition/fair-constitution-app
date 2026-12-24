/**
 * lib/joinText — the text after a link or a bold word.
 *
 * A sentence that stands in two parts around an element gets its second part from the catalogue of
 * the language. One language starts it with a mark (": speak, vote"), another with a word or a dash
 * ("— sprechen Sie"). The mark stands directly after the element; the word stands after a space. The
 * template cannot know which, so it writes no space and calls tail():
 *
 *   <a href="/register">{{ t('signup') }}</a>{{ tail(t('signup_after')) }}
 *
 * `mark` is a mark the template itself has between the parts. It is left out when the text
 * brings its own mark or a dash.
 */
const STARTS_WITH_MARK = /^\s*[.,;:!?)\]…。、，：；！？،؛؟।]/;
const STARTS_WITH_DASH = /^\s*[—–]/;

export function tail(text, mark = '') {
    const words = String(text ?? '');
    if (words.trim() === '') return mark;
    if (STARTS_WITH_MARK.test(words)) return words.trimStart();
    return (STARTS_WITH_DASH.test(words) ? '' : mark) + ' ' + words.trimStart();
}
