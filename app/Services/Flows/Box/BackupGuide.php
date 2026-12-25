<?php

namespace App\Services\Flows\Box;

use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStatus;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;

/**
 * Lane GF11: the services of the back-up-box guide (resources/flows/back-up-box.json).
 *
 *   backup.state  (read) the backups of this box in words: the newest backup of the people, the
 *                 messages and the files, its last check, and whether a second place is set. The
 *                 same summary the Backups page shows (BackupStatus::summary). may_act is the owner
 *                 right, so the launch card says why a person who is not the owner cannot start one.
 *   backup.make   starts a backup now (BackupRequests::make, the call of the admin action
 *                 "Run a backup now"). It runs on the queue and returns at once.
 *   backup.plan   sets how often the whole database is copied (BackupRequests::plan, the call of the
 *                 Save the plan button of the Backups page and of the bkp_act tool).
 *   backup.check  starts a check of the newest backups (BackupRequests::check, the call of the
 *                 Check now button of the Backups page).
 *
 * The second place a backup goes to needs a password or an access key. The guide never asks for one:
 * it sends the owner to the Backups page, which keeps the key in the credential store. A restore is
 * explained, never run: it is a step of the first start of a new box.
 */
final class BackupGuide
{
    public const PAGE = '/node/backups';

    private const KIND_WORDS = ['people' => 'the people backup', 'matrix' => 'the messages backup', 'files' => 'the files backup'];

    private const NONE_YET = ['people' => 'There is no people backup yet.', 'matrix' => 'There is no messages backup yet.', 'files' => 'There is no files backup yet.'];

    public function __construct(private readonly BackupStatus $status, private readonly BackupRequests $requests) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'backup.state' => $this->state($holder),
            'backup.make' => $this->made($this->requests->make(BoxOwner::is($holder)), __('A backup has started. It takes a few minutes. The box checks it when it is done.')),
            'backup.plan' => $this->plan($holder, (string) ($payload['every'] ?? '')),
            'backup.check' => $this->made($this->requests->check(BoxOwner::is($holder)), __('A check of the newest backups has started. The result shows in a few minutes.')),
        };
    }

    private function plan(FlowHolder $holder, string $every): array
    {
        if (! in_array($every, ['daily', 'weekly', 'monthly'], true)) {
            return ['status' => 'refused', 'reason' => __('Choose how often first.')];
        }

        return $this->made($this->requests->plan(BoxOwner::is($holder), 'database', ['enabled' => true, 'every' => $every, 'hour' => 3, 'weekday' => 0], $holder->userId()), __('The plan is saved.'));
    }

    private function state(FlowHolder $holder): array
    {
        $owner = BoxOwner::is($holder);
        if (! $owner) {
            return ['status' => 'read', 'may_act' => false, 'why' => 'owner', 'page' => self::PAGE, 'words' => __(self::NOT_OWNER)];
        }
        $s = $this->status->summary(true);

        return ['status' => 'read', 'may_act' => true, 'target_set' => (bool) $s['target_set'], 'page' => self::PAGE, 'words' => $this->words($s)];
    }

    public const NOT_OWNER = 'Only the owner of this box makes and checks backups. Your own things are in them.';

    /**
     * Work row W-0920: is this person the owner of the box, for an assistant call? The same answer as
     * BoxOwner: on the person's own request, the operator right of that request (a PIN or a shared
     * display takes it off); else the operator mark of the account.
     */
    public static function owns(string $userId): bool
    {
        $request = request();
        if ($request->user() !== null && (string) $request->user()->getKey() === $userId) {
            return \App\Support\DisplaySession::operator($request);
        }

        return (bool) \Illuminate\Support\Facades\DB::table('users')->where('id', $userId)->whereNull('deleted_at')->value('is_operator');
    }

    /**
     * Work row W-0920: the backups of this box in words, for the guide and for the spoken question "did
     * the backup run" (the bkp_status tool). It starts with the last backup asked for when it failed, and
     * with a backup that did not run in its time (BackupAlerts::limits).
     *
     * @param  array<string, mixed>|null  $s  the summary of BackupStatus, read here when not given
     */
    public function words(?array $s = null): string
    {
        $s ??= $this->status->summary(true);
        $lines = [];
        if (($s['make']['last']['status'] ?? null) === 'failed') {
            $lines[] = is_string($s['make']['last']['at'] ?? null)
                ? __('The last backup failed on :date. The Backups page says why.', ['date' => substr($s['make']['last']['at'], 0, 10)])
                : __('The last backup failed. The Backups page says why.');
        } elseif (in_array($s['make']['last']['status'] ?? null, ['waiting', 'running'], true)) {
            $lines[] = __('A backup is running now.');
        }
        $alerts = app(\App\Services\Backup\BackupAlerts::class);
        foreach ($alerts->limits() as $kind => $hours) {
            $made = $alerts->madeAt($kind);
            if ($made !== null && $made->lt(now()->subHours($hours))) {
                $lines[] = trans_choice('{1} :kind_words did not run in the last :hours hour.|[2,*] :kind_words did not run in the last :hours hours.', (int) $hours, ['kind_words' => \Illuminate\Support\Str::ucfirst(__(self::KIND_WORDS[$kind] ?? 'a backup')), 'hours' => $hours]);
            }
        }
        foreach ((array) $s['kinds'] as $k) {
            if (! isset(self::KIND_WORDS[$k['kind']])) {
                continue;
            }
            $what = __(self::KIND_WORDS[$k['kind']]);
            if ($k['last_backup'] === null) {
                $lines[] = __(self::NONE_YET[$k['kind']]);

                continue;
            }
            $made = is_string($k['last_backup']['made_at'] ?? null) ? substr($k['last_backup']['made_at'], 0, 10) : null;
            $check = $k['last_check']['status'] ?? null;
            $lines[] = ($made ? __(':backup is from :date.', ['backup' => \Illuminate\Support\Str::ucfirst($what), 'date' => $made]) : __(':backup exists.', ['backup' => \Illuminate\Support\Str::ucfirst($what)])).($check === 'done' ? ' '.__('Its last check passed.') : ($check === 'failed' ? ' '.__('Its last check failed.') : ''));
        }
        $lines[] = ($s['plans']['kinds'][3]['enabled'] ?? false) ? __('The whole database is copied on a plan too.') : __('The whole database is not copied by itself.');
        if (($s['target']['kind'] ?? null) === 'drive' && app(\App\Services\Backup\BackupDelivery::class)->readable() === null) {
            $lines[] = app(\App\Services\Backup\BackupDrive::class)->why((string) $s['target']['destination']);
        }
        $lines[] = $s['target_set'] ? __('A copy also goes to a second place.') : __('No second place is set. The backups stay on this box only.');
        if (Rehearsal::open()) {
            $lines[] = __('This is practice. Nothing starts.');
        }

        return implode(' ', $lines);
    }

    private function made(?string $refused, string $words): array
    {
        return $refused !== null ? ['status' => 'refused', 'reason' => $refused] : ['status' => 'accepted', 'words' => $words];
    }
}
