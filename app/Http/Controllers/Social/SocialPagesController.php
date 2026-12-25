<?php

namespace App\Http\Controllers\Social;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OutsideArchive\ArchiveFiles;
use App\Services\OutsideArchive\ExportReaders;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Publishing\OutsidePosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1114, lane 6: the pages of the social media manager. Each page gets the owners the person may
 * choose. The lists themselves are data reads of the page (posts/archive, posts/ads, posts/figures,
 * settings/open-social, and the groups and the Discord setup of an organization).
 */
class SocialPagesController extends Controller
{
    /** The person's own posts from other platforms, the files they come from, and the connected accounts. */
    public function archive(Request $r): Response
    {
        return $this->page($r, 'Personal/PostArchive', ['platforms' => OutsideArchive::platforms(), 'exports' => ExportReaders::platforms(), 'pieceBytes' => ArchiveFiles::pieceBytes()]);
    }

    public function ads(Request $r): Response
    {
        return $this->page($r, 'Personal/PaidAds');
    }

    public function figures(Request $r): Response
    {
        return $this->page($r, 'Personal/PostFigures');
    }

    public function openProfile(Request $r): Response
    {
        return $this->page($r, 'Personal/OpenProfile');
    }

    public function rooms(Request $r, string $organization): Response
    {
        return $this->organization($organization, 'Organizations/GroupsRooms');
    }

    public function discord(Request $r, string $organization): Response
    {
        return $this->organization($organization, 'Organizations/DiscordSetup');
    }

    /** @param  array<string, mixed>  $props */
    private function page(Request $r, string $name, array $props = []): Response
    {
        /** @var User $user */
        $user = $r->user();
        $owners = app(OutsidePosts::class)->owners($user);
        $owner = $r->query('owner');

        return Inertia::render($name, $props + [
            'owners' => array_map(fn (array $o) => ['owner' => $o['owner'], 'name' => $o['name'], 'can_approve' => $o['can_approve']], $owners),
            // A value that names no owner of the person falls back to the person.
            'owner' => is_string($owner) && in_array($owner, array_column($owners, 'owner'), true) ? $owner : 'me',
        ]);
    }

    private function organization(string $id, string $name): Response
    {
        $row = Str::isUuid($id) ? DB::table('organizations')->where('id', strtolower($id))->whereNull('deleted_at')->first() : null;
        abort_if($row === null, 404);

        return Inertia::render($name, ['organization' => ['id' => (string) $row->id, 'name' => (string) $row->name, 'is_cgc' => (bool) ($row->is_cgc ?? false)]]);
    }
}
