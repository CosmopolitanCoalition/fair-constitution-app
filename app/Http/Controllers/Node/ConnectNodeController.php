<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Links\NodeConnect;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0614 - the "Connect to another node" section of the Links and peers page. Anyone signed in
 * reads the list. Only the owner of this node starts, confirms, refuses or sends again. The
 * service checks each action.
 */
class ConnectNodeController extends Controller
{
    public function __construct(private readonly NodeConnect $connect) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->connect->view(DisplaySession::operator($r)));
    }

    /** The owner switches on links to other nodes. */
    public function allow(Request $r): JsonResponse
    {
        return $this->answer($r, $this->connect->allow(DisplaySession::operator($r)));
    }

    /** The owner enters the address of another node. */
    public function start(Request $r): JsonResponse
    {
        $data = $r->validate(['address' => ['required', 'string', 'max:300']]);

        return $this->answer($r, $this->connect->start($r->user(), DisplaySession::operator($r), $data['address']));
    }

    /** The owner says the numbers match. */
    public function confirm(Request $r, string $id): JsonResponse
    {
        $own = (bool) ($r->validate(['own' => ['sometimes', 'boolean']])['own'] ?? false);
        $operator = DisplaySession::operator($r);
        $person = app(\App\Services\Satellite\OwnPerson::class);
        // The mark counts only on an approved link, so it is written first: the new box can ask at once.
        $marked = $own && $operator && $person->mark($r->user(), $id);
        $problem = $this->connect->confirm($r->user(), $operator, $id);
        if ($problem !== null && $marked) {
            $person->unmark($id);
        }

        return $this->answer($r, $problem);
    }

    /** The owner refuses, or says the numbers do not match. */
    public function refuse(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['mismatch' => ['nullable', 'boolean']]);

        return $this->answer($r, $this->connect->refuse(DisplaySession::operator($r), $id, (bool) ($data['mismatch'] ?? false)));
    }

    /** The owner sends the waiting message again, or asks the other node again. */
    public function resend(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->connect->resend(DisplaySession::operator($r), $id));
    }

    /** The fresh list after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error] + $this->connect->view(DisplaySession::operator($r)), 422)
            : response()->json($this->connect->view(DisplaySession::operator($r)));
    }
}
