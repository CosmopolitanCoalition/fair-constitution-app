<?php

namespace App\Services\Sites\Move;

use App\Jobs\Sites\RunSiteMove;
use App\Models\User;
use App\Services\Import\FileCopy;
use App\Services\Sites\SiteNoRoom;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\SiteRun;
use App\Services\Sites\Sites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-1037: the move of a site from one box to another, in one file.
 *
 *   out  the box packs the site into a file (SiteMoveOut); the owner downloads it.
 *   in   the owner brings the file to the other box in pieces; that box unpacks it into a DRAFT
 *        site of the chosen owner (SiteMoveIn).
 *
 * No key, no password and no certificate is in the file. The file names the services that need a
 * key again on the new box. The site on the old box stays as it is until its owner takes it down.
 *
 * Every step is committed with the byte where the next step goes on. Only the person who started a
 * move sees it, and only while they still edit for its owner.
 */
class SiteMoves
{
    /** The most moves the page lists. */
    private const SHOWN = 20;

    /** The largest file a box takes: the free space of the disk is the real limit. */
    private const MAX_BYTES = 1024 ** 4;

    public function __construct(private readonly Sites $sites, private readonly SiteOwners $owners) {}

    public static function ready(): bool
    {
        return Schema::hasTable('site_moves');
    }

    public static function path(string $id): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('site-moves');

        return $disk->path('site-moves/'.$id.'.tar');
    }

    private static function lockPath(string $id): string
    {
        return self::path($id).'.lock';
    }

    /** Starts to pack a site. A packing of the same site that is not finished goes on. */
    public function startOut(User $by, object $site, bool $withEntries): string
    {
        $this->needReady();
        $open = DB::table('site_moves')->where('direction', 'out')->where('site_id', $site->id)->where('created_by', (string) $by->getKey())
            ->whereIn('state', ['queued', 'running'])->value('id');
        if (is_string($open)) {
            return $open;
        }
        $bytes = (int) DB::table('site_files')->where('site_id', $site->id)->sum('bytes');
        $this->needRoom((int) ($bytes * 1.05) + 1048576);
        $id = $this->insert($by, 'out', (string) $site->owner_type, (string) $site->owner_id, [
            'site_id' => (string) $site->id, 'title' => (string) $site->title, 'state' => 'queued', 'resume' => json_encode(['step' => 'manifest', 'entries' => $withEntries]),
        ]);
        RunSiteMove::dispatch($id);

        return $id;
    }

    /** Opens a move for a file of this size. The pieces follow. */
    public function startIn(User $by, string $ownerType, string $ownerId, int $bytes): string
    {
        $this->needReady();
        if (! $this->owners->mayEdit($by, $ownerType, $ownerId)) {
            throw new SiteRefused(__('You cannot make a site for that owner.'));
        }
        if (DB::table('sites')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->exists()) {
            throw new SiteRefused(__('This owner has a site already. A moved site needs an owner with no site.'));
        }
        if ($bytes < 1024 || $bytes > self::MAX_BYTES) {
            throw new SiteRefused(__('This is not the file of a moved site.'));
        }
        // The file and the pictures unpacked from it stand on the disk at the same time.
        $this->needRoom($bytes * 2);

        return $this->insert($by, 'in', $ownerType, $ownerId, ['state' => 'uploading', 'bytes' => $bytes]);
    }

    /** One piece of the file, at its place. Answers how many bytes the box has. A piece sent twice changes nothing. */
    public function piece(User $by, string $id, int $offset, string $from): int
    {
        $row = $this->row($by, $id);
        if ((string) $row->direction !== 'in' || (string) $row->state !== 'uploading') {
            throw new SiteRefused(__('This move takes no more pieces.'));
        }
        $out = @fopen(self::path((string) $row->id), 'cb');
        $in = @fopen($from, 'rb');
        if ($out === false || $in === false || ! flock($out, LOCK_EX)) {
            throw new SiteRefused(__('The piece could not be saved. Try again.'));
        }
        try {
            $have = (int) fstat($out)['size'];
            $size = (int) fstat($in)['size'];
            if ($offset !== $have) {
                return $have; // the page goes on from what the box has
            }
            if ($size < 1 || $have + $size > (int) $row->bytes) {
                throw new SiteRefused(__('The file is larger than its size said.'));
            }
            // More than one file can be on its way, so the room is looked at again for each piece.
            $this->needRoom($size);
            fseek($out, $have);
            if (stream_copy_to_stream($in, $out) !== $size || ! fflush($out)) {
                ftruncate($out, $have);
                throw new SiteNoRoom(__('The disk of this box has no room for more files. Free some space, then try again.'));
            }
            $have += $size;
        } finally {
            flock($out, LOCK_UN);
            fclose($out);
            fclose($in);
        }
        DB::table('site_moves')->where('id', $row->id)->update(['updated_at' => now()]);

        return $have;
    }

    /**
     * Starts the move, or goes on with a stopped one. It never waits for a run that looks alive: a
     * second worker finds the lock of the first one and ends (SiteRun).
     */
    public function run(User $by, string $id): void
    {
        $row = $this->row($by, $id);
        if ((string) $row->state === 'uploading') {
            if ((int) @filesize(self::path((string) $row->id)) !== (int) $row->bytes) {
                throw new SiteRefused(__('The file is not here whole yet.'));
            }
        } elseif (! in_array((string) $row->state, ['failed', 'queued', 'running'], true)) {
            return;
        }
        DB::table('site_moves')->where('id', $row->id)->update(['state' => (string) $row->state === 'running' ? 'running' : 'queued', 'message' => null, 'updated_at' => now()]);
        RunSiteMove::dispatch((string) $row->id);
    }

    /** One run of the work. True when there is more to do. $progress gets (done, total) after each item. */
    public function work(string $id, ?int $seconds, ?callable $progress = null): bool
    {
        if (! self::ready() || ! Str::isUuid($id) || ! DB::table('site_moves')->where('id', $id)->exists()) {
            return false;
        }
        $lock = SiteRun::take(self::lockPath($id));
        if ($lock === null) {
            return false; // the first worker goes on
        }
        try {
            return $this->workAlone($id, $seconds, $progress);
        } finally {
            SiteRun::release($lock);
            if (! DB::table('site_moves')->where('id', $id)->whereIn('state', ['queued', 'running', 'failed'])->exists()) {
                @unlink(self::lockPath($id));
            }
        }
    }

    private function workAlone(string $id, ?int $seconds, ?callable $progress): bool
    {
        $row = DB::table('site_moves')->where('id', $id)->first();
        if ($row === null || ! in_array((string) $row->state, ['queued', 'running', 'failed'], true)) {
            return false;
        }
        $by = User::query()->find((string) $row->created_by);
        try {
            if ($by === null || ! $this->owners->mayEdit($by, (string) $row->owner_type, (string) $row->owner_id)) {
                throw new SiteRefused(__('You cannot make a site for that owner.'));
            }
            DB::table('site_moves')->where('id', $id)->update(['state' => 'running', 'message' => null, 'updated_at' => now()]);
            $until = $seconds === null ? null : microtime(true) + $seconds;

            return (string) $row->direction === 'out'
                ? app(SiteMoveOut::class)->work($id, $until, $progress)
                : app(SiteMoveIn::class)->work($id, $by, $until, $progress);
        } catch (\Throwable $e) {
            $words = $e instanceof SiteRefused || $e::class === \RuntimeException::class ? $e->getMessage() : __('The move stopped on an error. Start it again. It goes on from the last finished part.');
            DB::table('site_moves')->where('id', $id)->update(['state' => 'failed', 'message' => mb_substr($words, 0, 300), 'updated_at' => now()]);
            if (! $e instanceof SiteRefused) {
                report($e);
            }

            return false;
        }
    }

    /** The products that waited for a payment account are made now, and their donation blocks go back to their pages. */
    public function products(User $by, string $id): void
    {
        $row = $this->row($by, $id);
        if ((string) $row->direction !== 'in' || (string) $row->state !== 'done') {
            throw new SiteRefused(__('That move was not found.'));
        }
        app(SiteMoveIn::class)->productsAgain($row, $by);
    }

    /** Removes the file and the line of a move. The site stays. */
    public function remove(User $by, string $id): void
    {
        $row = $this->row($by, $id);
        self::dropFiles((string) $row->id);
        DB::table('site_moves')->where('id', $row->id)->delete();
    }

    private static function dropFiles(string $id): void
    {
        @unlink(self::path($id));
        @unlink(self::lockPath($id));
    }

    /** The file of a finished packing, for the download. */
    public function file(User $by, string $id): ?object
    {
        $row = $this->row($by, $id);
        $path = self::path((string) $row->id);

        return (string) $row->direction === 'out' && (string) $row->state === 'done' && is_file($path)
            ? (object) ['path' => $path, 'name' => rtrim('site-'.Str::slug((string) $row->title), '-').'.tar'] : null;
    }

    /** The files of moves of a removed site leave with it. */
    public function forgetSite(string $siteId): void
    {
        if (! self::ready()) {
            return;
        }
        foreach (DB::table('site_moves')->where('site_id', $siteId)->pluck('id') as $id) {
            self::dropFiles((string) $id);
        }
        DB::table('site_moves')->where('site_id', $siteId)->delete();
    }

    /** Removes the files whose days are over. Answers how many. One small read when nothing is due. */
    public function clean(int $limit = 200): int
    {
        if (! self::ready()) {
            return 0;
        }
        $n = 0;
        foreach (DB::table('site_moves')->where('state', '!=', 'removed')->whereNot(fn ($q) => $q->where('direction', 'in')->where('state', 'done'))->where('updated_at', '<', now()->subDays((int) config('sites.move_keep_days', 7)))->limit($limit)->pluck('id') as $id) {
            self::dropFiles((string) $id);
            DB::table('site_moves')->where('id', $id)->where('state', '!=', 'done')->delete();
            DB::table('site_moves')->where('id', $id)->update(['state' => 'removed']);
            $n++;
        }

        return $n;
    }

    /** What the page shows of one move. */
    public function view(User $by, string $id): array
    {
        return $this->shape($this->row($by, $id));
    }

    /**
     * The moves of this person: of one site, or every one that brings a site to this box.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(User $by, ?string $siteId = null): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('site_moves')->where('created_by', (string) $by->getKey())
            ->where(fn ($q) => $siteId !== null ? $q->where('site_id', $siteId) : $q->where('direction', 'in'))
            ->orderByDesc('created_at')->limit(self::SHOWN)->get();

        return $rows->filter(fn ($r) => $this->owners->mayEdit($by, (string) $r->owner_type, (string) $r->owner_id))->map(fn ($r) => $this->shape($r))->values()->all();
    }

    private function shape(object $r): array
    {
        $uploading = (string) $r->state === 'uploading';

        return [
            'id' => (string) $r->id, 'direction' => (string) $r->direction, 'state' => (string) $r->state,
            'site_id' => $r->site_id !== null ? (string) $r->site_id : null, 'title' => (string) ($r->title ?? ''),
            'owner' => ['type' => (string) $r->owner_type, 'id' => (string) $r->owner_id, 'label' => $this->owners->label((string) $r->owner_type, (string) $r->owner_id)],
            'done' => (int) $r->done_items, 'total' => (int) $r->total_items, 'bytes' => (int) $r->bytes,
            'have' => $uploading ? (int) @filesize(self::path((string) $r->id)) : (int) $r->place,
            'message' => (string) ($r->message ?? ''), 'report' => json_decode((string) ($r->report ?? ''), true) ?: null,
            'file' => (string) $r->direction === 'out' && (string) $r->state === 'done' && is_file(self::path((string) $r->id)),
            'days' => (int) config('sites.move_keep_days', 7), 'at' => (string) $r->created_at, 'stopped' => SiteRun::silent((string) $r->state, (string) $r->updated_at),
        ];
    }

    private function row(User $by, string $id): object
    {
        $row = self::ready() && Str::isUuid($id) ? DB::table('site_moves')->where('id', strtolower($id))->where('created_by', (string) $by->getKey())->first() : null;
        if ($row === null || ! $this->owners->mayEdit($by, (string) $row->owner_type, (string) $row->owner_id)) {
            throw new SiteRefused(__('That move was not found.'));
        }

        return $row;
    }

    private function insert(User $by, string $direction, string $ownerType, string $ownerId, array $more): string
    {
        $id = (string) Str::uuid();
        DB::table('site_moves')->insert($more + ['id' => $id, 'direction' => $direction, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function needRoom(int $bytes): void
    {
        if (! FileCopy::fits(dirname(self::path('x')), $bytes)) {
            throw new SiteNoRoom(__('The disk of this box has no room for more files. Free some space, then try again.'));
        }
    }

    private function needReady(): void
    {
        if (! self::ready() || ! $this->sites->ready()) {
            throw new SiteRefused(__('This box is not ready to move sites yet.'));
        }
    }
}
