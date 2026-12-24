<?php

namespace App\Services\Notifier;

use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Display\DisplayAlerts;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifier\Rules\FloodRule;
use App\Services\Notifier\Rules\LiveActivityRule;
use App\Services\Notifier\Rules\PresenceRule;
use App\Services\Notifier\Rules\QuietHoursRule;
use App\Support\ReaderLanguage;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Lane notifier (W-0736) - the one entry point for a signal to people.
 *
 * Other code raises a signal with one call:
 *
 *   app(Notifier::class)->signal('backup', 'person', $userId, 2, 'The backup finished', 'All files are saved.', 'backup:nightly');
 *   app(Notifier::class)->toPerson($userId, 'watch', 1, 'The front door is open');
 *
 * A signal has a source, an audience (person, household, guests or node, as DisplayAlerts uses
 * them), a priority, a correlation key, a title and a body as plain text.
 *
 *   P1  interrupts. It may take the whole screen (ScreenTake::mayTakeScreen) and goes at once.
 *   P2  is announced once: a banner, one spoken line for the room loop, and the phone when set.
 *   P3  waits for the next digest at the times the person set.
 *
 * Four rules change each signal for each person, always in this order (RULES): quiet hours,
 * presence, dictation or a live call, and flood collapse. Every decision is recorded in
 * notifier_deliveries: what, to whom, by which channel, when, held or sent, and why. The person
 * reads that record on the Notifier page of Settings. The release pass (notifier:release, once a
 * minute) sends what was held, the flood summaries and the digests.
 */
class Notifier
{
    public const PRIORITIES = [1, 2, 3];

    /** The sources that report a fault of the box or of a machine. Their P2 signal is a warning; see screenLevel(). */
    public const FAULT_SOURCES = ['backup', 'monitoring'];

    /** The rules, in the fixed order they apply. */
    public const RULES = [QuietHoursRule::class, PresenceRule::class, LiveActivityRule::class, FloodRule::class];

    /** @var array<string, bool> */
    private static array $ready = [];

    /** Lane notifier-join: whether notifier_signals has its route column, for each connection. @var array<string, bool> */
    private static array $routes = [];

    /** Lane notifier-join: whether display_alerts has its sound column, for each connection. @var array<string, bool> */
    private static array $sounds = [];

    public function __construct(
        private readonly AudienceMembers $members,
        private readonly NotifierSettings $settings,
        private readonly NotifierPresence $presence,
        private readonly NotifierBusy $busy,
        private readonly ScreenTake $screen,
    ) {}

    /** True when the notifier tables exist. A yes is kept for each process and connection; a no is read again. */
    public static function ready(): bool
    {
        return (self::$ready[DB::getDefaultConnection()] ?? false) ?: (self::$ready[DB::getDefaultConnection()] = Schema::hasTable('notifier_signals') && Schema::hasTable('notifier_deliveries'));
    }

    /** Forgets what was read about the tables. Tests that build the tables call this. */
    public static function reset(): void
    {
        self::$ready = [];
        self::$routes = [];
        self::$sounds = [];
        NotifierSettings::reset();
        NotifierJoinSettings::reset();
    }

    /**
     * Raises one signal. Returns the signal id, or null on a box that has no notifier tables yet.
     * $options: room_id (the room the signal is about, for the room's quiet hours), by (the person who raised it).
     *
     * Lane notifier-join adds four options for the older callers that moved onto the notifier:
     *   channels  the channels this signal uses, in place of the person's channels for the priority
     *   own       the channels the caller shows itself (the display shows a ringing timer). They are recorded as sent, never held.
     *   push      the phone notice of the caller: category, event, context and expires_seconds. The phone gets the words of that notice.
     *   members   "officers": a household reaches its adults only. An organization always reaches its officers.
     *
     * Work row W-0919: one more option.
     *   open      the address of the item the signal is about, a page of this node ("/elections/<id>"). The phone
     *             notice opens it. Any other address is left out and the notice opens the record of the notifier.
     */
    public function signal(string $source, string $audienceKind, ?string $audienceId, int $priority, string|Closure $title, string|Closure $body = '', ?string $key = null, array $options = []): ?string
    {
        // Lane reader-language: a title or body given as a function is made once for each language of the
        // people who get the signal, so each person reads it in their own language (see textOf()).
        $make = $title instanceof Closure || $body instanceof Closure ? [$title, $body] : null;
        [$title, $body] = $make === null ? [$title, $body] : ReaderLanguage::in(ReaderLanguage::boxDefault(), fn () => self::made($make));
        if (! in_array($audienceKind, AudienceMembers::KINDS, true) || ! in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException(__('Unknown signal audience or priority.'));
        }
        if (! in_array($audienceKind, ['node', 'people'], true) && ! Str::isUuid((string) $audienceId)) {
            throw new InvalidArgumentException(__('This signal needs a person or a household.'));
        }
        $title = mb_substr(trim($title), 0, 160);
        if ($title === '') {
            throw new InvalidArgumentException(__('A signal needs a title.'));
        }
        if (! self::ready()) {
            return null;
        }
        $key = $key !== null && trim($key) !== '' ? mb_substr(trim($key), 0, 120) : null;
        $roomId = isset($options['room_id']) && Str::isUuid((string) $options['room_id']) ? (string) $options['room_id'] : null;
        // Lane notifier-join: the route of an older caller, kept on the signal so a held signal is sent the same way later.
        $route = self::route($options);
        $members = in_array($options['members'] ?? 'all', AudienceMembers::MEMBERS, true) ? (string) ($options['members'] ?? 'all') : 'all';
        // Work row W-0918: a civic signal names its people (option people); they are read as real accounts, bounded.
        $people = $audienceKind === 'people' ? $this->members->people((array) ($options['people'] ?? []))
            : $this->members->of($audienceKind, $audienceKind === 'node' ? null : $audienceId, $members);
        if ($make !== null && ($texts = self::textsFor($make, $people, [$title, trim($body)])) !== []) {
            $route = ($route ?? []) + ['texts' => $texts];
        }
        $fields = [
            'kind' => 'signal', 'source' => mb_substr(trim($source) !== '' ? trim($source) : 'system', 0, 40),
            'audience_kind' => $audienceKind, 'audience_id' => in_array($audienceKind, ['node', 'people'], true) ? null : $audienceId,
            'priority' => $priority, 'correlation_key' => $key, 'title' => $title,
            'body' => trim($body) === '' ? null : mb_substr(trim($body), 0, 2000), 'room_id' => $roomId,
            'created_by' => isset($options['by']) && Str::isUuid((string) $options['by']) ? (string) $options['by'] : null,
        ];
        if ($route !== null && self::routesReady()) {
            $fields['route'] = json_encode($route);
        }
        $signal = $this->store($fields);
        if ($route !== null) {
            // The route rides on the signal in this request also on a box whose table has no route column yet.
            $signal->route = json_encode($route);
        }
        if ($people === []) {
            return $signal->id;
        }
        $states = array_values($this->presence->states($people));
        $home = in_array('home', $states, true) ? 'home' : (count(array_unique($states)) === 1 && $states[0] === 'away' ? 'away' : 'unknown');
        foreach ($people as $userId) {
            $channels = $route !== null && isset($route['channels']) ? $route['channels'] : $this->settings->channels($userId, $priority);
            $case = new NotifierCase($signal->id, $userId, $priority, $title, $key, $roomId, $channels, $home);
            foreach (self::RULES as $rule) {
                app($rule)->apply($case);
            }
            $this->decide($signal, $case);
        }

        return $signal->id;
    }

    /** A signal to one person. A title or body given as a function is made in the language of that person. */
    public function toPerson(string $userId, string $source, int $priority, string|Closure $title, string|Closure $body = '', ?string $key = null, array $options = []): ?string
    {
        return $this->signal($source, 'person', $userId, $priority, $title, $body, $key, $options);
    }

    /**
     * The level of the banner on a screen. It is the first word of the banner: Urgent, Warning or Notice.
     * The priority says when a signal is told, not what it is about: a guide for a new role, a message and
     * a failed backup all have P2. Only a source that reports a fault makes a warning; the rest are notices.
     */
    public static function screenLevel(object $signal): string
    {
        if ((int) $signal->priority === 1) {
            return 'urgent';
        }

        return (int) $signal->priority === 2 && ($signal->kind ?? null) === 'signal' && in_array($signal->source ?? null, self::FAULT_SOURCES, true) ? 'warning' : 'info';
    }

    // ── Lane reader-language: the text of a signal in the language of each reader ───────────────

    /**
     * The title and body of a signal for one person: the text made in the language of that person
     * when the signal holds one, else the stored text.
     *
     * @return array{0: string, 1: string}
     */
    public static function textOf(object $signal, ?string $userId, ?string $locale = null): array
    {
        $stored = [(string) ($signal->title ?? ''), (string) ($signal->body ?? '')];
        $texts = self::routeOf($signal)['texts'] ?? null;
        if (! is_array($texts) || $texts === []) {
            return $stored;
        }
        $text = $texts[$locale ?? ReaderLanguage::of($userId)] ?? null;

        return is_array($text) ? [(string) ($text['title'] ?? $stored[0]), (string) ($text['body'] ?? $stored[1])] : $stored;
    }

    /** @param array{0: string|Closure, 1: string|Closure} $make @return array{0: string, 1: string} */
    private static function made(array $make): array
    {
        return [$make[0] instanceof Closure ? (string) ($make[0])() : $make[0], $make[1] instanceof Closure ? (string) ($make[1])() : $make[1]];
    }

    /**
     * The text in each language of the people, without the language of the stored text and without a
     * language whose text is the same as the stored text.
     *
     * @param  array{0: string|Closure, 1: string|Closure}  $make
     * @param  list<string>  $people
     * @param  array{0: string, 1: string}  $stored
     * @return array<string, array{title: string, body: string}>
     */
    private static function textsFor(array $make, array $people, array $stored): array
    {
        $out = [];
        foreach (array_unique(array_values(ReaderLanguage::ofMany($people))) as $locale) {
            if ($locale === ReaderLanguage::boxDefault()) {
                continue;
            }
            [$title, $body] = ReaderLanguage::in($locale, fn () => self::made($make));
            $title = mb_substr(trim($title), 0, 160);
            $body = mb_substr(trim($body), 0, 2000);
            if ($title !== '' && [$title, $body] !== [$stored[0], mb_substr($stored[1], 0, 2000)]) {
                $out[$locale] = ['title' => $title, 'body' => $body];
            }
        }

        return $out;
    }

    /** What happens to one signal for one person after the rules. */
    private function decide(object $signal, NotifierCase $c): void
    {
        $base = ['signal_id' => $signal->id, 'user_id' => $c->userId, 'priority' => $c->priority, 'correlation_key' => $c->key];
        if ($c->collapsed) {
            $this->write($base + ['channel' => 'none', 'decision' => 'collapsed', 'reason' => 'flood', 'steps' => $c->steps]);
            $this->openSummary($signal, $c);

            return;
        }
        if ($c->priority === 3) {
            $this->write($base + ['channel' => 'digest', 'decision' => 'held', 'reason' => 'waits_for_digest', 'steps' => $c->steps,
                'release_at' => $this->settings->nextDigest($c->userId)]);

            return;
        }
        if ($c->channels === []) {
            $this->write($base + ['channel' => 'none', 'decision' => 'dropped', 'reason' => 'no_channel', 'steps' => $c->steps]);

            return;
        }
        // Lane notifier-join: a channel the caller shows itself is never held. The caller already shows it.
        $own = self::routeOf($signal)['own'] ?? [];
        foreach ($c->channels as $channel) {
            if ($c->holdUntil !== null && ! in_array($channel, $own, true)) {
                $this->write($base + ['channel' => $channel, 'decision' => 'held', 'reason' => $c->holdReason, 'steps' => $c->steps, 'release_at' => $c->holdUntil]);
            } else {
                $this->send($signal, $c->userId, $channel, $c->steps, 'sent', $c->key);
            }
        }
    }

    /**
     * Sends one signal to one person by one channel and records it. Only a plain P1 signal may
     * take the whole screen. A summary or a digest shows as a banner.
     */
    private function send(object $signal, string $userId, string $channel, array $steps, string $reason, ?string $key): void
    {
        $base = ['signal_id' => $signal->id, 'user_id' => $userId, 'priority' => (int) $signal->priority, 'correlation_key' => $key, 'channel' => $channel];
        // Lane notifier-join: the caller shows this channel itself, for example the display rings a timer. The record says so.
        $route = self::routeOf($signal);
        if (in_array($channel, $route['own'] ?? [], true)) {
            $this->write($base + ['decision' => 'sent', 'reason' => 'shown_by_source', 'steps' => $steps]);

            return;
        }
        // A caller that named its channels is never sent by another one, for example a timer whose owner turned its phone notice off.
        if (isset($route['channels']) && ! in_array($channel, $route['channels'], true)) {
            $this->write($base + ['decision' => 'dropped', 'reason' => 'not_named', 'steps' => $steps]);

            return;
        }
        if ($channel === 'screen') {
            if (! Schema::hasTable('display_alerts')) {
                $this->write($base + ['decision' => 'dropped', 'reason' => 'no_screen', 'steps' => $steps]);

                return;
            }
            $take = (int) $signal->priority === 1 && $signal->kind === 'signal' && $this->screen->mayTakeScreen($userId, 1);
            $steps[] = ['rule' => 'screen', 'outcome' => $take ? 'takes_screen' : 'banner'];
            $level = self::screenLevel($signal);
            [$title, $body] = self::textOf($signal, $userId);
            $alert = app(DisplayAlerts::class)->toPerson($userId, $title, $body, $level, $take ? 'full' : 'banner', 'notifier');
            // Lane notifier-join: a P1 or P2 plays the notice sound of the voice-sounds lane on the display, unless the person turned sounds off.
            $sound = $this->noticeSound($userId, (int) $signal->priority, $alert);
            if ($sound !== null) {
                $steps[] = ['rule' => 'sound', 'outcome' => $sound];
            }
            $this->write($base + ['decision' => 'sent', 'reason' => $take ? 'takes_screen' : $reason, 'steps' => $steps, 'ref' => $alert]);

            return;
        }
        if ($channel === 'speech') {
            // The room loop takes it once through unspoken().
            $this->write($base + ['decision' => 'sent', 'reason' => $reason, 'steps' => $steps]);

            return;
        }
        if ($channel === 'push') {
            if (! Schema::hasTable('web_push_subscriptions')) {
                $this->write($base + ['decision' => 'dropped', 'reason' => 'no_phone', 'steps' => $steps]);

                return;
            }
            $id = $this->write($base + ['decision' => 'sent', 'reason' => $reason, 'steps' => $steps]);
            // Lane notifier-join: an older caller's phone notice keeps its own time to live. NotifierPush words it as before.
            $expires = isset($route['push']['expires_seconds']) ? now()->addSeconds(max(60, (int) $route['push']['expires_seconds']))
                : ((int) $signal->priority === 1 ? now()->addHour() : now()->addDay());
            $phones = app(AppNotificationService::class)->toPerson($userId, 'notifier', 'ntf:'.$id, ['delivery_id' => $id], $expires);
            DB::table('notifier_deliveries')->where('id', $id)->update($phones > 0
                ? ['ref' => (string) $phones, 'updated_at' => now()] : ['decision' => 'dropped', 'reason' => 'no_phone', 'ref' => '0', 'updated_at' => now()]);

            return;
        }
        $this->write($base + ['decision' => 'dropped', 'reason' => 'no_channel', 'steps' => $steps]);
    }

    /** One open summary row for one person and one key. It is sent when the flood window ends. */
    private function openSummary(object $signal, NotifierCase $c): void
    {
        $open = DB::table('notifier_deliveries')->where('user_id', $c->userId)->where('correlation_key', $c->key)->where('channel', 'summary')
            ->where('decision', 'held')->whereNull('closed_at')->exists();
        if ($open) {
            return;
        }
        $window = $this->settings->of($c->userId)['flood_window_minutes'];
        $this->write(['signal_id' => $signal->id, 'user_id' => $c->userId, 'priority' => $c->priority, 'correlation_key' => $c->key,
            'channel' => 'summary', 'decision' => 'held', 'reason' => 'flood_summary', 'steps' => $c->steps, 'release_at' => now()->addMinutes($window)]);
    }

    /**
     * The release pass: held signals whose time came, flood summaries whose window ended, and the
     * digests that are due. Bounded by the release_batch setting. Returns the number of rows it handled.
     */
    public function releaseDue(): int
    {
        if (! self::ready()) {
            return 0;
        }
        $rows = DB::table('notifier_deliveries')->where('decision', 'held')->whereNull('closed_at')->where('release_at', '<=', now())
            ->orderBy('release_at')->orderBy('id')->limit(max(1, (int) config('notifier.release_batch', 200)))->get();
        $digests = [];
        $done = 0;
        foreach ($rows as $row) {
            if ($row->channel === 'digest') {
                $digests[(string) $row->user_id][] = (string) $row->id;

                continue;
            }
            $done += $row->channel === 'summary' ? $this->releaseSummary($row) : $this->releaseHeld($row);
        }
        foreach ($digests as $userId => $ids) {
            $done += $this->releaseDigest($userId, $ids);
        }
        $this->prune();

        return $done;
    }

    /** A P2 held for quiet hours, dictation or a call. While the person is still busy it waits again. */
    private function releaseHeld(object $row): int
    {
        $steps = self::stepsOf($row);
        $kind = $this->busy->busy((string) $row->user_id);
        if ($kind !== null) {
            $steps[] = ['rule' => 'release', 'outcome' => 'still_'.$kind];
            DB::table('notifier_deliveries')->where('id', $row->id)->whereNull('closed_at')->update([
                'release_at' => now()->addSeconds(max(5, (int) config('notifier.busy_recheck_seconds', 30))), 'reason' => $kind,
                'steps' => json_encode($steps), 'updated_at' => now(),
            ]);

            return 0;
        }
        if (! $this->claim([(string) $row->id])) {
            return 0;
        }
        $signal = DB::table('notifier_signals')->where('id', $row->signal_id)->first();
        if (! $signal) {
            return 0;
        }
        $steps[] = ['rule' => 'release', 'outcome' => 'after_'.$row->reason];
        $this->send($signal, (string) $row->user_id, (string) $row->channel, $steps, 'released', $row->correlation_key);

        return 1;
    }

    /** The flood window of one person and one key ended: one summary with the count. */
    private function releaseSummary(object $row): int
    {
        // Lane reader-language: the summary is written in the language of the person who gets it.
        return ReaderLanguage::as((string) $row->user_id, fn () => $this->releaseSummaryIn($row));
    }

    private function releaseSummaryIn(object $row): int
    {
        if (! $this->claim([(string) $row->id])) {
            return 0;
        }
        $userId = (string) $row->user_id;
        $window = $this->settings->of($userId)['flood_window_minutes'];
        $count = DB::table('notifier_deliveries')->where('user_id', $userId)->where('correlation_key', $row->correlation_key)
            ->where('channel', '!=', 'summary')->where('created_at', '>=', Carbon::parse((string) $row->created_at)->subMinutes($window))
            ->distinct()->count('signal_id');
        DB::table('notifier_deliveries')->where('user_id', $userId)->where('correlation_key', $row->correlation_key)
            ->where('decision', 'collapsed')->whereNull('closed_at')->update(['closed_at' => now(), 'updated_at' => now()]);
        $first = DB::table('notifier_signals')->where('id', $row->signal_id)->first();
        $summary = $this->store([
            'kind' => 'summary', 'source' => $first ? (string) $first->source : 'notifier', 'audience_kind' => 'person', 'audience_id' => $userId,
            'priority' => (int) $row->priority, 'correlation_key' => null, 'title' => $first ? self::textOf($first, $userId)[0] : __('Many alerts'),
            'body' => __('This happened :count times in :minutes minutes.', ['count' => $count, 'minutes' => $window]),
            'room_id' => null, 'count' => $count, 'created_by' => null,
        ]);
        DB::table('notifier_deliveries')->where('id', $row->id)->update(['ref' => $summary->id, 'updated_at' => now()]);
        $steps = [['rule' => 'flood', 'outcome' => 'summary of '.$count]];
        if ((int) $row->priority === 3) {
            $this->write(['signal_id' => $summary->id, 'user_id' => $userId, 'priority' => 3, 'correlation_key' => null, 'channel' => 'digest',
                'decision' => 'held', 'reason' => 'waits_for_digest', 'steps' => $steps, 'release_at' => $this->settings->nextDigest($userId)]);

            return 1;
        }
        foreach ($this->settings->channels($userId, (int) $row->priority) as $channel) {
            $this->send($summary, $userId, $channel, $steps, 'summary', null);
        }

        return 1;
    }

    /** The P3 signals of one person that wait for this digest become one digest. */
    private function releaseDigest(string $userId, array $ids): int
    {
        // Lane reader-language: the digest is written in the language of the person who gets it.
        return ReaderLanguage::as($userId, fn () => $this->releaseDigestIn($userId, $ids));
    }

    private function releaseDigestIn(string $userId, array $ids): int
    {
        $signalIds = DB::table('notifier_deliveries')->whereIn('id', $ids)->pluck('signal_id')->all();
        if (! $this->claim($ids)) {
            return 0;
        }
        $locale = ReaderLanguage::of($userId);
        $titles = DB::table('notifier_signals')->whereIn('id', $signalIds)->orderBy('created_at')->limit(10)->get()
            ->map(fn ($s) => self::textOf($s, $userId, $locale)[0])->all();
        $count = count($ids);
        $body = implode("\n", array_map(fn ($t) => '- '.$t, $titles)).($count > count($titles) ? "\n".__('And :count more.', ['count' => $count - count($titles)]) : '');
        $digest = $this->store([
            'kind' => 'digest', 'source' => 'notifier', 'audience_kind' => 'person', 'audience_id' => $userId, 'priority' => 3,
            'correlation_key' => null, 'title' => trans_choice('{1} Your digest: one item|[2,*] Your digest: :count items', $count, ['count' => $count]),
            'body' => $body, 'room_id' => null, 'count' => $count, 'created_by' => null,
        ]);
        DB::table('notifier_deliveries')->whereIn('id', $ids)->update(['ref' => $digest->id, 'updated_at' => now()]);
        foreach ($this->settings->channels($userId, 3) as $channel) {
            $this->send($digest, $userId, $channel, [['rule' => 'digest', 'outcome' => 'items '.$count]], 'digest', null);
        }

        return $count;
    }

    /** Closes the held rows. Only one release pass wins each row. */
    private function claim(array $ids): bool
    {
        return DB::table('notifier_deliveries')->whereIn('id', $ids)->whereNull('closed_at')->update(['closed_at' => now(), 'updated_at' => now()]) > 0;
    }

    /**
     * The spoken signals of the person that no room loop took yet. Each is handed out once. A
     * line older than the speech_late_minutes setting is never spoken.
     *
     * @return list<array{said: string, priority: int}>
     */
    public function unspoken(string $userId): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('notifier_deliveries as d')->join('notifier_signals as s', 's.id', '=', 'd.signal_id')
            ->where('d.user_id', $userId)->where('d.channel', 'speech')->where('d.decision', 'sent')->whereNull('d.spoken_at')
            ->where('d.created_at', '>=', now()->subMinutes(max(1, (int) config('notifier.speech_late_minutes', 10))))
            ->orderBy('d.priority')->orderBy('d.created_at')->limit(5)
            ->get(['d.id', 'd.priority', 's.title', 's.body', 's.kind', ...(self::routesReady() ? ['s.route'] : [])]);
        $out = [];
        $locale = $rows->isEmpty() ? null : ReaderLanguage::of($userId);
        foreach ($rows as $row) {
            // The mark is set only where it is still empty, so two rooms never say the same line.
            if (DB::table('notifier_deliveries')->where('id', $row->id)->whereNull('spoken_at')->update(['spoken_at' => now(), 'updated_at' => now()]) === 1) {
                [$said, $body] = self::textOf($row, $userId, $locale);
                if ($row->kind === 'summary' && $body !== '') {
                    $said .= '. '.$body;
                }
                $out[] = ['said' => $said, 'priority' => (int) $row->priority];
            }
        }

        return $out;
    }

    /**
     * The record the person reads: each decision about a signal to them, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function record(string $userId, int $limit = 100): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('notifier_deliveries as d')->join('notifier_signals as s', 's.id', '=', 'd.signal_id')->where('d.user_id', $userId)
            ->orderByDesc('d.created_at')->orderByDesc('d.id')->limit(max(1, min(200, $limit)))
            ->get(['d.id', 'd.channel', 'd.decision', 'd.reason', 'd.steps', 'd.priority', 'd.release_at', 'd.closed_at', 'd.spoken_at', 'd.created_at',
                's.title', 's.source', 's.kind', 's.count', ...(self::routesReady() ? ['s.route'] : [])]);

        $locale = $rows->isEmpty() ? null : ReaderLanguage::of($userId);

        return $rows->map(fn ($r) => [
            // Work row W-0963: the page of this node the signal names (W-0919), so a tap on the row opens it. Null with none.
            'open' => self::localPath(self::routeOf($r)['open'] ?? null),
            'id' => (string) $r->id, 'title' => self::textOf($r, $userId, $locale)[0], 'source' => (string) $r->source, 'kind' => (string) $r->kind,
            'count' => (int) $r->count, 'priority' => (int) $r->priority, 'channel' => (string) $r->channel, 'decision' => (string) $r->decision,
            'reason' => $r->reason !== null ? (string) $r->reason : null, 'steps' => self::stepsOf($r),
            'at' => self::instant($r->created_at), 'release_at' => self::instant($r->release_at),
            'closed_at' => self::instant($r->closed_at), 'spoken_at' => self::instant($r->spoken_at),
        ])->all();
    }

    /** Writes one row of the record. Returns its id. */
    private function write(array $row): string
    {
        $id = (string) Str::uuid();
        $steps = $row['steps'] ?? [];
        DB::table('notifier_deliveries')->insert([
            'id' => $id, 'signal_id' => $row['signal_id'], 'user_id' => $row['user_id'], 'priority' => (int) $row['priority'],
            'channel' => $row['channel'], 'decision' => $row['decision'], 'reason' => $row['reason'] ?? null,
            'steps' => json_encode(array_values($steps)), 'correlation_key' => $row['correlation_key'] ?? null,
            'release_at' => $row['release_at'] ?? null, 'ref' => $row['ref'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Stores one signal row and returns it. */
    private function store(array $fields): object
    {
        $row = ['id' => (string) Str::uuid()] + $fields + ['count' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('notifier_signals')->insert($row);

        return (object) $row;
    }

    /** Old rows of the record go after the record_days setting, a bounded batch each pass. */
    private function prune(): void
    {
        $before = now()->subDays(max(1, (int) config('notifier.record_days', 30)));
        $ids = DB::table('notifier_deliveries')->where('created_at', '<', $before)->orderBy('created_at')->limit(500)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('notifier_deliveries')->whereIn('id', $ids)->delete();
        }
        $signals = DB::table('notifier_signals')->where('created_at', '<', $before)->orderBy('created_at')->limit(500)->pluck('id');
        if ($signals->isNotEmpty()) {
            DB::table('notifier_signals')->whereIn('id', $signals)->delete();
        }
    }

    /** @return list<array{rule: string, outcome: string}> */
    private static function stepsOf(object $row): array
    {
        $steps = json_decode((string) ($row->steps ?? '[]'), true);

        return is_array($steps) ? array_values($steps) : [];
    }

    private static function instant(mixed $stored): ?string
    {
        return $stored === null ? null : Carbon::parse((string) $stored)->toIso8601String();
    }

    // ── Lane notifier-join: the route of an older caller, and the notice sound ──────────────────

    /**
     * The route the options name, or null when they name none. Unknown channels and categories are left out.
     *
     * @return array{channels?: list<string>, own?: list<string>, push?: array<string, mixed>, open?: string}|null
     */
    private static function route(array $options): ?array
    {
        $route = [];
        // Work row W-0919: the address of the item, a page of this node only.
        if (($open = self::localPath($options['open'] ?? null)) !== null) {
            $route['open'] = $open;
        }
        foreach (['channels', 'own'] as $field) {
            if (isset($options[$field]) && is_array($options[$field])) {
                $route[$field] = array_values(array_intersect(NotifierSettings::CHANNELS, array_map('strval', $options[$field])));
            }
        }
        $push = $options['push'] ?? null;
        $category = is_array($push) ? (string) ($push['category'] ?? '') : '';
        if ($category !== '' && $category !== 'notifier' && $category !== 'test' && in_array($category, AppNotificationService::CATEGORIES, true)) {
            $route['push'] = ['category' => $category, 'event' => mb_substr((string) ($push['event'] ?? ''), 0, 200),
                'context' => is_array($push['context'] ?? null) ? $push['context'] : []];
            if (isset($push['expires_seconds'])) {
                $route['push']['expires_seconds'] = max(60, (int) $push['expires_seconds']);
            }
        }

        return $route === [] ? null : $route;
    }

    /** Work row W-0919: a page of this node ("/x/y?z"), or null for any other address. */
    public static function localPath(mixed $path): ?string
    {
        return is_string($path) && strlen($path) <= 300 && preg_match('#^/(?![/\\\\])[^\s]*$#', $path) === 1 && ! str_contains($path, '..') ? $path : null;
    }

    /** @return array<string, mixed> the route stored on a signal, or an empty array */
    public static function routeOf(object $signal): array
    {
        $raw = $signal->route ?? null;
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $route = json_decode($raw, true);

        return is_array($route) ? $route : [];
    }

    /** True when display_alerts has the sound column. Only a yes is kept; a no is read again. */
    private static function soundsReady(): bool
    {
        return (self::$sounds[DB::getDefaultConnection()] ?? false) ?: (self::$sounds[DB::getDefaultConnection()] = Schema::hasColumn('display_alerts', 'sound'));
    }

    /** True when notifier_signals has the route column. */
    private static function routesReady(): bool
    {
        return (self::$routes[DB::getDefaultConnection()] ?? false) ?: (self::$routes[DB::getDefaultConnection()] = Schema::hasColumn('notifier_signals', 'route'));
    }

    /**
     * Marks the display alert of a P1 or P2 with the notice sound. The display plays it once. A person
     * who turned confirmation sounds off gets no sound. Returns what the record says, or null.
     */
    private function noticeSound(string $userId, int $priority, string $alertId): ?string
    {
        if (! in_array($priority, [1, 2], true)) {
            return null;
        }
        $on = (bool) rescue(fn () => app(VoiceConfirm::class)->person($userId)['sounds'], true, false);
        if (! $on) {
            return 'sounds_off';
        }
        if (! self::soundsReady()) {
            return null;
        }
        DB::table('display_alerts')->where('id', $alertId)->update(['sound' => 'notice']);

        return 'notice';
    }
}
