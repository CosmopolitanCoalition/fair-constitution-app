<?php

namespace App\Jobs\Matrix;

use App\Models\MatrixRoom;
use App\Services\Matrix\MatrixRoomProvisioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * Creates the Matrix room of one institution or one private space on a queue worker.
 *
 * A page that finds no room calls request() and renders at once. The page shows the room on a
 * later visit. When the homeserver answers "too many requests", the job goes back on the queue
 * for the time the homeserver names. Another error puts it back with a longer wait each time.
 * The job stops asking after the configured number of hours.
 */
class ProvisionMatrixRoomJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const KIND_LEGISLATURE = MatrixRoom::ENTITY_LEGISLATURE;

    public const KIND_CASE = MatrixRoom::ENTITY_CASE;

    public const KIND_BOARD = MatrixRoom::ENTITY_BOARD;

    public const KIND_SOCIAL_SPACE = MatrixRoom::ENTITY_SOCIAL_SPACE;

    /** How long one request mark lasts when no job renews it, in seconds. */
    private const MARK_SECONDS = 900;

    /** The time limit below decides when the job stops, not a count of tries. */
    public int $tries = 0;

    public function __construct(public readonly string $kind, public readonly string $entityId) {}

    /**
     * Asks for the room once. A second call for the same room does nothing while the first job is
     * still waiting or working. Returns true when a job was sent.
     */
    public static function request(string $kind, string $entityId): bool
    {
        if (! in_array($kind, MatrixRoomProvisioner::KINDS, true) || $entityId === '') {
            return false;
        }
        if (! Cache::add(self::markKey($kind, $entityId), true, self::MARK_SECONDS)) {
            return false;
        }

        try {
            // A node with no queue worker runs jobs in the same process. The job then runs after
            // the answer has gone to the browser, so the page still does not wait for the homeserver.
            $sameProcess = Queue::connection() instanceof SyncQueue;
            $pending = self::dispatch($kind, $entityId);
            if ($sameProcess) {
                $pending->afterResponse();
            }
            // The job is sent here, inside the try, and not when the variable goes out of use.
            unset($pending);
        } catch (\Throwable $e) {
            // The queue could not take the job. The page still renders, and a later visit asks again.
            Cache::forget(self::markKey($kind, $entityId));
            report($e);

            return false;
        }

        return true;
    }

    public static function markKey(string $kind, string $entityId): string
    {
        return 'matrix.provision.requested.'.$kind.'.'.$entityId;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(max(1, (int) config('matrix.provision.give_up_hours', 6)));
    }

    public function handle(MatrixRoomProvisioner $provisioner): void
    {
        $result = $provisioner->attempt($this->kind, $this->entityId);

        if ($result['status'] === MatrixRoomProvisioner::WAIT) {
            // Rooms that wait together start again a few seconds apart, in a fixed order.
            $this->again($result['seconds'] + (crc32($this->kind.$this->entityId) % 20));

            return;
        }
        if ($result['status'] === MatrixRoomProvisioner::FAILED) {
            // One minute, then two, four and so on, up to the configured limit.
            $max = max(60, (int) config('matrix.provision.max_wait', 900));
            $this->again(min($max, 60 * (2 ** min(10, max(0, $this->attempts() - 1)))));

            return;
        }

        Cache::forget(self::markKey($this->kind, $this->entityId));
    }

    /** The job ran out of time. A later page visit may ask again. */
    public function failed(?\Throwable $e): void
    {
        Cache::forget(self::markKey($this->kind, $this->entityId));
    }

    /** Puts the job back on the queue and keeps the request mark for the whole wait. */
    private function again(int $seconds): void
    {
        $seconds = max(1, $seconds);
        Cache::put(self::markKey($this->kind, $this->entityId), true, $seconds + self::MARK_SECONDS);
        $this->release($seconds);
    }
}
