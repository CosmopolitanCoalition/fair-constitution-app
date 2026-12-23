<?php

namespace App\Http\Controllers\FirstStart;

use App\Http\Controllers\Controller;
use App\Jobs\FirstStart\RestoreBackupJob;
use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use App\Services\FirstStart\BackupFinder;
use App\Services\FirstStart\BoxFinder;
use App\Services\FirstStart\RestoreRuns;
use App\Services\FirstStart\StartJoin;
use App\Services\FirstStart\StartPointAccess;
use App\Services\Node\FirstRun;
use App\Services\Satellite\NodeKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Lane start-point (S3): the addresses of the start point of the first start.
 * Routes: routes/setup_v2/start_point.php. Components: resources/js/Components/FirstStart.
 *
 * Who may call (StartPointAccess):
 *   - state: anyone. It gives the public identity of this box (its name and kind) and whether an
 *     owner exists. Nothing else.
 *   - every other address: the first visitor of a box with no account, from the home network, or
 *     the signed-in node owner. Anyone else gets 403 and no data.
 *   - find (the home-network search) answers only a request from the home network, owner or not.
 *   - restore over a box that has an owner: the owner only, with confirm=true, and only the rows
 *     that are absent are added (mode `missing`). A row that is there is never replaced here.
 * Every address is rate-limited in the route file.
 */
class StartPointController extends Controller
{
    private const ACTIVE = 'first-start:restore:active';

    public function __construct(
        private readonly BoxFinder $finder,
        private readonly StartJoin $join,
        private readonly BackupFinder $backups,
        private readonly RestoreRuns $runs,
    ) {}

    /** GET state: the public identity of this box, whether an owner exists, and whether this caller may act. */
    public function state(Request $r): JsonResponse
    {
        $settings = FirstRun::peek();

        return response()->json([
            'box' => ['name' => $settings !== null && trim((string) $settings->instance_name) !== '' ? (string) $settings->instance_name : null, 'kind' => NodeKind::current()],
            'owner_exists' => FirstRun::anyAccount(),
            'can_act' => StartPointAccess::actor($r) !== null,
            'home_network' => StartPointAccess::local($r),
        ]);
    }

    /** POST find: search the home network, or read one typed address. */
    public function find(Request $r): JsonResponse
    {
        $this->allow($r);
        abort_unless(StartPointAccess::local($r), 403, __('Searching the home network works only from the home network.'));
        $d = $r->validate(['address' => ['nullable', 'string', 'max:300']]);
        if (trim((string) ($d['address'] ?? '')) !== '') {
            $out = $this->finder->typed((string) $d['address']);

            return response()->json(['boxes' => $out['boxes'], 'error' => $out['error'], 'looked_at' => [], 'stopped_early' => false]);
        }
        if (! config('cga.federation_lan_discovery')) {
            return response()->json(['boxes' => [], 'error' => 'switched_off', 'looked_at' => [], 'stopped_early' => false]);
        }
        $out = $this->finder->search(StartPointAccess::callerIpv4($r));

        return response()->json($out + ['error' => $out['looked_at'] === [] ? 'no_range' : null]);
    }

    /** POST join: ask the chosen box to link with this box. */
    public function join(Request $r): JsonResponse
    {
        $this->allow($r);
        $d = $r->validate(['address' => ['required', 'string', 'max:300']]);
        $out = $this->join->ask($r->user(), $d['address']);

        return response()->json($out, $out['connection'] === null || $out['error'] !== null ? 422 : 200);
    }

    /** GET join/{id}: where the request stands. */
    public function joinStatus(Request $r, string $id): JsonResponse
    {
        $this->allow($r);
        $out = $this->join->status($id);
        abort_if($out['connection'] === null, 404);

        return response()->json($out);
    }

    /** POST join/{id}/confirm: the digits here match the digits on the other box. */
    public function joinConfirm(Request $r, string $id): JsonResponse
    {
        $this->allow($r);
        $problem = $this->join->confirm($r->user(), $id);

        return response()->json(['error' => $problem] + $this->join->status($id), $problem === null ? 200 : 422);
    }

    /** POST join/{id}/cancel: stop the request, or say the digits do not match. */
    public function joinCancel(Request $r, string $id): JsonResponse
    {
        $this->allow($r);
        $d = $r->validate(['mismatch' => ['sometimes', 'boolean']]);
        $problem = $this->join->cancel($id, (bool) ($d['mismatch'] ?? false));

        return response()->json(['error' => $problem] + $this->join->status($id), $problem === null ? 200 : 422);
    }

    /** GET backups?place=folder|file: the people backups found in that place. */
    public function backups(Request $r): JsonResponse
    {
        $this->allow($r);
        $d = $r->validate(['place' => ['required', 'string', 'in:folder,file']]);
        $rows = $d['place'] === 'folder' ? $this->backups->listFolders() : $this->backups->listUploads();

        return response()->json(['backups' => array_map([BackupFinder::class, 'shown'], $rows), 'owner_exists' => FirstRun::anyAccount()]);
    }

    /** POST backups/upload: one archive of a backup folder. */
    public function upload(Request $r): JsonResponse
    {
        $this->allow($r);
        $max = max(1, (int) config('cga.first_start.upload_max_mb', 1024)) * 1024;
        $d = $r->validate(['file' => ['required', 'file', 'max:'.$max]]);
        $out = $this->backups->unpack($d['file']);
        if ($out['backup'] === null) {
            return response()->json(['error' => $out['error'], 'backup' => null], 422);
        }

        return response()->json(['error' => null, 'backup' => BackupFinder::shown($out['backup'])]);
    }

    /**
     * POST restore: start bringing back one listed backup. Body: backup (the id from the list), key
     * (the backup key of the box that made it, when this box's key does not open it), confirm (true:
     * needed when this box has an owner). Answers with the run token the screen reads the state with.
     */
    public function restore(Request $r): JsonResponse
    {
        $actor = $this->allow($r);
        $d = $r->validate([
            'backup' => ['required', 'string', 'size:40'],
            'key' => ['nullable', 'string', 'max:4096'],
            'confirm' => ['sometimes', 'boolean'],
        ]);
        $owned = FirstRun::anyAccount();
        if ($owned && $actor !== StartPointAccess::OWNER) {
            abort(403);
        }
        if ($owned && ! (bool) ($d['confirm'] ?? false)) {
            return response()->json(['error' => 'confirm_needed'], 422);
        }
        $dir = $this->backups->resolve((string) $d['backup']);
        if ($dir === null) {
            return response()->json(['error' => 'not_found'], 404);
        }
        $row = $this->backups->describe($dir, str_starts_with($dir, $this->backups->uploadRoot()) ? 'file' : 'folder');
        $manifest = app(BackupStore::class)->manifest($dir);
        if ($row === null || $manifest === null) {
            return response()->json(['error' => 'not_found'], 404);
        }
        if (! $row['sealed']) {
            // An old backup without a seal cannot be checked for changes. The first start does not take one.
            return response()->json(['error' => 'unsealed'], 422);
        }
        $key = null;
        if (trim((string) ($d['key'] ?? '')) !== '') {
            $key = BackupSeal::keyFromText((string) $d['key']);
            if ($key === null || BackupSeal::checkManifest($manifest, $key) !== null) {
                return response()->json(['error' => 'key_wrong'], 422);
            }
        } elseif (! $row['key_fits']) {
            return response()->json(['error' => 'key_needed'], 422);
        }
        // One restore at a time.
        $active = Cache::get(self::ACTIVE);
        if (is_string($active) && in_array($this->runs->get($active)['state'] ?? null, ['queued', 'running'], true)) {
            return response()->json(['error' => 'busy', 'run' => $active], 409);
        }
        $mode = $owned ? 'missing' : 'new';
        $token = $this->runs->open($row, $mode);
        Cache::put(self::ACTIVE, $token, 86400);
        RestoreBackupJob::dispatch($token, $dir, $mode, $key);

        return response()->json(['error' => null, 'run' => $token, 'state' => $this->runs->get($token)], 202);
    }

    /** GET restore/{token}: the state of one restore. The token is the screen's own; nothing else opens it. */
    public function restoreStatus(Request $r, string $token): JsonResponse
    {
        abort_unless(StartPointAccess::local($r) || (bool) $r->user()?->is_operator, 403);
        $state = $this->runs->get($token);
        abort_if($state === null, 404);

        return response()->json(['run' => $token, 'state' => $state]);
    }

    /** The caller's role, or 403. */
    private function allow(Request $r): string
    {
        $actor = StartPointAccess::actor($r);
        abort_if($actor === null, 403, __('Only the owner of this box, or the first person at a new box on its home network, can do this.'));

        return $actor;
    }
}
