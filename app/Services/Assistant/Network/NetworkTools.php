<?php

namespace App\Services\Assistant\Network;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\Integrations\Integrations;
use App\Services\Monitoring\MonitorReadFailed;
use App\Services\Monitoring\MonitorSources;
use App\Services\Monitoring\UniFiAdapter;
use App\Support\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane network-voice (W-0738). The assistant tools for the network.
 *
 *   nvc_problems  reads the open Zabbix problems aloud, one sentence each
 *   nvc_ack       acknowledges one open Zabbix problem, after the person approves a card
 *   nvc_graph     draws a line chart of one Zabbix measure for the last hour, day or week
 *   nvc_ap        names the access point and the signal of one device on the UniFi network
 *
 * Every tool runs as the person, through the permission check (AssistantAccess) and the one
 * handler entry (AssistantTools::run). The connections are the Zabbix and UniFi sources of the
 * monitoring lane (MonitorSources): the person may use a source they see, which is their own
 * connection, or one that their household or organization owns. The calls go out through
 * Integrations::client with the key of the person who made the connection, under the named use
 * "assistant_tools", so a connection that does not allow the assistant answers with its refusal.
 *
 * The acknowledgement is the only change made in Zabbix. Its tool makes its own approval card,
 * like the ballot tools, so its class is W and not A. The card names the one problem that matched.
 * The change is sent only from that card, after a yes, and only once.
 *
 * The graph is drawn by the node from the numbers. No picture is fetched from Zabbix. The last
 * graph of a person is held in the cache for a short time, and the person's screen is asked to
 * open the graph page.
 */
class NetworkTools
{
    public const PROBLEMS = 'nvc_problems';

    public const ACK = 'nvc_ack';

    public const GRAPH = 'nvc_graph';

    public const AP = 'nvc_ap';

    /** The tools this class answers for. */
    public const TOOLS = [self::PROBLEMS, self::ACK, self::GRAPH, self::AP];

    /** The ranges a graph takes, in seconds. */
    public const RANGES = ['hour' => 3600, 'day' => 86400, 'week' => 604800];

    /** The page that draws the last graph. */
    public const GRAPH_PAGE = '/machines/graph';

    public const NOT_READY = 'Machine and network monitoring is not set up on this box yet.';

    private const RANGE_WORDS = ['hour' => 'the last hour', 'day' => 'the last day', 'week' => 'the last week'];

    /** Zabbix units in plain words. A unit not listed here is said as Zabbix writes it. */
    private const UNIT_WORDS = [
        'bps' => 'bits per second', 'Bps' => 'bytes per second', 'B' => 'bytes', '%' => 'percent', 's' => 'seconds', 'ms' => 'milliseconds',
        'C' => 'degrees Celsius', '°C' => 'degrees Celsius', 'rpm' => 'turns a minute', 'W' => 'watts', 'V' => 'volts', 'A' => 'amperes', 'dBm' => 'dBm', 'vps' => 'values per second',
    ];

    /** Words that name no part of a problem or a device. */
    private const STOP = ['the', 'a', 'an', 'my', 'our', 'on', 'of', 'in', 'for', 'problem', 'problems', 'alert', 'alerts', 'issue', 'issues', 'please', 'that', 'this', 'one', 'device'];

    private const COUNT_WORDS = [2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine'];

    /** The most matches a question about "which one" names. */
    private const CHOICES = 4;

    private static ?bool $ackColumns = null;

    public function __construct(
        private readonly MonitorSources $sources,
        private readonly Integrations $integrations,
        private readonly ZabbixActs $zabbix,
        private readonly UniFiStations $unifi,
        private readonly Approvals $approvals,
    ) {}

    // ── Words ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Spoken words that name one of these tools. The words are run through the permission check
     * and the one handler entry. Null when the words are not about the network, so other commands can take them.
     */
    public function phrase(string $userId, string $t): ?string
    {
        $call = self::words($t);
        // A node with no monitoring tables leaves the words to the other commands and to the assistant.
        if ($call === null || ! MonitorSources::ready()) {
            return null;
        }
        $d = app(AssistantAccess::class)->call($userId, $call[0], 'voice');
        if (! $d['allowed']) {
            return (string) $d['text'];
        }

        $said = (string) app(AssistantTools::class)->run($d['permit'], $call[1])['text'];
        // Lane voice-join: a spoken run writes the same assistant audit entry as a typed run.
        \App\Services\Assistant\Voice\ToolAudit::ran($userId, $call[0]);

        return $said;
    }

    /**
     * The tool and its values for words in the plain form (lower case, letters, digits and spaces).
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public static function words(string $t): ?array
    {
        $t = trim((string) preg_replace('/^(please|can you|could you|would you) /', '', $t));
        if (preg_match('/^(?:what|which|any) (?:open )?(?:problems|alerts|issues)(?: are| is)?(?: there)?(?: open| now| open now)?$/', $t)
            || preg_match('/^(?:read|list|tell me|say) (?:the |my )?open (?:problems|alerts)$/', $t) || $t === 'open problems'
            || preg_match('/^(?:what|which|any) (?:network )?(?:devices|machines)(?: are| is)? (?:offline|down|online)$|^(?:is|are) (?:the |my )?network devices online$/', $t)) {
            return [self::PROBLEMS, []];
        }
        // The speech program of a box can write "acknowledged" for "acknowledge", and "HP" for "AP" (heard on Vinculum, 2026-12-23).
        // It can also hear "I acknowledged" (heard on Voyager the same day). Then the word problem, alert or issue must be there.
        if (preg_match('/^(?:acknowledged?|ack) (.+)$/', $t, $m) || preg_match('/^i (?:have )?acknowledged? (.*\b(?:problem|alert|issue)s?\b.*)$/', $t, $m)) {
            return [self::ACK, ['problem' => trim($m[1])]];
        }
        $g = str_replace(['twenty four hours', '24 hours', 'seven days', '7 days', 'sixty minutes', '60 minutes'], ['day', 'day', 'week', 'week', 'hour', 'hour'], $t);
        if (preg_match('/^(?:graph|chart|plot|draw a graph of|show (?:me )?a graph of|make a graph of)(?: the| my)? (.+?)(?: for| over| in)(?: the)? (?:last|past) (hour|day|week)$/', $g, $m)) {
            return [self::GRAPH, ['measure' => trim($m[1]), 'range' => $m[2]]];
        }
        if (preg_match('/^(?:graph|chart|plot|draw a graph of|show (?:me )?a graph of|make a graph of)(?: the| my)? (.+)$/', $g, $m)) {
            return [self::GRAPH, ['measure' => trim($m[1]), 'range' => 'day']];
        }
        if (preg_match('/^(?:which|what) (?:access point|ap|a p|hp|h p|app|wifi point|wi fi point) (?:is )?(?:the |my )?(.+?) (?:on|connected to|using)$/', $t, $m)) {
            return [self::AP, ['device' => trim($m[1])]];
        }

        return null;
    }

    /** Text in the plain form the spoken commands use. */
    public static function normal(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower(str_replace("'", '', $s)))));
    }

    // ── The handler ───────────────────────────────────────────────────────────────────────────

    /**
     * One tool call. AssistantTools::run reaches here only with a permit for the person.
     * When the call carries the person's words (text), the missing values are read from them.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (! MonitorSources::ready()) {
            return self::say(__(self::NOT_READY));
        }
        $args = self::filled($toolId, $args);

        return match ($toolId) {
            self::PROBLEMS => $this->problems($userId),
            self::ACK => array_key_exists('card', $args) ? $this->finish($userId, (string) $args['card']) : $this->ask($userId, (string) ($args['problem'] ?? '')),
            self::GRAPH => $this->graph($userId, (string) ($args['measure'] ?? ''), (string) ($args['range'] ?? 'day')),
            self::AP => $this->accessPoint($userId, (string) ($args['device'] ?? '')),
            default => self::say(__('That tool is not built yet.')),
        };
    }

    /**
     * The values of a call, with the ones it lacks read from the person's words.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private static function filled(string $toolId, array $args): array
    {
        $text = is_string($args['text'] ?? null) ? $args['text'] : '';
        if ($text === '') {
            return $args;
        }
        $parsed = self::words(self::normal($text));
        if ($parsed !== null && $parsed[0] === $toolId) {
            foreach ($parsed[1] as $key => $value) {
                if (trim((string) (is_scalar($args[$key] ?? null) ? $args[$key] : '')) === '') {
                    $args[$key] = $value;
                }
            }
        }

        return $args;
    }

    // ── The open problems ─────────────────────────────────────────────────────────────────────

    /** @return array{text: string, data: array<string, mixed>} */
    private function problems(string $userId): array
    {
        $watched = array_merge($this->sourcesOf($userId, 'unifi')[0], $this->sourcesOf($userId, 'snmp')[0]);
        $devices = $watched === [] ? null : $this->watched($watched);
        [$sources, $no] = $this->sourcesOf($userId, 'zabbix');
        if ($no !== null) {
            return $devices === null ? self::say($no) : self::say($devices, ['problems' => []]);
        }
        $ids = array_map(fn ($s) => (string) $s->id, $sources);
        $q = DB::table('monitor_problems')->whereIn('source_id', $ids)->where('status', 'open');
        $total = (clone $q)->count();
        if ($total === 0) {
            return self::say(trim(__('No problems are open.').' '.$devices), ['problems' => []]);
        }
        $limit = max(1, (int) config('network_voice.problems_spoken', 10));
        $columns = ['id', 'host', 'name', 'severity', 'opened_at'];
        if (self::ackColumns()) {
            $columns[] = 'acknowledged_at';
        }
        $rows = (clone $q)->orderByDesc('severity')->orderBy('opened_at')->limit($limit)->get($columns);
        $tz = $this->zone($userId);
        $lines = [$total === 1 ? __('One problem is open.') : __(':total problems are open.', ['total' => $total])];
        foreach ($rows as $p) {
            $lines[] = __('On :host, :name, since :when:value.', ['host' => self::clean((string) $p->host), 'name' => self::clean((string) $p->name), 'when' => $this->when((string) $p->opened_at, $tz), 'value' => (! empty($p->acknowledged_at) ? __(', acknowledged') : '')]);
        }
        if ($total > $rows->count()) {
            $lines[] = __(':total more are on the Machines and network page.', ['total' => ($total - $rows->count())]);
        }

        if ($devices !== null) {
            $lines[] = $devices;
        }

        return self::say(implode("\n", $lines), ['problems' => $rows->map(fn ($p) => ['id' => (string) $p->id, 'host' => (string) $p->host, 'name' => (string) $p->name])->all()]);
    }

    /** Work row W-0849: the devices this box watches itself over SNMP and the devices of a UniFi controller, in one or two sentences. */
    private function watched(array $sources): string
    {
        $rows = DB::table('monitor_devices')->whereIn('source_id', array_map(fn ($s) => (string) $s->id, $sources))->where('kind', '!=', 'port')->orderBy('name')->limit(50)->get(['name', 'state']);
        $off = $rows->where('state', 'offline')->map(fn ($d) => self::clean((string) $d->name))->values()->all();
        if ($rows->isEmpty()) {
            return __('No watched device has answered yet.');
        }
        if ($off === []) {
            return $rows->count() === 1 ? __('The watched device :name is online.', ['name' => self::clean((string) $rows[0]->name)]) : __('All :count watched devices are online.', ['count' => $rows->count()]);
        }

        return count($off) === 1 ? __('The device :off is offline.', ['off' => $off[0]]) : __(':count devices are offline: :off.', ['count' => count($off), 'off' => implode(', ', $off)]);
    }

    // ── Acknowledge ───────────────────────────────────────────────────────────────────────────

    /**
     * Finds the one open problem the words name and makes the approval card for it.
     * Nothing is sent to Zabbix here.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    private function ask(string $userId, string $said): array
    {
        [$sources, $no] = $this->sourcesOf($userId, 'zabbix');
        if ($no !== null) {
            return self::say($no);
        }
        $words = self::tokens($said);
        if ($words === []) {
            return self::say(__('Say which problem. For example: acknowledge the disk problem.'));
        }
        $q = DB::table('monitor_problems')->whereIn('source_id', array_map(fn ($s) => (string) $s->id, $sources))->where('status', 'open');
        if (self::ackColumns()) {
            $q->whereNull('acknowledged_at');
        }
        $rows = $q->orderByDesc('severity')->orderBy('opened_at')->limit(max(1, (int) config('network_voice.problems_matched', 200)))
            ->get(['id', 'source_id', 'host', 'name']);
        $hits = $rows->filter(fn ($p) => self::covers(self::normal($p->host.' '.$p->name), $words))->values();
        if ($hits->isEmpty()) {
            return self::say(__('No open problem that is not acknowledged matches ":words".', ['words' => implode(' ', $words)]));
        }
        if ($hits->count() > 1) {
            return self::say(self::whichOne($hits->map(fn ($p) => self::problemWords($p))->all(), 'problems').' '.__('Say acknowledge and more words from its name.'));
        }
        $p = $hits->first();
        // One card waits at a time. An earlier acknowledge card that is still waiting is closed.
        DB::table('assistant_approvals')->where('user_id', $userId)->where('tool', self::ACK)->where('status', 'pending')
            ->update(['status' => 'rejected', 'decided_via' => 'replaced', 'decided_at' => now(), 'updated_at' => now()]);
        $card = $this->approvals->create($userId, [
            'kind' => 'tool', 'risk' => 'normal', 'minutes' => max(1, (int) config('network_voice.card_minutes', 10)), 'tool' => self::ACK,
            'title' => mb_substr(__('Acknowledge in Zabbix: :host: :name', ['host' => self::clean((string) $p->host), 'name' => self::clean((string) $p->name)]), 0, 200),
            'detail' => __('The box tells Zabbix that this problem is acknowledged, with the note: ":note" Nothing else changes in Zabbix.', ['note' => $this->note($userId)]),
        ]);
        $id = (string) $card->id;
        DB::table('assistant_approvals')->where('id', $id)->update(['tool' => self::ACK, 'tool_args' => json_encode(['card' => $id, 'problem' => (string) $p->id])]);
        $this->approvals->asked($userId, $id);

        return self::say(__('Acknowledge :value? It needs your approval. It is waiting on your screen. You can also say approve or reject.', ['value' => self::problemWords($p)]), [
            'approval' => ['id' => $id, 'title' => (string) $card->title, 'detail' => $card->detail, 'risk' => (string) $card->risk, 'expires_at' => (string) $card->expires_at],
        ]);
    }

    /**
     * Sends the acknowledgement of an approved card, once. The card must be approved and taken
     * by the run that follows the yes (AssistantService::runApproved marks it taken). The problem
     * is read from the card itself, never from the values of the call.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    private function finish(string $userId, string $cardId): array
    {
        $row = Str::isUuid($cardId) ? DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)->where('tool', self::ACK)
            ->where('status', 'approved')->where('result', '')->first(['id', 'tool_args']) : null;
        if ($row === null) {
            return self::say(__('That card is no longer waiting. Say acknowledge and the problem again.'));
        }
        $problemId = (string) ((json_decode((string) $row->tool_args, true) ?: [])['problem'] ?? '');
        $p = Str::isUuid($problemId) ? DB::table('monitor_problems')->where('id', $problemId)->first() : null;
        if ($p === null) {
            return self::say(__('That problem is not on this box any more. Nothing was sent.'));
        }
        if ($p->status !== 'open') {
            return self::say(__('Zabbix already says that problem is resolved. Nothing was sent.'));
        }
        if (self::ackColumns() && ! empty($p->acknowledged_at)) {
            return self::say(__('That problem is already acknowledged. Nothing was sent.'));
        }
        $source = DB::table('monitor_sources')->where('id', $p->source_id)->first();
        if ($source === null || ! $this->sources->sees($userId, $source)) {
            return self::say(__('You may not use that Zabbix connection. Nothing was sent.'));
        }
        $client = $this->integrations->client((string) $source->user_id, (string) $source->provider);
        if ($client === null) {
            return self::say(__('The Zabbix connection is off, or its key cannot be opened. Nothing was sent.'));
        }
        try {
            $ok = $this->zabbix->acknowledge($client, (string) $p->external_id, $this->note($userId));
        } catch (MonitorReadFailed $e) {
            return self::say($e->getMessage().' '.__('Nothing was acknowledged.'));
        } catch (\Illuminate\Http\Client\ConnectionException) {
            // The request may have left the box before the wait ended. Seen on a slow real server (W-0738):
            // Zabbix kept the acknowledgement after the box had stopped waiting. The next read of Zabbix shows which it is.
            return self::say(__('Zabbix did not answer in time. The acknowledgement may still have reached it. The box reads Zabbix again in a few minutes and shows the result.'));
        } catch (\Throwable) {
            // Only plain words are said. The error of a request can hold the address of the service.
            return self::say(__('Zabbix did not answer. Nothing was acknowledged.'));
        }
        if (! $ok) {
            return self::say(__('Zabbix did not confirm the acknowledgement. Look at the problem in Zabbix.'));
        }
        $this->mark($userId, $p);

        return self::say(__('Acknowledged in Zabbix: :value.', ['value' => self::problemWords($p)]), ['problem' => (string) $p->id]);
    }

    /** Marks the problem as acknowledged on the node, and adds a line to its task. */
    private function mark(string $userId, object $p): void
    {
        if (self::ackColumns()) {
            DB::table('monitor_problems')->where('id', $p->id)->update(['acknowledged_at' => now(), 'acknowledged_by' => $userId, 'updated_at' => now()]);
        }
        if (! empty($p->task_id) && Schema::hasTable('personal_tasks')) {
            $notes = (string) DB::table('personal_tasks')->where('id', $p->task_id)->value('notes');
            DB::table('personal_tasks')->where('id', $p->task_id)->update([
                'notes' => mb_substr(trim($notes."\n".__('Acknowledged in Zabbix by :person_name at :to_iso8601_string.', ['person_name' => $this->personName($userId), 'to_iso8601_string' => now()->toIso8601String()])), -4000), 'updated_at' => now(),
            ]);
        }
    }

    /** The note Zabbix keeps with the acknowledgement. It names the person. */
    private function note(string $userId): string
    {
        return __('Acknowledged by :person_name through the Statecraft assistant.', ['person_name' => $this->personName($userId)]);
    }

    private function personName(string $userId): string
    {
        $u = DB::table('users')->where('id', $userId)->first();
        $name = $u ? trim((string) (($u->display_name ?? null) ?: ($u->name ?? ''))) : '';

        return $name !== '' ? mb_substr($name, 0, 80) : __('a member of this box');
    }

    // ── The graph ─────────────────────────────────────────────────────────────────────────────

    /** @return array{text: string, data: array<string, mixed>} */
    private function graph(string $userId, string $measure, string $range): array
    {
        [$sources, $no] = $this->sourcesOf($userId, 'zabbix');
        if ($no !== null) {
            return self::say($no);
        }
        $measure = trim((string) preg_replace('/\s+/', ' ', $measure));
        if ($measure === '') {
            return self::say(__('Say what to graph. For example: graph WAN for the last day.'));
        }
        $range = isset(self::RANGES[strtolower(trim($range))]) ? strtolower(trim($range)) : 'day';
        // "Agent availability on Voyager": the words after the last "on" can name the machine.
        $name = $measure;
        $machine = [];
        if (preg_match('/^(.+) on (.+)$/iu', $measure, $m) && self::nameWords($m[1]) !== []) {
            $name = $m[1];
            $machine = self::tokens($m[2]);
        }
        $found = [];
        $failed = null;
        $closed = false;
        foreach ($sources as $source) {
            $client = $this->integrations->client((string) $source->user_id, (string) $source->provider);
            if ($client === null) {
                $closed = true;

                continue;
            }
            try {
                foreach ($this->measures($client, $measure, $name, $machine) as $item) {
                    $found[] = ['client' => $client, 'item' => $item];
                }
            } catch (MonitorReadFailed $e) {
                $failed = $e->getMessage();
            } catch (\Throwable) {
                $failed = __('Zabbix did not answer.');
            }
        }
        if ($found === []) {
            return self::say($failed ?? ($closed ? __('The Zabbix connection is off, or its key cannot be opened.') : __('Zabbix has no measure whose name holds ":measure".', ['measure' => $measure])));
        }
        // A name that is exactly the words wins over names that only hold them.
        $exact = array_values(array_filter($found, fn ($f) => in_array(self::normal($f['item']['name']), [self::normal($measure), self::normal($name)], true)));
        $pick = count($exact) === 1 ? $exact[0] : (count($found) === 1 ? $found[0] : null);
        if ($pick === null) {
            $some = count($exact) > 1 ? $exact : $found;
            $choices = array_map(fn ($f) => self::onHost($f['item']), $some);
            // One name on several machines: only the machine tells them apart.
            $next = count(array_unique(array_map(fn ($f) => self::normal($f['item']['name']), $some))) === 1
                ? __('Say the same words, then the word on, then the name of the machine.') : __('Say graph and the full name of the measure.');

            return self::say(self::whichOne($choices, 'measures').' '.$next);
        }
        $item = $pick['item'];
        if (! in_array($item['type'], ZabbixActs::NUMERIC_TYPES, true)) {
            return self::say(__(':name holds text, not numbers, so it has no graph.', ['name' => self::clean($item['name'])]));
        }
        $till = now()->getTimestamp();
        $from = $till - self::RANGES[$range];
        $limit = max(10, (int) config('network_voice.read_points', 2000));
        try {
            // A day or a week reads the hourly averages. When Zabbix keeps none yet, the readings are read instead.
            $points = $range === 'hour' ? [] : $this->zabbix->series($pick['client'], $item, $from, $till, $limit, true);
            if ($points === []) {
                $points = $this->zabbix->series($pick['client'], $item, $from, $till, $limit, false);
            }
        } catch (MonitorReadFailed $e) {
            return self::say($e->getMessage());
        } catch (\Throwable) {
            return self::say(__('Zabbix did not answer.'));
        }
        $what = self::onHost($item);
        if ($points === []) {
            return self::say(__('Zabbix has no numbers for :what in :range_words.', ['what' => $what, 'range_words' => __(self::RANGE_WORDS[$range])]));
        }
        $values = array_column($points, 1);
        $low = min($values);
        $high = max($values);
        $latest = (float) end($values);
        $unitWords = self::unitWords($item['units']);
        $graph = [
            'title' => $what, 'unit' => $item['units'], 'unit_words' => $unitWords, 'range' => $range, 'range_words' => __(self::RANGE_WORDS[$range]),
            'from' => CarbonImmutable::createFromTimestamp($from)->toIso8601String(), 'till' => CarbonImmutable::createFromTimestamp($till)->toIso8601String(),
            'points' => self::fold($points, max(2, (int) config('network_voice.graph_points', 240))),
            'low' => $low, 'high' => $high, 'latest' => $latest, 'made_at' => now()->toIso8601String(),
        ];
        Cache::put(self::graphKey($userId), $graph, max(60, (int) config('network_voice.graph_seconds', 900)));
        // The person's screen opens the graph page. The display follows within a few seconds.
        VoiceCommands::sendToScreen($userId, 'nav', self::GRAPH_PAGE);
        $in = $unitWords !== '' ? __(', in :unit', ['unit' => $unitWords]) : '';

        return self::say(__(':what over :range_words:in: low :low, high :high, latest :latest. The graph is on your screen.', ['what' => $what, 'range_words' => __(self::RANGE_WORDS[$range]), 'in' => $in, 'low' => self::amount($low), 'high' => self::amount($high), 'latest' => self::amount($latest)]),
            ['graph' => $graph]);
    }

    /**
     * The measures the words name. With a machine named, the measures of that machine; when it has none, the
     * whole text is read as the name of a measure, because a name can hold the word "on" itself.
     *
     * @param  list<string>  $machine
     * @return list<array{id: string, name: string, units: string, type: int, host: string}>
     */
    private function measures(\Illuminate\Http\Client\PendingRequest $client, string $measure, string $name, array $machine): array
    {
        $limit = max(1, (int) config('network_voice.items_found', 200));
        if ($machine !== []) {
            $there = array_values(array_filter($this->zabbix->items($client, self::nameWords($name), $limit), fn ($i) => self::covers(self::normal($i['host']), $machine)));
            if ($there !== []) {
                return self::startingWith($there, $name);
            }
        }

        return self::startingWith($this->zabbix->items($client, self::nameWords($measure), $limit), $measure);
    }

    /** Zabbix finds "wan" inside "swan" too. The names where each word starts a word come first, when there are any. */
    private static function startingWith(array $items, string $said): array
    {
        $words = self::nameWords($said);
        $whole = array_values(array_filter($items, fn ($i) => self::covers(self::normal($i['name']), $words)));

        return $whole !== [] ? $whole : $items;
    }

    /**
     * The words of a measure's name in any alphabet, without the small words. "Percent" is written as a mark in Zabbix.
     *
     * @return list<string>
     */
    private static function nameWords(string $said): array
    {
        $all = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($said), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($all, fn ($w) => $w !== 'percent' && ! in_array($w, self::STOP, true)))) ?: array_slice($all, 0, 1);
    }

    /** "Bits received on Gateway" */
    private static function onHost(array $item): string
    {
        return $item['host'] !== '' ? __(':measure on :host', ['measure' => self::clean($item['name']), 'host' => self::clean($item['host'])]) : self::clean($item['name']);
    }

    /** The cache key of a person's last graph. */
    public static function graphKey(string $userId): string
    {
        return 'nvc:graph:'.$userId;
    }

    /**
     * The person's last graph, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function lastGraph(string $userId): ?array
    {
        $g = Cache::get(self::graphKey($userId));

        return is_array($g) ? $g : null;
    }

    /**
     * The points folded down to at most $max: each point is the average of a run of readings, at the time of its middle reading.
     *
     * @param  list<array{0: int, 1: float}>  $points
     * @return list<array{0: int, 1: float}>
     */
    public static function fold(array $points, int $max): array
    {
        $n = count($points);
        if ($n <= $max) {
            return $points;
        }
        $out = [];
        for ($i = 0; $i < $max; $i++) {
            $start = (int) floor($i * $n / $max);
            $end = (int) floor(($i + 1) * $n / $max);
            $slice = array_slice($points, $start, max(1, $end - $start));
            if ($slice === []) {
                continue;
            }
            $out[] = [(int) $slice[intdiv(count($slice), 2)][0], array_sum(array_column($slice, 1)) / count($slice)];
        }

        return $out;
    }

    /** A number said in plain words: at most three figures, with thousand, million or billion. */
    public static function amount(float $v): string
    {
        $abs = abs($v);

        return match (true) {
            $abs >= 1e12 => __(':number trillion', ['number' => self::figures($v / 1e12)]),
            $abs >= 1e9 => __(':number billion', ['number' => self::figures($v / 1e9)]),
            $abs >= 1e6 => __(':number million', ['number' => self::figures($v / 1e6)]),
            $abs >= 1e3 => __(':number thousand', ['number' => self::figures($v / 1e3)]),
            default => self::figures($v),
        };
    }

    private static function figures(float $v): string
    {
        $abs = abs($v);
        $decimals = $abs >= 100 ? 0 : ($abs >= 10 ? 1 : 2);
        return \App\Support\ReaderLanguage::number(round($v, $decimals), $decimals, false, true);
    }

    /** The unit in plain words, or the unit as Zabbix writes it when it is not known here. */
    public static function unitWords(string $units): string
    {
        $units = trim($units);

        return isset(self::UNIT_WORDS[$units]) ? __(self::UNIT_WORDS[$units]) : $units;
    }

    // ── The access point ──────────────────────────────────────────────────────────────────────

    /** @return array{text: string, data: array<string, mixed>} */
    private function accessPoint(string $userId, string $device): array
    {
        [$sources, $no] = $this->sourcesOf($userId, 'unifi');
        if ($no !== null) {
            return self::say($no);
        }
        $wanted = self::normal($device);
        $words = self::tokens($device);
        if ($words === []) {
            return self::say(__('Say the name of the device. For example: which access point is the phone on.'));
        }
        $exact = [];
        $partial = [];
        $failed = null;
        $closed = false;
        foreach ($sources as $source) {
            $client = $this->integrations->client((string) $source->user_id, (string) $source->provider);
            if ($client === null) {
                $closed = true;

                continue;
            }
            try {
                $clients = $this->clientsOf($source, $client);
            } catch (MonitorReadFailed $e) {
                $failed = $e->getMessage();

                continue;
            } catch (\Throwable) {
                $failed = __('The UniFi controller did not answer.');

                continue;
            }
            foreach ($clients as $c) {
                $name = self::normal($c['name']);
                $key = $source->id.'|'.($c['mac'] !== '' ? $c['mac'] : $name);
                if ($name === $wanted) {
                    $exact[$key] = ['source' => $source, 'client' => $c];
                } elseif (self::covers($name, $words)) {
                    $partial[$key] = ['source' => $source, 'client' => $c];
                }
            }
        }
        $hits = array_values($exact !== [] ? $exact : $partial);
        if ($hits === []) {
            return self::say($failed ?? ($closed ? __('The UniFi connection is off, or its key cannot be opened.') : __('No device named ":device" is on the network now.', ['device' => trim($device)])));
        }
        if (count($hits) > 1) {
            return self::say(self::whichOne(array_map(fn ($h) => self::clean($h['client']['name']), $hits), 'devices').' '.__('Say the full name of the device.'));
        }
        ['source' => $source, 'client' => $c] = $hits[0];
        $name = self::clean($c['name']);
        if ($c['wired']) {
            return self::say(__(':name is wired. It is not on an access point.', ['name' => $name]), ['device' => $c['name'], 'access_point' => null]);
        }
        if ($c['ap'] === null && ($c['device'] ?? null) === null) {
            return self::say(__(':name is on the network, but the controller does not say which access point it uses.', ['name' => $name]), ['device' => $c['name'], 'access_point' => null]);
        }
        // The access point is named from the device table of the monitoring lane.
        $ap = null;
        foreach (DB::table('monitor_devices')->where('source_id', $source->id)->whereNotNull('mac')->orderBy('name')
            ->limit(max(1, (int) config('monitoring.devices_shown', 2000)))->get(['name', 'mac', 'external_id']) as $d) {
            if ($c['ap'] !== null ? UniFiStations::mac((string) $d->mac) === $c['ap'] : (string) $d->external_id === $c['device']) {
                $ap = (string) $d->name;
                break;
            }
        }
        $signal = $c['signal'] !== null ? ' '.__('The signal is :signal dBm, which is :signal_2.', ['signal' => $c['signal'], 'signal_2' => self::signalWords($c['signal'])]) : '';
        if ($ap === null) {
            return self::say(__(':name is on an access point that the device table does not know yet. The box reads the controller again in a few minutes.:signal', ['name' => $name, 'signal' => $signal]),
                ['device' => $c['name'], 'access_point' => null, 'signal' => $c['signal']]);
        }

        return self::say(__(':name is on the access point :ap.:signal', ['name' => $name, 'ap' => self::clean($ap), 'signal' => $signal]), ['device' => $c['name'], 'access_point' => $ap, 'signal' => $c['signal']]);
    }

    /**
     * The clients of one controller. The older client call is asked first: it names the signal. A controller that does
     * not serve it, or refuses the key for it, is asked for the official client list, which names the access point only.
     *
     * @return list<array<string, mixed>>
     */
    private function clientsOf(object $source, \Illuminate\Http\Client\PendingRequest $client): array
    {
        $adapter = app(UniFiAdapter::class);
        $config = json_decode((string) DB::table('user_integrations')->where('user_id', $source->user_id)->where('provider', $source->provider)->value('config'), true) ?: [];
        $site = trim((string) ($config['site'] ?? '')) ?: 'default';
        $account = trim((string) ($config['username'] ?? '')) !== '';
        $prefix = $account ? $adapter->accountPrefix($client) : $adapter->prefix($client);
        $most = max(1, (int) config('network_voice.clients_read', 2000));
        try {
            return $this->unifi->clients($client, $site, $most, $prefix);
        } catch (MonitorReadFailed $e) {
            if ($account) {
                // An account opens the older calls only.
                throw $e;
            }
            $siteId = $adapter->siteId($client, $site, $prefix);
            if ($siteId === null) {
                throw $e;
            }
            $size = max(1, min(200, (int) config('monitoring.page_size', 100)));

            return array_map(fn ($c) => ['name' => $c['name'] ?? $c['mac'], 'mac' => UniFiStations::mac($c['mac']), 'ap' => null, 'device' => $c['device'], 'signal' => null, 'wired' => $c['wired'], 'network' => null],
                $adapter->clients($client, $siteId, $size, (int) ceil($most / $size), $prefix));
        }
    }

    /** A Wi-Fi signal in dBm in plain words. */
    public static function signalWords(int $dbm): string
    {
        return match (true) {
            $dbm >= -55 => __('strong'),
            $dbm >= -67 => __('good'),
            $dbm >= -75 => __('fair'),
            default => __('weak'),
        };
    }

    // ── Shared parts ──────────────────────────────────────────────────────────────────────────

    /**
     * The connections of one kind the person may use now, or the plain sentence of why there are none.
     * A connection whose row was removed or switched off counts as not connected.
     *
     * @return array{0: list<object>, 1: ?string}
     */
    private function sourcesOf(string $userId, string $kind): array
    {
        $name = ['zabbix' => 'Zabbix', 'snmp' => 'SNMP'][$kind] ?? 'UniFi';
        $seen = array_values(array_filter($this->sources->visibleTo($userId), fn ($s) => $s->kind === $kind));
        $live = [];
        foreach (array_slice($seen, 0, max(1, (int) config('network_voice.sources_read', 5))) as $s) {
            if ((bool) DB::table('user_integrations')->where('user_id', $s->user_id)->where('provider', $s->provider)->value('enabled')) {
                $live[] = $s;
            }
        }
        if ($live !== []) {
            return [$live, null];
        }
        if ($seen === [] && DB::table('monitor_sources')->where('kind', $kind)->exists()) {
            return [[], __('You may not use the :name connection on this box. Ask the person who connected it to give it to your household or organization.', ['name' => $name])];
        }

        return [[], __(':name is not connected. Connect it under Settings, Services.', ['name' => $name])];
    }

    /** "Two problems match. Which one: A, or B?" */
    private static function whichOne(array $choices, string $kind): string
    {
        $count = count($choices);
        $choices = array_values(array_unique($choices));
        $shown = array_slice($choices, 0, self::CHOICES);
        $list = count($shown) > 1 ? __(':first, or :last', ['first' => implode(', ', array_slice($shown, 0, -1)), 'last' => end($shown)]) : (string) ($shown[0] ?? '');

        $named = ['count_words' => isset(self::COUNT_WORDS[$count]) ? __(self::COUNT_WORDS[$count]) : (string) $count, 'list' => $list];

        return match ($kind) {
            'problems' => __(':count_words problems match. Which one: :list?', $named),
            'measures' => __(':count_words measures match. Which one: :list?', $named),
            default => __(':count_words devices match. Which one: :list?', $named),
        };
    }

    /** "Disk space is low on /srv, on Storage box" */
    private static function problemWords(object $p): string
    {
        return __(':problem, on :host', ['problem' => self::clean((string) $p->name), 'host' => self::clean((string) $p->host)]);
    }

    /**
     * The words that name a thing, without the small words.
     *
     * @return list<string>
     */
    private static function tokens(string $said): array
    {
        $out = [];
        foreach (explode(' ', self::normal($said)) as $w) {
            if ($w !== '' && ! in_array($w, self::STOP, true)) {
                $out[] = $w;
            }
        }

        return array_values(array_unique($out));
    }

    /** Does every word start a word of the text? */
    private static function covers(string $hay, array $words): bool
    {
        foreach ($words as $w) {
            if (! preg_match('/(?<![a-z0-9])'.preg_quote($w, '/').'/', $hay)) {
                return false;
            }
        }

        return $words !== [];
    }

    /** A name from an outside service, made safe to say: one line, no closing full stop, at most 160 characters. */
    private static function clean(string $s): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));

        return mb_substr(rtrim($s, '. ') ?: 'unknown', 0, 160);
    }

    private function zone(string $userId): string
    {
        $tz = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }

    /** A time in the person's own zone: the hour for today, else the day and the hour. */
    private function when(string $at, string $tz): string
    {
        if ($at === '') {
            return __('an unknown time');
        }
        try {
            $t = CarbonImmutable::parse($at)->setTimezone($tz);
        } catch (\Throwable) {
            return __('an unknown time');
        }

        return $t->isSameDay(now()->setTimezone($tz)) ? $t->format('H:i') : SpokenTime::date($t, 'D j M H:i');
    }

    /** Are the acknowledgement columns there? Only a yes is kept; a no is read again. */
    private static function ackColumns(): bool
    {
        return (self::$ackColumns ?? false) ?: (self::$ackColumns = Schema::hasColumn('monitor_problems', 'acknowledged_at') && Schema::hasColumn('monitor_problems', 'acknowledged_by'));
    }

    /** Forgets what was read about the columns. Tests that build the tables call this. */
    public static function reset(): void
    {
        self::$ackColumns = null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{text: string, data: array<string, mixed>}
     */
    private static function say(string $text, array $data = []): array
    {
        return ['text' => $text, 'data' => $data];
    }
}
