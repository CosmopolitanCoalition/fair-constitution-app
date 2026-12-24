<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupCheck;
use App\Services\Integrations\SetupRecipes;
use App\Support\CredentialTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
            'last_status' => $r['reason'] === 'no_test' ? null : ($r['ok'] ? 'ok' : 'failed'), 'last_message' => \App\Services\Integrations\ProviderWords::cut($r['message']), 'last_checked_at' => now(),
        ]);

        return response()->json($r);
    }

    /** The guided setup of a service of the node. The steps and words live in the page. */
    public function nodePage(Request $request, string $recipe)
    {
        abort_unless(SetupRecipes::node($recipe) !== null, 404);
        // A mailbox has the same guide as the connected services. ?mailbox= names the stored password it works on.
        $kept = $request->query('mailbox');
        $kept = is_string($kept) && Str::isUuid($kept) ? $kept : null;

        return Inertia::render('Personal/ServiceSetup', [
            'family' => 'node',
            'recipe' => $recipe,
            'provider' => null,
            'secrets' => [],
            'operator' => (bool) $request->user()->is_operator,
            'mailboxes' => $this->mailboxes((string) $request->user()->id, $recipe),
            'guide' => app(ConnectGuideDesk::class)->forMailbox($request->user(), $recipe, $kept),
        ]);
    }

    public function nodeCheck(Request $request, string $recipe, SetupCheck $check): JsonResponse
    {
        abort_unless(SetupRecipes::node($recipe) !== null, 404);
        $d = $request->validate(['secret_id' => 'nullable|string|max:40']);

        $r = $check->node((string) $request->user()->id, (bool) $request->user()->is_operator, $recipe, $d);
        if (! $r['ok'] && ($guide = ConnectGuides::find($recipe)) !== null) {
            $r['fix'] = ConnectGuides::fix($guide, $r['message']);
        }

        return response()->json($r);
    }

    /**
     * The values step of a mailbox guide. The password goes into the person's vault with the server, the port and the user
     * name, by the one form that stores a credential (ConnectionsController::storeSecret). With "secret_id" the values of
     * that stored password change. The password is needed again when the server changes, so it never goes to a new address.
     */
    public function saveMailbox(Request $request, string $recipe, CredentialAccess $access): JsonResponse
    {
        $d = $request->validate(['config' => 'present|array|max:12', 'secret_id' => 'nullable|uuid', 'secret_value' => 'nullable|string|max:1000']);
        $type = CredentialTypes::find(ConnectGuideDesk::MAILBOXES[$recipe]);
        $details = CredentialTypes::details($type, $d['config']);
        abort_if(is_string($details), 422, is_string($details) ? $details : '');
        abort_if(isset($details['port']) && (! ctype_digit($details['port']) || (int) $details['port'] < 1 || (int) $details['port'] > 65535), 422, __('The port must be a number from 1 to 65535.'));
        $uid = (string) $request->user()->id;
        $row = empty($d['secret_id']) ? null : DB::table('user_secrets')->where('id', $d['secret_id'])->where('user_id', $uid)->where('credential_type', $type['id'])->first();
        $row = $row !== null && $access->manages($uid, $row) ? $row : null;
        $value = trim((string) ($d['secret_value'] ?? ''));
        $old = $row === null ? [] : (json_decode((string) ($row->details ?? ''), true) ?: []);
        $name = $row !== null ? (string) $row->name : self::freeName($uid, $details, $type['id']);
        if ($value === '') {
            abort_if($row === null || strcasecmp((string) ($old['host'] ?? ''), $details['host']) !== 0, 422, __('Enter the password. A new mail server needs it again.'));
            DB::table('user_secrets')->where('id', $row->id)->update(['details' => json_encode($details), 'updated_at' => now()]);
            $access->log($row, $uid, 'replace', 'ok');
        } else {
            $request->merge(['name' => $name, 'provider' => null, 'type' => $type['id'], 'details' => $details, 'value' => $value, 'organization_id' => null]);
            app(ConnectionsController::class)->storeSecret($request, $access);
        }
        $id = (string) DB::table('user_secrets')->where('user_id', $uid)->where('name', $name)->value('id');
        // The name this page gave follows a corrected user name. A name the person chose stays.
        $new = self::mailboxName($details['username'], $type['id']);
        if ($name !== $new && $name === self::mailboxName((string) ($old['username'] ?? ''), $type['id']) && ! DB::table('user_secrets')->where('user_id', $uid)->where('name', $new)->exists()) {
            DB::table('user_secrets')->where('id', $id)->update(['name' => $new]);
        }

        return response()->json(['id' => $id]);
    }

    private static function mailboxName(string $user, string $type): string
    {
        return mb_substr($user, 0, 70).' · '.strtoupper($type);
    }

    /**
     * The name of a new mailbox. The same user name on the same server is the same mailbox, so its password is replaced.
     * The same user name on another server is another mailbox: its name has the server in it, and nothing is overwritten.
     */
    private static function freeName(string $uid, array $details, string $type): string
    {
        $long = mb_substr($details['username'], 0, 30).' · '.mb_substr($details['host'], 0, 34).' · '.strtoupper($type);
        foreach ([self::mailboxName($details['username'], $type), $long, ...array_map(fn ($n) => $long.' '.$n, range(2, 9))] as $name) {
            $kept = DB::table('user_secrets')->where('user_id', $uid)->where('name', $name)->first();
            if ($kept === null) {
                return $name;
            }
            $has = json_decode((string) ($kept->details ?? ''), true) ?: [];
            if ($kept->credential_type === $type && $kept->owner_type === 'user' && $kept->owner_id === $uid
                && strcasecmp((string) ($has['host'] ?? ''), $details['host']) === 0 && strcasecmp((string) ($has['username'] ?? ''), $details['username']) === 0) {
                return $name;
            }
        }
        abort(422, __('Too many stored secrets.'));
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
