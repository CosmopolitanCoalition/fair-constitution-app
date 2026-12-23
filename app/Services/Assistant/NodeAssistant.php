<?php

namespace App\Services\Assistant;

use App\Services\Credentials\PersonalSecrets;
use App\Services\Integrations\Integrations;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * W-0519 - the assistant from the first login.
 *
 * The node operator sets one model for the node: its address, its name and its key. The key goes
 * to the credential vault. Every person may use that model up to a small number of requests a day.
 * This class answers three questions: what is the node's model, may this person use it now, and
 * has this person done the first-login step.
 *
 * A node with no saved setting keeps the model from the node's settings file, with no daily limit.
 */
class NodeAssistant implements NodeModelKey
{
    /** The vault name and provider of the node's model key. */
    private const SECRET_NAME = 'Box assistant model';

    private const SECRET_PROVIDER = 'node_model';

    /** The number of requests a person gets each day when the operator sets no other number. */
    public const DEFAULT_DAILY = 20;

    /** True once the tables were seen. A box before its database update is asked again each time. */
    private bool $ready = false;

    /** False on a database that has no node assistant tables yet. */
    public function ready(): bool
    {
        return $this->ready = $this->ready || (Schema::hasTable('node_assistant_settings') && Schema::hasTable('node_assistant_usage') && Schema::hasTable('assistant_first_steps'));
    }

    /** The operator's saved setting, or null when nothing was saved. */
    public function settings(): ?object
    {
        return $this->ready() ? DB::table('node_assistant_settings')->orderByDesc('created_at')->first() : null;
    }

    /**
     * The node's model: the one the operator saved, else the one in the node's settings file.
     *
     * @return array{endpoint: string, model: string, key: string}|null
     */
    public function model(): ?array
    {
        $s = $this->settings();
        if ($s && $s->endpoint && $s->model) {
            $key = '';
            if ($s->secret_id && Schema::hasTable('user_secrets')) {
                $row = DB::table('user_secrets')->where('id', $s->secret_id)->where('provider', self::SECRET_PROVIDER)->first();
                $key = $row ? (string) CredentialVault::open($row) : '';
            }

            return ['endpoint' => (string) $s->endpoint, 'model' => (string) $s->model, 'key' => $key];
        }
        if (config('assistant.endpoint') && config('assistant.model')) {
            return ['endpoint' => (string) config('assistant.endpoint'), 'model' => (string) config('assistant.model'), 'key' => (string) config('assistant.api_key')];
        }

        return null;
    }

    /**
     * May this person use the node's model right now?
     * ok: yes. off: the operator does not share the model. quota: today's requests are used.
     */
    public function admit(string $userId): string
    {
        $s = $this->settings();
        if (! $s) {
            return 'ok';
        }
        if (! $s->enabled) {
            // The operator keeps the model for the operator account.
            return DB::table('users')->where('id', $userId)->value('is_operator') ? 'ok' : 'off';
        }
        $limit = (int) $s->daily_requests;

        return $limit > 0 && $this->used($userId) >= $limit ? 'quota' : 'ok';
    }

    /** True while the operator shares the node's model with people. A node with no saved setting shares it. */
    public function shared(): bool
    {
        $s = $this->settings();

        return $s === null || (bool) $s->enabled;
    }

    /** The requests this person made on the node's model today. */
    public function used(string $userId): int
    {
        return $this->ready() ? (int) DB::table('node_assistant_usage')->where(['user_id' => $userId, 'day' => $this->day()])->value('requests') : 0;
    }

    /** Counts one request on the node's model for this person. */
    public function count(string $userId): void
    {
        if (! $this->ready()) {
            return;
        }
        $where = ['user_id' => $userId, 'day' => $this->day()];
        if (DB::table('node_assistant_usage')->where($where)->increment('requests', 1, ['updated_at' => now()]) > 0) {
            return;
        }
        // The first request of the day. Two first requests at one moment make one row: the second adds to it.
        $made = DB::table('node_assistant_usage')->insertOrIgnore($where + ['id' => (string) Str::uuid(), 'requests' => 1, 'created_at' => now(), 'updated_at' => now()]);
        if ($made === 0) {
            DB::table('node_assistant_usage')->where($where)->increment('requests', 1, ['updated_at' => now()]);
        }
    }

    /**
     * Saves the operator's setting. $d holds enabled, endpoint, model, key and daily_requests.
     * A key left empty keeps the stored one while the address stays the same. An address and a
     * model name go together.
     */
    public function save(string $operatorId, array $d): void
    {
        $old = $this->settings();
        $endpoint = rtrim(trim((string) ($d['endpoint'] ?? '')), '/');
        $model = trim((string) ($d['model'] ?? ''));
        $key = trim((string) ($d['key'] ?? ''));
        if (($endpoint === '') !== ($model === '')) {
            throw ValidationException::withMessages([$endpoint === '' ? 'endpoint' : 'model' => __('Give both the address of the model and its name, or leave both empty.')]);
        }
        if ($endpoint !== '' && ! Integrations::safeUrl($endpoint)) {
            throw ValidationException::withMessages(['endpoint' => __('Give a web address that starts with http:// or https://.')]);
        }
        if ($key !== '' && $endpoint === '') {
            throw ValidationException::withMessages(['endpoint' => __('Give the address of the model that this key belongs to.')]);
        }
        $secretId = $old->secret_id ?? null;
        if ($endpoint === '') {
            $this->dropSecret($secretId);
            $secretId = null;
        } elseif ($key !== '') {
            if (! Schema::hasTable('user_secrets')) {
                throw ValidationException::withMessages(['key' => __('This box has no credential vault yet, so the key cannot be stored.')]);
            }
            $newId = PersonalSecrets::keep($operatorId, self::SECRET_NAME, self::SECRET_PROVIDER, $key);
            if ($secretId && $secretId !== $newId) {
                $this->dropSecret($secretId);
            }
            $secretId = $newId;
        } elseif ($old && (string) $old->endpoint !== $endpoint) {
            // A stored key belongs to the address it was typed for. It is never sent to a new address.
            $this->dropSecret($secretId);
            $secretId = null;
        }
        $id = $old->id ?? (string) Str::uuid();
        DB::table('node_assistant_settings')->where('id', '!=', $id)->delete();
        DB::table('node_assistant_settings')->updateOrInsert(['id' => $id], [
            'enabled' => (bool) ($d['enabled'] ?? true),
            'endpoint' => $endpoint === '' ? null : $endpoint,
            'model' => $model === '' ? null : $model,
            'secret_id' => $secretId,
            'daily_requests' => max(0, min(100000, (int) ($d['daily_requests'] ?? self::DEFAULT_DAILY))),
            'set_by' => $operatorId,
            'created_at' => $old->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }

    /** Removes the node's model and its key in the vault. The other choices stay. */
    public function forgetModel(): void
    {
        $old = $this->settings();
        if (! $old) {
            return;
        }
        $this->dropSecret($old->secret_id);
        DB::table('node_assistant_settings')->where('id', $old->id)->update(['endpoint' => null, 'model' => null, 'secret_id' => null, 'updated_at' => now()]);
    }

    private function dropSecret(?string $secretId): void
    {
        if ($secretId && Schema::hasTable('user_secrets')) {
            DB::table('user_secrets')->where('id', $secretId)->where('provider', self::SECRET_PROVIDER)->delete();
        }
    }

    /**
     * What the operator's page shows. Everyone reads whether the node shares a model and the daily
     * number. Only the operator reads the address, the model name and whether a key is stored.
     * The key itself is never sent.
     *
     * @return array<string, mixed>
     */
    public function summary(bool $operator): array
    {
        $s = $this->settings();
        $node = $this->model();
        $out = [
            'ready' => $this->ready(),
            'can_manage' => $operator,
            'enabled' => $s ? (bool) $s->enabled : true,
            'model_set' => $node !== null,
            'daily_requests' => $s ? (int) $s->daily_requests : self::DEFAULT_DAILY,
            'saved' => $s !== null,
        ];
        if ($operator) {
            $out['endpoint'] = $s->endpoint ?? null;
            $out['model'] = $s->model ?? null;
            $out['has_key'] = (bool) ($s->secret_id ?? false);
            // True when the model comes from the node's settings file and not from this page.
            $out['from_file'] = $node !== null && ! ($s && $s->endpoint && $s->model);
        }

        return $out;
    }

    /**
     * What the first-login step tells a person: which model answers them, and how much is left today.
     * source is own (their own key), node (the node's model), quota (today's requests are used),
     * off (the operator does not share the model) or none (no model on this node).
     *
     * @return array{source: string, daily_requests: int, used: int}
     */
    public function statusFor(string $userId): array
    {
        $s = $this->settings();
        $daily = $s ? (int) $s->daily_requests : 0;
        $used = $s ? $this->used($userId) : 0;
        $own = Schema::hasTable('user_integrations')
            && DB::table('user_integrations')->where('user_id', $userId)->whereIn('provider', ['model', 'local_model'])->where('enabled', true)->exists();
        if ($own) {
            return ['source' => 'own', 'daily_requests' => $daily, 'used' => $used];
        }
        if ($this->model() === null) {
            return ['source' => 'none', 'daily_requests' => $daily, 'used' => $used];
        }
        $gate = $this->admit($userId);

        return ['source' => $gate === 'ok' ? 'node' : $gate, 'daily_requests' => $daily, 'used' => $used];
    }

    /**
     * True when new people meet the assistant at their first login (setup step S1.5). A node with
     * no saved setting offers it, the same as summary() reads 'enabled' for that node. Only an
     * operator who switched the shared model off stops the offer.
     */
    public function offersFirstStep(): bool
    {
        $s = $this->settings();

        return $s === null || (bool) $s->enabled;
    }

    /** True when the operator saved a node assistant setting. With none, the step says the assistant is not set up yet. */
    public function isSetUp(): bool
    {
        return $this->settings() !== null || $this->model() !== null;
    }

    /** Has this person finished the first-login step? */
    public function firstStepDone(string $userId): bool
    {
        return $this->ready() && DB::table('assistant_first_steps')->where('user_id', $userId)->whereNotNull('finished_at')->exists();
    }

    public function finishFirstStep(string $userId): void
    {
        if (! $this->ready()) {
            return;
        }
        DB::table('assistant_first_steps')->updateOrInsert(['user_id' => $userId], ['finished_at' => now(), 'updated_at' => now()]);
    }

    private function day(): string
    {
        return now()->utc()->toDateString();
    }
}
