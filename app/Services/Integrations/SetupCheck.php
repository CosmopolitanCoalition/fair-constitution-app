<?php

namespace App\Services\Integrations;

use App\Services\Credentials\CredentialAccess;
use App\Services\Node\BundlePrograms;
use App\Services\Node\PublicAccess;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane setup-recipes (W-0561). The check step of a guided setup. It calls the service's own test
 * and adds a reason code, so the page says in plain words what failed (c_personal srp_reason_<code>).
 *
 * A connected service is checked by Integrations::ping, the same test as the Test button.
 * A service of the node is checked by the class that owns it: PublicAccess for the tunnel,
 * BundlePrograms for the call and stream servers, the chat server's own version answer, the
 * notification queue for phone notifications, and MailServerCheck for a mailbox.
 */
final class SetupCheck
{
    /** Every reason the check can give. Each has words in c_personal.json. */
    public const REASONS = [
        'ok', 'not_saved', 'address', 'unreachable', 'refused', 'not_found', 'server', 'sign_in', 'folder',
        'operator_only', 'not_running', 'not_reported', 'waiting', 'no_device', 'no_credential', 'no_tls',
        'certificate', 'wrong_host', 'no_key', 'not_called', 'no_test', 'other',
    ];

    /** The node recipes this class checks. Each node recipe in setupRecipes.json is one of them. */
    public const NODE = ['public_access', 'call_server', 'stream_server', 'chat_server', 'web_push', 'mail_imap', 'mail_smtp', 'alexa'];

    /** The most key rows of one person the Alexa check reads. */
    private const KEY_LIMIT = 200;

    public function __construct(private readonly Integrations $integrations) {}

    /** @return array{ok: bool, reason: string, message: string, said?: ?string, fix?: ?string} */
    public function service(string $userId, string $key): array
    {
        $r = $this->integrations->ping($userId, $key);
        if ($r['ok'] && ! empty($r['untested'])) {
            // Work row W-0543 (a stream key), the analytics ID and a service that only the browser reaches: the value is saved and nothing more is known. The page must not say that it works.
            return ['ok' => true, 'reason' => 'no_test', 'message' => $r['message']];
        }

        // Lane guide-core: a refusal carries the words of the service and the fix the guide of the service names.
        return ['ok' => $r['ok'], 'reason' => self::classify($r['ok'], $r['message']), 'message' => $r['message']]
            + ($r['ok'] ? [] : ['said' => $r['said'] ?? null, 'fix' => ConnectGuides::fix(ConnectGuides::find($key), $r['said'] ?? $r['message'], $r['status'] ?? null)]);
    }

    /** The answers that name the code of the service, and the other answers of a ping with their reason. */
    private const WITH_STATUS = ['The provider answered with :status.', 'The service answered with :status.', 'The endpoint answered with :status.', 'The chat server answered with :status.'];

    private const SENTENCES = [
        'Not connected.' => 'not_saved',
        'The endpoint address is not allowed.' => 'address',
        'The address is not allowed.' => 'address',
        'The service refused the credential, or the address is not allowed.' => 'address',
        'The server address or the stream key is not written right. Copy both again from the service.' => 'address',
        'The service did not answer.' => 'unreachable',
        'No account is connected, or the provider ended the connection. Use Connect account.' => 'sign_in',
        'That folder is not readable by the app.' => 'folder',
        'Zabbix refused the token or the address.' => 'refused',
        'Cloudflare refused the token.' => 'refused',
    ];

    /** The reason for a ping result, read from its sentence, in the language the sentence was written in. */
    public static function classify(bool $ok, string $message): string
    {
        if ($ok) {
            return 'ok';
        }
        foreach (\App\Support\Words::of(self::WITH_STATUS) as $line) {
            // The language file may put the number at any place of the sentence.
            [$before, $after] = explode(':status', (string) $line, 2) + [1 => ''];
            if (preg_match('/^'.preg_quote($before, '/').'(\d{3})'.preg_quote($after, '/').'$/u', $message, $m)) {
                $status = (int) $m[1];

                return match (true) {
                    in_array($status, [401, 403], true) => 'refused',
                    $status === 404 => 'not_found',
                    $status >= 500 => 'server',
                    default => 'other',
                };
            }
        }
        foreach (self::SENTENCES as $line => $reason) {
            if ($message === (string) __($line)) {
                return $reason;
            }
        }

        return 'other';
    }

    /**
     * The check of a node recipe. $input carries the chosen mailbox credential for a mailbox check.
     *
     * @return array{ok: bool, reason: string, message: string}
     */
    public function node(string $userId, bool $isOperator, string $recipe, array $input = []): array
    {
        return match ($recipe) {
            'public_access' => $this->publicAccess($isOperator),
            'call_server' => $this->program('call_server'),
            'stream_server' => $this->program('stream_server'),
            'chat_server' => $this->chatServer(),
            'web_push' => $this->webPush($userId),
            'mail_imap' => $this->mailbox($userId, 'imap', (string) ($input['secret_id'] ?? '')),
            'mail_smtp' => $this->mailbox($userId, 'smtp', (string) ($input['secret_id'] ?? '')),
            'alexa' => $this->alexa($userId),
            default => self::out(false, 'other', __('This setup has no check.')),
        };
    }

    /** The tunnel or public address: the node asks its own public address for a one-time answer. */
    private function publicAccess(bool $isOperator): array
    {
        if (! $isOperator) {
            return self::out(false, 'operator_only', __('Only the operator of this box runs this check.'));
        }
        $access = app(PublicAccess::class);
        if (! $access->ready()) {
            return self::out(false, 'not_saved', __('This box has no saved public address.'));
        }
        $r = $access->check();
        $detail = (string) ($r['detail'] ?? '');
        $reason = match ($r['status']) {
            'reachable' => 'ok',
            'no_address' => 'not_saved',
            'wrong_host' => 'wrong_host',
            'certificate' => 'certificate',
            'refused' => 'refused',
            'not_reachable' => 'unreachable',
            default => 'other',
        };

        return self::out($reason === 'ok', $reason, $detail !== '' ? $detail : __('The public address check ended with: :status.', ['status' => $r['status']]));
    }

    /** A program on the box: the last report of the host step and whether it answers on its port now. */
    private function program(string $id): array
    {
        $h = app(BundlePrograms::class)->health($id, true);
        $message = implode(' ', $h['lines']);
        if ($h['ok'] === true) {
            return self::out(true, 'ok', $message);
        }
        $reason = match (true) {
            $h['waiting'] !== null => 'waiting',
            $h['state'] === 'unknown' => 'not_reported',
            default => 'not_running',
        };

        return self::out(false, $reason, $message);
    }

    /** The chat server answers its list of versions when it runs. */
    private function chatServer(): array
    {
        $base = rtrim((string) config('matrix.synapse_url', ''), '/');
        if ($base === '') {
            return self::out(false, 'not_saved', __('The address of the chat server is not set on this box.'));
        }
        try {
            $r = Http::timeout(5)->acceptJson()->get($base.'/_matrix/client/versions');
        } catch (\Throwable) {
            return self::out(false, 'unreachable', __('The chat server did not answer.'));
        }
        if ($r->successful() && is_array($r->json('versions'))) {
            return self::out(true, 'ok', __('The chat server answered.'));
        }

        return self::out(false, self::classify(false, __('The chat server answered with :status.', ['status' => $r->status()])), __('The chat server answered with :status.', ['status' => $r->status()]));
    }

    /** Phone notifications: the person's newest device gets a test notification. */
    private function webPush(string $userId): array
    {
        if (! Schema::hasTable('web_push_subscriptions')) {
            return self::out(false, 'no_device', __('This box keeps no notification devices yet.'));
        }
        $device = DB::table('web_push_subscriptions')->where('user_id', $userId)->orderByDesc('created_at')->first();
        if ($device === null) {
            return self::out(false, 'no_device', __('No device of yours gets notifications yet.'));
        }
        app(AppNotificationService::class)->enqueue($device, 'test', 'test:'.Str::uuid(), []);

        return self::out(true, 'ok', __('A test notification is on its way to your newest device.'));
    }

    /**
     * Alexa (work rows W-0532, W-0527). The skill of the person calls this box with a key of the person
     * (scope assistant:alexa). The connection is confirmed when a live key with that scope was used: the
     * key door writes last_used_at at each call. The check reads the key rows of this person only and
     * never a key value (only the hash of a key is stored).
     */
    private function alexa(string $userId): array
    {
        if (! Schema::hasTable('api_keys')) {
            return self::out(false, 'no_key', __('This box keeps no keys yet.'));
        }
        $keys = DB::table('api_keys')->where('user_id', $userId)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')->limit(self::KEY_LIMIT)->get(['scopes', 'last_used_at'])
            ->filter(fn ($k) => in_array('assistant:alexa', json_decode((string) $k->scopes, true) ?: [], true));
        if ($keys->isEmpty()) {
            return self::out(false, 'no_key', __('You have no key with the permission assistant:alexa.'));
        }
        $last = $keys->pluck('last_used_at')->filter()->sort()->last();
        if ($last === null) {
            return self::out(false, 'not_called', __('Your Alexa key was never used.'));
        }

        return self::out(true, 'ok', __('The Alexa skill called this box with your key. Last call: :to_date_time_string UTC.', ['to_date_time_string' => \Illuminate\Support\Carbon::parse($last)->toDateTimeString()]));
    }

    /** A stored mailbox credential: the node signs in to the mail server one time. */
    private function mailbox(string $userId, string $type, string $secretId): array
    {
        if (! Str::isUuid($secretId) || ! Schema::hasColumn('user_secrets', 'credential_type')) {
            return self::out(false, 'no_credential', __('Pick a stored mailbox credential first.'));
        }
        $row = DB::table('user_secrets')->where('id', $secretId)->where('credential_type', $type)->first();
        $access = app(CredentialAccess::class);
        if ($row === null || ! $access->mayUse($userId, $row, 'connect')) {
            return self::out(false, 'no_credential', __('Pick a stored mailbox credential that you own or that is shared with you.'));
        }
        $password = $access->open($userId, $row, 'connect');
        if ($password === null) {
            return self::out(false, 'no_credential', __('The credential could not be opened. It may have ended.'));
        }
        $details = json_decode((string) ($row->details ?? ''), true) ?: [];
        $host = trim((string) ($details['host'] ?? ''));
        $port = (int) ($details['port'] ?? 0);
        $user = trim((string) ($details['username'] ?? ''));
        $check = app(MailServerCheck::class);

        return $type === 'imap' ? $check->imap($host, $port, $user, $password) : $check->smtp($host, $port, $user, $password);
    }

    /** @return array{ok: bool, reason: string, message: string} */
    private static function out(bool $ok, string $reason, string $message): array
    {
        return ['ok' => $ok, 'reason' => $reason, 'message' => $message];
    }
}
