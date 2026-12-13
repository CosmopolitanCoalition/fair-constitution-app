<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Address\AddressBook;
use App\Services\Credentials\DomainAssets;
use App\Services\Node\ReachDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W-0495 and W-0498 - the "Addresses and domains" page.
 *
 * Every signed-in person reads the page. A person adds addresses for themselves. Only the person
 * who acts for a holder (the head of a household, the agent of an organization, the node operator
 * for the community) adds, checks, grants or removes its domains and certificates. Each write
 * answers with the whole page data again. No answer holds a private key.
 */
class DomainsController extends Controller
{
    public function __construct(
        private readonly DomainAssets $domains,
        private readonly AddressBook $book,
        private readonly ReachDocument $reach,
    ) {}

    public function show(Request $request): Response
    {
        return Inertia::render('Personal/Domains', ['view' => $this->view($request)]);
    }

    public function list(Request $request): JsonResponse
    {
        return response()->json($this->view($request));
    }

    // ── Addresses ────────────────────────────────────────────────────────────────────────────

    public function claimAddress(Request $request): JsonResponse
    {
        $d = $request->validate([
            'owner_type' => 'required|string|in:'.implode(',', AddressBook::OWNER_TYPES), 'owner_id' => 'required|uuid',
            'name' => 'required|string|max:63', 'sub' => 'nullable|string|max:63', 'zone' => 'required|string|max:255',
        ]);

        return $this->done($request, $this->book->claim($request->user(), $d['owner_type'], $d['owner_id'], $d['name'], $d['sub'] ?? null, $d['zone']));
    }

    public function releaseAddress(Request $request, string $id): JsonResponse
    {
        return $this->done($request, $this->book->release($request->user(), $id));
    }

    public function alias(Request $request): JsonResponse
    {
        $d = $request->validate([
            'owner_type' => 'required|string|in:'.implode(',', AddressBook::OWNER_TYPES), 'owner_id' => 'required|uuid', 'alias' => 'nullable|string|max:63',
        ]);

        return $this->done($request, $this->book->setAlias($request->user(), $d['owner_type'], $d['owner_id'], $d['alias'] ?? null));
    }

    /** Answers an address text: its forms, the kind of its holder, and the boxes that can serve it. */
    public function find(Request $request): JsonResponse
    {
        $d = $request->validate(['address' => 'required|string|max:320', 'store' => ['nullable', 'string', 'regex:/^[a-z0-9_]{1,40}$/']]);
        try {
            $found = $this->book->resolve($d['address'], $d['store'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        // The page shows who holds the address by kind and name. The id of the holder stays on the node.
        if ($found['owner'] !== null) {
            unset($found['owner']['id']);
        }

        return response()->json($found);
    }

    // ── Domains and certificates ─────────────────────────────────────────────────────────────

    public function addDomain(Request $request): JsonResponse
    {
        $d = $request->validate([
            'owner_type' => 'required|string|in:user,household,organization,community', 'owner_id' => 'required|uuid',
            'name' => 'required|string|max:253', 'renews_at' => 'nullable|date',
        ]);

        return $this->done($request, $this->domains->add($request->user(), $d['owner_type'], $d['owner_id'], $d['name'], $d['renews_at'] ?? null));
    }

    public function renewal(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['renews_at' => 'nullable|date']);

        return $this->done($request, $this->domains->setRenewal($request->user(), $id, $d['renews_at'] ?? null));
    }

    /** One lookup of the domain's record. The answer says in plain words what was found. */
    public function verify(Request $request, string $id): JsonResponse
    {
        $result = $this->domains->verify($request->user(), $id);

        if ($result['result'] === 'refused') {
            return response()->json(['message' => $result['message']], 422);
        }

        return response()->json($this->view($request) + ['checked' => $result]);
    }

    public function grantBox(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['server_id' => 'required|uuid', 'days' => 'nullable|integer|min:1|max:3650']);

        return $this->done($request, $this->domains->grantBox($request->user(), $id, $d['server_id'], isset($d['days']) ? (int) $d['days'] : null));
    }

    public function revokeBox(Request $request, string $id, string $grantId): JsonResponse
    {
        return $this->done($request, $this->domains->revokeBox($request->user(), $id, $grantId));
    }

    public function removeDomain(Request $request, string $id): JsonResponse
    {
        return $this->done($request, $this->domains->remove($request->user(), $id));
    }

    /** Asks for a certificate. With a certificate and its key in the request, keeps that one. */
    public function certificate(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['certificate' => 'nullable|string|max:40000|required_with:private_key', 'private_key' => 'nullable|string|max:20000|required_with:certificate']);
        $error = isset($d['certificate'], $d['private_key'])
            ? $this->domains->importCertificate($request->user(), $id, $d['certificate'], $d['private_key'])
            : $this->domains->requestCertificate($request->user(), $id);

        return $this->done($request, $error);
    }

    public function removeCertificate(Request $request, string $id): JsonResponse
    {
        return $this->done($request, $this->domains->removeCertificate($request->user(), $id));
    }

    /** The page data after a write, or the refusal in plain words. */
    private function done(Request $request, ?string $error): JsonResponse
    {
        return $error === null ? response()->json($this->view($request)) : response()->json(['message' => $error], 422);
    }

    /** @return array<string, mixed> */
    private function view(Request $request): array
    {
        $user = $request->user();

        return [
            'ready' => $this->domains->ready() && $this->book->ready(),
            'tree' => $this->reach->treeName(),
            'root' => $this->book->roots()[0] ?? null,
            'soon_days' => DomainAssets::SOON_DAYS,
            'owners' => $this->domains->ready() ? $this->domains->owners($user) : [],
            'boxes' => $this->domains->boxes(),
            'domains' => $this->domains->list($user),
            'zones' => $this->book->zones($user),
            'addresses' => $this->book->mine($user),
            'identities' => $this->book->identities($user),
        ];
    }
}
