<?php

namespace App\Services\Assistant;

use App\Services\Texts\NoTextProvider;
use App\Services\Texts\TextProvider;
use Illuminate\Support\Facades\DB;

/**
 * Spoken text message commands: "text Ann saying I am on my way" and "read my texts".
 * The words go through the one TextProvider door. With no adapter bound, every command gets the
 * plain answer that texts are not set up. With an adapter, a dictated text is held for the
 * person's own button press. Nothing is sent from here.
 */
class SpokenTexts
{
    /** What to say back, or null when the words are not a text command. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t): ?string
    {
        $to = '';
        $body = '';
        $read = false;
        if (preg_match('/^(?:send )?(?:a )?text(?: message)? (?:to )?(.+?) (?:saying|that says|and say|to say) (.+)$/', $t, $m)) {
            [$to, $body] = [trim($m[1]), trim($m[2])];
        } elseif (preg_match('/^(?:send|write) (?:a )?text(?: message)?(?: to (.+))?$/', $t, $m)) {
            $to = trim($m[1] ?? '');
        } elseif (preg_match('/^(?:read|check)(?: me)?(?: my| the)?(?: new| unread)? (?:texts|text messages)$/', $t)) {
            $read = true;
        } else {
            return null;
        }
        $provider = app()->bound(TextProvider::class) ? app(TextProvider::class) : new NoTextProvider;
        if (! $provider->ready($uid)) {
            return __(NoTextProvider::NOT_SET_UP);
        }
        if ($read) {
            // Reading goes on to the texts page and the assistant. This class only dictates.
            return null;
        }
        if ($to === '') {
            return __('Who is the text for? Say text, then the name, then saying, then your words.');
        }
        // The name is looked up in the person's contacts, so the assistant permission check decides first.
        if (($no = app(AssistantAccess::class)->refusal($uid, 'contacts')) !== null) {
            return $no;
        }
        $found = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')->whereNotNull('phone')->where('contact_class', '!=', 'blocked')
            ->whereRaw('lower(name) like ?', ['%'.addcslashes($to, '%_\\').'%'])
            // Lane locked-assistant (W-0608): a locked contact is not found by a spoken command.
            ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'contact'))->orderBy('name')->limit(4)->get(['name', 'phone']);
        if ($found->isEmpty()) {
            return __('I do not have a number for :to.', ['to' => $to]);
        }
        if ($found->count() > 1) {
            return __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->implode(', ')]);
        }
        if ($body === '') {
            return __('What should the text say? Say text :name saying, then your words.', ['name' => $found[0]->name]);
        }

        return $provider->hold($uid, (string) $found[0]->phone, (string) $found[0]->name, mb_substr(ucfirst($body), 0, 1600));
    }
}
