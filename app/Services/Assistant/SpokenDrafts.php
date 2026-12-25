<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Mailboxes\MailDrafts;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * W-0568: "read my mail draft", "change my mail draft to ..." and "delete my mail draft", spoken or typed.
 *
 * Each acts on the newest mail that was not approved yet, and names it. A change and a delete wait for a
 * yes. A changed mail waits for the approval on the screen again. Nothing is sent from here.
 */
class SpokenDrafts
{
    private const WAIT = 120;

    /** What to say back, or null when the words are not about a mail draft. */
    public function handle(string $uid, string $t, string $raw): ?string
    {
        $lex = CommandWords::current();
        $key = 'jarvis:draft:'.$uid;
        $asked = Cache::get($key);
        if ($asked) {
            $yes = $lex->is('confirm_yes', $t);
            if ($yes || $lex->is('confirm_no', $t)) {
                Cache::forget($key);

                return $yes ? $this->refused($uid) ?? $this->act($uid, $asked) : __('Your mail draft stays as it is.');
            }
        }
        $words = $lex->match('mail_draft_change', trim($raw), raw: true)['value'] ?? null;
        $act = match (true) {
            $words !== null => 'change',
            $lex->is('mail_draft_delete', $t) => 'delete',
            $lex->is('mail_draft_read', $t) => 'read',
            default => null,
        };
        if ($act === null) {
            return null;
        }
        if (($no = $this->refused($uid)) !== null) {
            return $no;
        }
        $draft = $this->newest($uid);
        if ($draft === null) {
            return __('You have no mail draft that waits for you.');
        }
        $facts = ['subject' => $draft->subject, 'to' => ReaderLanguage::list(self::to($draft))];
        if ($act === 'read') {
            return __('Your mail to :to about :subject says: :words', $facts + ['words' => mb_substr((string) $draft->body, 0, 1500)]);
        }
        if ($act === 'change' && app(MailDrafts::class)->linked($uid, (string) $draft->id) !== null) {
            return __('This mail belongs to a conversation. Change it on the mail page.');
        }
        // One question is open at a time, so a yes never answers an older one.
        Cache::forget('jarvis:confirm:'.$uid);
        Cache::put($key, ['act' => $act, 'id' => (string) $draft->id, 'body' => mb_substr(trim((string) $words), 0, 5000)], self::WAIT);

        return $act === 'delete' ? __('Delete your mail to :to about :subject for good? Say yes or no.', $facts)
            : __('Your mail to :to about :subject would say: :words. Say yes or no.', $facts + ['words' => rtrim(trim((string) $words), '.')]);
    }

    /** @param  array{act: string, id: string, body: string}  $asked */
    private function act(string $uid, array $asked): string
    {
        $drafts = app(MailDrafts::class);
        $done = $asked['act'] === 'delete' ? $drafts->delete($uid, $asked['id']) : $drafts->change($uid, $asked['id'], ['body' => $asked['body']]);
        if (! $done) {
            return __('This mail is already on its way. It cannot be changed any more.');
        }

        return $asked['act'] === 'delete' ? __('Your mail draft is deleted.') : __('Your mail draft is changed. It is sent only after you approve it on the screen.');
    }

    private function refused(string $uid): ?string
    {
        return app(AssistantAccess::class)->refusal($uid, 'inbox');
    }

    /** The newest mail that waits for the person. A mail to a contact in the locked area is passed over. */
    private function newest(string $uid): ?object
    {
        $rows = DB::table('mail_drafts')->where('user_id', $uid)->whereIn('status', ['draft', 'pending'])->orderByDesc('updated_at')->orderByDesc('id')->limit(20)->get();
        $all = $rows->flatMap(fn ($d) => self::to($d))->unique()->values()->all();
        $cards = fn () => DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')->whereIn(DB::raw('lower(email)'), $all);
        if ($all === []) {
            return $rows->first();
        }
        $open = $cards()->tap(fn ($q) => app(LockedAnswers::class)->filter($q, $uid, 'contact'))->pluck('id');
        $locked = $cards()->whereNotIn('id', $open)->pluck('email')->map(fn ($e) => mb_strtolower((string) $e))->all();

        return $rows->first(fn ($d) => array_intersect(self::to($d), $locked) === []);
    }

    /** @return list<string> */
    private static function to(object $draft): array
    {
        return array_map(fn ($a) => mb_strtolower((string) $a), array_values((array) json_decode((string) $draft->to_addresses, true)));
    }
}
