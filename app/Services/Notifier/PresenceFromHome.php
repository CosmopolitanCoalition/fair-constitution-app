<?php

namespace App\Services\Notifier;

use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier-join: whether a person is at home, read from their own Home Assistant.
 *
 * The person names one person or device tracker entity on the Notifier page (NotifierJoinSettings).
 * The release pass calls pass() once a minute. One pass reads at most the presence_batch setting of
 * people, each one only when their last read is older than the presence_poll_seconds setting. Each
 * read uses the person's own Home Assistant connection on the credential rail, under the "connect"
 * use, and asks for that one entity only.
 *
 * "home" means at home. "not_home" or the name of another zone means away. "unknown" and
 * "unavailable" change nothing. The hand switch on the page wins while it is set: a fresh mark the
 * person made is never overwritten. The person sets the switch back to automatic on the page.
 */
class PresenceFromHome
{
    public const PROVIDER = 'home_assistant';

    public function __construct(private readonly Integrations $integrations, private readonly NotifierPresence $presence) {}

    /** One pass. Returns the number of people read. */
    public function pass(): int
    {
        if (! NotifierJoinSettings::ready() || ! Schema::hasTable('notifier_presence') || ! Schema::hasTable('user_integrations')) {
            return 0;
        }
        $batch = max(1, (int) config('notifier.presence_batch', 50));
        $due = now()->subSeconds(max(30, (int) config('notifier.presence_poll_seconds', 120)));
        // Never read first, then the ones read longest ago. Both reads are bounded by the batch.
        $rows = DB::table('notifier_settings')->whereNotNull('presence_entity')->whereNull('presence_polled_at')->orderBy('user_id')->limit($batch)
            ->get(['user_id', 'presence_entity']);
        if ($rows->count() < $batch) {
            $rows = $rows->concat(DB::table('notifier_settings')->whereNotNull('presence_entity')->where('presence_polled_at', '<=', $due)
                ->orderBy('presence_polled_at')->limit($batch - $rows->count())->get(['user_id', 'presence_entity']));
        }
        // The pass runs before the release of held signals. A Home Assistant that does not answer must not hold
        // that release back, so the pass stops after its time budget. The people not read wait for the next pass.
        $started = microtime(true);
        $budget = max(1, (int) config('notifier.presence_pass_seconds', 20));
        $read = 0;
        foreach ($rows as $row) {
            if (microtime(true) - $started >= $budget) {
                break;
            }
            $this->read((string) $row->user_id, (string) $row->presence_entity);
            $read++;
        }

        return $read;
    }

    /**
     * Reads one person's entity now and marks them. Returns home, away, or null when nothing changed.
     */
    public function read(string $userId, string $entity): ?string
    {
        DB::table('notifier_settings')->where('user_id', $userId)->update(['presence_polled_at' => now()]);
        if (preg_match(NotifierJoinSettings::ENTITY, $entity) !== 1 || $this->handSet($userId)) {
            return null;
        }
        try {
            $client = ServiceUses::within(ServiceUses::CONNECT, fn () => $this->integrations->client($userId, self::PROVIDER));
            if ($client === null) {
                return null;
            }
            $wait = max(1, (int) config('notifier.presence_timeout_seconds', 5));
            $r = $client->connectTimeout($wait)->timeout($wait)->get('/api/states/'.rawurlencode($entity));
            $state = $r->successful() ? $r->json('state') : null;
        } catch (\Throwable) {
            // A Home Assistant that does not answer changes nothing. The next pass asks again.
            return null;
        }
        if (! is_string($state) || in_array($state, ['', 'unknown', 'unavailable'], true)) {
            return null;
        }
        $mark = $state === 'home' ? 'home' : 'away';
        $this->presence->mark($userId, $mark, self::PROVIDER);

        return $mark;
    }

    /** True while the person's own mark from the page is fresh. The hand switch wins. */
    public function handSet(string $userId): bool
    {
        $row = DB::table('notifier_presence')->where('user_id', $userId)->first(['source', 'updated_at']);
        if (! $row || $row->source !== 'person') {
            return false;
        }

        return Carbon::parse((string) $row->updated_at)->greaterThanOrEqualTo(now()->subMinutes(max(1, (int) config('notifier.presence_fresh_minutes', 720))));
    }

    /** The person sets the hand switch back to automatic. Returns true when a mark was taken away. */
    public function automatic(string $userId): bool
    {
        if (! Schema::hasTable('notifier_presence')) {
            return false;
        }
        $gone = DB::table('notifier_presence')->where('user_id', $userId)->where('source', 'person')->delete() > 0;
        if (NotifierJoinSettings::ready()) {
            // The entity is read again at the next pass.
            DB::table('notifier_settings')->where('user_id', $userId)->update(['presence_polled_at' => null]);
        }

        return $gone;
    }
}
