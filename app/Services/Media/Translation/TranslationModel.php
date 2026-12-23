<?php

namespace App\Services\Media\Translation;

use App\Services\Integrations\Integrations;
use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Support\Str;

/**
 * Lane text-translation (W-0637). Which model translates the text of a project.
 *
 * Translation uses a model connection of the owner, through the connection rail the assistant
 * uses (Integrations::load opens the key from the credential vault at the moment of use):
 *
 *   a person's project          the person's own "Assistant model" connection (their key), or their
 *                               "Local model" connection when they have no key connection
 *   an organization's project   the model connection of the officer who starts the job. The officer
 *                               may attach a key the organization owns to that connection.
 *
 * A shared key that someone else issued is not used for this work. With no connection the work
 * does not start, and the page says how to add one.
 */
class TranslationModel
{
    public const NO_MODEL_PERSON = 'Translation needs your own model connection. Add "Assistant model" or "Local model" under Connections, then try again.';

    public const NO_MODEL_ORG = 'Translation of an organization file uses the model connection of the officer who starts it. Add "Assistant model" or "Local model" under your Connections, then try again.';

    public function __construct(private readonly Integrations $integrations) {}

    /** The person whose connection translates for this owner, or null. */
    public static function connectionUser(string $ownerKind, string $ownerId, ?string $byUserId): ?string
    {
        $id = $ownerKind === MediaOwnerFolder::PERSON ? $ownerId : $byUserId;

        return $id !== null && Str::isUuid($id) ? $id : null;
    }

    /** The plain sentence for an owner kind with no connection. */
    public static function missing(string $ownerKind): string
    {
        return $ownerKind === MediaOwnerFolder::PERSON ? __(self::NO_MODEL_PERSON) : __(self::NO_MODEL_ORG);
    }

    /**
     * The model of one person: ['endpoint', 'model', 'key', 'source'], or null when they have none.
     *
     * @return array{endpoint: string, model: string, key: string, source: string}|null
     */
    public function forUser(string $userId): ?array
    {
        $own = $this->integrations->load($userId, 'model');
        if ($own && ! empty($own['config']['endpoint']) && ! empty($own['config']['model']) && ! empty($own['secret'])) {
            return ['endpoint' => (string) $own['config']['endpoint'], 'model' => (string) $own['config']['model'], 'key' => (string) $own['secret'], 'source' => 'own_key'];
        }
        $local = $this->integrations->load($userId, 'local_model');
        if ($local && ! empty($local['config']['endpoint']) && ! empty($local['config']['model'])) {
            return ['endpoint' => (string) $local['config']['endpoint'], 'model' => (string) $local['config']['model'], 'key' => (string) ($local['secret'] ?? ''), 'source' => 'self_hosted'];
        }

        return null;
    }

    /**
     * The model for an owner.
     *
     * @return array{endpoint: string, model: string, key: string, source: string}|null
     */
    public function forOwner(string $ownerKind, string $ownerId, ?string $byUserId): ?array
    {
        $user = self::connectionUser($ownerKind, $ownerId, $byUserId);

        return $user === null ? null : $this->forUser($user);
    }
}
