<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Sharing\Audience;
use App\Services\Sharing\AudienceClasses;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * "Who can see this" (W-0504): the owner of an item reads and sets its audience, and a person
 * reads the profile fields another person opened to them. The Audience class decides everything.
 */
class AudienceController extends Controller
{
    public function __construct(private readonly Audience $audience) {}

    /** The settings page: who sees each field of the person's own profile. */
    public function page(Request $r)
    {
        $uid = (string) $r->user()->id;
        $classes = app(AudienceClasses::class);

        // Lane audience-rings: the classes of the person's data, and what other people let the person see.
        return Inertia::render('Personal/Audience', ['fields' => $this->fields($r), 'classes' => $classes->mine($uid), 'shared' => $classes->sharedWith($uid)]);
    }

    /**
     * Lane audience-rings: the times one person is busy in the coming days. Start and end only.
     * A person who was not given this answers "not found", the same as a person who does not exist.
     */
    public function busy(Request $r, string $id)
    {
        abort_unless(Str::isUuid($id), 404);
        $d = $r->validate(['days' => 'nullable|integer|min:1|max:31']);
        $this->ownDevice($r);
        $times = app(AudienceClasses::class)->busy((string) $r->user()->id, $id, (int) ($d['days'] ?? 7));
        abort_unless($times !== null, 404);

        return ['data' => $times];
    }

    /** The same data as the page, for a reload after a save. */
    public function fields(Request $r): array
    {
        $uid = (string) $r->user()->id;
        $own = $this->audience->profile($uid, $uid);

        return array_map(fn ($field) => ['field' => $field, 'id' => Audience::fieldKey($uid, $field), 'value' => $own[$field] ?? ''], Audience::PROFILE_FIELDS);
    }

    /** The audience of one item, and the choices its owner has. Only the owner reads it. */
    public function show(Request $r)
    {
        $d = $r->validate(['kind' => 'required|in:'.implode(',', Audience::KINDS), 'id' => 'required|string|max:80']);
        $this->ownDevice($r);
        $view = $this->audience->describe((string) $r->user()->id, $d['kind'], $d['id']);
        abort_unless($view !== null, 404, __('That item was not found.'));

        return ['data' => $view];
    }

    /** The owner sets who sees one item. An empty list makes it private. */
    public function save(Request $r)
    {
        $d = $r->validate([
            'kind' => 'required|in:'.implode(',', Audience::KINDS),
            'id' => 'required|string|max:80',
            'rings' => 'present|array|max:70',
            'rings.*.ring' => 'required|in:'.implode(',', Audience::RINGS),
            'rings.*.ring_id' => 'nullable|uuid',
            'rings.*.guests' => 'nullable|boolean',
            // relationship-roles lane (W-0492): the word of a relationship ring.
            'rings.*.word' => 'nullable|string|max:60',
        ]);
        $this->ownDevice($r);
        $uid = (string) $r->user()->id;
        $problem = $this->audience->set($uid, $d['kind'], $d['id'], $d['rings']);
        abort_if($problem !== null, 422, (string) $problem);

        return ['data' => $this->audience->describe($uid, $d['kind'], $d['id'])];
    }

    /** The profile fields of one person that the signed-in person may see. */
    public function person(Request $r, string $id)
    {
        abort_unless(Str::isUuid($id), 404);

        return ['data' => $this->audience->profile((string) $r->user()->id, $id)];
    }

    /** An audience is read and set from the person's own sign-in, never from a shared display that is locked or with a guest. */
    private function ownDevice(Request $r): void
    {
        abort_if(DisplaySession::mode($r) !== null, 403, __('Do this from your own device.'));
    }
}
