<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Relationships\RelationshipBook;
use App\Support\RealPeople;
use App\Support\RegistrationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF11: the services of the add-person guide (resources/flows/add-person.json).
 *
 *   people.box     (read) who may make an account on this box, in words: the registration mode the
 *                  People page shows (RegistrationGate). The owner also hears how many people have an
 *                  account; the People page shows that list to the owner only.
 *   people.invite  invites a person by name and email through RelationshipBook::invite, the call of
 *                  the Relationships page (RelationshipsController::invite). A person with no account
 *                  gets a one-time invite link; a person who has one gets a request to link.
 *   people.page    (read) the hand-over: the invite link waits on the People page for the owner of
 *                  the box (lane P1, the page that adds a person), and on the Relationships page for
 *                  any other person. This read says whether a link for that email is open and until
 *                  when. It never gives the link: the link is the key to the new account, so it shows
 *                  on those pages only.
 *
 * The box sends no mail. The person who invites passes the link on.
 */
final class PeopleGuide
{
    public const PAGE = '/settings/relationships';

    /** Lane P1: the owner adds people on the People page, with the same call. */
    public const OWNER_PAGE = '/node/people';

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'people.box' => $this->box($holder),
            'people.invite' => $this->invite($holder, $payload),
            'people.page' => $this->page($holder, $payload),
        };
    }

    private function box(FlowHolder $holder): array
    {
        $mode = RegistrationGate::mode();
        $words = match ($mode) {
            'closed' => __('This box takes no new accounts by itself. The owner makes each account.'),
            'invite' => __('This box takes new accounts by invite. A new person opens their invite link first.'),
            default => __('Anyone who reaches this box may make an account. An invite link also works.'),
        };
        if (BoxOwner::is($holder)) {
            $n = RealPeople::query()->count();
            $words .= ' '.trans_choice('{1} One person has an account here: you.|[0,*] :count people have an account here.', $n, ['count' => $n]);
        }

        return ['status' => 'read', 'mode' => $mode, 'words' => $words];
    }

    private function invite(FlowHolder $holder, array $p): array
    {
        $email = mb_strtolower(trim((string) ($p['email'] ?? '')));
        $name = trim((string) ($p['name'] ?? ''));
        $known = $email !== '' && RealPeople::byEmail($email) !== null;
        $problem = app(RelationshipBook::class)->invite($holder->user, $email, null, $name);
        if ($problem !== null) {
            return ['status' => 'refused', 'reason' => $problem];
        }

        return ['status' => 'accepted', 'known' => $known, 'words' => $known
            ? __('That person already has an account on this box. They got a request to link with you.')
            : (BoxOwner::is($holder) ? __('The invite link is ready on the People page.') : __('The invite link is ready on the Relationships page.'))];
    }

    private function page(FlowHolder $holder, array $p): array
    {
        $email = mb_strtolower(trim((string) ($p['answers']['who']['email'] ?? '')));
        $owner = BoxOwner::is($holder);
        $out = ['status' => 'read', 'page' => $owner ? self::OWNER_PAGE : self::PAGE];
        $pageName = $owner ? __('the People page') : __('the Relationships page');
        $link = $email !== '' && Schema::hasTable('relationship_invites')
            ? DB::table('relationship_invites')->where('inviter_user_id', (string) $holder->userId())->where('email', $email)
                ->where('status', 'pending')->where('expires_at', '>', now())->orderByDesc('created_at')->first(['name', 'expires_at'])
            : null;
        if ($link !== null) {
            return $out + ['done' => true, 'words' => __('The invite link for :name is ready. It works until :expires_at. Open :page_name, copy the link, and send it to them yourself.', ['name' => $link->name, 'expires_at' => substr((string) $link->expires_at, 0, 10), 'page_name' => $pageName])];
        }
        if ($email !== '' && RealPeople::byEmail($email) !== null) {
            return $out + ['done' => true, 'words' => __('That person already has an account. Your request to link waits on their Relationships page.')];
        }

        return $out + ['done' => false, 'words' => __('No invite link is open for that email. You can make one on :page_name.', ['page_name' => $pageName])];
    }
}
