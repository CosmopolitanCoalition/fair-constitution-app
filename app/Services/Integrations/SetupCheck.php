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
        'certificate', 'wrong_host', 'other',
    ];

    /** The node recipes this class checks. Each node recipe in setupRecipes.json is one of them. */
    public const NODE = ['public_access', 'call_server', 'stream_server', 'chat_server', 'web_push', 'mail_imap', 'mail_smtp',
        'backup_target', 'dns_credential', 'payment_account'];

    public function __construct(private readonly Integrations $integrations) {}

    /** @return array{ok: bool, reason: string, message: string} */
    public function service(string $userId, string $key): array
    {
        $r = $this->integrations->ping($userId, $key);

        return ['ok' => $r['ok'], 'reason' => self::classify($r['ok'], $r['message']), 'message' => $r['message']];
    }

    /** The reason for a ping result, read from the plain sentence the ping gives. */
    public static function classify(bool $ok, string $message): string
    {
        if ($ok) {
            return 'ok';
        }
        if (preg_match('/answered with (\d{3})/', $message, $m)) {
            $status = (int) $m[1];

            return match (true) {
                in_array($status, [401, 403], true) => 'refused',
                $status === 404 => 'not_found',
                $status >= 500 => 'server',
                default => 'other',
            };
        }

        return match (true) {
            str_starts_with($message, 'Not connected') => 'not_saved',
            str_contains($message, 'not allowed') => 'address',
            str_contains($message, 'did not answer') => 'unreachable',
            str_contains($message, 'No account is connected') => 'sign_in',
            str_contains($message, 'not readable') => 'folder',
            str_contains($message, 'refused') => 'refused',
            default => 'other',
        };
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
            'backup_target' => $this->backupTarget($isOperator),
            'dns_credential' => $this->dnsCredential($isOperator),
            'payment_account' => $this->paymentAccount($userId),
            default => self::out(false, 'other', 'This setup has no check.'),
        };
    }

    /** The tunnel or public address: the node asks its own public address for a one-time answer. */
    private function publicAccess(bool $isOperator): array
    {
        if (! $isOperator) {
            return self::out(false, 'operator_only', 'Only the operator of this box runs this check.');
        }
        $access = app(PublicAccess::class);
        if (! $access->ready()) {
            return self::out(false, 'not_saved', 'This box has no saved public address.');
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

        return self::out($reason === 'ok', $reason, $detail !== '' ? $detail : 'The public address check ended with: '.$r['status'].'.');
    }

    /** W-0834: the place the box sends its backups to. The check reads that one is saved; the Backups page runs the delivery. */
    private function backupTarget(bool $isOperator): array
    {
        if (! $isOperator) {
            return self::out(false, 'operator_only', 'Only the operator of this box runs this check.');
        }
        $target = rescue(fn () => app(\App\Services\Backup\BackupDelivery::class)->target(), null, false);

        return $target === null
            ? self::out(false, 'not_saved', 'This box has no saved backup target.')
            : self::out(true, 'ok', 'A backup target is saved on this box.');
    }

    /** W-0834: the key of the DNS provider, by domain. The check reads that one is stored; no request leaves the box. */
    private function dnsCredential(bool $isOperator): array
    {
        if (! $isOperator) {
            return self::out(false, 'operator_only', 'Only the operator of this box runs this check.');
        }
        $domains = (array) rescue(fn () => app(\App\Services\Federation\BrokerCredentialService::class)->domains(), [], false);

        return $domains === []
            ? self::out(false, 'not_saved', 'This box holds no DNS provider key.')
            : self::out(true, 'ok', 'A DNS provider key is stored for '.count($domains).' domain(s).');
    }

    /** W-0834: the person's own payment provider account. The check reads that one is saved; no payment is made. */
    private function paymentAccount(string $userId): array
    {
        $accounts = (array) rescue(fn () => app(\App\Services\Payments\PaymentAccounts::class)->forOwner('user', $userId), [], false);

        return $accounts === []
            ? self::out(false, 'not_saved', 'You have no saved payment provider account.')
            : self::out(true, 'ok', 'Your payment provider account is saved.');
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
            return self::out(false, 'not_saved', 'The address of the chat server is not set on this box.');
        }
        try {
            $r = Http::timeout(5)->acceptJson()->get($base.'/_matrix/client/versions');
        } catch (\Throwable) {
            return self::out(false, 'unreachable', 'The chat server did not answer.');
        }
        if ($r->successful() && is_array($r->json('versions'))) {
            return self::out(true, 'ok', 'The chat server answered.');
        }

        return self::out(false, self::classify(false, 'The chat server answered with '.$r->status().'.'), 'The chat server answered with '.$r->status().'.');
    }

    /** Phone notifications: the person's newest device gets a test notification. */
    private function webPush(string $userId): array
    {
        if (! Schema::hasTable('web_push_subscriptions')) {
            return self::out(false, 'no_device', 'This box keeps no notification devices yet.');
        }
        $device = DB::table('web_push_subscriptions')->where('user_id', $userId)->orderByDesc('created_at')->first();
        if ($device === null) {
            return self::out(false, 'no_device', 'No device of yours gets notifications yet.');
        }
        app(AppNotificationService::class)->enqueue($device, 'test', 'test:'.Str::uuid(), []);

        return self::out(true, 'ok', 'A test notification is on its way to your newest device.');
    }

    /** A stored mailbox credential: the node signs in to the mail server one time. */
    private function mailbox(string $userId, string $type, string $secretId): array
    {
        if (! Str::isUuid($secretId) || ! Schema::hasColumn('user_secrets', 'credential_type')) {
            return self::out(false, 'no_credential', 'Pick a stored mailbox credential first.');
        }
        $row = DB::table('user_secrets')->where('id', $secretId)->where('credential_type', $type)->first();
        $access = app(CredentialAccess::class);
        if ($row === null || ! $access->mayUse($userId, $row, 'connect')) {
            return self::out(false, 'no_credential', 'Pick a stored mailbox credential that you own or that is shared with you.');
        }
        $password = $access->open($userId, $row, 'connect');
        if ($password === null) {
            return self::out(false, 'no_credential', 'The credential could not be opened. It may have ended.');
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
