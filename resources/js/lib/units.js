/**
 * The units a person reads and types: metric (kilograms, kilometres) or imperial (pounds, miles).
 *
 * The choice is the field "units" of the look of the person (App\Support\Appearance,
 * composables/useAppearance.js), which writes it here. Every weight and distance is KEPT in metric:
 * the node stores kilograms and kilometres, so a history stays right after a change of the choice,
 * and a shared program shows each reader their own units. Only the screen converts.
 */
import { ref } from 'vue';

/** 'metric' | 'imperial'. One state for the whole app. */
export const unitStyle = ref('metric');
export const isImperial = () => unitStyle.value === 'imperial';

export const KG_PER_LB = 0.45359237;
export const KM_PER_MILE = 1.609344;

/** The most weight a field takes: the node's bound of 1000 kg, in the units of the person. */
export const maxWeight = () => (isImperial() ? 2204 : 1000);

const empty = (v) => v === '' || v === null || v === undefined || !Number.isFinite(Number(v));

/** Kilograms as the person reads them. Pounds have one decimal: 25 lb is kept as 11.34 kg and reads as 25 again. */
export function weightShown(kg) {
    if (empty(kg)) return null;
    return isImperial() ? Math.round((Number(kg) / KG_PER_LB) * 10) / 10 : Number(kg);
}

/** What the person typed, as kilograms with the two decimals the node keeps. Null when there is no number. */
export function weightKept(typed) {
    if (empty(typed)) return null;
    return isImperial() ? Math.round(Number(typed) * KG_PER_LB * 100) / 100 : Number(typed);
}

/** Kilometres as the person reads them. A distance below ten miles has one decimal. */
export function distanceShown(km) {
    if (empty(km)) return null;
    if (!isImperial()) return Number(km);
    const miles = Number(km) / KM_PER_MILE;
    return miles < 10 ? Math.round(miles * 10) / 10 : Math.round(miles);
}
