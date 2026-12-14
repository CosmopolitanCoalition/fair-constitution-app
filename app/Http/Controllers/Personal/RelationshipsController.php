<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Relationships\RelationshipBook;
use App\Services\Relationships\Ties;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0492 - the Relationships page. Any signed-in person reads it. A person invites another person
 * and names the relationship, answers a tie someone asked for, renames their side of a tie, ends a
 * tie, and keeps their own list of words. A head of a household sets which words may not do which
 * household act. The agent of an organization names its members. The services decide who may act.
 */
class RelationshipsController extends Controller
{
    public function __construct(private readonly RelationshipBook $book, private readonly Ties $ties) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/Relationships', ['initial' => $this->book->view($r->user())]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->book->view($r->user()));
    }

    /** Invite a person by email and name the relationship. A person with no account gets a link. */
    public function invite(Request $r): JsonResponse
    {
        $d = $r->validate(['email' => 'required|string|max:255', 'word' => 'nullable|string|max:60', 'name' => 'nullable|string|max:120', 'days' => 'nullable|integer|min:1|max:30']);

        return $this->done($r, $this->book->invite($r->user(), $d['email'], $d['word'] ?? null, $d['name'] ?? null, (int) ($d['days'] ?? RelationshipBook::LINK_DAYS)));
    }

    public function addWord(Request $r): JsonResponse
    {
        $d = $r->validate(['word' => 'required|string|max:60']);

        return $this->done($r, $this->ties->addWord((string) $r->user()->id, $d['word']));
    }

    public function removeWord(Request $r): JsonResponse
    {
        $d = $r->validate(['word' => 'required|string|max:60']);
        $this->ties->removeWord((string) $r->user()->id, $d['word']);

        return $this->done($r, null);
    }

    public function answer(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['approve' => 'required|boolean', 'word' => 'nullable|string|max:60']);

        return $this->done($r, $this->book->answer($r->user(), $id, (bool) $d['approve'], $d['word'] ?? null));
    }

    public function withdraw(Request $r, string $id): JsonResponse
    {
        return $this->done($r, $this->book->withdraw($r->user(), $id));
    }

    /** Rename this person's side of a tie. An empty word removes it. */
    public function rename(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['word' => 'nullable|string|max:60']);

        return $this->done($r, $this->book->rename($r->user(), $id, $d['word'] ?? null));
    }

    public function end(Request $r, string $id): JsonResponse
    {
        return $this->done($r, $this->book->end($r->user(), $id));
    }

    public function cancelLink(Request $r, string $id): JsonResponse
    {
        return $this->done($r, $this->book->cancelLink($r->user(), $id));
    }

    /** A head of the household refuses an act to members named with a word, or takes that back. */
    public function householdRule(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['act' => ['required', Rule::in(Ties::ruleActs())], 'word' => 'required|string|max:60', 'refuse' => 'required|boolean']);

        return $this->done($r, $this->book->setHouseholdRule($r->user(), $id, $d['act'], $d['word'], (bool) $d['refuse']));
    }

    /** The agent of an organization names a member. */
    public function memberWord(Request $r, string $id, string $user): JsonResponse
    {
        $d = $r->validate(['word' => 'nullable|string|max:60']);

        return $this->done($r, $this->book->setMemberWord($r->user(), $id, $user, $d['word'] ?? null));
    }

    private function done(Request $r, ?string $problem): JsonResponse
    {
        return $problem !== null
            ? response()->json(['message' => $problem], 422)
            : response()->json($this->book->view($r->user()));
    }
}
