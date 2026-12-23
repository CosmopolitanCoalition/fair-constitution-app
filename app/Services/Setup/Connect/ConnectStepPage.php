<?php

namespace App\Services\Setup\Connect;

use App\Models\User;
use App\Services\Assistant\NodeAssistant;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupRecipes;
use App\Services\Setup\Steps\BaseStepPage;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V2, lane connect (W-0781, W-0778): what the step handlers of stages 5 to 7 share.
 *
 * The card parts of the Connect step (S5.2, S5.3, S5.4, S7.2, S7.3) all render the connected
 * services page (Personal/Services) with a part. The cards are the recipes of that part, filtered
 * (operator-only cards for the owner only, Bluesky never in the flow) and ordered by the help tiles
 * the person chose in S1.5 (SetupRecipes::arrange). A saved card names its owner.
 */
abstract class ConnectStepPage extends BaseStepPage
{
    /** The component of the card parts. */
    public const SERVICES = 'Personal/Services';

    /** The component of the parts that have no page of their own (screen, defaults, box defaults, routine). */
    public const STEP_PAGE = 'Setup/Steps/ConnectStep';

    /** True for the box owner on their own signed-in session. */
    protected function owner(Request $request): bool
    {
        return DisplaySession::operator($request);
    }

    /** True when the context is the owner's (the rehearsal reads the variant). */
    protected function sampleOwner(array $ctx): bool
    {
        return ($ctx['role'] ?? null) === 'owner';
    }

    /** The props of one card part for the signed-in person. */
    protected function cardProps(Request $request, array $ctx, string $page, array $extra = []): array
    {
        $user = $request->user();
        $owner = $this->owner($request);
        $uid = $user === null ? '' : (string) $user->id;
        $name = $user === null ? '' : (string) ($user->display_name ?? $user->name);
        $tiles = SetupRecipes::tilesOf($user?->id === null ? null : (string) $user->id);
        $arranged = SetupRecipes::arrange('services', $page, $tiles, $owner);
        $node = SetupRecipes::arrange('node', $page, [], $owner);

        return [
            'part' => $page,
            'providers' => $uid === '' ? [] : Integrations::cards($uid, $name, array_merge($arranged['shown'], $arranged['more'])),
            'groups' => ConnectorTemplates::groups(),
            'secrets' => $uid === '' ? [] : rescue(fn () => app(CredentialAccess::class)->usableBy($uid)->values()->all(), [], false),
            'arranged' => $arranged,
            'node_cards' => $node['shown'],
            'tiles' => $tiles,
            'is_owner' => $owner,
            'me' => ['id' => $uid, 'name' => $name],
            'extra' => $extra,
        ];
    }

    /** The same shape with sample values and no database read. */
    protected function sampleCardProps(array $ctx, string $page, array $extra = []): array
    {
        $owner = $this->sampleOwner($ctx);
        $tiles = ['calendar_mail', 'home_devices'];
        $arranged = SetupRecipes::arrange('services', $page, $tiles, $owner);
        $node = SetupRecipes::arrange('node', $page, [], $owner);

        return [
            'part' => $page,
            'providers' => Integrations::cards('sample', 'Sam', array_merge($arranged['shown'], $arranged['more']), collect()),
            'groups' => ConnectorTemplates::groups(),
            'secrets' => [],
            'arranged' => $arranged,
            'node_cards' => $node['shown'],
            'tiles' => $tiles,
            'is_owner' => $owner,
            'me' => ['id' => 'sample', 'name' => 'Sam'],
            'extra' => $extra,
        ];
    }

    /** The answer of a card part: the cards save on their own form, so the step records only that the person went through it. */
    protected function cardSave(Request $request, string $page): array
    {
        $count = $this->savedCount($request->user(), $page);

        return ['next' => null, 'summary' => $count > 0 ? __(':count connected', ['count' => $count]) : null, 'reload' => false];
    }

    /** How many of the part's services this person saved. */
    protected function savedCount(?User $user, string $page): int
    {
        if ($user === null) {
            return 0;
        }
        $ids = [];
        foreach (SetupRecipes::data()['services'] as $id => $recipe) {
            if (($recipe['page'] ?? null) === $page) {
                $ids[] = (string) $id;
            }
        }

        return (int) rescue(function () use ($user, $ids) {
            if ($ids === [] || ! Schema::hasTable('user_integrations')) {
                return 0;
            }
            $count = 0;
            foreach (DB::table('user_integrations')->where('user_id', (string) $user->id)->pluck('provider') as $provider) {
                if (in_array(Integrations::base((string) $provider), $ids, true)) {
                    $count++;
                }
            }

            return $count;
        }, 0, false);
    }

    /** The probe of a card part: done when the person saved one of its services, else the stored row decides. */
    protected function cardProbe(?User $user, string $page): ?string
    {
        return $this->savedCount($user, $page) > 0 ? 'done' : null;
    }

    /** True when the owner shares an assistant model with every person on this box. */
    protected function assistantShared(): bool
    {
        return (bool) rescue(fn () => app(NodeAssistant::class)->shared(), false, false);
    }
}
