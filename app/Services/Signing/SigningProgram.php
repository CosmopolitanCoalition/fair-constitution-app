<?php

namespace App\Services\Signing;

use App\Models\User;
use App\Services\Integrations\ConnectionCheck;
use App\Services\Integrations\Integrations;
use App\Services\Node\BundlePrograms;
use App\Services\Node\PublicAccess;
use App\Services\Node\SelfAddress;
use App\Services\Node\TunnelMaker;
use App\Services\Organizations\OrgAccounts;
use App\Support\BoxChoices;
use App\Support\DisplaySession;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Row W-1115 - the one owner of three facts about the signing program (DocuSeal):
 *
 *   its name        a host name of its own that starts with "docuseal.". A signer opens the link of a
 *                   document there. docker/nginx/signing.conf serves every such name.
 *   its door        only the owner of this box opens the administration of the program. The app gives one
 *                   pass for one use (door), the name of the program changes it into a cookie (enter),
 *                   and nginx asks for each request whether the cookie still stands (passes).
 *   its connection  which DocuSeal takes a document. A document of an organization goes to the DocuSeal of that
 *                   organization first. Then comes the person's own connection (a paid key is tied to one
 *                   person). Else the connection the owner of the box chose serves everybody here.
 *
 * With the program off and no connection, nothing in the app changes: signing inside the app stays as it is.
 * No key is ever in an answer of this class.
 */
class SigningProgram
{
    /** The id in BundlePrograms, the id of the bundle, and the key of the box choice. */
    public const PROGRAM = 'signing';

    /** The connector (resources/connectors/docuseal.json). */
    public const PROVIDER = 'docuseal';

    /** Every name of the program starts with this label. nginx serves such names only. */
    public const LABEL = 'docuseal';

    /** The address of the API for a DocuSeal that runs on this box. */
    public const LOCAL_API = 'http://signing:3000/api';

    public const COOKIE = 'signing_pass';

    /** How long a pass waits for its one use, in seconds. */
    public const DOOR_SECONDS = 60;

    /** How long the owner stays in after a pass, in minutes. */
    public const STAY_MINUTES = 120;

    // ─── The name ────────────────────────────────────────────

    /** The saved host name of the program, or null. */
    public function address(): ?string
    {
        return self::nameOf((string) ($this->choice()['address'] ?? ''));
    }

    /** A host name the program can have, or null: a full name that starts with "docuseal.". */
    public static function nameOf(string $value): ?string
    {
        $host = PublicAccess::host($value);

        return $host !== null && str_starts_with($host, self::LABEL.'.') && substr_count($host, '.') >= 2 ? $host : null;
    }

    /**
     * The name to offer. When this box keeps the DNS key of the domain, the name stands directly under the
     * domain: the free certificate of the tunnel covers one label only.
     */
    public function suggestion(): ?string
    {
        $url = SelfAddress::saved() ?? SelfAddress::url();
        $host = $url === null ? null : PublicAccess::host($url);
        if ($host === null || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        return self::nameOf(self::LABEL.'.'.(rescue(fn () => app(TunnelMaker::class)->keyFor($host), null, false) ?? $host));
    }

    /** Saves the name. An empty text removes it. Returns a sentence when it is not saved, else null. */
    public function saveAddress(string $value): ?string
    {
        $host = null;
        if (trim($value) !== '') {
            $host = self::nameOf($value);
            if ($host === null) {
                return __('The name starts with docuseal, then a dot and your own name. For example docuseal.home.example.org.');
            }
            if (! Integrations::safeUrl('https://'.$host)) {
                return __('That address is not allowed.');
            }
        }

        return $this->keep(['address' => $host, 'checked' => null]) ? null : __('This box needs its database update first.');
    }

    /** Asks the saved name one time whether it leads to this box. */
    public function checkAddress(): array
    {
        $host = $this->address();
        $status = $host === null ? 'no_address' : app(PublicAccess::class)->probe($host)['status'];
        if ($host !== null) {
            $this->keep(['checked' => ['status' => $status, 'at' => now()->toIso8601String()]]);
        }

        return ['ok' => $status === 'reachable', 'words' => self::checkWords($status)];
    }

    public static function checkWords(string $status): string
    {
        return match ($status) {
            'reachable' => __('The name leads to this box. A signer can open a link from outside.'),
            'no_address' => __('The signing program has no name yet.'),
            'wrong_host' => __('Another computer answers at that name. Look at the name in the tunnel or in the DNS page.'),
            'certificate' => __('The name answers, and its certificate is not good.'),
            'refused' => __('That address is not allowed.'),
            default => __('Nothing answers at that name yet. Wait two minutes and check again.'),
        };
    }

    // ─── The door of the owner ───────────────────────────────

    /**
     * The address that opens the administration of the program, with a pass for one use. Null when the
     * program has no name and the owner does not sit at this box: then there is no name to open.
     */
    public function door(Request $request): ?string
    {
        $user = $request->user();
        abort_unless($user instanceof User && DisplaySession::operator($request) && ! DisplaySession::isKiosk($request), 403, __('Only the owner of this box opens the signing program.'));
        $base = $this->doorBase($request);
        if ($base === null) {
            return null;
        }
        $pass = Str::random(48);
        Cache::put(self::passKey($pass), (string) $user->getKey(), self::DOOR_SECONDS);

        return $base.'/signing/door?pass='.$pass;
    }

    /** Where the owner opens the program: a name on this computer at the box itself, else the saved name. */
    public function doorBase(Request $request): ?string
    {
        if (in_array(strtolower($request->getHost()), ['localhost', '127.0.0.1'], true)) {
            $port = $request->getPort();

            return $request->getScheme().'://'.self::LABEL.'.localhost'.(in_array($port, [80, 443, null], true) ? '' : ':'.$port);
        }
        $host = $this->address();

        return $host === null ? null : 'https://'.$host;
    }

    /** Uses a pass up. Returns the value of the cookie, or null when the pass is not good. */
    public function enter(string $pass): ?string
    {
        if (preg_match('/^[A-Za-z0-9]{48}$/', $pass) !== 1) {
            return null;
        }
        $userId = Cache::pull(self::passKey($pass));

        return is_string($userId) && $this->isOwner($userId)
            ? Crypt::encryptString(json_encode(['for' => self::COOKIE, 'user' => $userId, 'until' => now()->addMinutes(self::STAY_MINUTES)->getTimestamp()]))
            : null;
    }

    /** Does this cookie open the administration now? The person must still own the box. */
    public function passes(?string $cookie): bool
    {
        if ($cookie === null || $cookie === '' || strlen($cookie) > 2000) {
            return false;
        }
        $d = rescue(fn () => json_decode(Crypt::decryptString($cookie), true), null, false);

        return is_array($d) && ($d['for'] ?? null) === self::COOKIE && (int) ($d['until'] ?? 0) > now()->getTimestamp()
            && is_string($d['user'] ?? null) && $this->isOwner($d['user']);
    }

    private function isOwner(string $userId): bool
    {
        return User::query()->whereKey($userId)->where('is_operator', true)->exists();
    }

    private static function passKey(string $pass): string
    {
        return 'signing-door:'.hash('sha256', $pass);
    }

    // ─── The connection ──────────────────────────────────────

    /**
     * Which DocuSeal takes a document. A document of an organization goes to the DocuSeal of that organization, when
     * it has one and this person may use it. Else the person's own connection, else the one that serves the box.
     * "ref" names the connection without a key. A sent document keeps it, so its result is read at the same place.
     *
     * @return array{ref: array{account?: string, user_id?: string, provider?: string}, own: bool, config: array<string, mixed>}|null
     */
    public function connectionFor(?string $userId, ?string $organizationId = null): ?array
    {
        if ($userId !== null && $organizationId !== null && ($by = User::query()->find($userId)) !== null) {
            $accounts = app(OrgAccounts::class);
            $may = array_column(array_filter($accounts->usable($by, $organizationId, 'sign'), fn ($a) => $a['service'] === self::PROVIDER), 'id');
            foreach ($accounts->listed($organizationId) as $a) {
                if (in_array($a['id'], $may, true)) {
                    return ['ref' => ['account' => $a['id']], 'own' => false, 'config' => $a['config']];
                }
            }
        }
        $own = $userId === null ? null : $this->rowOf($userId);
        $row = $own ?? $this->servingRow();

        return $row === null ? null : ['ref' => ['user_id' => (string) $row->user_id, 'provider' => (string) $row->provider], 'own' => $own !== null,
            'config' => json_decode((string) $row->config, true) ?: []];
    }

    /** A client that sends a document of this person or of this organization, or null. The key stays inside the client. */
    public function clientFor(?string $userId, ?string $organizationId = null): ?PendingRequest
    {
        $ref = $this->connectionFor($userId, $organizationId)['ref'] ?? null;
        if (isset($ref['account'])) {
            return app(OrgAccounts::class)->signer($ref['account'], User::query()->find($userId));
        }

        return $ref === null ? null : $this->clientOf($ref);
    }

    /** A client of the connection a sent document went through ("ref" of connectionFor), or null when it ended. This box reads the result with it. */
    public function clientOf(array $ref): ?PendingRequest
    {
        return isset($ref['account']) ? app(OrgAccounts::class)->signer((string) $ref['account'], null)
            : app(Integrations::class)->client((string) ($ref['user_id'] ?? ''), (string) ($ref['provider'] ?? ''));
    }

    /** Does the connection have a paid plan? A paid plan takes a whole PDF by the API; a free one signs the sheet. */
    public function paidFor(?string $userId, ?string $organizationId = null): bool
    {
        return self::yes((string) ($this->connectionFor($userId, $organizationId)['config']['plan'] ?? ''));
    }

    /** The template of the signature sheet in the DocuSeal that takes the document, or null. */
    public function sheetFor(?string $userId, ?string $organizationId = null): ?int
    {
        return self::sheetIn($this->connectionFor($userId, $organizationId)['config'] ?? []);
    }

    private static function sheetIn(array $config): ?int
    {
        $id = trim((string) ($config['template_id'] ?? ''));

        return ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * The link a signer opens. A DocuSeal on this box gives its own saved name, whatever address DocuSeal
     * itself was set up with. Another DocuSeal gives the link of its answer ("embed_src").
     */
    public function signerLink(?string $userId, string $slug, ?string $given = null, ?string $organizationId = null): ?string
    {
        return $this->linkAt((string) ($this->connectionFor($userId, $organizationId)['config']['base_url'] ?? ''), $slug, $given);
    }

    /** The link of a signer at the DocuSeal with this API address. A saved name that changes later changes the link too. */
    public function linkAt(string $api, string $slug, ?string $given = null): ?string
    {
        $host = $this->address();
        if (rtrim($api, '/') === self::LOCAL_API && $host !== null && preg_match('/^[A-Za-z0-9_-]{6,64}$/', $slug) === 1) {
            return 'https://'.$host.'/s/'.$slug;
        }

        return $given !== null && preg_match('#^https?://#', $given) === 1 && Integrations::safeUrl($given) ? $given : null;
    }

    /**
     * The Test button of the owner: one question to DocuSeal. When it answers, the connection serves the box.
     * The owner's own connection comes first, else the one that serves now.
     *
     * @return array{ok: bool, words: string}
     */
    public function test(string $userId): array
    {
        $row = $this->rowOf($userId, true) ?? $this->servingRow();
        if ($row === null) {
            return ['ok' => false, 'words' => __('DocuSeal is not connected yet. Paste its API key in the guided setup first.')];
        }
        $r = app(ConnectionCheck::class)->run((string) $row->user_id, (string) $row->provider);
        if (! $r['ok']) {
            return ['ok' => false, 'words' => trim(__('DocuSeal did not take the connection.').' '.$r['message'])];
        }
        if (! $this->keep(['connection' => (string) $row->id])) {
            return ['ok' => false, 'words' => __('This box needs its database update first.')];
        }

        return ['ok' => true, 'words' => __('DocuSeal answers and takes the key. This connection serves everybody on this box.').(self::paid($row)
            ? ' '.__('It is a paid key. To keep it for your own documents, connect a free DocuSeal too and press Test again.') : '')];
    }

    /**
     * The owner's button for the signature sheet: is the chosen template the sheet of the app? The first time, the
     * app sets the places on it.
     *
     * @return array{ok: bool, words: string}
     */
    public function arrangeSheet(string $userId): array
    {
        $row = $this->rowOf($userId, true) ?? $this->servingRow();
        if ($row !== null && self::paid($row)) {
            return ['ok' => true, 'words' => __('The key is a paid key. It signs the whole document and needs no signature sheet.')];
        }
        $config = $row === null ? [] : (json_decode((string) $row->config, true) ?: []);
        $sheet = self::sheetIn($config);
        $client = $row === null ? null : $this->clientOf(['user_id' => (string) $row->user_id, 'provider' => (string) $row->provider]);
        if ($client === null || $sheet === null) {
            return ['ok' => false, 'words' => SignatureRequests::problemWords($client === null ? 'no_connection' : 'no_sheet')];
        }
        $seal = new DocuSeal($client, (string) ($config['base_url'] ?? ''));

        return $seal->prepareSheet($sheet) ? ['ok' => true, 'words' => __('The signature sheet is ready. People can sign now.')]
            : ['ok' => false, 'words' => SignatureRequests::problemWords((string) $seal->problem)];
    }

    // ─── The quick answer (webhook) ──────────────────────────

    /** The address DocuSeal on this box posts to, and the name of the header that carries the secret. */
    public const WEBHOOK_URL = 'http://nginx/signing/webhook';

    public const WEBHOOK_HEADER = 'X-Statecraft-Signing';

    /** Makes a new secret for the webhook and gives it back one time. The box keeps its SHA-256 only. Null when the box cannot keep it. */
    public function makeWebhook(): ?string
    {
        $secret = Str::random(48);

        return $this->keep(['webhook' => ['sha256' => hash('sha256', $secret), 'at' => now()->toIso8601String()]]) ? $secret : null;
    }

    /** Does this call come from the DocuSeal the owner set up? */
    public function webhookKnows(string $secret): bool
    {
        $kept = $this->choice()['webhook']['sha256'] ?? null;

        return is_string($kept) && $secret !== '' && strlen($secret) <= 200 && hash_equals($kept, hash('sha256', $secret));
    }

    // ─── Rows ────────────────────────────────────────────────

    /**
     * The enabled DocuSeal connection of a person. A person can hold a paid key and a free one. The paid key is tied to
     * the person, so it takes the person's own documents, and the free one is for everybody on the box ($forBox).
     */
    private function rowOf(string $userId, bool $forBox = false): ?object
    {
        if (! Schema::hasTable('user_integrations')) {
            return null;
        }

        $rows = DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->where(fn ($q) => $q->where('provider', self::PROVIDER)->orWhere('provider', 'like', self::PROVIDER.'.%'))
            ->orderBy('created_at')->get()->sortBy(fn ($r) => [self::paid($r) === $forBox ? 1 : 0, $r->provider === self::PROVIDER ? 0 : 1]);

        return $rows->first();
    }

    private static function paid(object $row): bool
    {
        return self::yes((string) ((json_decode((string) $row->config, true) ?: [])['plan'] ?? ''));
    }

    /** The connection that serves the box, while its person still owns the box. */
    private function servingRow(): ?object
    {
        $id = (string) ($this->choice()['connection'] ?? '');
        if (! Str::isUuid($id) || ! Schema::hasTable('user_integrations')) {
            return null;
        }
        $row = DB::table('user_integrations')->where('id', $id)->where('enabled', true)->first();

        return $row !== null && Integrations::base((string) $row->provider) === self::PROVIDER && $this->isOwner((string) $row->user_id) ? $row : null;
    }

    // ─── What the page, the guide and the assistant say ──────

    /** The state for everybody: may a document be sent for signature, and by which way. No address of the box and no key. */
    public function publicState(?string $userId): array
    {
        $c = $this->connectionFor($userId);

        return ['connected' => $c !== null, 'own' => (bool) ($c['own'] ?? false), 'running' => $this->running()];
    }

    /** The whole state for the owner of the box. */
    public function state(string $userId): array
    {
        $choice = $this->choice();
        $serving = $this->servingRow();
        $mine = $this->rowOf($userId, true);
        $row = $mine ?? $serving;
        $config = $row === null ? [] : (json_decode((string) $row->config, true) ?: []);
        $health = app(BundlePrograms::class)->health(self::PROGRAM);

        return $this->publicState($userId) + [
            'program' => ['state' => $health['state'], 'lines' => $health['lines'], 'waiting' => $health['waiting'] === null ? null : $health['waiting']['action']],
            'address' => $this->address(),
            'suggestion' => $this->address() === null ? $this->suggestion() : null,
            'checked' => is_array($choice['checked'] ?? null) ? $choice['checked'] + ['words' => self::checkWords((string) ($choice['checked']['status'] ?? ''))] : null,
            'api_address' => self::LOCAL_API,
            'service_address' => PublicAccess::SERVICE_URL,
            'webhook' => ['url' => self::WEBHOOK_URL, 'header' => self::WEBHOOK_HEADER, 'made_at' => $choice['webhook']['at'] ?? null],
            'connection' => $row === null ? null : [
                'mine' => $mine !== null, 'serves' => $serving !== null && $serving->id === $row->id,
                'here' => rtrim((string) ($config['base_url'] ?? ''), '/') === self::LOCAL_API,
                'paid' => self::yes((string) ($config['plan'] ?? '')), 'sheet' => trim((string) ($config['template_id'] ?? '')) !== '',
                'status' => $row->last_status, 'checked_at' => $row->last_checked_at === null ? null : Carbon::parse($row->last_checked_at)->toIso8601String(),
            ],
        ];
    }

    /** Where the program stands, in a few sentences: the page, the guide and the assistant say the same words. */
    public function words(string $userId): string
    {
        $s = $this->state($userId);
        $lines = [match ($s['program']['state']) {
            'running' => __('The signing program runs on this box.'),
            'unhealthy' => __('The signing program runs, and something is wrong with it.'),
            default => __('The signing program is off.'),
        }];
        $lines[] = $s['address'] === null ? __('It has no name yet, so a phone cannot open a link.') : __('Its name is :name.', ['name' => $s['address']]);
        $lines[] = match (true) {
            $s['connection'] === null => __('DocuSeal is not connected yet.'),
            ! $s['connection']['serves'] => __('DocuSeal is connected for you. Press Test, and it serves everybody on this box.'),
            $s['connection']['status'] === 'failed' => __('DocuSeal is connected, and it did not take the last test.'),
            default => __('DocuSeal is connected and serves everybody on this box.'),
        };

        return implode(' ', $lines);
    }

    /** Asks the host step of this box to start or stop the program. Returns a sentence when it cannot be asked. */
    public function ask(string $action, string $userId): ?string
    {
        return app(BundlePrograms::class)->request(self::PROGRAM, $action === 'stop' ? 'stop' : 'start', $userId);
    }

    public function running(): bool
    {
        return in_array(app(BundlePrograms::class)->health(self::PROGRAM)['state'], ['running', 'unhealthy'], true);
    }

    private static function yes(string $value): bool
    {
        return in_array(mb_strtolower(trim($value)), ['yes', 'y', 'true', '1'], true);
    }

    /** @return array<string, mixed> */
    private function choice(): array
    {
        $v = BoxChoices::get(self::PROGRAM, []);

        return is_array($v) ? $v : [];
    }

    private function keep(array $values): bool
    {
        $next = array_filter(array_merge($this->choice(), $values), fn ($v) => $v !== null);

        return BoxChoices::put(self::PROGRAM, $next === [] ? null : $next);
    }
}
