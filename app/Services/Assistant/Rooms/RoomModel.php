<?php

namespace App\Services\Assistant\Rooms;

use App\Services\Assistant\AssistantKeyset;
use App\Services\Assistant\Brain\BrainRoster;
use App\Services\Assistant\NodeAssistant;
use App\Services\Assistant\NodeModelKey;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\SessionScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1113, lane 4 - which model answers for an assistant in a room, and what the room is told about it.
 *
 * The words of a room leave the room when a model reads them. So the room is told first: who runs the
 * model, under which arrangement (their own machine, their own account, a key somebody lent them, the
 * model of this box), the name of the model and the address it is at. The hash of those facts is what
 * the room agreed to. When one of them changes, the assistant stops until the room is asked again.
 *
 * One source is named and only that one answers. There is no second choice: another source would be an
 * arrangement the room never heard of. The built-in rules, a coding agent, the agent program of a box
 * and a key that another box holds are not offered here.
 */
class RoomModel
{
    public function __construct(private readonly AssistantKeyset $keys, private readonly NodeAssistant $node) {}

    /** @return list<array<string, mixed>> the sources this person can lend to an assistant in a room, each as facts() gives it */
    public function choices(string $userId): array
    {
        $keys = [BrainRoster::LOCAL, BrainRoster::OWN, ...array_map(fn ($id) => BrainRoster::SUBKEY.$id, $this->keys->shares($userId)), BrainRoster::NODE];

        return array_values(array_filter(array_map(fn ($k) => $this->facts($userId, $k), $keys)));
    }

    /**
     * The facts of one source of this person now, or null when it is not in force. No key is in them.
     *
     * @return array{key: string, kind: string, model: string, host: ?string, at: string}|null
     */
    public function facts(string $userId, string $key): ?array
    {
        [$kind, $m] = match (true) {
            $key === BrainRoster::LOCAL => ['own_machine', $this->connection($userId, 'local_model', false)],
            $key === BrainRoster::OWN => ['own_account', $this->connection($userId, 'model', true)],
            $key === BrainRoster::NODE => ['this_box', $this->boxModel($userId)],
            str_starts_with($key, BrainRoster::SUBKEY) => $this->lent($userId, substr($key, strlen(BrainRoster::SUBKEY))),
            default => ['', null],
        };
        if ($m === null || $m['endpoint'] === '' || $m['model'] === '') {
            return null;
        }

        return ['key' => $key, 'kind' => $kind, 'model' => $m['model'], 'host' => self::host($m['endpoint']), 'at' => hash('sha256', $m['endpoint'])];
    }

    /**
     * What the room is told about a seat now, or null when its model is not in force.
     *
     * @param  object  $seat  a row of room_assistants
     * @return array{terms: array<string, mixed>, hash: string}|null
     */
    public function terms(object $seat, object $assistant): ?array
    {
        $facts = $seat->user_id === null ? null : $this->facts((string) $seat->user_id, (string) $seat->model);

        return $facts === null ? null : self::sealed($facts, $assistant);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{terms: array<string, mixed>, hash: string}
     */
    public static function sealed(array $facts, object $assistant): array
    {
        $terms = $facts + ['tools' => SessionScope::roomTools(AssistantBook::toolGroups($assistant))];
        ksort($terms);

        return ['terms' => $terms, 'hash' => hash('sha256', (string) json_encode($terms))];
    }

    /**
     * The model for one turn of a seat, in the form the model brain takes, or null when the source the
     * room agreed to is not in force any more.
     *
     * @return array<string, mixed>|null
     */
    public function llm(SessionScope $scope): ?array
    {
        $uid = (string) $scope->modelOf;
        $key = (string) $scope->modelKey;
        $facts = $this->facts($uid, $key);
        if ($facts === null) {
            return null;
        }
        if ($key === BrainRoster::NODE) {
            $m = $this->node->admit($uid) === 'ok' ? app(NodeModelKey::class)->model() : null;
            $llm = $m === null ? null : $m + ['node' => true, 'vision' => false];
        } else {
            $llm = $this->keys->resolve($uid, $key)['llm'];
            // The first choice "local" can go on to another source. Here it never does.
            $source = ['own_machine' => 'self_hosted', 'own_account' => 'own_key'][$facts['kind']] ?? 'subkey';
            if (($llm['source'] ?? null) !== $source || ! empty($llm['relay'])) {
                return null;
            }
        }

        return $llm !== null && $llm['model'] === $facts['model'] && hash('sha256', (string) $llm['endpoint']) === $facts['at'] ? $llm : null;
    }

    /** @return array{endpoint: string, model: string}|null a connection of the person, from its saved settings only */
    private function connection(string $userId, string $provider, bool $needsKey): ?array
    {
        if (! Schema::hasTable('user_integrations')) {
            return null;
        }
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->where('enabled', true)->first(['config', 'secret_id']);
        $c = $row === null || ($needsKey && ! $row->secret_id) ? [] : (json_decode((string) $row->config, true) ?: []);

        return ! empty($c['endpoint']) && ! empty($c['model']) ? ['endpoint' => (string) $c['endpoint'], 'model' => (string) $c['model']] : null;
    }

    /** @return array{endpoint: string, model: string}|null */
    private function boxModel(string $userId): ?array
    {
        if ($this->node->admit($userId) === 'off') {
            return null;
        }
        $m = app(NodeModelKey::class)->model();

        return $m === null ? null : ['endpoint' => (string) $m['endpoint'], 'model' => (string) $m['model']];
    }

    /** @return array{0: string, 1: array{endpoint: string, model: string}|null} the kind names who lent the key, not which household it is */
    private function lent(string $userId, string $id): array
    {
        $s = $this->keys->shareFacts($userId, $id);

        return $s === null ? ['', null] : ['lent_'.$s['issuer_type'], ['endpoint' => $s['endpoint'], 'model' => $s['model']]];
    }

    /** The name of a public address. Null for a machine at home: its address is nobody else's business. */
    private static function host(string $endpoint): ?string
    {
        $h = strtolower((string) parse_url($endpoint, PHP_URL_HOST));

        return $h === '' || ! str_contains($h, '.') || filter_var(trim($h, '[]'), FILTER_VALIDATE_IP) !== false
            || Str::endsWith($h, ['.local', '.localhost', '.lan', '.home', '.internal', '.intranet', '.arpa', '.ts.net']) ? null : $h;
    }
}
