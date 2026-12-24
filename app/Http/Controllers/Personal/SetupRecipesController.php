<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupCheck;
use App\Services\Integrations\SetupRecipes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * Lane setup-recipes (W-0561). The check step of the guided setup of a connected service, and the
 * guided setups of the services of the node itself. Anyone signed in reads every setup. Saving a
 * node setting and the tunnel check stay with the operator, on the pages that own them.
 */
class SetupRecipesController extends Controller
{
    /** The check step of a connected service. It records the result like the Test button does. */
    public function serviceCheck(Request $request, string $provider, SetupCheck $check): JsonResponse
    {
        abort_unless(Integrations::validKey($provider) && SetupRecipes::service($provider) !== null, 404);
        $uid = (string) $request->user()->id;
        $r = $check->service($uid, $provider);
        DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update([
            'last_status' => $r['reason'] === 'no_test' ? null : ($r['ok'] ? 'ok' : 'failed'), 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
        ]);

        return response()->json($r);
    }

    /** The guided setup of a service of the node. The steps and words live in the page. */
    public function nodePage(Request $request, string $recipe)
    {
        abort_unless(SetupRecipes::node($recipe) !== null, 404);

        return Inertia::render('Personal/ServiceSetup', [
            'family' => 'node',
            'recipe' => $recipe,
            'provider' => null,
            'secrets' => [],
            'operator' => (bool) $request->user()->is_operator,
            'mailboxes' => $this->mailboxes((string) $request->user()->id, $recipe),
        ]);
    }

    public function nodeCheck(Request $request, string $recipe, SetupCheck $check): JsonResponse
    {
        abort_unless(SetupRecipes::node($recipe) !== null, 404);
        $d = $request->validate(['secret_id' => 'nullable|string|max:40']);

        return response()->json($check->node((string) $request->user()->id, (bool) $request->user()->is_operator, $recipe, $d));
    }

    /**
     * The stored mailbox credentials the person may use, for the mailbox setups. Names only.
     *
     * @return list<array{id: string, name: string}>
     */
    private function mailboxes(string $uid, string $recipe): array
    {
        $type = ['mail_imap' => 'imap', 'mail_smtp' => 'smtp'][$recipe] ?? null;
        if ($type === null || ! Schema::hasTable('user_secrets') || ! Schema::hasColumn('user_secrets', 'credential_type')) {
            return [];
        }
        $ids = app(CredentialAccess::class)->usableBy($uid)->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        return DB::table('user_secrets')->whereIn('id', $ids)->where('credential_type', $type)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name])->values()->all();
    }
}
