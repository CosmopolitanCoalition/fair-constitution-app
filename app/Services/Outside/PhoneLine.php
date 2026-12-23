<?php

namespace App\Services\Outside;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0622: a person's own telephone number (Twilio) for the assistant and the spoken commands.
 *
 *   "Call Ann"                 the person's device rings, then Ann's (VoiceCommands asks first).
 *   "Forward my calls to Ann"  the next incoming call goes to that number, after a yes.
 *   "Send my calls to voicemail"
 *   "Stop forwarding my calls" the calls ring the person's devices again. Rules with days or hours stay.
 *   "Who called me"            the newest calls the person missed.
 *
 * A call and a text go through OutsideThreads, so each one shows in the one list of conversations.
 */
class PhoneLine
{
    /** The most missed calls one answer names. */
    private const NAMED = 3;

    public function __construct(
        private readonly OutsideThreads $threads,
        private readonly TwilioChannel $twilio,
        private readonly TelephoneRoutes $routes,
        private readonly Integrations $integrations,
    ) {}

    /** @return list<object> the person's Twilio numbers that are on and set up */
    public function lines(string $uid): array
    {
        if (! Schema::hasTable('outside_channels')) {
            return [];
        }

        return DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'telephone')->where('enabled', true)->orderBy('created_at')->limit(10)->get()
            ->filter(fn ($c) => TwilioChannel::is($c) && $this->twilio->describe($c)['ready'])->values()->all();
    }

    public function ready(string $uid): bool
    {
        return $this->lines($uid) !== [];
    }

    /** The refusal when the person keeps their text message service away from the assistant, or null. */
    public function refusal(string $uid): ?string
    {
        if (! Schema::hasTable('user_integrations') || ! DB::table('user_integrations')->where('user_id', $uid)->where('provider', 'texts')->exists()) {
            return null;
        }
        $no = null;
        ServiceUses::within(ServiceUses::ASSISTANT_TOOLS, fn () => $this->integrations->load($uid, 'texts'), $no);

        return $no;
    }

    /** Places a call the person said yes to. Returns [placed, the sentence to say]. */
    public function call(string $uid, string $name, string $number): array
    {
        $address = TwilioChannel::e164($number);
        if ($address === null) {
            return [false, __('The number of :name has no country code. Add it with a plus on the contact first.', ['name' => $name])];
        }
        $asked = $this->threads->askCall($uid, (string) $this->threads->open($uid, 'telephone', $address, $name)->id);
        if (is_string($asked)) {
            return [false, $asked];
        }

        return $asked->status === 'calling' ? [true, __('Calling :name. Your own phone rings first. Answer it to be joined.', ['name' => $name])]
            : [false, (string) $asked->body !== '' ? (string) $asked->body : __('The call could not be placed.')];
    }

    /** Sends a text the person approved. Returns [sent, the sentence to say]. */
    public function text(string $uid, string $name, string $number, string $body): array
    {
        $address = TwilioChannel::e164($number);
        if ($address === null) {
            return [false, __('That number is not one I can text.')];
        }
        $held = $this->threads->reply($uid, (string) $this->threads->open($uid, 'telephone', $address, $name)->id, $body);
        $sent = is_string($held) ? $held : $this->threads->approve($uid, (string) $held->id);
        if (is_string($sent)) {
            return [false, $sent];
        }

        return $sent->status === 'sent' ? [true, __('Text sent to :name.', ['name' => $name])] : [false, (string) ($sent->error ?: __('The message could not be sent.'))];
    }

    /** The unread texts of a person, read out. Each conversation that was read whole is marked as read. */
    public function readTexts(string $uid): string
    {
        // A text comes from a named person, so the right to read the contacts and the texts decides first.
        if (($no = app(AssistantAccess::class)->refusal($uid, 'contacts') ?? $this->refusal($uid)) !== null) {
            return $no;
        }
        $threads = DB::table('outside_threads')->where('user_id', $uid)->where('channel_kind', 'telephone')->where('unread', '>', 0)
            ->orderByDesc('last_at')->limit(self::NAMED)->get(['id', 'name', 'address', 'unread', 'contact_id']);
        // Lane locked-assistant (W-0608): a text of a locked contact is not read out in a room.
        $cards = $threads->pluck('contact_id')->filter()->unique()->values()->all();
        $open = $cards === [] ? [] : DB::table('crm_contacts')->where('user_id', $uid)->whereIn('id', $cards)
            ->tap(fn ($q) => app(LockedAnswers::class)->filter($q, $uid, 'contact'))->pluck('id')->map(fn ($id) => (string) $id)->all();
        $say = [];
        foreach ($threads as $t) {
            if ($t->contact_id !== null && ! in_array((string) $t->contact_id, $open, true)) {
                continue;
            }
            $texts = DB::table('outside_messages')->where('thread_id', $t->id)->where('direction', 'in')->where('kind', 'message')
                ->orderByDesc('created_at')->limit(min(self::NAMED, (int) $t->unread))->pluck('body');
            if ($texts->isEmpty()) {
                continue;
            }
            $say[] = __('From :who: :words', ['who' => $t->name ?: $t->address, 'words' => $texts->reverse()->map(fn ($b) => rtrim(mb_substr(trim((string) $b), 0, 300), '.').'.')->implode(' ')]);
            if ((int) $t->unread <= self::NAMED) {
                DB::table('outside_threads')->where('id', $t->id)->update(['unread' => 0, 'updated_at' => now()]);
            }
        }

        return $say === [] ? __('You have no new texts.') : implode(' ', $say);
    }

    /**
     * The spoken words about the person's line, or null when they are not such words.
     * A change that sends calls away waits for a yes: $ask keeps it (VoiceCommands::confirm).
     *
     * @param  callable(array<string, string>): void  $ask
     */
    public function spoken(string $uid, string $t, callable $ask): ?string
    {
        $m = [];
        $act = match (true) {
            preg_match('/^(?:forward|send|route|divert) (?:all )?my (?:phone )?calls to (.{2,60})$/', $t, $m) === 1 => preg_match('/^(?:my )?voice ?mail$/', $m[1]) === 1 ? 'voicemail' : 'forward',
            preg_match('/^(?:stop forwarding|stop sending|bring back|take back|stop diverting) my (?:phone )?calls(?: to voice ?mail| away)?$/', $t) === 1 => 'devices',
            preg_match('/^(?:who called(?: me)?(?: today)?|did (?:anyone|anybody|somebody) call(?: me)?|(?:read|check|what are) my missed calls|do i have (?:any )?(?:missed calls|voice ?mail))$/', $t) === 1 => 'missed',
            default => null,
        };
        if ($act === null) {
            return null;
        }
        if (! $this->ready($uid)) {
            return __('You have no phone number on this box yet. Set it up under Connected services, Text messages.');
        }
        if (($no = $this->refusal($uid)) !== null) {
            return $no;
        }
        if ($act === 'missed') {
            return $this->missed($uid);
        }
        if ($act === 'devices') {
            return $this->ring($uid) ? __('Your calls ring your own phones again.') : __('Your calls are not forwarded.');
        }
        if ($act === 'voicemail') {
            $ask(['act' => 'voicemail', 'name' => '', 'number' => '']);

            return __('Send all your calls to voicemail? Say yes or no.');
        }
        $to = $this->person($uid, trim($m[1]));
        if (is_string($to)) {
            return $to;
        }
        $ask(['act' => 'forward', 'name' => $to['name'], 'number' => $to['number']]);

        return __('Forward all your calls to :name? Say yes or no.', ['name' => $to['name']]);
    }

    /** The change the person said yes to. The rule stands first on each of their numbers. */
    public function apply(string $uid, string $act, string $name, string $number): string
    {
        $this->ring($uid);
        $done = 0;
        foreach ($this->lines($uid) as $line) {
            $rule = ['action' => $act, 'target' => $number, 'days' => [], 'starts' => '', 'ends' => '', 'ring_seconds' => TelephoneRoutes::RING_DEFAULT, 'voicemail_after' => true, 'enabled' => true];
            // A rule for every call that is off already makes room for the new one.
            $rest = array_values(array_filter($this->routes->list($line), fn ($r) => ! self::everyCall($r)));
            $saved = $this->routes->save($uid, $line, array_merge([$rule], $rest));
            if (is_string($saved)) {
                return $saved;
            }
            $done++;
        }
        if ($done === 0) {
            return __('You have no phone number on this box yet. Set it up under Connected services, Text messages.');
        }

        return $act === 'voicemail' ? __('Your calls go to voicemail now. Say stop forwarding my calls to end it.')
            : __('Your calls go to :name now. Say stop forwarding my calls to end it.', ['name' => $name]);
    }

    /** Switches off each rule that sends every call away. Returns whether one was on. */
    private function ring(string $uid): bool
    {
        $changed = false;
        foreach ($this->lines($uid) as $line) {
            $rules = $this->routes->list($line);
            $next = array_map(fn ($r) => self::everyCall($r) ? ['enabled' => false] + $r : $r, $rules);
            if (collect($rules)->contains(fn ($r) => self::everyCall($r) && $r['enabled'])) {
                $changed = is_array($this->routes->save($uid, $line, $next)) || $changed;
            }
        }

        return $changed;
    }

    /** A rule that sends every call away: no days and no hours. */
    private static function everyCall(array $rule): bool
    {
        return in_array($rule['action'], ['forward', 'pbx', 'voicemail'], true) && $rule['days'] === [] && empty($rule['starts']);
    }

    private function missed(string $uid): string
    {
        $calls = DB::table('telephone_calls')->where('user_id', $uid)->whereIn('status', ['missed', 'voicemail'])->where('created_at', '>', now()->subDays(7))
            ->orderByDesc('created_at')->limit(50)->get(['thread_id', 'remote', 'status']);
        if ($calls->isEmpty()) {
            return __('You missed no call in the last seven days.');
        }
        $names = DB::table('outside_threads')->where('user_id', $uid)->whereIn('id', $calls->pluck('thread_id')->filter()->unique()->values()->all())->pluck('name', 'id');
        // The name comes from the contacts, so the assistant's right to read them decides whether it is said.
        $mayName = app(AssistantAccess::class)->refusal($uid, 'contacts') === null;
        $who = $calls->map(fn ($c) => ($mayName ? ($names[$c->thread_id] ?? null) : null) ?? ($c->remote ?: __('a hidden number')))->unique()->take(self::NAMED)->implode(', ');
        $left = $calls->where('status', 'voicemail')->count();

        return trans_choice('{1} You missed one call in the last seven days, from :who.|[2,*] You missed :count calls in the last seven days. The newest are from :who.', $calls->count(), ['who' => $who])
            .($left > 0 ? ' '.trans_choice('{1} There is one voicemail. It is on the page People outside the mesh.|[2,*] There are :count voicemails. They are on the page People outside the mesh.', $left) : '');
    }

    /** @return array{name: string, number: string}|string a contact or a spoken number, or the sentence that says why not */
    private function person(string $uid, string $who): array|string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $who);
        if (strlen($digits) >= 7 && preg_match('/^[0-9 ]+$/', $who)) {
            return ['name' => implode(' ', str_split($digits)), 'number' => '+'.$digits];
        }
        if (($no = app(AssistantAccess::class)->refusal($uid, 'contacts')) !== null) {
            return $no;
        }
        $found = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')->whereNotNull('phone')->where('contact_class', '!=', 'blocked')
            ->whereRaw('lower(name) like ?', ['%'.addcslashes($who, '%_\\').'%'])
            ->tap(fn ($q) => app(LockedAnswers::class)->filter($q, $uid, 'contact'))->orderBy('name')->limit(4)->get(['name', 'phone']);
        if ($found->isEmpty()) {
            return __('I do not have a number for :who.', ['who' => $who]);
        }
        if ($found->count() > 1) {
            return __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->implode(', ')]);
        }
        $number = TwilioChannel::e164((string) $found[0]->phone);

        return $number === null ? __('The number of :name has no country code. Add it with a plus on the contact first.', ['name' => $found[0]->name])
            : ['name' => (string) $found[0]->name, 'number' => $number];
    }
}
