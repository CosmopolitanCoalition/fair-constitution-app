<?php

namespace App\Http\Middleware;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Support\BoardProvenance;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Write gate for the district map API (/api/legislatures/{legislature_id}/...).
 * A guest is refused. A signed-in person passes when they are the node operator, or hold their own
 * seat on the active election board of the legislature's jurisdiction (the same pair the map page
 * uses for can_draw). Read routes do not use this gate.
 */
class EnsureMapEditor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user !== null, 401, __('Sign in to change a district map.'));

        if (! $user->is_operator) {
            $jurisdictionId = DB::table('legislatures')
                ->where('id', (string) $request->route('legislature_id'))
                ->whereNull('deleted_at')
                ->value('jurisdiction_id');
            abort_unless($jurisdictionId !== null, 404);
            try {
                $board = BoardProvenance::boardForJurisdiction((string) $jurisdictionId, 'F-ELB-008');
                BoardProvenance::resolveMemberOnBoard($user, $board, 'F-ELB-008');
            } catch (ConstitutionalViolation) {
                abort(403, __('Only the election board or the node operator can change a district map.'));
            }
        }

        return $next($request);
    }
}
