<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Address lookup for onboarding. A person types an address and picks a match. The match gives a
 * point, and the point places their home exactly as a map click does.
 *
 * The lookup service belongs to the node operator: it is the "geocoder" connection of an operator
 * account, with the operator's own key where the service needs one. A node with no such connection
 * offers no address field. The typed address is sent to that service and is not stored here.
 */
class AddressLookup
{
    public function __construct(private readonly Integrations $integrations) {}

    public function available(): bool
    {
        return $this->operatorId() !== null;
    }

    /** @return list<array{label: string, lat: float, lng: float}>|null null when the service did not answer */
    public function search(string $address): ?array
    {
        $operatorId = $this->operatorId();
        $client = $operatorId ? $this->integrations->client($operatorId, 'geocoder') : null;
        if (! $client) {
            return null;
        }
        try {
            $r = $client->get('/search', ['q' => mb_substr($address, 0, 200), 'format' => 'json', 'limit' => 5, 'addressdetails' => 0]);
        } catch (\Throwable) {
            return null;
        }
        if (! $r->successful() || ! is_array($r->json())) {
            return null;
        }
        $out = [];
        foreach ($r->json() as $hit) {
            if (is_array($hit) && is_numeric($hit['lat'] ?? null) && is_numeric($hit['lon'] ?? null)) {
                $out[] = ['label' => mb_substr((string) ($hit['display_name'] ?? ''), 0, 200), 'lat' => (float) $hit['lat'], 'lng' => (float) $hit['lon']];
            }
        }

        return array_slice($out, 0, 5);
    }

    private function operatorId(): ?string
    {
        if (! Schema::hasTable('user_integrations')) {
            return null;
        }
        $id = DB::table('user_integrations as i')->join('users as u', 'u.id', '=', 'i.user_id')
            ->where('i.provider', 'geocoder')->where('i.enabled', true)->where('u.is_operator', true)->whereNull('u.deleted_at')
            ->orderBy('i.created_at')->value('u.id');

        return $id ? (string) $id : null;
    }
}
