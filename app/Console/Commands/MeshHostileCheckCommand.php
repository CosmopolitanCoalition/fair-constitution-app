<?php

namespace App\Console\Commands;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * W-0658 (lane sec-hostile-node) - the hostile-node check for the two-box run.
 *
 * The operator runs this on the box that plays the attacker. That box must be linked to the box
 * under test. Each step sends one signed message to the box under test with this box's own key,
 * made wrong in one way, and prints the answer next to the answer it must give:
 *
 *   good       a correct heartbeat                         200
 *   repeat     the same bytes again                        200 (first form, changes nothing) or 401 (second form)
 *   changed    a body changed after signing                401
 *   stale      a time one hour old                         401
 *   other      the id of another known node in the header  401
 *   v2-repeat  a second-form message sent twice            200, then 401
 *   v2-other   a second-form message for another node      401
 *   flood      --flood=N heartbeats in a row               429 after the limit of the box under test
 *
 * Every refusal must then show on the mesh health page of the box under test. The command sends
 * only to the address given. It changes nothing on this box.
 */
class MeshHostileCheckCommand extends Command
{
    protected $signature = 'mesh:hostile-check
        {target : The address of the box under test, for example https://box-b.example.org}
        {--flood=0 : Also send this many heartbeats in a row to test the limit}';

    protected $description = 'Send wrong signed messages to one linked box and show whether each one is refused';

    private const PATH = '/api/federation/heartbeat';

    public function handle(InstanceIdentityService $identity): int
    {
        $target = rtrim(trim((string) $this->argument('target')), '/');
        if (preg_match('#^https?://[^/\s]+$#i', $target) !== 1) {
            $this->error('Give the address of the box under test, for example https://box-b.example.org.');

            return self::FAILURE;
        }
        $audience = (string) (FederationPeer::query()->whereIn('url', [$target, $target.'/'])->value('server_id') ?? '');
        $rows = [];
        $at = now()->timestamp;
        $body = (string) json_encode(['check' => 'hostile', 'at' => $at]);

        $rows[] = ['good', '200', $this->send($target, $this->headers($identity, $at, $body), $body)];
        $rows[] = ['repeat', '200 or 401', $this->send($target, $this->headers($identity, $at, $body), $body)];
        $rows[] = ['changed', '401', $this->send($target, $this->headers($identity, $at, $body), $body.' ')];
        $old = now()->timestamp - 3600;
        $rows[] = ['stale', '401', $this->send($target, $this->headers($identity, $old, $body), $body)];
        $someone = FederationPeer::query()->where('url', '!=', $target)->value('server_id');
        $other = $this->headers($identity, $at, $body);
        $other['X-Federation-Server-Id'] = (string) ($someone ?? Str::uuid());
        $rows[] = ['other', '401', $this->send($target, $other, $body)];

        $nonce = bin2hex(random_bytes(16));
        $v2 = $this->headers($identity, $at, $body, $nonce, $audience);
        $rows[] = ['v2-first', '200', $this->send($target, $v2, $body)];
        $rows[] = ['v2-repeat', '401', $this->send($target, $v2, $body)];
        $rows[] = ['v2-other', '401', $this->send($target, $this->headers($identity, $at, $body, bin2hex(random_bytes(16)), (string) Str::uuid()), $body)];

        $flood = max(0, (int) $this->option('flood'));
        if ($flood > 0) {
            $limited = 0;
            for ($i = 0; $i < $flood; $i++) {
                $now = now()->timestamp;
                $b = (string) json_encode(['check' => 'flood', 'n' => $i]);
                $limited += $this->send($target, $this->headers($identity, $now, $b), $b) === '429' ? 1 : 0;
            }
            $rows[] = ['flood', '429 after the limit', $limited.' of '.$flood.' answered 429'];
        }

        $this->table(['Step', 'Must answer', 'Answered'], $rows);
        $this->line('Now open the mesh health page of the box under test. Each refused step must show there with this box, the time and the reason.');

        return self::SUCCESS;
    }

    /** The signature headers of this box for one heartbeat body. With a nonce the second form is used. */
    private function headers(InstanceIdentityService $identity, int $at, string $body, ?string $nonce = null, string $audience = ''): array
    {
        $message = $nonce === null
            ? FederationClient::signingString('POST', self::PATH, $at, $body)
            : PeerSignatureV2::signingString('POST', self::PATH, $at, $nonce, $audience, $body);
        $headers = [
            'X-Federation-Server-Id' => $identity->serverId(),
            'X-Federation-Timestamp' => (string) $at,
            'X-Federation-Signature' => $identity->sign($message),
        ];
        if ($nonce !== null) {
            $headers[PeerSignatureV2::NONCE_HEADER] = $nonce;
            $headers[PeerSignatureV2::AUDIENCE_HEADER] = $audience;
        }

        return $headers;
    }

    /** Sends one message and returns the answer code as text, or the error in short words. */
    private function send(string $target, array $headers, string $body): string
    {
        try {
            return (string) Http::withHeaders($headers)->timeout(20)->acceptJson()
                ->withBody($body, 'application/json')->post($target.self::PATH)->status();
        } catch (\Throwable $e) {
            return 'no answer ('.class_basename($e).')';
        }
    }
}
