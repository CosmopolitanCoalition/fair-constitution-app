<?php

namespace App\Services\Matrix\Bridges;

use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Node\BundleCheck\BundleChecks;
use App\Services\Node\BundlePrograms;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - the bridges as the owner of the box sees them: which one runs, what it lacks, start and stop.
 * The page Tools to add, the guide chat-bridges and the assistant all read this class.
 *
 * Telegram asks each program for a number and a hash of its own (my.telegram.org). The owner of the box
 * gets them there. The hash is sealed in the credential vault and is never part of an answer.
 */
class BoxBridges
{
    public const TABLE = 'node_bridge_settings';

    public const PROVIDER = 'telegram_app';

    public const SECRET_NAME = 'Telegram app hash';

    /** Where the owner of the box makes the Telegram app. */
    public const TELEGRAM_PAGE = 'https://my.telegram.org/apps';

    public function __construct(private readonly BundlePrograms $programs) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable('user_secrets');
    }

    /**
     * Every bridge with its words, its state and what it lacks.
     *
     * @return list<array{id: string, name: string, program: string, risk: string, licence: string, source: string, version: string, state: string, waiting: ?string, lacks: ?string, lines: list<string>}>
     */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(BridgeCatalog::SERVICES) as $id) {
            $s = BridgeCatalog::find($id);
            $h = $this->programs->health($s['program']);
            $out[] = ['id' => $id, 'name' => $s['name'], 'program' => $s['program'], 'risk' => $s['risk'], 'licence' => BridgeCatalog::LICENCE, 'source' => $s['source'],
                'version' => $s['version'], 'state' => $h['state'], 'waiting' => $h['waiting']['action'] ?? null, 'lacks' => $this->missing($id), 'lines' => $h['lines']];
        }

        return $out;
    }

    /** Does the bridge of this service run, by the last report of the host step? */
    public function runs(string $id): bool
    {
        return isset(BridgeCatalog::SERVICES[$id]) && $this->programs->health(BridgeCatalog::SERVICES[$id]['program'])['state'] === 'running';
    }

    /**
     * How the bridges stand, one sentence each, for the assistant.
     *
     * @return list<string>
     */
    public function words(?string $only = null): array
    {
        $out = [];
        foreach ($this->all() as $b) {
            if ($only !== null && $only !== $b['id']) {
                continue;
            }
            $out[] = $b['state'] === 'running' ? __('The :name bridge runs.', ['name' => $b['name']]) : __('The :name bridge does not run.', ['name' => $b['name']]);
            if ($only !== null && $b['lacks'] !== null) {
                $out[] = $b['lacks'];
            }
        }

        return $out;
    }

    /** What must be there before the bridge can start, as a sentence, or null. */
    public function missing(string $id): ?string
    {
        if ($id !== 'telegram') {
            return null;
        }
        if (! $this->ready()) {
            return __('This box needs its database update first.');
        }

        return $this->secret() === null ? __('Telegram asks for an app number and an app hash. The owner of the box saves them on the page Tools to add.') : null;
    }

    /**
     * Saves the number and the hash of the Telegram app. Returns a sentence when they have the wrong form, else null.
     * A bridge that runs is started again, so it takes the new values.
     */
    public function saveTelegram(string $userId, string $number, string $hash): ?string
    {
        if (! $this->ready()) {
            return __('This box needs its database update first.');
        }
        $number = trim($number);
        $hash = strtolower(trim($hash));
        if (preg_match('/^[1-9]\d{3,9}$/D', $number) !== 1) {
            return __('The app number of Telegram has only digits. Copy it again from the page of Telegram.');
        }
        if (preg_match('/^[0-9a-f]{32}$/D', $hash) !== 1) {
            return __('The app hash of Telegram has 32 letters and digits. Copy it again from the page of Telegram.');
        }
        $old = DB::table(self::TABLE)->where('service', 'telegram')->first();
        $secretId = PersonalSecrets::keep($userId, __(self::SECRET_NAME), self::PROVIDER, $hash);
        if ($old?->secret_id && (string) $old->secret_id !== $secretId) {
            // Another owner of the box stored it before. One copy is in use.
            DB::table('user_secrets')->where('id', $old->secret_id)->where('provider', self::PROVIDER)->delete();
        }
        $values = ['app_number' => $number, 'secret_id' => $secretId, 'updated_by' => $userId, 'updated_at' => now()];
        if ($old) {
            DB::table(self::TABLE)->where('id', $old->id)->update($values);
        } else {
            DB::table(self::TABLE)->insert($values + ['id' => (string) Str::uuid(), 'service' => 'telegram', 'created_at' => now()]);
        }

        return $this->runs('telegram') ? $this->start($userId, 'telegram') : null;
    }

    /**
     * The two values, for the command that writes the settings of the bridge. Never call this for a web answer.
     * The opening is written to the use log of the credential.
     *
     * @return array{number: int, hash: string}|null
     */
    public function telegramApp(): ?array
    {
        $secret = $this->secret();
        if ($secret === null) {
            return null;
        }
        $plain = CredentialVault::open($secret);
        app(CredentialAccess::class)->log($secret, null, 'bridge_settings', $plain === null ? 'refused' : 'ok');

        return $plain === null ? null : ['number' => (int) DB::table(self::TABLE)->where('service', 'telegram')->value('app_number'), 'hash' => $plain];
    }

    /** Asks the host step to start a bridge and the chat server it needs. Returns a sentence when it cannot, else null. */
    public function start(?string $userId, string $id, string $via = 'bridges'): ?string
    {
        return $this->ask($userId, $id, 'start', $via);
    }

    /** Asks the host step to stop a bridge. Its chats and its sign-ins stay. */
    public function stop(?string $userId, string $id, string $via = 'bridges'): ?string
    {
        return $this->ask($userId, $id, 'stop', $via);
    }

    private function ask(?string $userId, string $id, string $action, string $via): ?string
    {
        $program = BridgeCatalog::SERVICES[$id]['program'] ?? null;
        if ($program === null) {
            return __('That program does not exist.');
        }
        // The same gate as on the page (BundleProgramsController): a held install check is read and confirmed there first.
        if ($action === 'start' && ! app(BundleChecks::class)->cleared($program)) {
            return __('The install check holds this program. Open its check, read the findings and confirm it first.');
        }

        return $this->programs->request($program, $action, $userId, $via);
    }

    private function secret(): ?object
    {
        $id = $this->ready() ? DB::table(self::TABLE)->where('service', 'telegram')->value('secret_id') : null;

        return $id === null ? null : DB::table('user_secrets')->where('id', $id)->where('provider', self::PROVIDER)->first();
    }
}
