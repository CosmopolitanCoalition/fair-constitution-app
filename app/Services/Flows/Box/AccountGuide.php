<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Integrations\ConnectionCheck;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF11: the services of the connect-account guide (resources/flows/connect-account.json).
 *
 *   outside.state  (read) whether the person connected the account they picked, and the words of
 *                  its last check. It reads the person's own row of user_integrations and never a key
 *                  or a token. The hand-over step reads it when the person comes back from the setup
 *                  page of that service (/connections/services/<kind>/setup), which takes the sign-in.
 *   outside.check  checks the connection now: one call to the service, through ConnectionCheck, the
 *                  same call as the Test button of the connected services.
 *
 * The kinds are the read-only accounts the box copies from (AccountSync::PROVIDERS): a Microsoft
 * account and a Google account.
 */
final class AccountGuide
{
    public const KINDS = ['microsoft', 'google'];

    public function __construct(private readonly ConnectionCheck $check) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'outside.state' => $this->state($holder, $payload),
            'outside.check' => $this->checkNow($holder, $payload),
        };
    }

    private function kind(array $p): string
    {
        $k = (string) ($p['provider'] ?? $p['answers']['which']['value'] ?? '');

        return in_array($k, self::KINDS, true) ? $k : 'microsoft';
    }

    private function state(FlowHolder $holder, array $p): array
    {
        $kind = $this->kind($p);
        $name = (string) (Integrations::provider($kind)['name'] ?? $kind);
        $out = ['status' => 'read', 'kind' => $kind, 'page' => '/connections/services/'.$kind.'/setup'];
        $row = Schema::hasTable('user_integrations')
            ? DB::table('user_integrations')->where('user_id', (string) $holder->userId())->where('provider', $kind)->first(['last_status', 'last_message', 'enabled'])
            : null;
        if ($row === null) {
            return $out + ['done' => false, 'words' => __('Your :name is not connected yet. Open its setup page, finish it there, then come back here.', ['name' => $name])];
        }
        $words = __('Your :name is saved on this box.', ['name' => $name]);
        if ($row->last_status === 'ok') {
            $words .= ' '.__('Its last check worked.');
        } elseif ($row->last_status === 'failed') {
            $words .= ' '.__('Its last check did not work: :last_message.', ['last_message' => rtrim((string) $row->last_message, '.')]);
        }

        return $out + ['done' => true, 'words' => $words];
    }

    private function checkNow(FlowHolder $holder, array $p): array
    {
        $r = $this->check->run((string) $holder->userId(), $this->kind($p));

        return $r['ok'] ? ['status' => 'accepted', 'words' => __('The connection works.').' '.$r['message']] : ['status' => 'refused', 'reason' => $r['message']];
    }
}
