<?php

namespace App\Services\Node;

use App\Services\Organizations\CoalitionSeedService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1043: every box template (PC, Raspberry Pi, cloud) carries the two community organizations,
 * so a box that joins the community finds them already present:
 *   Cosmopolitan Party Foundation            the legal entity, the parent
 *   Cosmopolitan Coalition of United Earth   a project of the Foundation, the child
 * (the legal reality recorded in CoalitionSeedService).
 *
 * Each is marked carried_by = "template". Nothing else is made up: no member, no agent, no board,
 * no staff. People join them through the ordinary membership of an organization.
 *
 * WHEN: every template installs or updates a box with "php artisan migrate", so the end of each
 * migrate run calls ensure() (AppServiceProvider, MigrationsEnded). The end of the first start
 * (FirstRun::finish) and the end of a map baseline load call it too, and the command
 * node:template-organizations runs it by hand. ensure() looks before it writes, so every call
 * after the first writes nothing.
 *
 * WHERE: an organization is registered at a place. The two are registered at New York County,
 * New York, when the map data holds it, else at the top place of the map (the planet). A box
 * with no map data yet has no place, and ensure() waits: the call at the end of the map load
 * makes them.
 */
class TemplateOrganizations
{
    public const MARK = 'template';

    /** name => [slug, purpose] */
    private const ORGS = [
        CoalitionSeedService::FOUNDATION_NAME => [
            'slug' => 'cosmopolitan-party-foundation',
            'purpose' => 'A nonprofit foundation for cosmopolitan governance: it publishes the Fair Constitution template and this application, and it holds the governance of the Coalition programme.',
        ],
        CoalitionSeedService::COALITION_NAME => [
            'slug' => 'cosmopolitan-coalition-of-united-earth',
            'purpose' => 'A programme of the Cosmopolitan Party Foundation: the authoring and operating side, which writes and publishes the template, the application and its education material.',
        ],
    ];

    /**
     * Makes the two organizations when they are missing.
     *
     * @return array{status: string, written: list<string>, foundation: ?string, coalition: ?string}
     */
    public function ensure(): array
    {
        $out = ['status' => 'ok', 'written' => [], 'foundation' => null, 'coalition' => null];
        if (! Schema::hasTable('organizations') || ! Schema::hasColumn('organizations', 'carried_by') || ! Schema::hasTable('jurisdictions')) {
            return ['status' => 'waiting'] + $out;
        }
        $foundation = $this->find(CoalitionSeedService::FOUNDATION_NAME);
        $coalition = $this->find(CoalitionSeedService::COALITION_NAME);
        if ($foundation !== null && $coalition !== null) {
            return ['foundation' => $foundation, 'coalition' => $coalition] + $out;
        }
        $place = $this->place();
        if ($place === null) {
            return ['status' => 'waiting'] + $out;
        }
        DB::transaction(function () use (&$foundation, &$coalition, $place, &$out) {
            if ($foundation === null) {
                $foundation = $this->make(CoalitionSeedService::FOUNDATION_NAME, $place, null);
                $out['written'][] = 'foundation';
            }
            if ($coalition === null) {
                $coalition = $this->make(CoalitionSeedService::COALITION_NAME, $place, $foundation);
                $out['written'][] = 'coalition';
            }
        });

        return ['foundation' => $foundation, 'coalition' => $coalition] + $out;
    }

    /** Never throws: a box keeps starting when this cannot run. */
    public function ensureQuietly(): void
    {
        try {
            $this->ensure();
        } catch (\Throwable $e) {
            Log::warning('The template organizations were not made: '.$e->getMessage());
        }
    }

    /** The id of an organization with this name, carried or registered. One read by name. */
    private function find(string $name): ?string
    {
        $id = DB::table('organizations')->where('name', $name)->whereNull('deleted_at')->orderBy('created_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    /** New York County when the map holds it, else the top place of the map. Two bounded reads. */
    private function place(): ?string
    {
        $home = DB::table('jurisdictions')->where('slug', CoalitionSeedService::HOME_SLUG)->whereNull('deleted_at')->value('id');
        if ($home !== null) {
            return (string) $home;
        }
        $root = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->limit(1)->value('id');

        return $root === null ? null : (string) $root;
    }

    private function make(string $name, string $place, ?string $parent): string
    {
        $def = self::ORGS[$name];
        $id = (string) Str::uuid();
        $slug = $def['slug'];
        if (DB::table('organizations')->where('slug', $slug)->exists()) {
            $slug .= '-'.substr($id, 0, 8);
        }
        $row = [
            'id' => $id, 'jurisdiction_id' => $place, 'type' => 'nonprofit', 'name' => $name, 'slug' => $slug,
            'description' => $def['purpose'], 'parent_organization_id' => $parent, 'status' => 'registered',
            'carried_by' => self::MARK, 'created_at' => now(), 'updated_at' => now(),
        ];
        foreach (['purpose' => $def['purpose'], 'structure' => 'nonprofit', 'is_active' => true] as $col => $value) {
            if (Schema::hasColumn('organizations', $col)) {
                $row[$col] = $value;
            }
        }
        // The Coalition's work is public domain by its own choice (CoalitionSeedService).
        if ($parent !== null && Schema::hasColumn('organizations', 'public_domain_charter')) {
            $row['public_domain_charter'] = true;
        }
        DB::table('organizations')->insert($row);

        return $id;
    }
}
