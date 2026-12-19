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

    public function __construct(private readonly BackupStatus $status, private readonly BackupRequests $requests) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'backup.state' => $this->state($holder),
            'backup.make' => $this->made($this->requests->make(BoxOwner::is($holder)), 'A backup has started. It takes a few minutes. The box checks it when it is done.'),
            'backup.check' => $this->made($this->requests->check(BoxOwner::is($holder)), 'A check of the newest backups has started. The result shows in a few minutes.'),
        };
    }

    private function state(FlowHolder $holder): array
    {
        $owner = BoxOwner::is($holder);
        if (! $owner) {
            return ['status' => 'read', 'may_act' => false, 'why' => 'owner', 'page' => self::PAGE,
                'words' => 'Only the owner of this box makes and checks backups. Your own things are in them.'];
        }
        $s = $this->status->summary(true);
        $lines = [];
        foreach ((array) $s['kinds'] as $k) {
            $what = self::KIND_WORDS[$k['kind']] ?? null;
            if ($what === null) {
                continue;
            }
            if ($k['last_backup'] === null) {
                $lines[] = 'There is no '.substr($what, 4).' yet.';

                continue;
            }
            $made = is_string($k['last_backup']['made_at'] ?? null) ? substr($k['last_backup']['made_at'], 0, 10) : null;
            $check = $k['last_check']['status'] ?? null;
            $lines[] = ucfirst($what).($made ? ' is from '.$made : ' exists').'.'.($check === 'done' ? ' Its last check passed.' : ($check === 'failed' ? ' Its last check failed.' : ''));
        }
        $lines[] = $s['target_set'] ? 'A copy also goes to a second place.' : 'No second place is set. The backups stay on this box only.';
        if (Rehearsal::open()) {
            $lines[] = 'This is practice. Nothing starts.';
        }

        return ['status' => 'read', 'may_act' => true, 'target_set' => (bool) $s['target_set'], 'page' => self::PAGE, 'words' => implode(' ', $lines)];
    }

    private function made(?string $refused, string $words): array
    {
        return $refused !== null ? ['status' => 'refused', 'reason' => $refused] : ['status' => 'accepted', 'words' => $words];
    }
}
