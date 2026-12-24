<?php

namespace App\Services\NodeMail;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Integrations\MailLine;
use App\Services\Integrations\SocketMailLine;
use App\Services\Reach\NetworkCheck;
use Illuminate\Support\Facades\Schema;

/**
 * W-0501: is port 25 open on the line of this box? Many home lines close it.
 *
 * Out: the box opens port 25 of two large mail servers, reads their greeting and says goodbye. It sends no mail.
 * In: a linked box is asked, by a signed request, to open port 25 at the address the request came from and to
 * read the greeting. It tries no other address and no other port. The greeting of a mail server names its
 * host, so another mail server at the same address is told apart.
 *
 * out: open or closed.
 * in:  open, closed, other (another mail server answers), off (the mail server of this box does not run),
 *      private (the linked box is in the same home), silent (no linked box answered), nobody (no linked box).
 */
class MailPortTest
{
    public const WIRE_PATH = '/api/federation/mail-probe';

    /** @var \Closure(string, int): ?MailLine */
    private \Closure $dial;

    /** @param  (\Closure(string, int): ?MailLine)|null  $dial  opens a plain line; a test passes a scripted one */
    public function __construct(
        private readonly FederationClient $client,
        private readonly NodeMailDomains $domains,
        private readonly NodeMailSettings $settings,
        ?\Closure $dial = null,
    ) {
        $this->dial = $dial ?? fn (string $host, int $port): ?MailLine => SocketMailLine::open($host, $port, false, 8.0);
    }

    /**
     * Runs both tests and keeps the result for the page.
     *
     * @return array{out: string, in: string, seen: ?string, at: string}
     */
    public function run(?string $userId): array
    {
        $result = ['out' => $this->out()] + $this->in() + ['at' => now()->toIso8601String()];
        $this->settings->keep($userId, ['line_test' => json_encode($result)]);

        return $result;
    }

    /** @return array{out: string, in: string, seen: ?string, at: string}|null the last result */
    public function last(): ?array
    {
        $r = json_decode((string) ($this->settings->row()->line_test ?? ''), true);

        return is_array($r) && isset($r['out'], $r['in']) ? $r + ['seen' => null, 'at' => ''] : null;
    }

    /** The way that fits a result: direct, path, or unknown when the way in could not be tested. */
    public static function advice(?array $r): string
    {
        return match (true) {
            $r === null => 'unknown',
            $r['out'] === 'closed' || in_array($r['in'], ['closed', 'other'], true) => 'path',
            $r['in'] === 'open' => 'direct',
            default => 'unknown',
        };
    }

    /** @return list<string> the result in plain words, and what to do */
    public static function words(?array $r): array
    {
        if ($r === null) {
            return [__('The mail line of this box is not tested yet.')];
        }
        $seen = (string) ($r['seen'] ?? '');

        return [
            $r['out'] === 'open' ? __('Out: this box can send mail to other mail servers.') : __('Out: the internet line lets no mail out. Many home lines close port 25.'),
            match ($r['in']) {
                'open' => __('In: mail from outside reaches this box.'),
                'closed' => __('In: mail from outside does not reach this box at :address. Port 25 is closed at the router or by the internet provider.', ['address' => $seen]),
                'other' => __('In: another mail server answers at :address. Mail from outside goes to it and not to this box.', ['address' => $seen]),
                'off' => __('In: the mail server of this box does not run yet. Start it, wait a minute and test again.'),
                'private' => __('In: the linked box is in the same home, so it cannot test from outside. Link with a box in another place and test again.'),
                'nobody' => __('In: no other box is linked with this one, so nobody can test from outside. Link with a box in another place and test again.'),
                default => __('In: the linked box did not answer. Test again later.'),
            },
            match (self::advice($r)) {
                'direct' => __('This box can take and send its mail by itself.'),
                'path' => __('This box needs another way for its mail: a linked box that carries it, or a relay service.'),
                default => __('The test is not complete. If you are not sure, choose a linked box or a relay service.'),
            },
        ];
    }

    private function out(): string
    {
        foreach (array_slice((array) config('nodemail.port_test_hosts', []), 0, 3) as $host) {
            if (is_string($host) && $host !== '' && $this->greeting($host) !== null) {
                return 'open';
            }
        }

        return 'closed';
    }

    /** @return array{in: string, seen: ?string} */
    private function in(): array
    {
        if ($this->greeting((string) config('nodemail.host', 'mail')) === null) {
            return ['in' => 'off', 'seen' => null];
        }
        $peers = Schema::hasTable('federation_peers')
            ? FederationPeer::query()->orderByDesc('last_heartbeat_at')->limit(25)->get()->filter(fn ($p) => $p->isTrusted() && trim((string) $p->url) !== '')->take(3)->values()->all()
            : [];
        if ($peers === []) {
            return ['in' => 'nobody', 'seen' => null];
        }
        $private = null;
        foreach ($peers as $peer) {
            try {
                $r = $this->client->post((string) $peer->url, self::WIRE_PATH, [], 25);
            } catch (\Throwable) {
                continue;
            }
            $seen = filter_var($r->json('seen'), FILTER_VALIDATE_IP) ? (string) $r->json('seen') : null;
            if (! $r->successful() || ! in_array($r->json('state'), ['private', 'done'], true)) {
                continue;
            }
            if ($r->json('state') === 'private') {
                $private = $seen;

                continue; // The next box can stand outside the home.
            }
            $name = $r->json('greeting');

            return ['seen' => $seen, 'in' => ! is_string($name) ? 'closed' : (strcasecmp($name, (string) $this->domains->mailHost()) === 0 ? 'open' : 'other')];
        }

        return $private === null ? ['in' => 'silent', 'seen' => null] : ['in' => 'private', 'seen' => $private];
    }

    /**
     * The side of the linked box: opens port 25 at the address of the caller and reads the greeting.
     *
     * @return array{state: string, seen: ?string, greeting?: ?string}
     */
    public function answerFor(string $callerIp): array
    {
        if (! NetworkCheck::isPublic($callerIp)) {
            return ['state' => 'private', 'seen' => filter_var($callerIp, FILTER_VALIDATE_IP) ? $callerIp : null];
        }

        return ['state' => 'done', 'seen' => $callerIp, 'greeting' => $this->greeting(str_contains($callerIp, ':') ? '['.$callerIp.']' : $callerIp)];
    }

    /** The host name a mail server gives in its greeting ("220 name ..."), or null when none answers on port 25. */
    private function greeting(string $host): ?string
    {
        $line = ($this->dial)($host, 25);
        if ($line === null) {
            return null;
        }
        try {
            $text = $line->read();
            if ($text === null || preg_match('/^220[ -]([A-Za-z0-9.-]{1,253})?/', $text, $m) !== 1) {
                return null;
            }
            $line->send('QUIT');

            return strtolower($m[1] ?? '');
        } finally {
            $line->close();
        }
    }
}
