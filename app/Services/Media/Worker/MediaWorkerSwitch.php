<?php

namespace App\Services\Media\Worker;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane media-worker (W-0633). The switch of the media worker. It is off on a new node.
 *
 * While it is off no media job takes a step and no media program runs: a step reads the switch
 * before it starts, and the runner asks it about once a second while a program runs.
 * The answer is read from the table every time, so a switch takes effect at once in every process.
 */
class MediaWorkerSwitch
{
    public const TABLE = 'media_worker_switch';

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    public function on(): bool
    {
        if (! $this->ready()) {
            return false;
        }

        return (bool) DB::table(self::TABLE)->orderBy('created_at')->value('is_on');
    }

    /** @return array{on: bool, changed_by: ?string, changed_at: ?string} */
    public function state(): array
    {
        $row = $this->ready() ? DB::table(self::TABLE)->orderBy('created_at')->first() : null;

        return [
            'on' => (bool) ($row->is_on ?? false),
            'changed_by' => isset($row->changed_by) ? (string) $row->changed_by : null,
            'changed_at' => isset($row->changed_at) ? (string) $row->changed_at : null,
        ];
    }

    /** Sets the switch. The caller checks that the person is the node operator. Returns a sentence on failure, else null. */
    public function set(bool $on, ?string $byUserId): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before that can be saved.');
        }
        $now = now();
        $id = DB::table(self::TABLE)->orderBy('created_at')->value('id');
        if ($id === null) {
            DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'is_on' => $on, 'changed_by' => $byUserId, 'changed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            DB::table(self::TABLE)->where('id', $id)->update(['is_on' => $on, 'changed_by' => $byUserId, 'changed_at' => $now, 'updated_at' => $now]);
        }

        return null;
    }
}
