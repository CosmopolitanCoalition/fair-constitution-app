import { formatCodeMoney } from '@/lib/money.js';

/**
 * W-1104: the price of a membership level in words: the amount or the lowest amount, how often it
 * is paid, and the place it holds for when the price differs by place.
 * price: { amount, minimum, currency, interval, place } as OrgDues::prices sends it.
 */
export function levelPrice(t, price) {
    if (!price) return '';
    const money = (n) => formatCodeMoney(n, price.currency);
    const sum = price.amount ? money(price.amount) : price.minimum ? t('c_orgspace.mem_price_from', { amount: money(price.minimum) }) : t('c_orgspace.mem_price_open');
    const line = t(`c_orgspace.mem_price_${price.interval}`, { amount: sum });
    return price.place ? t('c_orgspace.mem_price_place', { price: line, place: price.place }) : line;
}
