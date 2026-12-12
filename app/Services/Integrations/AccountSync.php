<?php

namespace App\Services\Integrations;

use App\Http\Controllers\Personal\Api\CrmApiController;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copies a connected Microsoft or Google account's calendar and contacts into the person's own
 * calendar and contact tables. Read only at the provider. Rows are keyed by (source, the provider's
 * id), so a repeat run updates and never duplicates. The work is bounded: a fixed window of days
 * and a fixed number of pages per run, read one page at a time.
 */
class AccountSync
{
    public const PROVIDERS = ['microsoft', 'google'];

    private const DAYS_BACK = 7;

    private const DAYS_AHEAD = 90;

    private const MAX_PAGES = 20;

    public function __construct(private readonly Integrations $integrations) {}

    /** @return array{ok: bool, message: string, events?: int, contacts?: int} */
    public function run(string $userId, string $provider): array
    {
        $kind = Integrations::base($provider);
        if (! in_array($kind, self::PROVIDERS, true)) {
            return ['ok' => false, 'message' => 'This service has nothing to copy.'];
        }
        $client = $this->integrations->client($userId, $provider);
        if (! $client) {
            return ['ok' => false, 'message' => 'No account is connected, or the provider ended the connection.'];
        }
        $from = CarbonImmutable::now('UTC')->subDays(self::DAYS_BACK)->startOfDay();
        $to = CarbonImmutable::now('UTC')->addDays(self::DAYS_AHEAD)->endOfDay();
        try {
            [$events, $eventsWhole] = $kind === 'microsoft' ? $this->microsoftEvents($client, $from, $to) : $this->googleEvents($client, $from, $to);
            [$contacts] = $kind === 'microsoft' ? $this->microsoftContacts($client) : $this->googleContacts($client);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'The provider did not answer or refused the request.'];
        }
        $this->storeEvents($userId, $provider, $events, $eventsWhole ? [$from, $to] : null);
        $this->storeContacts($userId, $provider, $contacts);

        return ['ok' => true, 'message' => count($events).' events and '.count($contacts).' contacts copied.', 'events' => count($events), 'contacts' => count($contacts)];
    }

    /** Read pages until none is left or the page limit is met. Returns the items and whether every page was read. */
    private function pages(PendingRequest $client, string $url, array $query, callable $items, callable $next): array
    {
        $out = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $r = $client->get($url, $query)->throw();
            array_push($out, ...array_values($items($r->json() ?? [])));
            [$url, $query] = $next($r->json() ?? [], $url, $query);
            if ($url === null) {
                return [$out, true];
            }
        }

        return [$out, false];
    }

    private function microsoftEvents(PendingRequest $client, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$rows, $whole] = $this->pages(
            $client->withHeaders(['Prefer' => 'outlook.timezone="UTC"']), '/me/calendarView',
            ['startDateTime' => $from->format('Y-m-d\TH:i:s\Z'), 'endDateTime' => $to->format('Y-m-d\TH:i:s\Z'), '$top' => 100,
                '$select' => 'id,subject,start,end,isAllDay,location,showAs,isCancelled'],
            fn (array $j) => $j['value'] ?? [],
            fn (array $j) => [self::sameHost($j['@odata.nextLink'] ?? null, 'graph.microsoft.com'), []],
        );
        $events = [];
        foreach ($rows as $e) {
            if (! is_string($e['id'] ?? null) || empty($e['start']['dateTime']) || empty($e['end']['dateTime'])) {
                continue;
            }
            $events[] = [
                'external_id' => $e['id'], 'title' => (string) ($e['subject'] ?? '') ?: '(no title)',
                'starts_at' => CarbonImmutable::parse($e['start']['dateTime'], 'UTC'), 'ends_at' => CarbonImmutable::parse($e['end']['dateTime'], 'UTC'),
                'all_day' => (bool) ($e['isAllDay'] ?? false), 'location' => (string) ($e['location']['displayName'] ?? '') ?: null,
                'status' => ! empty($e['isCancelled']) ? 'cancelled' : (($e['showAs'] ?? '') === 'tentative' ? 'tentative' : 'confirmed'),
            ];
        }

        return [$events, $whole];
    }

    private function microsoftContacts(PendingRequest $client): array
    {
        [$rows, $whole] = $this->pages(
            $client, '/me/contacts', ['$top' => 100, '$select' => 'id,displayName,emailAddresses,mobilePhone,businessPhones,homePhones,companyName'],
            fn (array $j) => $j['value'] ?? [],
            fn (array $j) => [self::sameHost($j['@odata.nextLink'] ?? null, 'graph.microsoft.com'), []],
        );
        $contacts = [];
        foreach ($rows as $c) {
            if (is_string($c['id'] ?? null) && trim((string) ($c['displayName'] ?? '')) !== '') {
                $contacts[] = [
                    'external_id' => $c['id'], 'name' => $c['displayName'], 'email' => $c['emailAddresses'][0]['address'] ?? null,
                    'phone' => ($c['mobilePhone'] ?? null) ?: ($c['businessPhones'][0] ?? null) ?: ($c['homePhones'][0] ?? null),
                    'organization' => ($c['companyName'] ?? null) ?: null,
                ];
            }
        }

        return [$contacts, $whole];
    }

    private function googleEvents(PendingRequest $client, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $query = ['timeMin' => $from->toRfc3339String(), 'timeMax' => $to->toRfc3339String(), 'singleEvents' => 'true', 'maxResults' => 250, 'showDeleted' => 'false'];
        [$rows, $whole] = $this->pages(
            $client, '/calendar/v3/calendars/primary/events', $query,
            fn (array $j) => $j['items'] ?? [],
            fn (array $j, string $url, array $q) => empty($j['nextPageToken']) ? [null, []] : [$url, ['pageToken' => $j['nextPageToken']] + $q],
        );
        $events = [];
        foreach ($rows as $e) {
            $start = $e['start']['dateTime'] ?? $e['start']['date'] ?? null;
            $end = $e['end']['dateTime'] ?? $e['end']['date'] ?? null;
            if (! is_string($e['id'] ?? null) || ! $start || ! $end) {
                continue;
            }
            $events[] = [
                'external_id' => $e['id'], 'title' => (string) ($e['summary'] ?? '') ?: '(no title)',
                'starts_at' => CarbonImmutable::parse($start, 'UTC'), 'ends_at' => CarbonImmutable::parse($end, 'UTC'),
                'all_day' => isset($e['start']['date']), 'location' => (string) ($e['location'] ?? '') ?: null,
                'status' => in_array($e['status'] ?? '', ['tentative', 'cancelled'], true) ? $e['status'] : 'confirmed',
            ];
        }

        return [$events, $whole];
    }

    private function googleContacts(PendingRequest $client): array
    {
        $query = ['personFields' => 'names,emailAddresses,phoneNumbers,organizations', 'pageSize' => 200];
        [$rows, $whole] = $this->pages(
            $client, 'https://people.googleapis.com/v1/people/me/connections', $query,
            fn (array $j) => $j['connections'] ?? [],
            fn (array $j, string $url, array $q) => empty($j['nextPageToken']) ? [null, []] : [$url, ['pageToken' => $j['nextPageToken']] + $q],
        );
        $contacts = [];
        foreach ($rows as $c) {
            $name = trim((string) ($c['names'][0]['displayName'] ?? ''));
            if (is_string($c['resourceName'] ?? null) && $name !== '') {
                $contacts[] = [
                    'external_id' => $c['resourceName'], 'name' => $name, 'email' => $c['emailAddresses'][0]['value'] ?? null,
                    'phone' => $c['phoneNumbers'][0]['value'] ?? null, 'organization' => ($c['organizations'][0]['name'] ?? null) ?: null,
                ];
            }
        }

        return [$contacts, $whole];
    }

    /** A next-page address is followed only on the provider's own host. The access token goes with it. */
    private static function sameHost(?string $url, string $host): ?string
    {
        return is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === $host ? $url : null;
    }

    /** @param array{0: CarbonImmutable, 1: CarbonImmutable}|null $window set when every page was read: events gone at the provider are removed here */
    private function storeEvents(string $userId, string $source, array $events, ?array $window): void
    {
        $calendar = DB::table('personal_calendars')->where('user_id', $userId)->where('source', $source)->first();
        if (! $calendar) {
            $calendarId = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $calendarId, 'user_id' => $userId, 'name' => ucfirst($source), 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            $calendarId = (string) $calendar->id;
        }
        $fmt = fn (CarbonImmutable $t) => $t->utc()->format('Y-m-d H:i:s');
        foreach (array_chunk($events, 100) as $chunk) {
            DB::transaction(function () use ($chunk, $userId, $source, $calendarId, $fmt) {
                foreach ($chunk as $e) {
                    DB::table('personal_events')->updateOrInsert(
                        ['user_id' => $userId, 'external_source' => $source, 'external_id' => mb_substr($e['external_id'], 0, 200)],
                        ['title' => mb_substr($e['title'], 0, 200), 'starts_at' => $fmt($e['starts_at']), 'ends_at' => $fmt($e['ends_at']), 'all_day' => $e['all_day'],
                            'location' => $e['location'] !== null ? mb_substr($e['location'], 0, 200) : null, 'status' => $e['status'],
                            'calendar_id' => $calendarId, 'deleted_at' => null, 'updated_at' => now()]
                        + ['id' => (string) Str::uuid(), 'created_at' => now()],
                    );
                }
            });
        }
        if ($window !== null) {
            $seen = array_map(fn ($e) => mb_substr($e['external_id'], 0, 200), $events);
            DB::table('personal_events')->where('user_id', $userId)->where('external_source', $source)->whereNull('deleted_at')
                ->where('starts_at', '>=', $fmt($window[0]))->where('starts_at', '<=', $fmt($window[1]))
                ->orderBy('id')->select(['id', 'external_id'])->chunkById(500, function ($rows) use ($seen) {
                    $gone = $rows->reject(fn ($r) => in_array($r->external_id, $seen, true))->pluck('id');
                    if ($gone->isNotEmpty()) {
                        DB::table('personal_events')->whereIn('id', $gone)->update(['deleted_at' => now(), 'updated_at' => now()]);
                    }
                });
        }
    }

    private function storeContacts(string $userId, string $source, array $contacts): void
    {
        foreach (array_chunk($contacts, 100) as $chunk) {
            DB::transaction(function () use ($chunk, $userId, $source) {
                foreach ($chunk as $c) {
                    $email = is_string($c['email']) && filter_var($c['email'], FILTER_VALIDATE_EMAIL) ? mb_substr($c['email'], 0, 255) : null;
                    $phone = is_string($c['phone']) && preg_match('/\d{7,}/', preg_replace('/\D+/', '', $c['phone'])) ? CrmApiController::phone($c['phone']) : null;
                    DB::table('crm_contacts')->updateOrInsert(
                        ['user_id' => $userId, 'external_source' => $source, 'external_id' => mb_substr($c['external_id'], 0, 200)],
                        ['name' => mb_substr($c['name'], 0, 160), 'email' => $email, 'phone' => $phone !== null ? mb_substr($phone, 0, 40) : null,
                            'organization' => $c['organization'] !== null ? mb_substr((string) $c['organization'], 0, 160) : null, 'deleted_at' => null, 'updated_at' => now()]
                        + ['id' => (string) Str::uuid(), 'created_at' => now()],
                    );
                }
            });
        }
    }
}
