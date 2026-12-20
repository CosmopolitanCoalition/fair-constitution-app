<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Wave V, lane 10: the steps the site tests of this lane share: make a site through the editor,
 * save blocks, publish, an organization with an agent, and a verified host name.
 * Used with SitesFixture.
 */
trait SiteBuildHelpers
{
    /** A site through the editor. Returns the editor data. */
    protected function madeSite(User $u, string $slug, string $title, string $type = 'user', ?string $ownerId = null): array
    {
        $id = $this->actingAs($u)->postJson('/settings/sites', ['owner_type' => $type, 'owner_id' => $ownerId ?? $u->id, 'slug' => $slug, 'title' => $title])
            ->assertOk()->json('id');

        return $this->actingAs($u)->getJson("/settings/sites/$id/data")->assertOk()->json();
    }

    protected function saveBlocks(User $u, array $site, string $pageId, array $blocks): TestResponse
    {
        return $this->actingAs($u)->putJson("/settings/sites/{$site['id']}/pages/$pageId", ['blocks' => $blocks]);
    }

    protected function publishMade(User $u, array $site): void
    {
        $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/publish")->assertOk()->assertJsonPath('published', true);
    }

    /** An organization with this agent. Returns its id. */
    protected function madeOrg(User $agent, string $name): string
    {
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $org;
    }

    protected function memberOf(string $org, User $u, ?string $levelId = null): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active',
            'level_id' => $levelId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A host name of the owner that is verified for the site. */
    protected function verifiedHost(array $site, string $host): void
    {
        DB::table('site_hosts')->insert(['id' => (string) Str::uuid(), 'site_id' => $site['id'], 'host' => $host, 'host_key' => $host, 'state' => 'verified',
            'verify_token' => Str::random(32), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The test client keeps the host of the last request for a relative address. This goes back to the node's own host. */
    protected function backToNode(): void
    {
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));
    }

    /** The id of the first stored block of this kind on the page. */
    protected function blockId(array $site, string $pageId, string $kind): string
    {
        foreach (json_decode((string) DB::table('site_pages')->where('id', $pageId)->value('blocks'), true) as $b) {
            if ($b['kind'] === $kind) {
                return (string) $b['id'];
            }
        }
        $this->fail("No $kind block on the page.");
    }
}
