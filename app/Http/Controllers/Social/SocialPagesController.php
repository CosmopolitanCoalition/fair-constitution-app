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
        return Inertia::render('Personal/PostArchive', $this->owners($r) + ['platforms' => OutsideArchive::platforms(), 'exports' => ExportReaders::platforms(), 'pieceBytes' => ArchiveFiles::pieceBytes()]);
    }

    public function ads(Request $r): Response
    {
        return Inertia::render('Personal/PaidAds', $this->owners($r));
    }

    public function figures(Request $r): Response
    {
        return Inertia::render('Personal/PostFigures', $this->owners($r));
    }

    public function openProfile(Request $r): Response
    {
        return Inertia::render('Personal/OpenProfile', $this->owners($r));
    }

    public function rooms(Request $r, string $organization): Response
    {
        return Inertia::render('Organizations/GroupsRooms', $this->organization($organization));
    }

    public function discord(Request $r, string $organization): Response
    {
        return Inertia::render('Organizations/DiscordSetup', $this->organization($organization));
    }

    /** @return array<string, mixed> whose posts the page can show, and whose it shows first */
    private function owners(Request $r): array
    {
        /** @var User $user */
        $user = $r->user();
        $owners = app(OutsidePosts::class)->owners($user);
        $owner = $r->query('owner');

        return [
            'owners' => array_map(fn (array $o) => ['owner' => $o['owner'], 'name' => $o['name'], 'can_approve' => $o['can_approve']], $owners),
            // A value that names no owner of the person falls back to the person.
            'owner' => is_string($owner) && in_array($owner, array_column($owners, 'owner'), true) ? $owner : 'me',
        ];
    }

    /** @return array<string, mixed> */
    private function organization(string $id): array
    {
        $row = Str::isUuid($id) ? DB::table('organizations')->where('id', strtolower($id))->whereNull('deleted_at')->first() : null;
        abort_if($row === null, 404);

        return ['organization' => ['id' => (string) $row->id, 'name' => (string) $row->name, 'is_cgc' => (bool) ($row->is_cgc ?? false)]];
    }
}
