<?php

namespace App\Services\Ads;

use App\Services\Payments\Money;
use Illuminate\Support\Carbon;

/**
 * W-1114. One campaign as a sender reads it. The ids the platform gave are saved one by one through
 * step(), so a run that stops goes on with the next part and makes nothing twice.
 */
final class AdPlan
{
    /**
     * @param  array<string, string>  $post  id, url, page: what the platform calls the post
     * @param  list<string>  $countries  two-letter codes
     * @param  array<string, string>  $ids  what the platform made already
     */
    public function __construct(
        public readonly string $name,
        public readonly string $adAccount,
        public readonly string $currency,
        public readonly int $total,
        public readonly array $post,
        public readonly array $countries,
        public readonly ?int $ageMin,
        public readonly ?int $ageMax,
        public readonly string $category,
        public readonly string $advertiser,
        public readonly Carbon $starts,
        public readonly Carbon $ends,
        public array $ids = [],
        private readonly ?\Closure $save = null,
    ) {}

    public static function of(object $row, ?\Closure $save = null): self
    {
        $a = json_decode((string) $row->audience, true) ?: [];

        return new self((string) $row->name, (string) $row->ad_account, (string) $row->currency, (int) $row->total_minor, json_decode((string) $row->post, true) ?: [],
            $a['countries'] ?? [], $a['age_min'] ?? null, $a['age_max'] ?? null, (string) $row->category, (string) $row->advertiser,
            Carbon::parse((string) $row->starts_at)->utc(), Carbon::parse((string) $row->ends_at)->utc(), json_decode((string) $row->outside, true) ?: [], $save);
    }

    /** One part at the platform: made now, or known from the run before. */
    public function step(string $key, \Closure $make): string
    {
        if (! isset($this->ids[$key])) {
            $this->ids[$key] = (string) $make();
            $this->save !== null && ($this->save)($this->ids);
        }

        return $this->ids[$key];
    }

    /** The start for the platform. A start in the past is now. */
    public function start(): Carbon
    {
        return $this->starts->isPast() ? now()->utc()->addMinutes(2) : $this->starts;
    }

    /** The total in millionths of the currency. */
    public function micros(): int
    {
        return $this->total * intdiv(1000000, 10 ** Money::digits($this->currency));
    }

    /** Millionths of the currency in its smallest unit, rounded up: what was spent never looks smaller than it is. */
    public function fromMicros(mixed $micros): int
    {
        return (int) ceil(round((float) $micros * (10 ** Money::digits($this->currency)) / 1000000, 4));
    }

    /** An amount with a decimal point ("12.50") in the smallest unit. */
    public function fromDecimal(mixed $amount): int
    {
        return (int) round((float) $amount * (10 ** Money::digits($this->currency)));
    }
}
