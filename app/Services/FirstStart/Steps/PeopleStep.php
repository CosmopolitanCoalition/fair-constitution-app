<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\FirstStart\FirstStartUses;
use App\Services\Household\HomeHousehold;
use App\Services\Household\Households;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Lane S5, step "people" (Bring in people). Optional. Shows for household or organization answers.
 *
 * Household: the person's household (HomeHousehold::ensure). A person who has an account on this box
 * is invited by email (Households::invite, which sends the in-app and phone notice through
 * AppNotificationService::householdInvite). A person with no account gets a one-time invite link
 * (Households::linkInvite); the screen shows the link to pass on. Both keep every check of the
 * household page (only the head invites, the household rules).
 * Organization: the person's organizations are listed with their page, where its people are invited.
 * An organization started later in this flow is listed there too.
 */
class PeopleStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        if (! $ctx->hasPerson()) {
            return ['signed_in' => false, 'household' => null, 'organizations' => [], 'uses' => []];
        }
        $uid = (string) $ctx->userId();
        $household = null;
        $home = rescue(fn () => app(HomeHousehold::class)->ensure($uid), null, false);
        if ($home !== null) {
            $view = rescue(fn () => app(Households::class)->view($uid), null, false);
            $row = collect($view['households'] ?? [])->firstWhere('id', (string) $home->id);
            $household = ['id' => (string) $home->id, 'name' => (string) $home->name,
                'members' => $row['members'] ?? [], 'link_invites' => $row['link_invites'] ?? [], 'my_role' => $row['my_role'] ?? null];
        }

        return ['signed_in' => true, 'household' => $household, 'organizations' => $this->organizations($uid), 'uses' => FirstStartUses::stored()];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(['adult', 'child', 'guest'])],
        ];
    }

    /**
     * Invites one person to the household. An account on this box is invited by email; else a link
     * is made. The answer keeps the count and the names, never the emails.
     */
    public function apply(FirstStartContext $ctx, array $values): array
    {
        if (! $ctx->hasPerson()) {
            throw new HttpResponseException(response()->json(['message' => __('Sign in first.')], 403));
        }
        $uid = (string) $ctx->userId();
        $home = app(HomeHousehold::class)->ensure($uid);
        $households = app(Households::class);
        $email = trim((string) $values['email']);
        $hasAccount = \App\Support\RealPeople::byEmail($email) !== null;
        $how = $hasAccount ? 'account' : 'link';
        $problem = $hasAccount
            ? $households->invite($uid, (string) $home->id, $email, (string) $values['role'], null)
            : $households->linkInvite($uid, (string) $home->id, trim((string) $values['name']), $email, (string) $values['role'], null, false, Households::LINK_DAYS);
        if ($problem !== null) {
            throw new HttpResponseException(response()->json(['message' => __($problem)], 422));
        }
        $before = (array) (app(\App\Services\FirstStart\FirstStart::class)->run($ctx)['answers']['people']['invited'] ?? []);
        $before[] = ['name' => mb_substr(trim((string) $values['name']), 0, 120), 'how' => $how];

        return ['invited' => array_slice($before, -50)];
    }

    /** @return list<array{id: string, name: string, href: string}> */
    private function organizations(string $uid): array
    {
        try {
            if (! Schema::hasTable('organizations')) {
                return [];
            }

            return DB::table('organizations')->where('agent_user_id', $uid)->where('status', '!=', 'dissolved')
                ->when(Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->where('type', '!=', 'household')->orderBy('name')->limit(20)->get(['id', 'name'])
                ->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name, 'href' => '/organizations/'.$o->id])->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
