// Lane translate-button (W-0694). A small guess of the language of one message, made in the browser.
//
// The guess reads the writing system first (Cyrillic, Arabic, Han and others). For text in Latin
// letters it counts common short words and a few letters that belong to one language. A short or
// unclear text gives null: the translate control is then not shown, because a wrong guess would
// offer a translation the reader does not need. Nothing here is sent anywhere.

const SCRIPTS = [
    [/[぀-ヿ]/u, 'ja'],
    [/[가-힯]/u, 'ko'],
    [/[一-鿿]/u, 'zh'],
    [/[֐-׿]/u, 'he'],
    [/[฀-๿]/u, 'th'],
    [/[ऀ-ॿ]/u, 'hi'],
    [/[ঀ-৿]/u, 'bn'],
    [/[஀-௿]/u, 'ta'],
    [/[Ⴀ-ჿ]/u, 'ka'],
    [/[԰-֏]/u, 'hy'],
    [/[Ͱ-Ͽ]/u, 'el'],
];

const WORDS = {
    en: ['the', 'and', 'is', 'are', 'you', 'that', 'this', 'with', 'for', 'have', 'what', 'not', 'was', 'will', 'can', 'i', 'it', 'to', 'of', 'my', 'we', 'be', 'do'],
    es: ['el', 'la', 'los', 'las', 'que', 'de', 'y', 'es', 'en', 'un', 'una', 'por', 'para', 'con', 'no', 'pero', 'como', 'muy', 'hola', 'gracias', 'está', 'estoy', 'mañana', 'yo', 'tú'],
    fr: ['le', 'la', 'les', 'des', 'est', 'et', 'je', 'tu', 'vous', 'nous', 'une', 'pas', 'que', 'pour', 'avec', 'sur', 'bonjour', 'merci', 'mais', 'très', 'c\'est', 'oui'],
    de: ['der', 'die', 'das', 'und', 'ist', 'ich', 'du', 'nicht', 'ein', 'eine', 'mit', 'auf', 'für', 'wir', 'sie', 'es', 'danke', 'hallo', 'aber', 'sehr', 'ja', 'auch'],
    it: ['il', 'la', 'che', 'di', 'e', 'è', 'non', 'un', 'una', 'per', 'con', 'sono', 'ciao', 'grazie', 'ma', 'molto', 'anche', 'io', 'lo', 'gli'],
    pt: ['o', 'a', 'os', 'as', 'que', 'de', 'e', 'é', 'não', 'um', 'uma', 'para', 'com', 'obrigado', 'obrigada', 'olá', 'mas', 'muito', 'você', 'eu', 'está'],
    nl: ['de', 'het', 'een', 'en', 'is', 'niet', 'ik', 'je', 'wij', 'met', 'voor', 'op', 'dank', 'hallo', 'maar', 'heel', 'ook', 'zijn', 'dat'],
    sv: ['och', 'är', 'det', 'att', 'jag', 'du', 'inte', 'en', 'ett', 'med', 'för', 'på', 'tack', 'hej', 'men', 'mycket', 'också', 'vi'],
    pl: ['i', 'w', 'nie', 'się', 'jest', 'na', 'to', 'że', 'z', 'do', 'jak', 'ale', 'dziękuję', 'cześć', 'bardzo', 'tak', 'ja', 'ty'],
    tr: ['ve', 'bir', 'bu', 'için', 'ile', 'değil', 'ben', 'sen', 'çok', 'teşekkürler', 'merhaba', 'ama', 'evet', 'da', 'de', 'mi'],
    id: ['dan', 'yang', 'di', 'ini', 'itu', 'tidak', 'saya', 'kamu', 'dengan', 'untuk', 'ada', 'terima', 'kasih', 'halo', 'tapi', 'sangat'],
};

// Letters that belong to one language. Each one found adds to that language.
const LETTERS = [
    [/[ñ¿¡]/u, 'es'],
    [/[ãõ]/u, 'pt'],
    [/ß/u, 'de'],
    [/[łśźżćń]/u, 'pl'],
    [/[ğış]/u, 'tr'],
    [/[åø]/u, 'sv'],
    [/[œ]/u, 'fr'],
];

/** The main part of a language code: "es-MX" gives "es". Null when it is not a code. */
export function baseLanguage(code) {
    const main = String(code || '').trim().toLowerCase().replace('_', '-').split('-')[0];
    return /^[a-z]{2,3}$/.test(main) ? main : null;
}

/** The guessed language of a text, or null. */
export function detectLanguage(text) {
    const s = String(text || '').trim();
    if (s.length < 2) return null;
    for (const [re, code] of SCRIPTS) if (re.test(s)) return code;
    if (/[Ѐ-ӿ]/u.test(s)) return /[іїєґ]/iu.test(s) ? 'uk' : 'ru';
    if (/[؀-ۿ]/u.test(s)) return /[پچژگ]/u.test(s) ? 'fa' : 'ar';
    const words = s.toLowerCase().match(/[\p{L}']+/gu) || [];
    if (words.length < 3) return null;
    const score = {};
    for (const [lang, list] of Object.entries(WORDS)) {
        const set = new Set(list);
        score[lang] = words.filter(w => set.has(w)).length;
    }
    for (const [re, lang] of LETTERS) if (re.test(s)) score[lang] += 2;
    const ranked = Object.entries(score).sort((a, b) => b[1] - a[1]);
    const [best, second] = ranked;
    // At least two signs, and clearly more than the next language.
    if (best[1] < 2 || best[1] - second[1] < 1) return null;
    return best[0];
}

/** True when the translate control is offered: the language is known and is not the reader's. */
export function shouldOffer(detected, reader) {
    const a = baseLanguage(detected);
    const b = baseLanguage(reader);
    return Boolean(a && b && a !== b);
}

/** The name of a language in the reader's language, or `other` (the code) when the browser has no name. */
export function languageName(code, reader, other = code) {
    try {
        const name = new Intl.DisplayNames([reader || 'en'], { type: 'language' }).of(code);
        return name && name !== code ? name : other;
    } catch {
        return other;
    }
}
