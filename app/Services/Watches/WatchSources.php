<?php

namespace App\Services\Watches;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\SpokenTasks;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use App\Services\Timers\Timers;
use App\Support\ReaderLanguage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane watches (W-0737): the sources a watch reads.
 *
 *   monitor   a measure of the person's own monitoring service (Zabbix), read with item.get
 *   device    a device or sensor state through the person's own Home Assistant
 *   timer     one of the person's timers
 *   calendar  one event on the person's own calendar
 *
 * Every outside call goes through the person's own connection on the credential rail with the named
 * use "assistant_tools". A connection the person did not open to the assistant refuses the watch.
 * Nothing is written into the outside service: no trigger, no automation. The node reads.
 */
class WatchSources
{
    public function __construct(private readonly Integrations $integrations, private readonly AssistantAccess $access) {}

    /**
     * The source the words of a new watch mean. "source" holds the source with its current reading.
     * "say" holds the sentence to say instead: a refusal, a "not found", or one plain question.
     *
     * @return array{source?: array<string, mixed>, say?: string}
     */
    public function resolve(string $uid, array $spec): array
    {
        try {
            return match ($spec['kind'] ?? '') {
                'measure' => $this->measure($uid, $spec),
                'device' => $this->device($uid, $spec),
                'timer' => $this->timer($uid, (string) $spec['subject']),
                'calendar' => $this->event($uid, (string) $spec['subject']),
                default => ['say' => __(WatchWords::QUESTION)],
            };
        } catch (\Throwable) {
            return ['say' => __('The service did not answer. Try again in a moment.')];
        }
    }

    /**
     * The current reading of a watch's source.
     * "value" is the reading. "gone" says why the source went away. "error" means no reading this time.
     * "down", when present and true, means the service itself did not answer.
     *
     * @return array{value: ?string, gone: ?string, error: bool, down?: bool}
     */
    public function read(object $w): array
    {
        try {
            return match ((string) $w->source_kind) {
                'monitor' => $this->readMonitor($w),
                'device' => $this->readDevice($w),
                'timer' => $this->readTimer($w),
                'calendar' => $this->readEvent($w),
                default => self::gone(__('The watch has a source this box does not know.')),
            };
        } catch (\Throwable) {
            return ['value' => null, 'gone' => null, 'error' => true, 'down' => true];
        }
    }

    /** A measure: first the monitoring service, then a numeric sensor of Home Assistant. */
    private function measure(string $uid, array $spec): array
    {
        $subject = (string) $spec['subject'];
        $host = null;
        if (($m = \App\Services\Assistant\Voice\CommandWords::current()->match('watch_on_host', $subject)) !== null) {
            [$subject, $host] = [$m['name'], $m['place']];
        }
        [$zabbix, $no, $hasZabbix] = $this->open($uid, 'zabbix');
        if ($no !== null) {
            return ['say' => $no];
        }
        if ($zabbix !== null) {
            $r = $zabbix->post('/api_jsonrpc.php', ['jsonrpc' => '2.0', 'method' => 'item.get', 'id' => 1, 'params' => [
                'output' => ['itemid', 'name', 'lastvalue', 'units', 'value_type'], 'selectHosts' => ['name'],
                'search' => ['name' => $subject], 'monitored' => true, 'sortfield' => 'name', 'limit' => 20,
            ]]);
            $items = $r->successful() ? $r->json('result') : null;
            if (! is_array($items)) {
                return ['say' => __('The monitoring service did not answer. Try again in a moment.')];
            }
            $items = array_values(array_filter($items, fn ($i) => is_array($i) && in_array((string) ($i['value_type'] ?? '0'), ['0', '3'], true)
                && ($host === null || str_contains(SpokenTasks::words((string) ($i['hosts'][0]['name'] ?? '')), $host))));
            $pick = $this->pick($items, $subject, fn ($i) => (string) ($i['name'] ?? ''), fn ($i) => isset($i['hosts'][0]['name']) ? __(':name on :host', ['name' => (string) ($i['name'] ?? ''), 'host' => $i['hosts'][0]['name']]) : (string) ($i['name'] ?? ''));
            if (isset($pick['say'])) {
                return $pick;
            }
            if ($pick !== []) {
                $i = $pick['item'];

                return ['source' => ['kind' => 'monitor', 'provider' => 'zabbix', 'ref' => (string) $i['itemid'], 'name' => (string) $i['name'],
                    'value' => isset($i['lastvalue']) && $i['lastvalue'] !== '' ? (string) $i['lastvalue'] : null, 'unit' => (string) ($i['units'] ?? '')]];
            }
        }
        [$ha, $no, $hasHa] = $this->open($uid, 'home_assistant');
        if ($no !== null) {
            return ['say' => $no];
        }
        if ($ha !== null) {
            $states = $this->states($ha);
            if ($states === null) {
                return ['say' => __('Home Assistant did not answer. Try again in a moment.')];
            }
            $numeric = array_values(array_filter($states, fn ($s) => is_numeric($s['state'] ?? null)));
            $pick = $this->pick($numeric, $subject, fn ($s) => self::entityName($s), fn ($s) => self::entityName($s));
            if (isset($pick['say'])) {
                return $pick;
            }
            if ($pick !== []) {
                $s = $pick['item'];

                return ['source' => ['kind' => 'device', 'provider' => 'home_assistant', 'ref' => (string) $s['entity_id'], 'name' => self::entityName($s),
                    'value' => (string) $s['state'], 'unit' => (string) ($s['attributes']['unit_of_measurement'] ?? '')]];
            }
        }
        if (! $hasZabbix && ! $hasHa) {
            return ['say' => __('Nothing connected can measure :subject. Connect a monitoring service or Home Assistant under Connected services.', ['subject' => $subject])];
        }

        return ['say' => __('I found no measure called :subject.', ['subject' => $subject])];
    }

    /** A device or sensor state through Home Assistant. */
    private function device(string $uid, array $spec): array
    {
        $subject = (string) $spec['subject'];
        [$ha, $no, $hasHa] = $this->open($uid, 'home_assistant');
        if ($no !== null) {
            return ['say' => $no];
        }
        if (! $hasHa || $ha === null) {
            return ['say' => __('I can read devices and sensors through Home Assistant. It is not connected. Connect it under Connected services.')];
        }
        $states = $this->states($ha);
        if ($states === null) {
            return ['say' => __('Home Assistant did not answer. Try again in a moment.')];
        }
        $pick = $this->pick($states, $subject, fn ($s) => self::entityName($s), fn ($s) => self::entityName($s));
        if (isset($pick['say'])) {
            return $pick;
        }
        if ($pick === []) {
            return ['say' => __('I do not know a device or sensor called :subject.', ['subject' => $subject])];
        }
        $s = $pick['item'];

        return ['source' => ['kind' => 'device', 'provider' => 'home_assistant', 'ref' => (string) $s['entity_id'], 'name' => self::entityName($s),
            'value' => (string) ($s['state'] ?? ''), 'unit' => (string) ($s['attributes']['unit_of_measurement'] ?? '')]];
    }

    /** One of the person's own timers. */
    private function timer(string $uid, string $subject): array
    {
        if (! Timers::ready()) {
            return ['say' => __('This box has no timers yet.')];
        }
        if (! $this->access->decide($uid, 'tmr_timers')['allowed']) {
            return ['say' => __('The assistant may not use your timers. You can change that under This box.')];
        }
        $rows = DB::table('person_timers')->where('user_id', $uid)->whereIn('status', Timers::ACTIVE)->orderBy('ends_at')->limit(Timers::MAX_ACTIVE)->get(['id', 'kind', 'name', 'ends_at']);
        $items = array_map(fn ($r) => (array) $r, $rows->all());
        if ($items === []) {
            return ['say' => __('You have no timer running.')];
        }
        $label = fn ($r) => trim(($r['name'] !== '' ? $r['name'].' ' : '').$r['kind']);
        if ($subject === '') {
            if (count($items) > 1) {
                return ['say' => __('Which one? You have: :label.', ['label' => ReaderLanguage::list(array_map($label, $items))])];
            }
            $r = $items[0];
        } else {
            $pick = $this->pick($items, $subject, fn ($r) => (string) $r['name'], $label);
            if (isset($pick['say'])) {
                return $pick;
            }
            if ($pick === []) {
                return ['say' => __('You have no timer called :subject.', ['subject' => $subject])];
            }
            $r = $pick['item'];
        }

        return ['source' => ['kind' => 'timer', 'provider' => null, 'ref' => (string) $r['id'], 'name' => ucfirst($label($r)), 'value' => 'running', 'unit' => '']];
    }

    /** One coming event on the person's own calendar. */
    private function event(string $uid, string $subject): array
    {
        if (($no = $this->access->refusal($uid, 'calendar')) !== null) {
            return ['say' => $no];
        }
        if (! Schema::hasTable('personal_events')) {
            return ['say' => __('This box has no calendar yet.')];
        }
        $q = DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('starts_at', '>', now())->orderBy('starts_at');
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        if (! $lex->is(WatchWords::NEXT_EVENT, $subject)) {
            $like = '%'.addcslashes($lex->withoutTail('watch_event_words', $subject), '%_\\').'%';
            $q->whereRaw('lower(title) like ?', [$like]);
        }
        $e = $q->first(['id', 'title', 'starts_at']);
        if (! $e) {
            return ['say' => __('I found no coming event called :subject on your calendar.', ['subject' => $subject])];
        }

        return ['source' => ['kind' => 'calendar', 'provider' => null, 'ref' => (string) $e->id, 'name' => (string) $e->title,
            'value' => Carbon::parse((string) $e->starts_at)->utc()->toIso8601String(), 'unit' => '']];
    }

    private function readMonitor(object $w): array
    {
        [$client, $no, $connected] = $this->open((string) $w->user_id, (string) $w->source_provider);
        if (! $connected) {
            return self::gone(__('Its monitoring connection was removed.'));
        }
        if ($no !== null || $client === null) {
            return self::gone($no ?? __('The monitoring connection cannot be opened.'));
        }
        $r = $client->post('/api_jsonrpc.php', ['jsonrpc' => '2.0', 'method' => 'item.get', 'id' => 1, 'params' => [
            'output' => ['itemid', 'name', 'lastvalue', 'units'], 'itemids' => [(string) $w->source_ref],
        ]]);
        $result = $r->successful() ? $r->json('result') : null;
        if (! is_array($result)) {
            return ['value' => null, 'gone' => null, 'error' => true, 'down' => true];
        }
        if ($result === []) {
            return self::gone(__('The measure is no longer in the monitoring service.'));
        }
        $value = $result[0]['lastvalue'] ?? null;

        return $value === null || $value === '' ? ['value' => null, 'gone' => null, 'error' => true] : ['value' => (string) $value, 'gone' => null, 'error' => false];
    }

    private function readDevice(object $w): array
    {
        [$client, $no, $connected] = $this->open((string) $w->user_id, (string) $w->source_provider);
        if (! $connected) {
            return self::gone(__('Its Home Assistant connection was removed.'));
        }
        if ($no !== null || $client === null) {
            return self::gone($no ?? __('The Home Assistant connection cannot be opened.'));
        }
        $r = $client->get('/api/states/'.rawurlencode((string) $w->source_ref));
        if ($r->status() === 404) {
            return self::gone(__('The device is no longer in Home Assistant.'));
        }
        if (! $r->successful()) {
            return ['value' => null, 'gone' => null, 'error' => true, 'down' => true];
        }
        $state = $r->json('state');
        if (! is_scalar($state) || in_array((string) $state, ['unavailable', 'unknown', ''], true)) {
            return ['value' => null, 'gone' => null, 'error' => true];
        }

        return ['value' => (string) $state, 'gone' => null, 'error' => false];
    }

    private function readTimer(object $w): array
    {
        if (! Timers::ready()) {
            return self::gone(__('This box has no timers any more.'));
        }
        $t = DB::table('person_timers')->where('id', $w->source_ref)->where('user_id', $w->user_id)->first(['status']);
        if (! $t || $t->status === 'cancelled') {
            return self::gone(__('The timer was cancelled.'));
        }

        return ['value' => in_array($t->status, ['ringing', 'done', 'dismissed'], true) ? 'ended' : 'running', 'gone' => null, 'error' => false];
    }

    private function readEvent(object $w): array
    {
        if (($no = $this->access->refusal((string) $w->user_id, 'calendar', 'read', 'watch')) !== null) {
            return self::gone($no);
        }
        if (! Schema::hasTable('personal_events')) {
            return self::gone(__('This box has no calendar any more.'));
        }
        $e = DB::table('personal_events')->where('id', $w->source_ref)->where('user_id', $w->user_id)->first(['starts_at', 'status', 'deleted_at']);
        if (! $e || $e->deleted_at !== null || $e->status === 'cancelled') {
            return self::gone(__('The event was removed from your calendar.'));
        }

        return ['value' => Carbon::parse((string) $e->starts_at)->utc()->toIso8601String(), 'gone' => null, 'error' => false];
    }

    /**
     * The person's connection to one service, opened for the assistant.
     * Returns the client (or null), the refusal sentence when the person did not open it to the
     * assistant (or null), and whether a connection exists at all.
     *
     * @return array{0: ?PendingRequest, 1: ?string, 2: bool}
     */
    private function open(string $uid, string $provider): array
    {
        if ($provider === '' || ! Schema::hasTable('user_integrations')) {
            return [null, null, false];
        }
        $connected = DB::table('user_integrations')->where('user_id', $uid)->where('provider', $provider)->where('enabled', true)->exists();
        if (! $connected) {
            return [null, null, false];
        }
        $no = null;
        $client = ServiceUses::within(ServiceUses::ASSISTANT_TOOLS, fn () => $this->integrations->client($uid, $provider), $no);
        if ($client === null) {
            $name = (string) (Integrations::provider($provider)['name'] ?? $provider);

            return [null, $no ?? __('Your assistant may not use :name.', ['name' => $name]), true];
        }

        return [$client, null, true];
    }

    /** @return list<array<string, mixed>>|null every entity of Home Assistant, or null when it did not answer */
    private function states(PendingRequest $ha): ?array
    {
        $r = $ha->get('/api/states');
        $all = $r->successful() ? $r->json() : null;

        return is_array($all) ? array_values(array_filter($all, fn ($s) => is_array($s) && isset($s['entity_id']))) : null;
    }

    /** The name of a Home Assistant entity in plain words. */
    private static function entityName(array $s): string
    {
        $name = trim((string) ($s['attributes']['friendly_name'] ?? ''));
        if ($name === '') {
            $name = ucfirst(str_replace('_', ' ', Str::after((string) ($s['entity_id'] ?? ''), '.')));
        }

        return $name;
    }

    /**
     * The one item a spoken name means. An exact name wins. With one item that contains the words,
     * that item. With more, one plain question that names them. An empty array means none.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{item?: array<string, mixed>, say?: string}
     */
    private function pick(array $items, string $subject, callable $nameOf, callable $labelOf): array
    {
        $want = SpokenTasks::words($subject);
        if ($want === '') {
            return [];
        }
        $exact = array_values(array_filter($items, fn ($i) => SpokenTasks::words($nameOf($i)) === $want));
        if (count($exact) === 1) {
            return ['item' => $exact[0]];
        }
        $near = $exact !== [] ? $exact : array_values(array_filter($items, fn ($i) => str_contains(SpokenTasks::words($nameOf($i)), $want)));
        if (count($near) === 1) {
            return ['item' => $near[0]];
        }
        if ($near === []) {
            return [];
        }
        $names = array_slice(array_unique(array_map(fn ($i) => (string) $labelOf($i), $near)), 0, 4);

        return ['say' => __('I found more than one: :names. Which one should I watch?', ['names' => ReaderLanguage::list($names)])];
    }

    /** @return array{value: null, gone: string, error: bool} */
    private static function gone(string $why): array
    {
        return ['value' => null, 'gone' => $why, 'error' => false];
    }
}
