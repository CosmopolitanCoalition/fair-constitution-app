<?php

namespace App\Services\Organizations\Books;

use App\Models\User;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgKeyServices;
use App\Services\Payments\Money;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1120: reads what an organization pays for an outside service, straight from that service, into its
 * open accounts. One line for each month, account and currency. Its title is the id of the service, and OpenBooks names it for the reader. A month that is read again replaces its
 * own line, so the month that still runs grows and nothing is counted twice.
 *
 * The account is an account of the organization (OrgAccounts), added with a key that can read. Each
 * reading goes through OrgAccounts::reader, so the use "read" must be on and the use log names it.
 * Google Cloud gives no such figure through a plain call, so its cost is written by hand.
 */
class CostReader
{
    public const SERVICES = ['twilio_costs', 'azure_costs'];

    /** The months of a first reading, and of each one after it (a bill of the last month still changes). */
    private const FIRST = 12;

    private const AGAIN = 2;

    /** The most accounts of one organization, and of one daily run. */
    private const MOST = 12;

    private const DAILY = 500;

    /** The columns of an answer of Azure Cost Management that are read: the cost, the month and the currency. */
    private const AZURE_COLUMNS = ['Cost', 'BillingMonth', 'Currency'];

    public function __construct(private readonly OrgAccounts $accounts) {}

    public function nameOf(string $service): string
    {
        return (string) (OrgKeyServices::find($service)['name'] ?? $service);
    }

    /**
     * The cost accounts of an organization with their last reading.
     *
     * @param  array<string, array{at?: string, ok?: bool}>  $reads
     * @return list<array{id: string, name: string, service: string, read_at: ?string, ok: ?bool}>
     */
    public function accounts(string $organizationId, array $reads): array
    {
        return $this->rows($organizationId)->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'service' => $this->nameOf((string) $r->provider),
            'read_at' => $reads[(string) $r->id]['at'] ?? null, 'ok' => $reads[(string) $r->id]['ok'] ?? null])->all();
    }

    private function rows(string $organizationId): \Illuminate\Support\Collection
    {
        return Schema::hasTable('org_accounts') ? DB::table('org_accounts')->where('organization_id', $organizationId)->whereIn('provider', self::SERVICES)
            ->whereNull('removed_at')->whereNotNull('connected_at')->orderBy('created_at')->limit(self::MOST)->get(['id', 'name', 'provider', 'config']) : collect();
    }

    /**
     * Read every cost account of an organization. $by is the officer who asked, or null for the daily step.
     *
     * @return list<array{account: string, ok: bool, message: string}>
     */
    public function read(string $organizationId, ?User $by): array
    {
        $out = [];
        $this->mark($organizationId);
        $kept = DB::table('org_open_books')->where('organization_id', $organizationId)->value('reads');
        $kept = json_decode((string) $kept, true) ?: [];
        $reads = [];
        foreach ($this->rows($organizationId) as $a) {
            $id = (string) $a->id;
            $no = null;
            $client = $this->accounts->reader($id, $by, $no);
            $config = json_decode((string) $a->config, true) ?: [];
            $key = self::keyOf((string) $a->provider, $config);
            $first = ! DB::table('org_book_entries')->where('organization_id', $organizationId)->where('read_key', 'like', $key.':%')->exists();
            $months = $client === null ? null : rescue(fn () => $this->months($client, (string) $a->provider, $config, $first ? self::FIRST : self::AGAIN), null, false);
            if ($months !== null) {
                $this->keep($organizationId, $id, $key, (string) $a->provider, $months);
            }
            // A failed reading keeps the day of the last good one.
            $reads[$id] = $months === null ? ['ok' => false, 'at' => $kept[$id]['at'] ?? null] : ['ok' => true, 'at' => now('UTC')->toIso8601String()];
            $out[] = ['account' => (string) $a->name, 'ok' => $months !== null, 'message' => match (true) {
                $months !== null => __('The costs of :name are read.', ['name' => $a->name]),
                $no !== null => (string) $no['message'],
                default => __(':name did not give its costs. Open the guide of the account and check the key.', ['name' => $a->name]),
            }];
        }
        if ($out !== []) {
            DB::table('org_open_books')->where('organization_id', $organizationId)->update(['reads' => json_encode($reads)]);
        }

        return $out;
    }

    /** The daily step: every organization with a cost account and open accounts. @return int how many organizations were read */
    public function daily(OpenBooks $books): int
    {
        if (! OpenBooks::ready() || ! Schema::hasTable('org_accounts')) {
            return 0;
        }
        $n = 0;
        foreach (DB::table('org_accounts')->whereIn('provider', self::SERVICES)->whereNull('removed_at')->whereNotNull('connected_at')->distinct()
            ->orderBy('organization_id')->limit(self::DAILY)->pluck('organization_id') as $id) {
            $org = $books->organization((string) $id);
            if ($org !== null && $books->isOpen($org)) {
                rescue(fn () => $this->read((string) $id, null));
                $n++;
            }
        }

        return $n;
    }

    /** The row that keeps the readings. An organization whose accounts are open from the start stays open. */
    private function mark(string $organizationId): void
    {
        $books = app(OpenBooks::class);
        $org = $books->organization($organizationId);
        if ($org !== null) {
            DB::table('org_open_books')->insertOrIgnore(['organization_id' => $organizationId, 'is_open' => $books->isOpen($org), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * The account at the service itself: the Twilio account or the Azure subscription. An officer who removes the
     * connection and adds it again, or adds it twice, reads the same lines and no month counts twice.
     */
    private static function keyOf(string $service, array $config): string
    {
        return substr(hash('sha256', $service.'|'.strtolower((string) ($config['account_sid'] ?? $config['subscription_id'] ?? ''))), 0, 40);
    }

    /** @param  list<array{month: string, minor: int, currency: string}>  $months */
    private function keep(string $organizationId, string $accountId, string $key, string $service, array $months): void
    {
        foreach ($months as $m) {
            $day = Carbon::parse($m['month'].'-01', 'UTC')->endOfMonth();
            $day = ($day->isFuture() ? now('UTC') : $day)->toDateString();
            DB::table('org_book_entries')->upsert([['id' => (string) Str::uuid(), 'organization_id' => $organizationId, 'kind' => 'cost', 'title' => $service, 'amount_minor' => $m['minor'],
                'currency' => $m['currency'], 'day' => $day, 'source' => 'read', 'org_account_id' => $accountId, 'read_key' => $key.':'.$m['month'].':'.$m['currency'], 'created_at' => now(), 'updated_at' => now()]],
                ['organization_id', 'read_key'], ['title', 'amount_minor', 'day', 'org_account_id', 'updated_at']);
        }
    }

    /**
     * What the service says each month cost, or null when it gave no answer that can be read.
     *
     * @return list<array{month: string, minor: int, currency: string}>|null
     */
    private function months(PendingRequest $client, string $service, array $config, int $months): ?array
    {
        $from = now('UTC')->startOfMonth()->subMonths($months - 1);

        return $service === 'azure_costs' ? $this->azure($client, $config, $from) : $this->twilio($client, $from);
    }

    /** Twilio: the usage records of each month, category totalprice. */
    private function twilio(PendingRequest $client, Carbon $from): ?array
    {
        $r = $client->get('/Usage/Records/Monthly.json', ['Category' => 'totalprice', 'StartDate' => $from->toDateString(), 'EndDate' => now('UTC')->toDateString(), 'PageSize' => 50]);
        $rows = $r->successful() ? $r->json('usage_records') : null;

        return is_array($rows) ? self::sum(array_map(fn ($u) => [$u['start_date'] ?? '', max(0.0, (float) ($u['price'] ?? 0)), $u['price_unit'] ?? ''], $rows)) : null;
    }

    /** Azure: the actual cost of the subscription, one row for each month and currency. */
    private function azure(PendingRequest $client, array $config, Carbon $from): ?array
    {
        $r = $client->post('/subscriptions/'.rawurlencode((string) ($config['subscription_id'] ?? '')).'/providers/Microsoft.CostManagement/query?api-version=2023-11-01', [
            'type' => 'ActualCost', 'timeframe' => 'Custom', 'timePeriod' => ['from' => $from->toIso8601ZuluString(), 'to' => now('UTC')->toIso8601ZuluString()],
            'dataset' => ['granularity' => 'Monthly', 'aggregation' => ['totalCost' => ['name' => self::AZURE_COLUMNS[0], 'function' => 'Sum']]],
        ]);
        $names = $r->successful() ? array_column((array) $r->json('properties.columns'), 'name') : [];
        [$cost, $month, $currency] = array_map(fn ($n) => array_search($n, $names, true), self::AZURE_COLUMNS);
        $rows = $r->json('properties.rows');
        if ($cost === false || $month === false || $currency === false || ! is_array($rows)) {
            return null;
        }

        return self::sum(array_map(fn ($row) => [(string) ($row[$month] ?? ''), max(0.0, (float) ($row[$cost] ?? 0)), (string) ($row[$currency] ?? '')], $rows));
    }

    /**
     * One figure for each month and currency, in the smallest unit. A row with no month, no known currency or no cost is left out.
     *
     * @param  list<array{0: string, 1: float, 2: string}>  $rows
     */
    private static function sum(array $rows): array
    {
        $sum = [];
        foreach ($rows as [$day, $price, $currency]) {
            $currency = strtoupper($currency);
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])/', $day, $m) && Money::known($currency)) {
                $sum[$m[0].'|'.$currency] = ($sum[$m[0].'|'.$currency] ?? 0) + $price;
            }
        }
        $out = [];
        foreach ($sum as $key => $price) {
            [$month, $currency] = explode('|', $key);
            $minor = (int) round($price * 10 ** Money::digits($currency));
            if ($minor > 0) {
                $out[] = ['month' => $month, 'minor' => $minor, 'currency' => $currency];
            }
        }

        return $out;
    }
}
