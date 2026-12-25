<?php

namespace App\Http\Controllers\ProfileCard;

use App\Http\Controllers\Controller;
use App\Services\OpenSocial\OpenSocial;
use App\Services\OpenSocial\SocialWire;
use App\Services\ProfileCard\ProfileCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane profile-card (W-0679): GET /.well-known/webfinger?resource=acct:<person>@<node>.
 *
 * Answers in the standard form (RFC 7033) with links to the person's profile page and profile
 * card. Only a person who chose to be findable is answered. An unknown person and a person who
 * did not choose it get the same 404, so the answer never tells them apart. The route is open to
 * everyone and has its own rate limit.
 */
class WebFingerController extends Controller
{
    public function __construct(private readonly ProfileCard $card) {}

    public function show(Request $r): JsonResponse
    {
        $resource = $r->query('resource');
        if (! is_string($resource) || trim($resource) === '') {
            return response()->json(['error' => __('Give a resource, for example acct:name@box.')], 400, ['Access-Control-Allow-Origin' => '*']);
        }
        $hosts = array_values(array_filter([$r->getHost(), (string) parse_url((string) config('app.url', ''), PHP_URL_HOST)]));
        $userId = $this->card->findable($resource, $hosts);
        // W-1114: an open profile answers to its own name. Outside servers find it here before they follow it.
        $open = OpenSocial::named($resource);
        if ($open !== null) {
            return $this->open($r, $open, $userId !== null && $open->owner_type === 'user' && $userId === (string) $open->owner_id ? $userId : null);
        }
        if ($userId === null) {
            return response()->json(['error' => 'not_found'], 404, ['Access-Control-Allow-Origin' => '*']);
        }

        $profile = url('/people?who='.$userId);
        $cardUrl = ProfileCard::cardUrl($userId);
        $links = [
            ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => $profile],
            ['rel' => 'self', 'type' => 'application/json', 'href' => $cardUrl],
        ];

        return $this->answer($r, 'acct:'.strtolower(substr(trim($resource), 5)), [$cardUrl, $profile], $links);
    }

    /** The open profile, with the profile card beside it when the person is findable by the same name. */
    private function open(Request $r, object $open, ?string $userId): JsonResponse
    {
        $at = $open->base.'/ap/profiles/'.$open->id;
        $links = [['rel' => 'self', 'type' => SocialWire::TYPE, 'href' => $at], ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => $at]];
        if ($userId !== null) {
            $links[] = ['rel' => 'self', 'type' => 'application/json', 'href' => ProfileCard::cardUrl($userId)];
        }

        return $this->answer($r, 'acct:'.OpenSocial::nameAt($open), [$at, ...($userId !== null ? [ProfileCard::cardUrl($userId)] : [])], $links);
    }

    private function answer(Request $r, string $subject, array $aliases, array $links): JsonResponse
    {
        // A reader may ask for some link relations only.
        $rels = $r->query('rel');
        $rels = is_string($rels) ? [$rels] : (is_array($rels) ? array_filter($rels, 'is_string') : []);
        if ($rels !== []) {
            $links = array_values(array_filter($links, fn ($l) => in_array($l['rel'], $rels, true)));
        }

        return response()->json([
            'subject' => $subject,
            'aliases' => $aliases,
            'links' => $links,
        ], 200, ['Content-Type' => 'application/jrd+json', 'Access-Control-Allow-Origin' => '*'], JSON_UNESCAPED_SLASHES);
    }
}
