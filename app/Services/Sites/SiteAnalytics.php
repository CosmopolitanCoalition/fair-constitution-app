<?php

namespace App\Services\Sites;

use App\Models\User;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): the owner's own analytics on the public pages of the owner's site.
 *
 * The owner connects the service "Site analytics" in the connections area (the connector file
 * resources/connectors/site_analytics.json). The only value it keeps is a measurement id. This
 * class reads that id and accepts it only in its fixed form, G- and then letters and digits, so no
 * free text ever reaches a page. An editor of the site picks one of their own connections for it.
 *
 * The public page loads the tag for that id only: only on the pages of that site, never in the
 * editor, never in a preview, never for a visitor who is signed in on this node, and never on any
 * page of the app. When the person who connected it no longer edits the site, the tag stops.
 */
class SiteAnalytics
{
    public const PROVIDER = 'site_analytics';

    public const PATTERN = '/^G-[A-Z0-9]{4,15}$/';

    private const MAX_CHOICES = 20;

    public function __construct(private readonly SiteOwners $owners) {}

    /** The measurement id in its fixed form, or null. */
    public static function validId(mixed $value): ?string
    {
        $id = is_string($value) ? strtoupper(trim($value)) : '';

        return preg_match(self::PATTERN, $id) === 1 ? $id : null;
    }

    /**
     * This person's own connections of the service.
     *
     * @return list<array{id: string, label: string, valid: bool}>
     */
    public function choices(User $by): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }

        return DB::table('user_integrations')->where('user_id', (string) $by->getKey())
            ->where(fn ($q) => $q->where('provider', self::PROVIDER)->orWhere('provider', 'like', self::PROVIDER.'.%'))
            ->orderBy('provider')->limit(self::MAX_CHOICES)->get(['id', 'provider', 'config', 'enabled'])
            ->map(function ($r) {
                $config = json_decode((string) $r->config, true) ?: [];

                return [
                    'id' => (string) $r->id,
                    'label' => (string) ($config['_label'] ?? $r->provider),
                    'valid' => (bool) $r->enabled && self::validId($config['measurement_id'] ?? null) !== null,
                ];
            })->values()->all();
    }

    /** Picks one of this person's connections for the site, or none. Returns a refusal or null. */
    public function set(User $by, object $site, ?string $integrationId): ?string
    {
        if ($integrationId === null || $integrationId === '') {
            DB::table('sites')->where('id', $site->id)->update(['analytics_integration_id' => null, 'updated_at' => now()]);

            return null;
        }
        $choice = collect($this->choices($by))->firstWhere('id', strtolower($integrationId));
        if ($choice === null) {
            return __('Choose one of your own analytics connections.');
        }
        if (! $choice['valid']) {
            return __('That connection has no valid measurement id. It starts with G-, for example G-ABC123XYZ.');
        }
        DB::table('sites')->where('id', $site->id)->update(['analytics_integration_id' => $choice['id'], 'updated_at' => now()]);

        return null;
    }

    /** The measurement id the public pages of this site load, or null. */
    public function idFor(object $site): ?string
    {
        $iid = $site->analytics_integration_id ?? null;
        if (! is_string($iid) || ! Str::isUuid($iid) || ! Schema::hasTable('user_integrations')) {
            return null;
        }
        $row = DB::table('user_integrations')->where('id', $iid)->first(['user_id', 'provider', 'config', 'enabled']);
        if ($row === null || ! $row->enabled || Integrations::base((string) $row->provider) !== self::PROVIDER) {
            return null;
        }
        $person = User::query()->find((string) $row->user_id);
        if ($person === null || ! $this->owners->mayEdit($person, (string) $site->owner_type, (string) $site->owner_id)) {
            return null;
        }
        $config = json_decode((string) $row->config, true) ?: [];

        return self::validId($config['measurement_id'] ?? null);
    }

    /** What the editor shows. */
    public function view(User $by, object $site): array
    {
        $current = $site->analytics_integration_id ?? null;

        return [
            'choices' => $this->choices($by),
            'current' => is_string($current) ? $current : null,
            'active' => $this->idFor($site) !== null,
        ];
    }
}
