<?php

namespace App\Http\Controllers\NodeMail;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\DomainAssets;
use App\Services\Integrations\MailServerCheck;
use App\Services\Mailboxes\Mailboxes;
use App\Services\Node\BundlePrograms;
use App\Services\NodeMail\AddressConfirmation;
use App\Services\NodeMail\Hosted\HostedInboxes;
use App\Services\NodeMail\Hosted\HostedInboxHost;
use App\Services\NodeMail\MailPath;
use App\Services\NodeMail\MailPortTest;
use App\Services\NodeMail\MailPublish;
use App\Services\NodeMail\MailRecords;
use App\Services\NodeMail\MailWay;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailInbox;
use App\Services\NodeMail\NodeMailKeys;
use App\Services\NodeMail\NodeMailOut;
use App\Services\NodeMail\NodeMailSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane node-mail (W-0501, W-0683): the page "Mail on this node".
 *
 * Every signed-in person reads it: their own mail address on this node, whether their sign-in
 * address is confirmed, and the mail they sent that failed. The person who acts for a mail domain
 * also sees the DNS records of the domain, with a copy control and a check that reads public DNS
 * only when they press Check, and makes its signing key. The node operator switches the mail
 * server on or off, sets the limits and asks the host to start or stop the mail container.
 * The operator also tests port 25, chooses the way of the mail (this box, a linked box that carries
 * it, or a relay service) and lets the box write the DNS records it has a right for.
 */
class NodeMailSettingsController extends Controller
{
    public function __construct(
        private readonly NodeMailSettings $settings,
        private readonly NodeMailDomains $domains,
        private readonly NodeMailKeys $keys,
        private readonly MailRecords $records,
        private readonly NodeMailOut $out,
        private readonly AddressConfirmation $confirmations,
        private readonly HostedInboxes $hosted,
        private readonly HostedInboxHost $host,
    ) {}

    public function show(Request $request): Response
    {
        return Inertia::render('Personal/NodeMail', ['view' => $this->view($request->user())]);
    }

    public function data(Request $request): JsonResponse
    {
        return response()->json($this->view($request->user()));
    }

    /** The operator saves the switch and the limits. */
    public function save(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless((bool) $user->is_operator, 403);
        $rules = ['enabled' => 'sometimes|boolean'];
        foreach (array_keys(NodeMailSettings::LIMITS) as $key) {
            $rules[$key] = 'sometimes|nullable|integer|min:0|max:1048576';
        }
        $rules['relay_secret_id'] = 'sometimes|nullable|uuid';
        $d = $request->validate($rules);
        // W-0501: the mail provider for outgoing mail is a mailbox credential the operator may use. The box signs in one time before it is saved.
        if (! empty($d['relay_secret_id']) && $d['relay_secret_id'] !== ($this->settings->all()['relay_secret_id'] ?? '')) {
            $open = app(Mailboxes::class)->open((string) $user->id, $d['relay_secret_id'], 'smtp');
            abort_if($open === null, 422, __('Pick a stored mailbox credential that you own or that is shared with you.'));
            $r = app(MailServerCheck::class)->smtp($open['host'], $open['port'], $open['user'], $open['password']);
            abort_unless($r['ok'], 422, (string) $r['message']);
        }
        $this->settings->save((string) $user->id, $d);

        return response()->json($this->view($user));
    }

    /** The operator asks the host to start or stop the mail container. */
    public function server(Request $request, BundlePrograms $programs): JsonResponse
    {
        $user = $request->user();
        abort_unless((bool) $user->is_operator, 403);
        $d = $request->validate(['action' => 'required|in:start,stop,check']);
        $problem = $programs->request('mail_server', $d['action'], (string) $user->id);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->view($user));
    }

    /** The person who acts for a domain makes its signing key. */
    public function makeKey(Request $request): JsonResponse
    {
        $d = $request->validate(['domain' => 'required|string|max:253']);
        $problem = $this->keys->make($request->user(), $d['domain']);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->view($request->user()));
    }

    /** Reads public DNS for the records of one domain. Only on this press. */
    public function check(Request $request): JsonResponse
    {
        $d = $request->validate(['domain' => 'required|string|max:253']);
        $domain = strtolower(trim($d['domain'], '. '));
        abort_unless(in_array($domain, array_column($this->domainsFor($request->user()), 'domain'), true), 403);

        return response()->json(['domain' => $domain, 'records' => $this->records->check($domain)]);
    }

    /**
     * W-0501: the mail line of this box. One act for each press: test port 25, permit a linked box, ask a
     * linked box to carry the mail, ask it again, end a path, save the relay service, write the DNS records.
     */
    public function line(Request $request, MailPortTest $test, MailPath $path, MailWay $way, MailPublish $publish): JsonResponse
    {
        $user = $request->user();
        abort_unless((bool) $user->is_operator, 403);
        abort_unless($way->ready(), 422, __('This box needs its database update first.'));
        $d = $request->validate([
            'action' => 'required|in:test,offer,ask,again,end,service,publish',
            'box' => 'required_if:action,offer,ask|nullable|uuid', 'id' => 'required_if:action,end|nullable|uuid',
            'way' => 'required_if:action,ask|nullable|in:'.implode(',', MailPath::WAYS), 'host' => 'nullable|string|max:300',
            'mx' => 'nullable|string|max:1300', 'spf' => 'nullable|string|max:300',
            'domain' => 'required_if:action,publish|nullable|string|max:253',
        ]);
        $by = (string) $user->id;
        $said = null;
        if ($d['action'] === 'test') {
            $test->run($by);

            return response()->json($this->view($user));
        }
        $problem = match ($d['action']) {
            'offer' => $path->offer($by, $d['box']),
            'ask' => $path->ask($by, $d['box'], $d['way'], (string) ($d['host'] ?? '')),
            'again' => $path->refresh(),
            'end' => $path->end($d['id']),
            'service' => $way->saveService($by, preg_split('/[\s,;]+/', (string) ($d['mx'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [], (string) ($d['spf'] ?? '')),
            'publish' => (function () use ($publish, $d, $user, &$said): ?string {
                $domain = strtolower(trim($d['domain'], '. '));
                abort_unless(in_array($domain, array_column($this->domainsFor($user), 'domain'), true), 403);
                $r = $publish->one($domain);
                $said = $r['message'];

                return $r['ok'] ? null : $r['message'];
            })(),
        };
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->view($user) + ['said' => $said]);
    }

    /** What the operator sees of the mail line: the last test in words, the way in use, the paths and the linked boxes. */
    private function lineView(): array
    {
        $way = app(MailWay::class);
        $last = app(MailPortTest::class)->last();

        return [
            'ready' => $way->ready(),
            'test' => $last === null ? null : ['at' => $last['at'], 'out' => $last['out'] === 'open', 'in' => $last['in'] === 'open', 'words' => MailPortTest::words($last)],
            'advice' => MailPortTest::advice($last), 'kind' => $way->kind(),
            'service' => ['mx' => implode(', ', $way->serviceHosts()), 'spf' => $way->serviceSpf() ?? ''],
            'ports' => ['path' => MailPath::port(), 'service' => (int) config('nodemail.service_port', 2525)],
        ] + app(MailPath::class)->state();
    }

    /** Opens a file of a received message. Only the person who received it may open it. */
    public function file(Request $request, string $id, NodeMailInbox $inbox)
    {
        $row = $inbox->file((string) $request->user()->id, $id);
        abort_if($row === null, 404);
        $disk = Storage::disk(NodeMailInbox::disk());
        abort_unless($disk->exists((string) $row->path), 404);

        return $disk->download((string) $row->path, (string) $row->name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Sends a confirmation link for the person's address, or for a new address. */
    public function confirmAddress(Request $request): JsonResponse
    {
        $d = $request->validate(['email' => 'nullable|string|max:255']);
        $problem = $this->confirmations->send($request->user(), $d['email'] ?? null);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->view($request->user()));
    }

    /** W-0508: the person accepts, declines or ends one hosted inbox, or asks the boxes above for their offers. */
    public function hosted(Request $request): JsonResponse
    {
        $user = $request->user();
        $d = $request->validate(['action' => 'required|in:look,accept,decline,end', 'key' => 'required_unless:action,look|nullable|string|max:300']);
        $problem = null;
        if ($d['action'] === 'look') {
            $this->hosted->refresh();
        } else {
            $problem = $this->hosted->{$d['action']}($user, (string) $d['key']);
        }
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->view($user));
    }

    /** W-0508: the operator offers inboxes to the people below this box, sets the limits, or ends one inbox. */
    public function host(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless((bool) $user->is_operator, 403);
        $rules = ['close' => 'sometimes|uuid', 'offered' => 'sometimes|boolean'];
        foreach (array_keys(HostedInboxHost::LIMITS) as $key) {
            $rules[$key] = 'sometimes|nullable|integer|min:0|max:1000000';
        }
        $d = $request->validate($rules);
        $problem = isset($d['close']) ? $this->host->close($user, $d['close']) : $this->host->save($user, $d);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->view($user));
    }

    /**
     * The domains this person sees the records of: every mail domain for the operator; the own
     * domains they act for otherwise.
     *
     * @return list<array{domain: string, can_key: bool}>
     */
    private function domainsFor(User $user): array
    {
        $out = [];
        $origin = $this->domains->origin();
        if ($origin !== null && (bool) $user->is_operator) {
            $out[] = ['domain' => $origin, 'can_key' => $this->keys->mayManage($user, $origin)];
        }
        foreach (app(DomainAssets::class)->list($user) as $domain) {
            if ($domain['state'] === 'verified' && ($domain['can_manage'] || (bool) $user->is_operator)) {
                $out[] = ['domain' => (string) $domain['name'], 'can_key' => $this->keys->mayManage($user, (string) $domain['name'])];
            }
        }

        return $out;
    }

    /** @return list<array{id: string, name: string}> the sending credentials the operator may use, by name. Never a secret. */
    private function relays(string $userId): array
    {
        $names = app(CredentialAccess::class)->usableBy($userId)->pluck('name', 'id');

        return DB::table('user_secrets')->whereIn('id', $names->keys()->all())->where('credential_type', 'smtp')->orderBy('name')->limit(50)->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name])->all();
    }

    /** @return array<string, mixed> */
    private function view(User $user): array
    {
        $operator = (bool) $user->is_operator;
        $domains = array_map(fn ($d) => $d + [
            'has_key' => $this->keys->row($d['domain']) !== null,
            'records' => $this->records->records($d['domain']),
            'can_publish' => $operator && app(MailPublish::class)->can($d['domain']),
        ], $this->domainsFor($user));
        $failed = Schema::hasTable('node_mail_log')
            ? DB::table('node_mail_log')->where('user_id', $user->id)->where('direction', 'out')->where('outcome', 'failed')
                ->orderByDesc('created_at')->limit(10)->get(['note', 'created_at'])->map(fn ($r) => ['note' => $r->note, 'at' => (string) $r->created_at])->all()
            : [];

        return [
            'ready' => $this->settings->ready(),
            'is_operator' => $operator,
            'can_send' => $this->out->canSend(),
            'own_server' => $this->out->ownServer(),
            'my_address' => $this->domains->addressOf((string) $user->id),
            'account' => $this->confirmations->state($user),
            'failed' => $failed,
            'domains' => $domains,
            'mail_host' => $this->domains->mailHost(),
            'hosted' => $this->hosted->view($user),
            'host' => $operator && $this->host->ready() ? $this->host->view() : null,
            'settings' => $operator ? $this->settings->all() : null,
            'relays' => $operator && $this->settings->relayReady() ? $this->relays((string) $user->id) : null,
            'server' => $operator ? rescue(fn () => app(BundlePrograms::class)->health('mail_server'), null, false) : null,
            'line' => $operator ? $this->lineView() : null,
            'commands' => $operator ? [
                'config' => 'docker compose exec app php artisan node:mail-config',
                'start' => 'docker compose --profile mail up -d mail',
            ] : null,
        ];
    }
}
