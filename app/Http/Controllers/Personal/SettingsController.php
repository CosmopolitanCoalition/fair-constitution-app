<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Assistant\Memories;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifier\NotifierSettings;
use App\Services\ProfileCard\ProfileCard;
use App\Support\DisplaySession;
use App\Support\RegistrationGate;
use App\Support\ThemeChoice;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The front page of Settings: one tile per area, each with its present state, so a person sees what is set up and what is not. */
class SettingsController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $uid = (string) $user->id;
        // A missing table on an older box reads as "nothing yet" and never breaks the page.
        $count = fn (string $table, ?callable $where = null) => (int) rescue(function () use ($table, $uid, $where) {
            $q = DB::table($table)->where('user_id', $uid);

            return ($where ? $where($q) : $q)->count();
        }, 0, false);

        return Inertia::render('Personal/Settings', [
            'person' => ['name' => $user->display_name ?? $user->name, 'email' => $user->email],
            // W-0774: the owner also gets the tile 'Rehearse setup'.
            'is_owner' => DisplaySession::operator($request),
            'state' => [
                'two_factor' => $count('user_two_factor', fn ($q) => $q->whereNotNull('confirmed_at')) > 0,
                'passkeys' => $count('user_passkeys'),
                'sessions' => $count('user_sessions', fn ($q) => $q->whereNull('revoked_at')),
                'services' => $count('user_integrations'),
                'secrets' => $count('user_secrets', fn ($q) => $q->where('kind', '!=', 'oauth')),
                'keys' => $count('api_keys', fn ($q) => $q->whereNull('revoked_at')),
                'devices' => $count('device_pairings', fn ($q) => $q->where('status', 'paired')),
            ],
        ]);
    }

    /**
     * Setup flow S6.1 (W-0781): the defaults of one person, read from what the box uses now.
     *
     * Each row: id (the word key of the line), kind ('live' a value read now, 'rule' a rule of the
     * box that has no setting, 'not_built' a choice that does not exist yet), value (the value
     * read, or null), and href (where it changes, or null). A value that cannot be read is null,
     * never a guess. The registration row is for the owner only.
     *
     * @return list<array{id: string, kind: string, value: mixed, href: ?string}>
     */
    public static function defaults(User $user, bool $owner): array
    {
        $uid = (string) $user->id;
        $read = fn (callable $f) => rescue($f, null, false);
        $quiet = $read(fn () => app(NotificationSettings::class)->of($uid));
        $notifier = $read(fn () => app(NotifierSettings::class)->of($uid));
        $twoFactor = $read(fn () => DB::table('user_two_factor')->where('user_id', $uid)->whereNotNull('confirmed_at')->exists());

        $rows = [
            ['id' => 'private', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'sharing', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'profile_findable', 'kind' => 'live', 'value' => $read(fn () => app(ProfileCard::class)->settings($user)['findable']), 'href' => '/civic/record?tab=settings'],
            ['id' => 'memory', 'kind' => 'live', 'value' => $read(fn () => app(Memories::class)->enabled($uid)), 'href' => '/settings/memory'],
            ['id' => 'quiet_hours', 'kind' => 'live', 'value' => $quiet === null ? null : ($quiet['quiet_on'] ? __(':from to :until', ['from' => $quiet['quiet_from'], 'until' => $quiet['quiet_until']]) : false), 'href' => '/settings/notifications'],
            ['id' => 'previews', 'kind' => 'live', 'value' => $quiet === null ? null : (bool) $quiet['previews'], 'href' => '/settings/notifications'],
            ['id' => 'digests', 'kind' => 'live', 'value' => $notifier === null ? null : implode(', ', (array) $notifier['digest_times']), 'href' => '/settings/notifications'],
            ['id' => 'theme', 'kind' => 'live', 'value' => $read(fn () => ThemeChoice::for($uid)), 'href' => ThemeChoice::PAGE],
            ['id' => 'language', 'kind' => 'live', 'value' => trim((string) ($user->getAttribute('locale') ?? '')) ?: app()->getLocale(), 'href' => '/system/app'],
            ['id' => 'join_requests', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'second_factor', 'kind' => 'live', 'value' => $twoFactor, 'href' => '/connections/security'],
            ['id' => 'backups', 'kind' => 'live', 'value' => self::backupTimes(), 'href' => null],
            ['id' => 'text_size', 'kind' => 'not_built', 'value' => null, 'href' => null],
            ['id' => 'guest_link', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'money', 'kind' => 'rule', 'value' => null, 'href' => null],
        ];
        if ($owner) {
            $rows[] = ['id' => 'registration', 'kind' => 'live', 'value' => RegistrationGate::mode(), 'href' => '/setup/walk/S6.1'];
        }

        return $rows;
    }

    /**
     * When the backups run, read from the box's own schedule: the people backup and the files
     * backup, each as its cron words. Null when the schedule cannot be read.
     *
     * @return array{people: ?string, files: ?string}|null
     */
    public static function backupTimes(): ?array
    {
        return rescue(function () {
            $out = ['people' => null, 'files' => null];
            foreach (app(Schedule::class)->events() as $event) {
                $command = (string) ($event->command ?? '');
                foreach (['people', 'files'] as $kind) {
                    if (str_contains($command, 'backup:'.$kind.' ') || str_ends_with($command, 'backup:'.$kind) || str_contains($command, "'backup:".$kind."'")) {
                        $out[$kind] = self::cronWords((string) $event->expression);
                    }
                }
            }
            if ($out['people'] === null && $out['files'] === null) {
                // A web request does not load the schedule. Read it from the file the scheduler runs.
                $text = (string) @file_get_contents(base_path('routes/console.php'));
                foreach (['people', 'files'] as $kind) {
                    if (preg_match("/Schedule::command\\('backup:".$kind."'\\)->(hourly|daily|dailyAt|everyMinute|everyFiveMinutes|everyTenMinutes|everyThirtyMinutes|twiceDaily|weekly)\\(([^)]*)\\)/", $text, $m)) {
                        $at = trim($m[2], " '\"");
                        $out[$kind] = $at === '' ? $m[1] : $m[1].' '.$at;
                    }
                }
            }

            return $out['people'] === null && $out['files'] === null ? null : $out;
        }, null, false);
    }

    /** 'hourly', 'daily', 'dailyAt HH:MM' for the simple cron forms, else the cron words unchanged. */
    private static function cronWords(string $cron): string
    {
        if (preg_match('/^0 \* \* \* \*$/', $cron)) {
            return 'hourly';
        }
        if (preg_match('/^(\d{1,2}) (\d{1,2}) \* \* \*$/', $cron, $m)) {
            return $m[1] === '0' && $m[2] === '0' ? 'daily' : sprintf('dailyAt %02d:%02d', (int) $m[2], (int) $m[1]);
        }

        return $cron;
    }
}
