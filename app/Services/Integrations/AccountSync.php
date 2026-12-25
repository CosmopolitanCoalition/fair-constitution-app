<?php

namespace App\Services\Integrations;

use App\Http\Controllers\Personal\Api\CrmApiController;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copies a connected Microsoft or Google account's calendar, contacts and newest inbox mail into
 * the person's own calendar, contact and mail tables. Read only at the provider. Rows are keyed by (source, the provider's
 * id), so a repeat run updates and never duplicates. The work is bounded: a fixed window of days
 * and a fixed number of pages per run, read one page at a time.
 */
class AccountSync
{
    public const PROVIDERS = ['microsoft', 'google'];

    private const DAYS_BACK = 7;

    private const DAYS_AHEAD = 90;

    private const MAX_PAGES = 20;

    /** How many of the newest inbox messages one run copies. */
    private const MAIL_NEWEST = 50;

    public function __construct(private readonly Integrations $integrations) {}

    /** Lane connections-scopes (W-0509): the answer of a copy the person stopped while it ran. */
    public const STOPPED = 'Stopped. The copy ended and nothing more was saved.';

    /**
     * One copy of the account. Lane connections-scopes (W-0509): while it runs, a mark tells the connections
     * page that a copy is running. The stop control never waits for the mark: it switches the connection
     * off, and the copy checks the switch before it saves each part.
     *
     * @return array{ok: bool, message: string, events?: int, contacts?: int}
     */
    public function run(string $userId, string $provider): array
    {
        \Illuminate\Support\Facades\Cache::put(self::runningKey($userId, $provider), true, 600);
        try {
            return $this->copy($userId, $provider);
        } finally {
            \Illuminate\Support\Facades\Cache::forget(self::runningKey($userId, $provider));
        }
    }

    /** Is a copy of this account running now? */
    public static function isRunning(string $userId, string $provider): bool
    {
        return (bool) \Illuminate\Support\Facades\Cache::get(self::runningKey($userId, $provider));
    }

    private static function runningKey(string $userId, string $provider): string
    {
        return 'account-sync-running:'.$userId.':'.$provider;
    }

    /** True when the person stopped or removed the connection after the copy began. */
    private function stopped(string $userId, string $provider): bool
    {
        return ! (bool) DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->value('enabled');
    }

    /** @return array{ok: bool, message: string, events?: int, contacts?: int} */
    private function copy(string $userId, string $provider): array
    {
        $kind = Integrations::base($provider);
        if (! in_array($kind, self::PROVIDERS, true)) {
            return ['ok' => false, 'message' => __('This service has nothing to copy.')];
        }
        $client = $this->integrations->client($userId, $provider);
        if (! $client) {
            return ['ok' => false, 'message' => __('No account is connected, or the provider ended the connection.')];
        }
        $from = CarbonImmutable::now('UTC')->subDays(self::DAYS_BACK)->startOfDay();
        $to = CarbonImmutable::now('UTC')->addDays(self::DAYS_AHEAD)->endOfDay();
        try {
            [$events, $eventsWhole] = $kind === 'microsoft' ? $this->microsoftEvents($client, $from, $to) : $this->googleEvents($client, $from, $to);
            [$contacts] = $kind === 'microsoft' ? $this->microsoftContacts($client) : $this->googleContacts($client);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => __('The provider did not answer or refused the request.')];
        }
        if ($this->stopped($userId, $provider)) {
            return ['ok' => false, 'message' => __(self::STOPPED)];
        }
        $this->storeEvents($userId, $provider, $events, $eventsWhole ? [$from, $to] : null);
        $this->storeContacts($userId, $provider, $contacts);
        // One feed row per kind for the whole copy: the person's open screens load their lists again (W-0590).
        if ($events !== []) {
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'event', null, 'synced');
        }
        if ($contacts !== []) {
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'contact', null, 'synced');
        }
        // Mail is its own permission at the provider. An account connected before mail was asked for copies the rest and says so.
        $mail = null;
        if ($this->stopped($userId, $provider)) {
            return ['ok' => false, 'message' => __(self::STOPPED), 'events' => count($events), 'contacts' => count($contacts)];
        }
        try {
            $mail = $kind === 'microsoft' ? $this->microsoftMail($client) : $this->googleMail($client);
            // A stop pressed while the mail was read saves no mail.
            if ($this->stopped($userId, $provider)) {
                return ['ok' => false, 'message' => __(self::STOPPED), 'events' => count($events), 'contacts' => count($contacts)];
            }
            $this->storeMail($userId, $provider, $mail);
        } catch (\Throwable) {
            // $mail stays null
        }

        return ['ok' => true, 'message' => trans_choice('{1} :count event and :count_2 contacts copied.|[2,*] :count events and :count_2 contacts copied.', count($events), ['count' => count($events), 'count_2' => count($contacts)]).' '.($mail === null ? __('Mail was not copied: connect the account again to allow it.') : trans_choice('{1} :count inbox message copied.|[2,*] :count inbox messages copied.', count($mail), ['count' => count($mail)])),
            'events' => count($events), 'contacts' => count($contacts), 'mail' => $mail === null ? null : count($mail)];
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
                'external_id' => $e['id'], 'title' => (string) ($e['subject'] ?? '') ?: __('(no title)'),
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
                'external_id' => $e['id'], 'title' => (string) ($e['summary'] ?? '') ?: __('(no title)'),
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
    /** The newest inbox messages, text bodies. One page. */
    private function microsoftMail(PendingRequest $client): array
    {
        $rows = $client->withHeaders(['Prefer' => 'outlook.body-content-type="text"'])->get('/me/mailFolders/inbox/messages', [
            '$top' => self::MAIL_NEWEST, '$orderby' => 'receivedDateTime desc', '$select' => 'id,subject,from,bodyPreview,body,receivedDateTime,isRead,flag',
        ])->throw()->json('value') ?? [];
        $out = [];
        foreach ($rows as $m) {
            if (is_string($m['id'] ?? null) && ! empty($m['receivedDateTime'])) {
                $out[] = [
                    'external_id' => $m['id'], 'from_name' => $m['from']['emailAddress']['name'] ?? null, 'from_email' => $m['from']['emailAddress']['address'] ?? null,
                    'subject' => $m['subject'] ?? null, 'preview' => $m['bodyPreview'] ?? null, 'body' => $m['body']['content'] ?? null,
                    'received_at' => CarbonImmutable::parse($m['receivedDateTime'], 'UTC'), 'is_read' => (bool) ($m['isRead'] ?? false), 'is_flagged' => ($m['flag']['flagStatus'] ?? '') === 'flagged',
                ];
            }
        }

        return $out;
    }

    /** The newest inbox messages: sender, subject and the snippet Gmail gives. One list call, then one call a message. */
    private function googleMail(PendingRequest $client): array
    {
        $base = 'https://gmail.googleapis.com/gmail/v1/users/me/messages';
        $ids = $client->get($base, ['labelIds' => 'INBOX', 'maxResults' => self::MAIL_NEWEST])->throw()->json('messages') ?? [];
        $out = [];
        foreach ($ids as $row) {
            if (! is_string($row['id'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $row['id'])) {
                continue;
            }
            $m = $client->get($base.'/'.$row['id'].'?format=metadata&metadataHeaders=From&metadataHeaders=Subject')->throw()->json() ?? [];
            $head = collect($m['payload']['headers'] ?? [])->mapWithKeys(fn ($h) => [strtolower((string) ($h['name'] ?? '')) => (string) ($h['value'] ?? '')]);
            $from = (string) ($head['from'] ?? '');
            $email = preg_match('/<([^>]+)>/', $from, $x) ? $x[1] : $from;
            $labels = (array) ($m['labelIds'] ?? []);
            $out[] = [
                'external_id' => $row['id'], 'from_name' => trim((string) preg_replace('/<[^>]*>/', '', $from), " \"'") ?: null, 'from_email' => $email ?: null,
                'subject' => $head['subject'] ?? null, 'preview' => html_entity_decode((string) ($m['snippet'] ?? ''), ENT_QUOTES | ENT_HTML5), 'body' => null,
                'received_at' => CarbonImmutable::createFromTimestampMsUTC((int) ($m['internalDate'] ?? 0) ?: (int) (microtime(true) * 1000)),
                'is_read' => ! in_array('UNREAD', $labels, true), 'is_flagged' => in_array('STARRED', $labels, true),
            ];
        }

        return $out;
    }

    private function storeMail(string $userId, string $source, array $mail): void
    {
        foreach (array_chunk($mail, 50) as $chunk) {
            DB::transaction(function () use ($chunk, $userId, $source) {
                foreach ($chunk as $m) {
                    $key = ['user_id' => $userId, 'account' => $source, 'external_id' => mb_substr((string) $m['external_id'], 0, 200)];
                    $text = ['from_name' => $m['from_name'] !== null ? mb_substr((string) $m['from_name'], 0, 160) : null,
                        'from_email' => is_string($m['from_email']) && filter_var($m['from_email'], FILTER_VALIDATE_EMAIL) ? mb_substr($m['from_email'], 0, 255) : null,
                        'subject' => $m['subject'] !== null ? mb_substr((string) $m['subject'], 0, 400) : null, 'preview' => $m['preview'] !== null ? mb_substr((string) $m['preview'], 0, 1000) : null,
                        'body' => $m['body'] !== null ? mb_substr((string) $m['body'], 0, 200000) : null, 'received_at' => $m['received_at'], 'updated_at' => now()];
                    // Read and flagged are the person's own marks here once a message is stored. The provider's marks set them only the first time.
                    DB::table('mail_messages')->where($key)->exists()
                        ? DB::table('mail_messages')->where($key)->update($text)
                        : DB::table('mail_messages')->insert($key + $text + ['id' => (string) Str::uuid(), 'is_read' => $m['is_read'], 'is_flagged' => $m['is_flagged'], 'created_at' => now()]);
                }
            });
        }
    }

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
            DB::table('personal_calendars')->insert(['id' => $calendarId, 'user_id' => $userId, 'name' => app(ProviderAccounts::class)->calendarName($userId, $source) /* lane many-accounts: the account's own name */, 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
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
