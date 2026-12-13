<?php

namespace App\Services\Feed;

use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Household\Households;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A person's groups, read from this box.
 *
 * Households come from Households. Organizations come from CredentialAccess, the class that already
 * answers "which organizations is this person in". Communities are the places where the person has
 * an active residency, read by RoleService. A read that fails answers with an empty list.
 */
class LocalScopes implements ScopeReader
{
    public function households(string $userId, bool $writable = false): array
    {
        try {
            $ids = app(Households::class)->ids($userId, $writable);

            return $ids === [] ? [] : $this->named(DB::table('households')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('created_at')->get(['id', 'name']));
        } catch (\Throwable) {
            return [];
        }
    }

    public function organizations(string $userId): array
    {
        try {
            $ids = app(CredentialAccess::class)->organizationsOf($userId);

            return $ids === [] ? [] : $this->named(DB::table('organizations')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']));
        } catch (\Throwable) {
            return [];
        }
    }

    public function communities(string $userId): array
    {
        try {
            if (! Schema::hasTable('residency_confirmations') || ! Schema::hasTable('jurisdictions')) {
                return [];
            }
            $user = User::query()->find($userId);
            if (! $user) {
                return [];
            }
            $out = [];
            foreach (app(RoleService::class)->associationsFor($user) as $place) {
                $out[(string) $place['id']] = (string) $place['name'];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    public function stewards(string $userId, string $scope, string $ref): bool
    {
        try {
            if ($scope === 'household') {
                return app(Households::class)->membership($userId, $ref)?->role === 'head';
            }
            if ($scope === 'organization') {
                return in_array($ref, app(CredentialAccess::class)->organizationsManagedBy($userId), true);
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /** @return array<string, string> id => name */
    private function named(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->id] = (string) $row->name;
        }

        return $out;
    }
}
