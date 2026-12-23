<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Folders\ShareConfig;
use App\Services\Folders\ShareData;
use App\Services\Folders\ShareFiles;
use App\Services\Folders\SharePasswords;
use App\Services\Household\Households;
use App\Services\Node\Bundles;
use App\Support\LockedArea;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lane home-shares (W-0729): the home folders page. A person makes or revokes their share
 * password, reads the addresses to type on a Windows PC, a Mac and a phone, sees the files of
 * their own folder, and the head of a household sets whether a child writes and a guest reads.
 *
 * The password is shown once, in the answer that makes it. A shared screen never makes one.
 */
class FolderSharesController extends Controller
{
    public function __construct(
        private readonly SharePasswords $passwords,
        private readonly ShareData $data,
        private readonly ShareFiles $files,
        private readonly Households $households,
    ) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/FolderShares', ['state' => $this->view($r)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->view($r));
    }

    /** Makes a new share password in place of the old one. The answer holds it once. */
    public function make(Request $r): JsonResponse
    {
        abort_if(LockedArea::shared($r), 403, __('A share password is never made on a shared screen. Use your own device.'));
        $u = $r->user();
        $made = $this->passwords->make((string) $u->id, (string) (($u->display_name ?? '') !== '' ? $u->display_name : $u->name));
        abort_if(is_string($made), 422, is_string($made) ? $made : '');

        return response()->json(['made' => $made, 'state' => $this->view($r)])->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $r): JsonResponse
    {
        $this->passwords->revoke((string) $r->user()->id);

        return response()->json(['state' => $this->view($r)]);
    }

    /** The head of a household sets whether a child writes and whether a guest reads. */
    public function household(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['child_write' => 'required|boolean', 'guest_access' => 'required|string|in:read,none']);
        $me = $this->households->membership((string) $r->user()->id, $id);
        abort_unless($me !== null && $me->role === 'head', 403, __('Only the head of the household changes this.'));
        abort_unless($this->passwords->ready(), 503, __('This box needs a database update first.'));
        $this->data->save($id, (string) $r->user()->id, (bool) $d['child_write'], $d['guest_access']);

        return response()->json(['state' => $this->view($r)]);
    }

    /** One file of the person's own folder. A name that leads out of the folder is refused. */
    public function file(Request $r): BinaryFileResponse
    {
        $d = $r->validate(['path' => 'required|string|max:500']);
        $file = $this->files->personalFile((string) $r->user()->id, $d['path']);
        abort_if($file === null, 404);

        return response()->download($file, basename($file), ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function view(Request $r): array
    {
        $uid = (string) $r->user()->id;
        $bind = (string) config('folders.bind_address', '127.0.0.1');
        $network = (string) config('folders.home_network', '');
        $mine = $this->passwords->state($uid);

        // The shares this person opens, named as the file server names them.
        $shares = [];
        if ($mine['live']) {
            $made = ShareConfig::generate($this->data->collect());
            foreach ($made['shares'] as $s) {
                if (in_array($mine['username'], $s['valid'], true)) {
                    $shares[] = ['name' => $s['name'], 'comment' => $s['comment'], 'writes' => in_array($mine['username'], $s['write'], true),
                        'windows' => '\\\\'.$bind.'\\'.$s['name'], 'mac' => 'smb://'.$bind.'/'.$s['name'], 'phone' => 'smb://'.$bind.'/'.$s['name']];
                }
            }
        }

        $households = [];
        $ids = $this->households->ids($uid);
        $settings = $this->data->settingsFor($ids);
        foreach ($ids as $hid) {
            $me = $this->households->membership($uid, $hid);
            if ($me === null) {
                continue;
            }
            $s = $settings[$hid] ?? ShareData::defaults();
            $households[] = ['id' => $hid, 'name' => (string) (\Illuminate\Support\Facades\DB::table('households')->where('id', $hid)->value('name') ?? ''),
                'role' => (string) $me->role, 'can_change' => $me->role === 'head', 'child_write' => $s['child_write'], 'guest_access' => $s['guest_access']];
        }

        return [
            'ready' => $this->passwords->ready(),
            'problem' => ShareConfig::placeProblem($bind, $network),
            'address' => $bind,
            'username' => $mine['username'],
            'live' => $mine['live'],
            'made_at' => $mine['made_at'],
            'installed' => rescue(fn () => app(Bundles::class)->installed($uid, 'folders'), false, false),
            'shares' => $shares,
            'households' => $households,
            'files' => $this->files->personal($uid),
        ];
    }
}
