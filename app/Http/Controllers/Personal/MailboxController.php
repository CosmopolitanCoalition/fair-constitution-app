<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Jobs\CopyMailbox;
use App\Services\Credentials\CredentialAccess;
use App\Services\Mailboxes\Mailboxes;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailInbox;
use App\Services\NodeMail\NodeMailOut;
use App\Services\NodeMail\NodeMailSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * W-0568, W-0547: the mailboxes of the signed-in person on the mail page: connect, copy now, stop,
 * start and remove. A password comes in once and is never in an answer.
 */
class MailboxController extends Controller
{
    public function __construct(private readonly Mailboxes $boxes) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->view((string) $request->user()->id));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'address' => 'required|string|max:254', 'name' => 'nullable|string|max:80', 'username' => 'nullable|string|max:254', 'password' => 'nullable|string|max:1000',
            'imap_host' => 'nullable|string|max:253', 'imap_port' => 'nullable|integer|min:1|max:65535',
            'smtp_host' => 'nullable|string|max:253', 'smtp_port' => 'nullable|integer|min:1|max:65535',
            'imap_secret_id' => 'nullable|uuid', 'smtp_secret_id' => 'nullable|uuid',
        ]);
        $uid = (string) $request->user()->id;
        $r = $this->boxes->add($uid, $d);
        if (! $r['ok']) {
            return response()->json(['message' => $r['message'], 'reason' => $r['reason'], 'part' => $r['part']], 422);
        }
        CopyMailbox::dispatch($r['id']);

        return response()->json($this->view($uid), 201);
    }

    public function copy(Request $request, string $id): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $box = $this->boxes->find($uid, $id);
        abort_unless($box !== null, 404);
        abort_unless((bool) $box->enabled, 409, 'This mailbox is stopped. Start it first.');
        CopyMailbox::dispatch((string) $box->id);

        return response()->json($this->view($uid));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['enabled' => 'required|boolean']);
        $uid = (string) $request->user()->id;
        abort_unless($this->boxes->switch($uid, $id, (bool) $d['enabled']), 404);

        return response()->json($this->view($uid));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['with_mail' => 'nullable|boolean']);
        $uid = (string) $request->user()->id;
        abort_unless($this->boxes->remove($uid, $id, (bool) ($d['with_mail'] ?? false)), 404);

        return response()->json($this->view($uid));
    }

    /** @return array{data: list<array<string, mixed>>, senders: list<array{account: string, address: string}>, credentials: array<string, list<array{id: string, name: string}>>} */
    private function view(string $uid): array
    {
        $boxes = $this->boxes->list($uid);
        // The accounts a new mail can go out from: the address on this box, then each mailbox that sends.
        $senders = [];
        $own = rescue(fn () => app(NodeMailSettings::class)->enabled() && app(NodeMailOut::class)->ownServer() ? app(NodeMailDomains::class)->addressOf($uid) : null, null, false);
        if ($own !== null) {
            $senders[] = ['account' => NodeMailInbox::ACCOUNT, 'address' => $own];
        }
        foreach ($boxes as $box) {
            if ($box['sends'] && $box['enabled']) {
                $senders[] = ['account' => $box['account'], 'address' => $box['address']];
            }
        }
        $ids = app(CredentialAccess::class)->usableBy($uid)->pluck('id')->all();
        $kept = $ids === [] ? collect() : DB::table('user_secrets')->whereIn('id', $ids)->whereIn('credential_type', ['imap', 'smtp'])->orderBy('name')->get(['id', 'name', 'credential_type']);
        $of = fn (string $type) => $kept->where('credential_type', $type)->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name])->values()->all();

        return ['data' => $boxes, 'senders' => $senders, 'credentials' => ['imap' => $of('imap'), 'smtp' => $of('smtp')]];
    }
}
