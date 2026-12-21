<?php

namespace App\Http\Controllers\ProfileCard;

use App\Http\Controllers\Controller;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\ProfileCard\ContactExchange;
use App\Services\ProfileCard\LinkProofs;
use App\Services\ProfileCard\ProfileCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane profile-card (W-0679): the profile card of a person.
 *
 *   GET  /people/card?who=<person id>   open to everyone: the card as this reader sees it
 *   GET  /settings/profile-card         the owner's page: settings, links with proofs, exchanges
 *   and the owner's actions below it. Every action is checked in the services.
 */
class ProfileCardController extends Controller
{
    public function __construct(
        private readonly ProfileCard $card,
        private readonly LinkProofs $proofs,
        private readonly ContactExchange $exchange,
    ) {}

    /** The card of one person as the reader sees it. A reader who is not signed in sees the public links only. */
    public function card(Request $r): JsonResponse
    {
        $who = $r->query('who');
        $card = is_string($who) && Str::isUuid($who) ? $this->card->card($r->user() !== null ? (string) $r->user()->id : null, $who) : null;
        if ($card === null) {
            return response()->json(['error' => 'not_found'], 404, ['Access-Control-Allow-Origin' => '*']);
        }

        return response()->json($card, 200, ['Access-Control-Allow-Origin' => '*'], JSON_UNESCAPED_SLASHES);
    }

    /** W-1103: the picture of one person's account, for people who are signed in. */
    public function picture(Request $r, string $user, \App\Services\Account\AccountPictures $pictures): \Symfony\Component\HttpFoundation\Response
    {
        return $pictures->send($user);
    }

    /** W-1103: the person sets the picture of their own account. */
    public function setPicture(Request $r, \App\Services\Account\AccountPictures $pictures): JsonResponse
    {
        $r->validate(['file' => 'required|file']);
        try {
            return response()->json(['picture' => $pictures->set($r->user(), $r->file('file'))]);
        } catch (\App\Services\Sites\SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function removePicture(Request $r, \App\Services\Account\AccountPictures $pictures): JsonResponse
    {
        $pictures->remove($r->user());

        return response()->json(['picture' => null]);
    }

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/ProfileCard', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    public function saveSettings(Request $r): JsonResponse
    {
        $data = $r->validate([
            'findable' => ['sometimes', 'boolean'],
            'contact_mail' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'contact_chat' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->answer($r, $this->card->saveSettings($r->user(), $data));
    }

    public function addLink(Request $r): JsonResponse
    {
        [$problem] = $this->card->addLink($r->user(), $this->linkInput($r, true));

        return $this->answer($r, $problem);
    }

    public function updateLink(Request $r, string $id): JsonResponse
    {
        $data = $this->linkInput($r, false);
        if ($r->has('recheck')) {
            $data['recheck'] = $r->boolean('recheck');
        }

        return $this->answer($r, $this->card->updateLink($r->user(), $id, $data));
    }

    public function deleteLink(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->card->deleteLink($r->user(), $id));
    }

    /** The owner presses Check. The outside page is read by a queued job. */
    public function check(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->proofs->requestCheck($r->user(), $id));
    }

    public function ask(Request $r): JsonResponse
    {
        $data = $r->validate([
            'link_id' => ['required', 'uuid'],
            'kinds' => ['required', 'array', 'min:1', 'max:'.count(ProfileCard::handleKinds())],
            'kinds.*' => ['string', Rule::in(ProfileCard::handleKinds())],
        ]);

        return $this->answer($r, $this->exchange->ask($r->user(), $data['link_id'], $data['kinds']));
    }

    public function approve(Request $r, string $id): JsonResponse
    {
        $data = $r->validate([
            'kinds' => ['required', 'array', 'min:1', 'max:'.count(ProfileCard::handleKinds())],
            'kinds.*' => ['string', Rule::in(ProfileCard::handleKinds())],
        ]);

        return $this->answer($r, $this->exchange->approve($r->user(), $id, $data['kinds']));
    }

    public function decline(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->exchange->decline($r->user(), $id));
    }

    public function end(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->exchange->end($r->user(), $id));
    }

    // ── Internals ────────────────────────────────────────────────────────────────────────────

    /** Everything the owner's page shows. */
    private function state(Request $r): array
    {
        $user = $r->user();
        $uid = (string) $user->id;

        return [
            'ready' => $this->card->ready(),
            'settings' => $this->card->settings($user),
            'links' => $this->card->ownLinks($user),
            'kinds' => ProfileCard::LINK_KINDS,
            'audiences' => ProfileCard::AUDIENCES,
            'groups' => $this->groups($uid),
            'card_url' => ProfileCard::cardUrl($uid),
            'profile_url' => url('/people?who='.$uid),
            'exchange' => $this->exchange->view($user),
            'picture' => app(\App\Services\Account\AccountPictures::class)->url($uid), // W-1103
        ];
    }

    /** The households, organizations and circles the owner can open a link to. */
    private function groups(string $uid): array
    {
        $scopes = app()->bound(ScopeReader::class) ? app(ScopeReader::class) : app(LocalScopes::class);
        $list = fn (array $named) => array_map(fn ($id, $name) => ['id' => (string) $id, 'name' => (string) $name], array_keys($named), array_values($named));
        $circles = [];
        if (Schema::hasTable('feed_circles')) {
            $circles = DB::table('feed_circles')->where('owner_id', $uid)->whereNull('deleted_at')->orderBy('name')->limit(50)
                ->get(['id', 'name'])->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name])->all();
        }

        return ['households' => $list($scopes->households($uid, true)), 'organizations' => $list($scopes->organizations($uid)), 'circles' => $circles];
    }

    private function linkInput(Request $r, bool $create): array
    {
        $need = $create ? 'required' : 'sometimes';

        return $r->validate([
            'kind' => [$need, 'string', Rule::in(ProfileCard::LINK_KINDS)],
            'label' => [$need, 'string', 'max:80'],
            'address' => [$need, 'string', 'max:500'],
            'audience' => [$need, 'string', Rule::in(ProfileCard::AUDIENCES)],
            'audience_ref' => ['sometimes', 'nullable', 'uuid'],
        ]);
    }

    /** The fresh page state after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $problem): JsonResponse
    {
        return $problem !== null
            ? response()->json(['message' => $problem], 422)
            : response()->json($this->state($r));
    }
}
