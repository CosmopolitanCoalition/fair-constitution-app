/**
 * lib/levelNames — the plural name of a level of places ("Countries"), from the word lists.
 *
 * The setup pages show counts for each level. The counts come from the server, and some of them are kept
 * for a while, so a name in them has the language of the moment they were counted. The name is made here,
 * from the number of the level, in the language of the reader.
 */
const LEVELS = 7; // 0 = the planet, 6 = neighborhoods
const NO_LEVEL = 99; // work that belongs to no level

/** The name of a level: a number from 0 to 6, 99 for work with no level, or any other number. */
export function levelName(t, level) {
    const n = Number(level);
    if (n === NO_LEVEL) return t('c_setup.step3_districts.adm_other');
    return Number.isInteger(n) && n >= 0 && n < LEVELS
        ? t(`c_setup.step3_districts.adm_${n}`)
        : t('c_setup.step3_districts.level_n', { n: level });
}
