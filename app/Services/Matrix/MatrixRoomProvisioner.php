<?php

namespace App\Services\Matrix;

use App\Models\Board;
use App\Models\CourtCase;
use App\Models\Legislature;
use App\Models\MatrixRoom;
use App\Models\SocialSpace;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Creates the Matrix room of one institution or one private space, outside a page request.
 * The queued job ProvisionMatrixRoomJob calls attempt(). A page never calls it.
 *
 * When the homeserver answers "too many requests" (status 429), every room creation on this node
 * waits for the time the homeserver names. The wait is one shared mark, so many waiting rooms do
 * not each ask again and collect one refusal each. The refusal is logged once per wait.
 */
class MatrixRoomProvisioner
{
    /** Holds the unix time before which no room creation may call the homeserver. */
    public const HOLD_KEY = 'matrix.provision.hold_until';

    public const DONE = 'done';

    public const WAIT = 'wait';

    public const GONE = 'gone';

    public const FAILED = 'failed';

    /** The room kinds this class can create. Each is a MatrixRoom entity type. */
    public const KINDS = [
        MatrixRoom::ENTITY_LEGISLATURE,
        MatrixRoom::ENTITY_CASE,
        MatrixRoom::ENTITY_BOARD,
        MatrixRoom::ENTITY_SOCIAL_SPACE,
    ];

    public function __construct(
        private readonly SocialTopologyReconcilerService $topology,
        private readonly MatrixRoomCreationService $rooms,
    ) {}

    /** The seconds left of the shared wait, or 0 when room creation may call the homeserver. */
    public function holdSeconds(): int
    {
        return max(0, (int) Cache::get(self::HOLD_KEY, 0) - now()->timestamp);
    }

    /**
     * One attempt to create the room. It makes no outside call during the shared wait.
     *
     * `status` is done (the room exists or needs none), wait (ask again after `seconds`),
     * gone (the record no longer exists) or failed (another error, ask again later).
     *
     * @return array{status: string, seconds: int}
     */
    public function attempt(string $kind, string $id): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            return ['status' => self::GONE, 'seconds' => 0];
        }
        $held = $this->holdSeconds();
        if ($held > 0) {
            return ['status' => self::WAIT, 'seconds' => $held];
        }

        try {
            return ['status' => $this->create($kind, $id) ? self::DONE : self::GONE, 'seconds' => 0];
        } catch (RequestException $e) {
            if ($e->response->status() === 429) {
                $seconds = self::retryAfterSeconds($e->response);
                Cache::put(self::HOLD_KEY, now()->timestamp + $seconds, $seconds);
                // One line per wait, however many rooms are waiting.
                if (Cache::add(self::HOLD_KEY.'.logged', true, $seconds)) {
                    Log::warning('The Matrix homeserver refused a room creation with status 429. Room creation waits '.$seconds.' seconds.');
                }

                return ['status' => self::WAIT, 'seconds' => $seconds];
            }

            return $this->failed($kind, $id, $e);
        } catch (Throwable $e) {
            return $this->failed($kind, $id, $e);
        }
    }

    /**
     * The wait a 429 answer asks for, in whole seconds. The Retry-After header is read first, as
     * seconds or as a date. The `retry_after_ms` field of the answer body is read next. An answer
     * that names no wait gets the configured default. The result stays inside the configured limit.
     */
    public static function retryAfterSeconds(Response $response): int
    {
        $max = max(1, (int) config('matrix.provision.max_wait', 900));
        $seconds = null;

        $header = trim((string) $response->header('Retry-After'));
        if ($header !== '' && ctype_digit($header)) {
            $seconds = (int) $header;
        } elseif ($header !== '' && ($at = strtotime($header)) !== false) {
            $seconds = $at - now()->timestamp;
        }
        if ($seconds === null) {
            $ms = $response->json('retry_after_ms');
            if (is_numeric($ms)) {
                $seconds = (int) ceil(((float) $ms) / 1000);
            }
        }
        if ($seconds === null) {
            $seconds = (int) config('matrix.provision.default_wait', 30);
        }

        return max(1, min($max, $seconds));
    }

    /** Creates the room. Returns false when the record the room belongs to no longer exists. */
    private function create(string $kind, string $id): bool
    {
        if ($kind === MatrixRoom::ENTITY_LEGISLATURE) {
            $legislature = Legislature::query()->find($id);
            if ($legislature === null) {
                return false;
            }
            $this->topology->reconcileLegislature($legislature);

            return true;
        }
        if ($kind === MatrixRoom::ENTITY_CASE) {
            $case = CourtCase::query()->find($id);
            if ($case === null) {
                return false;
            }
            $this->topology->reconcileCase($case);

            return true;
        }
        if ($kind === MatrixRoom::ENTITY_BOARD) {
            $board = Board::query()->find($id);
            if ($board === null) {
                return false;
            }
            $this->topology->reconcileBoard($board);

            return true;
        }

        $space = SocialSpace::query()->find($id);
        if ($space === null || ! $space->is_private) {
            return false;
        }
        $this->rooms->createPrivateRoom($space, (string) $space->title);

        return true;
    }

    /**
     * Another error. It is logged once per room per hour, so a homeserver that is down does not
     * fill the log. The caller asks again later.
     *
     * @return array{status: string, seconds: int}
     */
    private function failed(string $kind, string $id, Throwable $e): array
    {
        if (Cache::add('matrix.provision.failed.'.$kind.'.'.$id, true, 3600)) {
            Log::warning('A Matrix room could not be created. It will be tried again.', [
                'kind' => $kind, 'id' => $id, 'error' => class_basename($e), 'message' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }

        return ['status' => self::FAILED, 'seconds' => 0];
    }
}
