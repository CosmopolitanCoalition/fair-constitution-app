<?php

namespace App\Http\Controllers\Civic;

use App\Http\Controllers\Controller;
use App\Models\Jurisdiction;
use App\Support\GovernorNomineeDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * GET /nominations/{jurisdiction}/people?nominee_q=… — the people search a
 * nomination form uses in place of a typed account id.
 *
 * Read only. Signed-in only and rate-limited (routes/web.php). It reuses the
 * nominee directory the court and board pages already show
 * (GovernorNomineeDirectory): public names and @handles of people with an
 * active residency in the jurisdiction. It never returns an email, a legal
 * name hidden behind a public one, or a location finer than the jurisdiction
 * that was asked about. The form's server action still checks eligibility.
 */
final class NomineeSearchController extends Controller
{
    public function __invoke(Request $request, Jurisdiction $jurisdiction, GovernorNomineeDirectory $directory): JsonResponse
    {
        $query = trim((string) $request->query('nominee_q', ''));
        // A pasted profile reference is looked up exactly; text is a name prefix.
        $request->query->set('nominee_by', Str::isUuid($query) ? 'reference' : 'name');

        $page = $directory->page(
            $request,
            'nomination:'.$jurisdiction->id,
            (string) $jurisdiction->id,
            '/nominations/'.$jurisdiction->id.'/people',
        );

        return response()->json([
            'searched' => $page['searched'],
            'place' => $jurisdiction->name,
            'people' => array_map(fn (array $person) => [
                'id' => $person['id'],
                'name' => $person['name'],
                'handle' => $person['public_handle'] ?? null,
                // Every match holds an active residency here; this is the level that matters.
                'place' => $jurisdiction->name,
            ], $page['candidates']),
            'more' => $page['next'] !== null,
        ]);
    }
}
