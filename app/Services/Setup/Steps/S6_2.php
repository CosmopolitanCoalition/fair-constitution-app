<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Backup\BackupDelivery;
use App\Services\Node\Update\NodeUpdates;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\ReaderLanguage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S6.2 (W-0781): box defaults. Box step, asked of the owner.
 *
 * The daily release check on or off (NodeUpdates::setDailyCheck; the check itself needs the
 * device-control host service from S0.1 to install anything). A second place for backups: none,
 * a folder, an rsync destination or a bucket (BackupDelivery::saveTarget, which checks each kind).
 */
class S6_2 extends ConnectStepPage
{
    public const BACKUP_KINDS = ['none', 'folder', 'rsync', 's3'];

    public function component(): string
    {
        return self::STEP_PAGE;
    }

    public function part(): string
    {
        return 'box_defaults';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $this->owner($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $updates = app(NodeUpdates::class);
        $delivery = app(BackupDelivery::class);
        $target = rescue(fn () => $delivery->target(), null, false);

        return $this->shape(
            (bool) rescue(fn () => $updates->dailyCheck(), false, false),
            (bool) rescue(fn () => $updates->ready(), false, false),
            $target === null ? 'none' : (string) $target->kind,
            $target === null ? null : (string) $target->destination,
            (bool) rescue(fn () => $delivery->ready(), false, false),
        );
    }

    public function sample(array $ctx): array
    {
        return $this->shape(false, true, 'none', null, true);
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'daily_check' => ['nullable', 'boolean'],
            'backup_kind' => ['nullable', 'string', Rule::in(self::BACKUP_KINDS)],
            'destination' => ['nullable', 'string', 'max:300'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'endpoint' => ['nullable', 'string', 'max:300'],
            'region' => ['nullable', 'string', 'max:40'],
            'prefix' => ['nullable', 'string', 'max:200'],
            'access_key' => ['nullable', 'string', 'max:300'],
            'secret' => ['nullable', 'string', 'max:8000'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $uid = (string) $request->user()->id;
        $summary = [];
        if (array_key_exists('daily_check', $data) && $data['daily_check'] !== null) {
            $updates = app(NodeUpdates::class);
            if (! $updates->ready()) {
                throw new HttpResponseException(response()->json(['error' => __('This box needs a database update before that can be saved.')], 422));
            }
            $updates->setDailyCheck($uid, (bool) $data['daily_check']);
            $summary[] = $data['daily_check'] ? __('Daily check on') : __('Daily check off');
        }
        $kind = $data['backup_kind'] ?? null;
        if ($kind !== null) {
            $delivery = app(BackupDelivery::class);
            if (! $delivery->ready()) {
                throw new HttpResponseException(response()->json(['error' => __('This box needs a database update before that can be saved.')], 422));
            }
            if ($kind === 'none') {
                $delivery->clearTarget();
            } else {
                // The checks of each kind live in BackupDelivery. A refusal is a validation answer.
                $delivery->saveTarget($uid, ['kind' => $kind] + array_intersect_key($data, array_flip(['destination', 'port', 'endpoint', 'region', 'prefix', 'access_key', 'secret'])));
            }
            $summary[] = __('Second backup place: :kind', ['kind' => $kind]);
        }

        return ['next' => null, 'summary' => $summary === [] ? null : ReaderLanguage::list($summary), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        $daily = (bool) rescue(fn () => app(NodeUpdates::class)->dailyCheck(), false, false);
        $target = rescue(fn () => app(BackupDelivery::class)->target(), null, false);

        return $daily || $target !== null ? 'done' : null;
    }

    private function shape(bool $daily, bool $updatesReady, string $kind, ?string $destination, bool $backupReady): array
    {
        return [
            'part' => 'box_defaults',
            'daily_check' => $daily,
            'updates_ready' => $updatesReady,
            'backup_kind' => $kind,
            'backup_destination' => $destination,
            'backup_ready' => $backupReady,
            'backup_kinds' => self::BACKUP_KINDS,
        ];
    }
}
