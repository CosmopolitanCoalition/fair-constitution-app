<?php

namespace App\Services\Outside;

use App\Http\Controllers\Personal\Api\ReceptionistApiController;
use App\Jobs\SummarizePhoneCall;
use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Support\ReaderLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The phone assistant (W-0622): the assistant of a person, or the receptionist of an organization,
 * answers a call on a telephone number.
 *
 * WHO OWNS THE NUMBER. A number uses a stored Twilio credential. A credential an organization owns
 * makes the number the organization's: the phone assistant answers as its receptionist. Every other
 * number is the number of the person who set it up.
 *
 * WHAT THE OWNER WRITES. How it speaks (the instructions and the greeting), what each kind of caller
 * may ask for, the open hours, the languages, and the limits of one call.
 *
 * THE CALLER IS A STRANGER. A call can do three acts at most, and only when the owner allowed each
 * one for that kind of caller: leave a message, be put through to the one number the owner wrote,
 * and book a free time through the owner's receptionist settings. A known contact is known by the
 * caller number, and a caller number can be faked, so a known contact gets more acts by the owner's
 * rule and never any private fact. No tool of the owner's own assistant is in reach of a call.
 *
 * SPEECH. With "turns" the provider hears and speaks (Gather and Say); this works on every box.
 * With "stream" the sound of the call comes to the box and the box's own speech services hear and
 * speak (PhoneStream). A box with no stream address answers in turns.
 *
 * LIMITS. One call ends at the owner's minutes, at the owner's cost (minutes times the price the
 * owner wrote; an estimate, never a bill) and at MAX_TURNS. A call that is put through to a person
 * leaves the minutes behind, and the cost limit still ends it. The words of a call are kept sealed
 * only when the owner keeps them, and then the caller hears that first. With no kept words the short
 * memory of the call (sealed too) serves for the summary and is dropped after it.
 *
 * TIME. The provider waits a few seconds for an answer and then drops the call. So a model has
 * TURN_SECONDS in all for one answer; after that the fixed script answers.
 */
class PhoneAttendant
{
    /** The rule of TelephoneRoutes that sends a call here. */
    public const ACTION = 'attendant';

    public const ACTS = ['message', 'transfer', 'book'];

    public const KINDS = ['unknown', 'known', 'vip'];

    public const DEFAULT_ACTS = ['unknown' => ['message'], 'known' => ['message'], 'vip' => ['message']];

    public const SPEECH = ['turns', 'stream'];

    public const MAX_TURNS = 30;

    /** The most seconds the model has for one answer. The provider gives up on a call instruction after 15 seconds. */
    public const TURN_SECONDS = 11;

    /** The same on a sound stream, where the box itself holds the line. */
    public const STREAM_SECONDS = 30;

    /** A call at its cost limit ends this many seconds before the next minute starts. */
    public const COST_MARGIN = 10;

    /** The tag of a contact card that a booking of a caller made (ReceptionistApiController). */
    private const BOOKED_TAG = 'receptionist';

    /** The only kind of address the sound of a call goes to: a secure websocket. */
    public const STREAM_SCHEME = 'wss';

    public const MAX_LANGUAGES = 4;

    public const MINUTES_DEFAULT = 5;

    public const MINUTES_MAX = 30;

    /** The most characters of one thing a caller says, of one message, and the most messages of one call. */
    public const WORDS_MAX = 600;

    public const MESSAGE_MAX = 2000;

    public const MESSAGES_MAX = 3;

    /** Money is kept in ten-thousandths of the owner's currency, so a price below one hundredth can be written. */
    public const MONEY_UNIT = 10000;

    public function __construct(private readonly OutsideThreads $threads, private readonly PhoneAttendantBrain $brain) {}

    // ---------------------------------------------------------------- the owner's settings

    /** The saved row of one number, or null. */
    public function row(string $channelId): ?object
    {
        return Schema::hasTable('phone_assistants') ? DB::table('phone_assistants')->where('channel_id', $channelId)->first() : null;
    }

    /** True when the phone assistant of this number is switched on. */
    public function ready(object $channel): bool
    {
        return (bool) ($this->row((string) $channel->id)->enabled ?? false);
    }

    /**
     * Who the number belongs to: the organization that owns its credential, else the person who set it up.
     *
     * @return array{type: string, name: string}
     */
    public function owner(object $channel): array
    {
        $secret = ! empty($channel->secret_id) ? DB::table('user_secrets')->where('id', $channel->secret_id)->first(['owner_type', 'owner_id']) : null;
        if ($secret && (string) $secret->owner_type === 'organization' && Schema::hasTable('organizations')) {
            $name = trim((string) DB::table('organizations')->where('id', $secret->owner_id)->value('name'));
            if ($name !== '') {
                return ['type' => 'organization', 'name' => $name];
            }
        }
        $person = DB::table('users')->where('id', $channel->user_id)->first();
        $name = trim((string) ($person->display_name ?? '')) ?: trim((string) ($person->name ?? ''));

        return ['type' => 'person', 'name' => $name];
    }

    /** The languages a call can be held in: English and the ones the provider speaks and this box serves. */
    public static function languages(): array
    {
        return array_values(array_filter(array_merge(['en'], array_keys(TwilioVoice::LANGUAGES)), fn ($l) => ReaderLanguage::known($l)));
    }

    /** True when this box has an address for the sound of a call, so the box itself can hear and speak. */
    public static function streamAddress(): ?string
    {
        $url = trim((string) config('services.phone_stream.url', ''));

        $parts = parse_url($url);
        $plain = is_array($parts) && array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) === [];

        // A secure address only, with a host, and no user, question part or mark.
        return $plain && ($parts['scheme'] ?? '') === self::STREAM_SCHEME && preg_match('/^[A-Za-z0-9.\-]+$/', (string) ($parts['host'] ?? ''))
            && preg_match('#^[A-Za-z0-9._~/\-]*$#', (string) ($parts['path'] ?? '')) ? $url : null;
    }

    /**
     * The settings of one number for a page. No secret is in it.
     *
     * @return array<string, mixed>
     */
    public function view(object $channel): array
    {
        $row = $this->row((string) $channel->id);
        $owner = $this->owner($channel);
        $languages = self::list($row->languages ?? null, self::languages());

        return [
            'enabled' => (bool) ($row->enabled ?? false),
            'owner_type' => $owner['type'], 'owner_name' => $owner['name'],
            'greeting' => (string) ($row->greeting ?? ''), 'instructions' => (string) ($row->instructions ?? ''),
            'acts' => self::acts($row),
            'transfer_target' => (string) ($row->transfer_target ?? ''),
            'days' => ($row->days ?? null) === null || $row->days === '' ? [] : array_map('intval', str_split((string) $row->days)),
            'starts' => self::clock($row->starts_min ?? null), 'ends' => self::clock($row->ends_min ?? null),
            'languages' => $languages !== [] ? $languages : [self::usual((string) $channel->user_id)],
            'speech' => in_array($row->speech ?? '', self::SPEECH, true) ? (string) $row->speech : 'turns',
            'brain' => ($row->brain ?? 'main') === 'local' ? 'local' : 'main',
            'keep_words' => (bool) ($row->keep_words ?? true),
            'max_minutes' => (int) ($row->max_minutes ?? self::MINUTES_DEFAULT),
            'minute_price' => self::money($row->minute_price ?? null), 'cost_limit' => self::money($row->cost_limit ?? null),
            // What the page needs to explain a choice.
            'stream_ready' => self::streamAddress() !== null,
            'language_choices' => self::languages(),
            'route' => Schema::hasTable('telephone_routes')
                && DB::table('telephone_routes')->where('channel_id', $channel->id)->where('action', self::ACTION)->where('enabled', true)->exists(),
        ];
    }

    /**
     * Saves the settings of one number. Only the person who set up the number calls this. Returns
     * the saved settings, or a plain sentence when a value is wrong. Nothing is saved then.
     *
     * @return array<string, mixed>|string
     */
    public function save(string $uid, object $channel, array $d): array|string
    {
        if ((string) $channel->user_id !== $uid) {
            return __('That number is not yours.');
        }
        // A value that was not sent keeps what is saved.
        $d += $this->view($channel);
        $acts = [];
        foreach (self::KINDS as $kind) {
            $given = is_array($d['acts'][$kind] ?? null) ? $d['acts'][$kind] : [];
            $acts[$kind] = array_values(array_filter(self::ACTS, fn ($a) => in_array($a, $given, true)));
        }
        $target = null;
        $typed = trim(is_scalar($d['transfer_target'] ?? null) ? (string) $d['transfer_target'] : '');
        if ($typed !== '') {
            $target = TwilioChannel::target($typed);
            if ($target === null) {
                return __('The number to put a caller through to must be a full number with a plus, or a phone system address that starts with sip:.');
            }
            if ($target === TwilioChannel::config($channel)['from_number']) {
                return __('A number cannot put a caller through to itself.');
            }
        }
        if ($target === null && array_filter($acts, fn ($a) => in_array('transfer', $a, true)) !== []) {
            return __('Enter the number to put a caller through to, or take that choice away from every kind of caller.');
        }
        $days = [];
        foreach (is_array($d['days'] ?? null) ? $d['days'] : [] as $day) {
            if (is_numeric($day) && (int) $day >= 0 && (int) $day <= 6) {
                $days[(int) $day] = true;
            }
        }
        ksort($days);
        $starts = TelephoneRoutes::minutes(is_scalar($d['starts'] ?? null) ? (string) $d['starts'] : '');
        $ends = TelephoneRoutes::minutes(is_scalar($d['ends'] ?? null) ? (string) $d['ends'] : '');
        if (($starts === null) !== ($ends === null)) {
            return __('Give the open hours both a start and an end time, or neither.');
        }
        if ($starts !== null && $starts === $ends) {
            return __('The start and the end of the open hours must differ.');
        }
        $languages = self::list(json_encode(is_array($d['languages'] ?? null) ? array_values($d['languages']) : []), self::languages());
        if (count($languages) > self::MAX_LANGUAGES) {
            return __('Choose at most four languages.');
        }
        if ($languages === []) {
            $languages = [self::usual($uid)];
        }
        $price = self::units($d['minute_price'] ?? null, 100);
        $limit = self::units($d['cost_limit'] ?? null, 10000);
        if ($price === false || $limit === false) {
            return __('Write a price as a number, for example 0.02.');
        }
        if ($limit !== null && $price === null) {
            return __('Write what one minute costs you, so the box can hold the cost limit.');
        }
        if ($limit !== null && $limit < $price) {
            return __('The most cost of one call must cover at least one minute at your price.');
        }
        $minutes = is_numeric($d['max_minutes'] ?? null) ? (int) $d['max_minutes'] : self::MINUTES_DEFAULT;
        $clean = fn (string $key, int $max) => mb_substr(trim(is_scalar($d[$key] ?? null) ? (string) $d[$key] : ''), 0, $max);
        $values = [
            'user_id' => $uid, 'enabled' => (bool) ($d['enabled'] ?? false),
            'greeting' => ($g = (string) preg_replace('/\s+/', ' ', $clean('greeting', 300))) !== '' ? $g : null,
            'instructions' => ($i = $clean('instructions', 4000)) !== '' ? $i : null,
            'acts' => json_encode($acts), 'transfer_target' => $target,
            'days' => $days === [] || count($days) === 7 ? null : implode('', array_keys($days)),
            'starts_min' => $starts, 'ends_min' => $ends,
            'languages' => json_encode($languages),
            'speech' => in_array($d['speech'] ?? '', self::SPEECH, true) ? (string) $d['speech'] : 'turns',
            'brain' => ($d['brain'] ?? 'main') === 'local' ? 'local' : 'main',
            'keep_words' => array_key_exists('keep_words', $d) ? (bool) $d['keep_words'] : true,
            'max_minutes' => max(1, min(self::MINUTES_MAX, $minutes)),
            'minute_price' => $price, 'cost_limit' => $limit, 'updated_at' => now(),
        ];
        if ($this->row((string) $channel->id)) {
            DB::table('phone_assistants')->where('channel_id', $channel->id)->update($values);
        } else {
            DB::table('phone_assistants')->insert($values + ['id' => (string) Str::uuid(), 'channel_id' => $channel->id, 'created_at' => now()]);
        }

        return $this->view($channel);
    }

    /** The language of a call when the owner chose none: their own when a call can be held in it, else English. */
    private static function usual(string $uid): string
    {
        $own = ReaderLanguage::of($uid);

        return in_array($own, self::languages(), true) ? $own : 'en';
    }

    /** Switches the phone assistant of one number on or off, and keeps every other setting. */
    public function switch(string $uid, object $channel, bool $on): array|string
    {
        return $this->save($uid, $channel, ['enabled' => $on]);
    }

    /**
     * The calls the phone assistant answered for one person, newest first, for a page. The words of
     * a call are not in it; words() opens them for the owner.
     *
     * @return list<array<string, mixed>>
     */
    public function calls(string $uid, int $limit = 50): array
    {
        if (! Schema::hasTable('phone_assistant_calls')) {
            return [];
        }

        return DB::table('phone_assistant_calls')->where('user_id', $uid)->orderByDesc('created_at')->limit(max(1, min(200, $limit)))->get()
            ->map(fn ($r) => [
                'call_id' => (string) $r->call_id, 'kind' => (string) $r->caller_kind, 'language' => $r->language, 'outcome' => $r->outcome,
                'summary' => $r->summary, 'message' => $r->message, 'seconds' => $r->seconds, 'cost' => self::money($r->cost_estimate),
                'has_words' => $r->words !== null, 'at' => $r->created_at,
            ])->values()->all();
    }

    /**
     * The words of one call, for its owner only, or null.
     *
     * @return list<array{who: string, text: string}>|null
     */
    public function words(string $uid, string $callId): ?array
    {
        $rec = Schema::hasTable('phone_assistant_calls') ? DB::table('phone_assistant_calls')->where('user_id', $uid)->where('call_id', $callId)->first() : null;

        return $rec ? self::opened($rec) : null;
    }

    // ---------------------------------------------------------------- one call

    /** The call arrives at the phone assistant: it is recorded, and the caller hears the first words. */
    public function answer(object $channel, object $call, ?object $card): string
    {
        $pa = $this->row((string) $channel->id);
        $voice = app(TwilioVoice::class);
        if (! $pa || ! $pa->enabled) {
            return $voice->voicemail($channel, $call);
        }
        if (in_array((string) DB::table('users')->where('id', $channel->user_id)->value('status'), ['closed', 'deceased'], true)) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        $languages = self::list($pa->languages, self::languages()) ?: ['en'];
        $rec = DB::table('phone_assistant_calls')->where('call_id', $call->id)->first();
        if (! $rec) {
            DB::table('phone_assistant_calls')->insert([
                'id' => (string) Str::uuid(), 'call_id' => $call->id, 'channel_id' => $channel->id, 'user_id' => $channel->user_id,
                'caller_kind' => self::kind($card),
                'language' => $languages[0], 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $rec = DB::table('phone_assistant_calls')->where('call_id', $call->id)->first();
            $voice->mark($call, 'answered', __('Answered by the phone assistant.'));
        }
        if (count($languages) > 1) {
            $lines = '';
            foreach ($languages as $i => $code) {
                $lines .= '<Say'.TwilioVoice::lang($code).'>'.TwilioVoice::x(__('To go on in this language, press :key.', ['key' => $i + 1], $code)).'</Say>';
            }

            return TwilioVoice::twiml(
                '<Gather input="dtmf" numDigits="1" timeout="5" action="'.TwilioVoice::x(TwilioChannel::hook($channel, 'attendant-lang', (string) $call->id)).'">'.$lines.'</Gather>'
                // No key: the call goes on in the first language.
                .'<Redirect method="POST">'.TwilioVoice::x(TwilioChannel::hook($channel, 'attendant-lang', (string) $call->id)).'</Redirect>'
            );
        }

        return $this->greet($channel, $call, $rec, $pa);
    }

    /** The caller pressed the key of a language, or no key. The call goes on in that language. */
    public function language(object $channel, string $callId, array $f): string
    {
        [$call, $rec, $pa] = $this->load($channel, $callId);
        if (! $call) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        $languages = self::list($pa->languages, self::languages()) ?: ['en'];
        $key = is_scalar($f['Digits'] ?? null) ? (int) $f['Digits'] : 0;
        $code = $languages[$key - 1] ?? $languages[0];
        DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['language' => $code, 'updated_at' => now()]);
        $rec->language = $code;

        return $this->greet($channel, $call, $rec, $pa);
    }

    /** The first words of the call, in the language of the call, and then the box or the provider listens. */
    private function greet(object $channel, object $call, object $rec, object $pa): string
    {
        app()->setLocale((string) $rec->language);
        $owner = $this->owner($channel);
        $name = $owner['name'] !== '' ? $owner['name'] : __('the person you called');
        $say = trim((string) $pa->greeting) !== '' ? trim((string) $pa->greeting)
            : ($owner['type'] === 'organization'
                ? __('Hello. You have reached :name. This is the automatic receptionist.', ['name' => $name])
                : __('Hello. This is the automatic assistant of :name.', ['name' => $name]));
        if ($pa->keep_words) {
            // The caller hears that the words of the call are kept, before they say one word.
            $say .= ' '.__('The words of this call are written down for :name.', ['name' => $name]);
        }
        $model = $this->brain->model((string) $channel->user_id, (string) $pa->brain) !== null;
        $say .= ' '.($model ? __('How can I help you?') : (in_array('message', $this->may($pa, $rec), true) ? __('Please say your message now.') : __('Nobody can take your call now.')));
        $this->keep($rec, 'assistant', $say, (bool) $pa->keep_words);

        $stream = (string) $pa->speech === 'stream' ? self::streamAddress() : null;
        if ($stream !== null) {
            $mark = Str::random(48);
            $gone = $this->elapsed($rec);
            $cost = self::costSeconds($pa);
            $seconds = max(5, min((int) $pa->max_minutes * 60, $cost === null ? PHP_INT_MAX : $cost - self::COST_MARGIN) - $gone);
            DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['stream_mark' => hash('sha256', $mark), 'updated_at' => now()]);

            return TwilioVoice::twiml(
                '<Say'.TwilioVoice::lang().'>'.TwilioVoice::x($say).'</Say>'
                .'<Connect action="'.TwilioVoice::x(TwilioChannel::hook($channel, 'attendant-stream', (string) $call->id)).'">'
                .'<Stream url="'.TwilioVoice::x($stream).'">'
                .'<Parameter name="call" value="'.TwilioVoice::x((string) $call->id).'"/>'
                .'<Parameter name="mark" value="'.TwilioVoice::x($mark).'"/>'
                .'<Parameter name="seconds" value="'.$seconds.'"/>'
                .'</Stream></Connect>'
            );
        }

        return $this->listen($channel, $call, $say);
    }

    /** The caller said something (turns). The answer is spoken and the provider listens again. */
    public function turn(object $channel, string $callId, array $f): string
    {
        [$call, $rec, $pa] = $this->load($channel, $callId);
        if (! $call) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        app()->setLocale((string) $rec->language);
        $words = is_scalar($f['SpeechResult'] ?? null) ? (string) $f['SpeechResult'] : '';

        return $this->shape($channel, $call, $this->spoken($channel, $call, $rec, $pa, $words));
    }

    /**
     * The heart of a call, for both kinds of speech: what the caller said, and what happens next.
     *
     * @return array{say: string, next: string, target?: string}  next is listen, end or transfer
     */
    public function spoken(object $channel, object $call, object $rec, object $pa, string $words, int $seconds = self::TURN_SECONDS): array
    {
        if ($rec->ended_at !== null) {
            return ['say' => '', 'next' => 'end'];
        }
        if ($this->over($pa, $rec)) {
            $this->finish($rec, 'limit');

            return ['say' => __('This call has reached its limit. Goodbye.'), 'next' => 'end'];
        }
        $words = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $words), 0, self::WORDS_MAX));
        $plain = trim((string) preg_replace('/[^\p{L}\p{M} ]+/u', '', mb_strtolower($words)));
        if ($words === '' || CommandWords::current()->is('phone_goodbye', $plain)) {
            $this->finish($rec, 'ended');

            return ['say' => __('Goodbye.'), 'next' => 'end'];
        }
        $keep = (bool) $pa->keep_words;
        DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['turns' => (int) $rec->turns + 1, 'updated_at' => now()]);
        $rec->turns = (int) $rec->turns + 1;
        $history = self::history($rec);
        $this->keep($rec, 'caller', $words, $keep);

        $state = ['end' => false, 'transfer' => false, 'message' => false, 'booked' => false];
        $llm = $this->brain->model((string) $channel->user_id, (string) $pa->brain);
        $say = null;
        if ($llm !== null) {
            try {
                $say = $this->brain->answer($llm, $this->facts($channel, $rec, $pa), $history, $words,
                    function (string $name, array $args) use ($channel, $call, $rec, $pa, &$state): string {
                        return $this->tool($channel, $call, $rec, $pa, $name, $args, $state);
                    }, microtime(true) + $seconds);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($say === null || $say === '') {
            // No model answered. The fixed script keeps the caller's words as a message when the owner allows it.
            // An act the model did before it stopped answering stands: it is told, and it is not done twice.
            $say = match (true) {
                $state['transfer'] => __('I put you through now.'),
                $state['booked'] => __('Your time is booked. Goodbye.'),
                $state['message'], in_array('message', $this->may($pa, $rec), true) && $this->message($call, $rec, $words, null) => __('Thank you. Your message is kept. Goodbye.'),
                default => __('Nobody can take your call now. Please call again later. Goodbye.'),
            };
            $state['end'] = true;
        }
        $say = mb_substr($say, 0, 1200);
        $this->keep($rec, 'assistant', $say, $keep);
        if ($state['transfer'] && $pa->transfer_target) {
            return ['say' => $say, 'next' => 'transfer', 'target' => (string) $pa->transfer_target];
        }
        if ($state['end']) {
            $this->finish($rec, 'ended');

            return ['say' => $say, 'next' => 'end'];
        }

        return ['say' => $say, 'next' => 'listen'];
    }

    /** The call instructions for one answer (turns). */
    public function shape(object $channel, object $call, array $r): string
    {
        $say = $r['say'] !== '' ? '<Say'.TwilioVoice::lang().'>'.TwilioVoice::x($r['say']).'</Say>' : '';
        if ($r['next'] === 'transfer') {
            // A person talks as long as they want. Only the cost limit of the owner ends that part of the call.
            $rec = DB::table('phone_assistant_calls')->where('call_id', $call->id)->first();
            $cost = self::costSeconds($this->row((string) $channel->id));
            $limit = $cost === null || ! $rec ? '' : ' timeLimit="'.max(5, min(14400, $cost - $this->elapsed($rec))).'"';

            return TwilioVoice::twiml($say.'<Dial timeout="25"'.$limit.' action="'.TwilioVoice::x(TwilioChannel::hook($channel, 'attendant-transfer', (string) $call->id)).'">'.TwilioVoice::noun((string) $r['target']).'</Dial>');
        }
        if ($r['next'] === 'end') {
            return TwilioVoice::twiml($say.'<Hangup/>');
        }

        return $this->listen($channel, $call, $r['say']);
    }

    /** The number the caller was put through to answered, or did not. */
    public function transferDone(object $channel, string $callId, array $f): string
    {
        [$call, $rec, $pa] = $this->load($channel, $callId);
        if (! $call) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        app()->setLocale((string) $rec->language);
        $status = is_scalar($f['DialCallStatus'] ?? null) ? (string) $f['DialCallStatus'] : '';
        if (in_array($status, ['completed', 'answered'], true)) {
            $this->finish($rec, 'transferred');

            return TwilioVoice::twiml('<Hangup/>');
        }
        if ($rec->ended_at !== null || ! in_array('message', $this->may($pa, $rec), true)) {
            $this->finish($rec, 'ended');

            return TwilioVoice::twiml('<Say'.TwilioVoice::lang().'>'.TwilioVoice::x(__('Nobody answered. Goodbye.')).'</Say><Hangup/>');
        }
        $say = __('Nobody answered. You can leave a message. What is your message?');
        $this->keep($rec, 'assistant', $say, (bool) $pa->keep_words);

        return $this->listen($channel, $call, $say);
    }

    /** The sound stream of the call ended. The call is put through, goes on in turns, or ends. */
    public function streamDone(object $channel, string $callId, array $f): string
    {
        [$call, $rec, $pa] = $this->load($channel, $callId);
        if (! $call) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        app()->setLocale((string) $rec->language);
        $next = Cache::pull(self::nextKey($rec));
        $next = is_array($next) ? $next : [];
        // An answer the box could not speak itself is spoken by the provider.
        $say = is_string($next['say'] ?? null) ? $next['say'] : '';
        if (($next['next'] ?? '') === 'transfer' && $pa->transfer_target && $rec->ended_at === null) {
            return $this->shape($channel, $call, ['say' => $say, 'next' => 'transfer', 'target' => (string) $pa->transfer_target]);
        }
        if (($next['next'] ?? '') === 'turns' && $rec->ended_at === null) {
            // The speech services of the box did not answer. The provider hears and speaks for the rest of the call.
            return $this->listen($channel, $call, $say !== '' ? $say : __('Please say that again.'));
        }
        $over = in_array(is_scalar($f['CallStatus'] ?? null) ? (string) $f['CallStatus'] : '', ['completed', 'canceled', 'failed'], true);
        if (($next['next'] ?? '') === '' && $rec->ended_at === null && ! $over) {
            // The stream was lost: the bridge does not run, or the node did not answer it. The caller is still there, so the provider goes on.
            DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['stream_mark' => null, 'updated_at' => now()]);

            return $this->listen($channel, $call, __('Please say that again.'));
        }
        $this->finish($rec, 'ended');

        return $this->shape($channel, $call, ['say' => $say, 'next' => 'end']);
    }

    /** The provider reports the end of the call. A call the caller ended is closed here. */
    public function ended(object $call, ?int $duration): void
    {
        $rec = Schema::hasTable('phone_assistant_calls') ? DB::table('phone_assistant_calls')->where('call_id', $call->id)->first() : null;
        if (! $rec) {
            return;
        }
        if ($rec->ended_at === null) {
            $this->finish($rec, 'hung_up');
        }
        if ($duration !== null && $duration > 0) {
            $pa = $this->row((string) $rec->channel_id);
            DB::table('phone_assistant_calls')->where('id', $rec->id)->update([
                'seconds' => $duration, 'cost_estimate' => self::cost($pa->minute_price ?? null, $duration), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * The summary of one finished call, written for the owner and shown in the conversation of the
     * caller. A model writes it from the words of the call. When the owner keeps no words, it reads the
     * short memory of the call, which is dropped here, and no word of the caller stands in the summary
     * of a call with no model. With no model it is the message.
     */
    public function summarize(string $recId): void
    {
        $rec = DB::table('phone_assistant_calls')->where('id', $recId)->first();
        $call = $rec ? DB::table('telephone_calls')->where('id', $rec->call_id)->first() : null;
        $channel = $rec ? DB::table('outside_channels')->where('id', $rec->channel_id)->first() : null;
        if (! $rec || ! $call || $rec->summary !== null) {
            return;
        }
        $uid = (string) $rec->user_id;
        $pa = $this->row((string) $rec->channel_id);
        $kept = self::opened($rec);
        $lines = $kept ?? array_map(fn ($h) => ['who' => $h['role'] === 'user' ? 'caller' : 'assistant', 'text' => $h['content']], self::history($rec));
        $spoke = collect($lines)->contains('who', 'caller');
        $summary = null;
        if ($spoke && $channel && ($llm = $this->brain->model($uid, (string) ($pa->brain ?? 'main'))) !== null) {
            try {
                $summary = $this->brain->summary($llm, $uid, $this->owner($channel)['name'], $lines);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        ReaderLanguage::as($uid, function () use ($rec, $call, $summary, $kept, $spoke) {
            $first = collect($kept ?? [])->firstWhere('who', 'caller')['text'] ?? null;
            $summary ??= $rec->message !== null ? __('The caller left a message: :message', ['message' => $rec->message])
                : ($first !== null ? __('The caller said: :words', ['words' => $first]) : ($spoke ? __('The caller talked with the phone assistant and left no message.') : __('The caller said nothing.')));
            $summary = mb_substr((string) $summary, 0, 1200);
            DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['summary' => $summary, 'updated_at' => now()]);
            if ($call->message_id) {
                $body = __('The phone assistant answered this call. :summary', ['summary' => $summary]);
                DB::table('outside_messages')->where('id', $call->message_id)->update(['body' => mb_substr($body, 0, 5000), 'updated_at' => now()]);
                if ($call->thread_id) {
                    DB::table('outside_threads')->where('id', $call->thread_id)->update([
                        'last_at' => now(), 'last_preview' => mb_substr($body, 0, 200), 'unread' => DB::raw('unread + 1'), 'updated_at' => now(),
                    ]);
                }
            }
        });
        Cache::forget(self::historyKey($rec));
    }

    // ---------------------------------------------------------------- the acts of a call

    /** One act the model asked for. Each is checked here again, whatever the model was told. */
    private function tool(object $channel, object $call, object $rec, object $pa, string $name, array $args, array &$state): string
    {
        $may = $this->may($pa, $rec);
        $text = fn (string $key, int $max) => mb_substr(trim(is_scalar($args[$key] ?? null) ? (string) $args[$key] : ''), 0, $max);
        if ($name === 'end_call') {
            $state['end'] = true;

            return __('The call ends after your goodbye.');
        }
        if ($name === 'take_message' && in_array('message', $may, true)) {
            if ($text('message', self::MESSAGE_MAX) === '') {
                return __('Ask the caller for the message first.');
            }

            $state['message'] = $this->message($call, $rec, $text('message', self::MESSAGE_MAX), $text('caller_name', 120) ?: null);

            return $state['message']
                ? __('The message is kept. Tell the caller that it is passed on.')
                : __('This call holds enough messages. Tell the caller that the messages are passed on.');
        }
        if ($name === 'transfer_call' && in_array('transfer', $may, true) && $pa->transfer_target) {
            if (! $this->open($channel, $pa)) {
                return __('It is closed now. A caller cannot be put through. Offer to take a message.');
            }
            $state['transfer'] = true;

            return __('The caller is put through after your next sentence.');
        }
        if (in_array($name, ['free_times', 'book_time'], true) && in_array('book', $may, true)) {
            return $this->book($channel, $call, $rec, $name, $args, $state);
        }

        return __('That is not possible on this call. Say so and offer what is possible.');
    }

    /** Keeps one message of the caller: on the call, and as an unread line in the conversation of the caller. */
    private function message(object $call, object $rec, string $message, ?string $name): bool
    {
        $now = DB::table('phone_assistant_calls')->where('id', $rec->id)->first();
        $held = $now->message === null ? [] : explode("\n\n", (string) $now->message);
        if (count($held) >= self::MESSAGES_MAX) {
            return false;
        }
        $line = ($name !== null ? $name.': ' : '').$message;
        $held[] = $line;
        DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['message' => implode("\n\n", $held), 'outcome' => $now->outcome ?? 'message', 'updated_at' => now()]);
        if ($call->thread_id) {
            $body = ReaderLanguage::as((string) $call->user_id, fn () => __('Message taken by the phone assistant: :message', ['message' => $line]));
            DB::table('outside_messages')->insert([
                'id' => (string) Str::uuid(), 'thread_id' => $call->thread_id, 'user_id' => $call->user_id, 'channel_id' => $call->channel_id,
                'direction' => 'in', 'kind' => 'message', 'body' => mb_substr($body, 0, 5000), 'status' => 'received', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('outside_threads')->where('id', $call->thread_id)->update([
                'last_at' => now(), 'last_preview' => mb_substr($body, 0, 200), 'unread' => DB::raw('unread + 1'), 'updated_at' => now(),
            ]);
        }

        return true;
    }

    /**
     * The free times of a day, or a booking, through the owner's receptionist settings. The caller
     * is named by the number of the call, and the receptionist's own rules decide: its switch, the
     * notice, known contacts only, and only a time it offers.
     */
    private function book(object $channel, object $call, object $rec, string $name, array $args, array &$state): string
    {
        $owner = User::query()->find($channel->user_id);
        if (! $owner || ! $this->bookable($channel, $rec)) {
            return __('A booking is not possible on this call.');
        }
        if (! $call->remote) {
            return __('The caller hides their number. A booking needs the number of the caller.');
        }
        $ask = function (string $method, array $data) use ($owner) {
            $req = Request::create('/', 'POST', $data);
            $req->setUserResolver(fn () => $owner);

            return app(ReceptionistApiController::class)->{$method}($req);
        };
        $kind = is_scalar($args['kind'] ?? null) ? (string) $args['kind'] : '';
        try {
            if ($name === 'free_times') {
                $day = CarbonImmutable::parse(is_scalar($args['day'] ?? null) ? (string) $args['day'] : 'today', $owner->timezone ?: 'UTC')->startOfDay();
                $slots = $ask('slots', ['type' => $kind, 'from' => $day->toIso8601String(), 'to' => $day->addDay()->toIso8601String()])['data'] ?? [];
                if ($slots === []) {
                    return __('No time is free on that day. Ask for another day.');
                }

                return __('Free times, to read to the caller: :times', ['times' => implode(', ', array_map(fn ($s) => (string) $s['starts_at'], array_slice($slots, 0, 8)))]);
            }
            $res = $ask('book', ['phone' => (string) $call->remote, 'name' => is_scalar($args['caller_name'] ?? null) ? mb_substr((string) $args['caller_name'], 0, 160) : null,
                'type' => $kind, 'starts_at' => is_scalar($args['starts_at'] ?? null) ? (string) $args['starts_at'] : '']);
            $when = (string) ($res->getData(true)['when'] ?? '');
            $state['booked'] = true;
            DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['outcome' => 'booked', 'updated_at' => now()]);

            return __('Booked for :when. Tell the caller the day and the time.', ['when' => $when]);
        } catch (\Illuminate\Validation\ValidationException) {
            return __('That kind of appointment or that time is not right. Ask the caller again.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // The receptionist refused. Its sentence says why, in plain words, and holds nothing private.
            return $e->getMessage() !== '' ? $e->getMessage() : __('A booking is not possible on this call.');
        } catch (\Throwable $e) {
            report($e);

            return __('A booking is not possible on this call.');
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * What the owner's contacts say about a caller. A card that a booking of a caller made says only
     * that this number called once: that caller stays unknown until the owner marks the card as
     * important. Without this a stranger could book a time and get what the owner allows contacts.
     */
    private static function kind(?object $card): string
    {
        if ($card === null) {
            return 'unknown';
        }
        if (($card->contact_class ?? '') === 'vip') {
            return 'vip';
        }
        $tags = json_decode((string) DB::table('crm_contacts')->where('id', $card->id)->value('tags'), true);

        return is_array($tags) && in_array(self::BOOKED_TAG, $tags, true) ? 'unknown' : 'known';
    }

    /** True when the receptionist settings of the owner let this caller book: it is on, and unknown callers are allowed or this one is known. */
    private function bookable(object $channel, object $rec): bool
    {
        $p = Schema::hasTable('receptionist_profiles') ? DB::table('receptionist_profiles')->where('user_id', $channel->user_id)->first(['enabled', 'allow_unknown']) : null;

        return $p !== null && (bool) $p->enabled && ((string) $rec->caller_kind !== 'unknown' || (bool) $p->allow_unknown);
    }

    /** @return array{0: ?object, 1: ?object, 2: ?object} the call, its record and the settings, or nulls */
    public function load(object $channel, string $callId): array
    {
        $call = Str::isUuid($callId) ? DB::table('telephone_calls')->where('id', $callId)->where('channel_id', $channel->id)->first() : null;
        $rec = $call && (string) $call->route_action === self::ACTION ? DB::table('phone_assistant_calls')->where('call_id', $call->id)->first() : null;
        $pa = $rec ? $this->row((string) $channel->id) : null;

        return $rec && $pa ? [$call, $rec, $pa] : [null, null, null];
    }

    /** What this caller may ask for: the owner's choice for the kind of caller. */
    private function may(object $pa, object $rec): array
    {
        return self::acts($pa)[(string) $rec->caller_kind] ?? [];
    }

    /** @return array<string, list<string>> kind of caller => acts */
    private static function acts(?object $pa): array
    {
        $saved = json_decode((string) ($pa->acts ?? ''), true);
        if (! is_array($saved)) {
            return self::DEFAULT_ACTS;
        }
        $out = [];
        foreach (self::KINDS as $kind) {
            $out[$kind] = array_values(array_filter(self::ACTS, fn ($a) => in_array($a, is_array($saved[$kind] ?? null) ? $saved[$kind] : [], true)));
        }

        return $out;
    }

    /** True in the open hours of the owner. With no hours written it is always open. */
    private function open(object $channel, object $pa): bool
    {
        $zone = (string) (DB::table('users')->where('id', $channel->user_id)->value('timezone') ?: 'UTC');
        try {
            $local = Carbon::now()->setTimezone($zone);
        } catch (\Throwable) {
            $local = Carbon::now()->setTimezone('UTC');
        }

        return TelephoneRoutes::matches($pa, (int) $local->dayOfWeek, (int) $local->hour * 60 + (int) $local->minute);
    }

    /** True when the call is at one of its limits: the minutes, the cost or the turns. */
    public function over(object $pa, object $rec): bool
    {
        $seconds = $this->elapsed($rec);
        if ((int) $rec->turns >= self::MAX_TURNS || $seconds >= (int) $pa->max_minutes * 60) {
            return true;
        }
        $cost = self::costSeconds($pa);

        return $cost !== null && $seconds >= $cost - self::COST_MARGIN;
    }

    /** The seconds since the phone assistant answered this call. */
    private function elapsed(object $rec): int
    {
        return $rec->started_at ? max(0, (int) Carbon::parse($rec->started_at)->diffInSeconds(now())) : 0;
    }

    /** The seconds one call may last for the cost limit of the owner: the whole minutes the limit pays. Null with no limit. */
    private static function costSeconds(?object $pa): ?int
    {
        return $pa === null || $pa->cost_limit === null || (int) $pa->minute_price <= 0 ? null : intdiv((int) $pa->cost_limit, (int) $pa->minute_price) * 60;
    }

    /** Closes the record of a call once, and asks for its summary. */
    private function finish(object $rec, string $outcome): void
    {
        $now = DB::table('phone_assistant_calls')->where('id', $rec->id)->first();
        if (! $now || $now->ended_at !== null) {
            return;
        }
        $pa = $this->row((string) $rec->channel_id);
        $seconds = $this->elapsed($now);
        // A message or a booking is the result of the call, whatever ended it. A transfer and a limit are named.
        $kept = in_array($now->outcome, ['message', 'booked'], true) && ! in_array($outcome, ['transferred', 'limit'], true);
        $closed = DB::table('phone_assistant_calls')->where('id', $rec->id)->whereNull('ended_at')->update([
            'outcome' => $kept ? $now->outcome : $outcome, 'ended_at' => now(), 'seconds' => $seconds,
            'cost_estimate' => self::cost($pa->minute_price ?? null, $seconds), 'stream_mark' => null, 'updated_at' => now(),
        ]);
        $rec->ended_at = now();
        if ($closed === 0) {
            // Another request closed the call at the same moment and asked for the summary.
            return;
        }
        SummarizePhoneCall::dispatch((string) $rec->id);
    }

    /** What the model is told about the call. Nothing private of the owner is in it. */
    private function facts(object $channel, object $rec, object $pa): array
    {
        $owner = $this->owner($channel);
        $may = $this->may($pa, $rec);
        $types = [];
        if (in_array('book', $may, true) && Schema::hasTable('appointment_types') && $this->bookable($channel, $rec)) {
            $types = DB::table('appointment_types')->where('user_id', $channel->user_id)->where('active', true)->orderBy('name')->limit(12)->get(['slug', 'name', 'minutes'])
                ->map(fn ($t) => ['slug' => (string) $t->slug, 'name' => (string) $t->name, 'minutes' => (int) $t->minutes])->all();
        }
        $zone = (string) (DB::table('users')->where('id', $channel->user_id)->value('timezone') ?: 'UTC');
        $hours = $pa->days === null && $pa->starts_min === null ? null : [
            'days' => $pa->days === null || $pa->days === '' ? [] : array_map('intval', str_split((string) $pa->days)),
            'starts' => (string) self::clock($pa->starts_min), 'ends' => (string) self::clock($pa->ends_min),
        ];

        return [
            'for' => $owner['name'] !== '' ? $owner['name'] : __('the person you called'), 'organization' => $owner['type'] === 'organization',
            'instructions' => trim((string) $pa->instructions), 'language' => (string) $rec->language, 'kind' => (string) $rec->caller_kind,
            'acts' => $may, 'open' => $this->open($channel, $pa), 'hours' => $hours, 'types' => $types,
            'now' => rescue(fn () => Carbon::now()->setTimezone($zone)->format('l Y-m-d H:i'), Carbon::now()->format('l Y-m-d H:i'), false),
        ];
    }

    /** Adds one line to the call: to the short memory of the model, and sealed on the record when the owner keeps the words. */
    private function keep(object $rec, string $who, string $text, bool $stored): void
    {
        $history = self::history($rec);
        $history[] = ['role' => $who === 'caller' ? 'user' : 'assistant', 'content' => $text];
        Cache::put(self::historyKey($rec), Crypt::encryptString((string) json_encode(array_slice($history, -2 * self::MAX_TURNS))), now()->addMinutes(self::MINUTES_MAX + 30));
        if (! $stored) {
            return;
        }
        $lines = self::opened(DB::table('phone_assistant_calls')->where('id', $rec->id)->first()) ?? [];
        $lines[] = ['who' => $who, 'text' => $text];
        DB::table('phone_assistant_calls')->where('id', $rec->id)->update(['words' => Crypt::encryptString((string) json_encode($lines)), 'updated_at' => now()]);
    }

    /** @return list<array{role: string, content: string}> the short memory of a call, sealed in the cache */
    private static function history(object $rec): array
    {
        try {
            $sealed = Cache::get(self::historyKey($rec));
            $lines = is_string($sealed) ? json_decode(Crypt::decryptString($sealed), true) : null;
        } catch (\Throwable) {
            return [];
        }

        return is_array($lines) ? array_values(array_filter($lines, fn ($l) => is_array($l) && is_string($l['role'] ?? null) && is_string($l['content'] ?? null))) : [];
    }

    /** @return list<array{who: string, text: string}>|null the kept words of a call, opened */
    private static function opened(?object $rec): ?array
    {
        if (! $rec || $rec->words === null) {
            return null;
        }
        try {
            $lines = json_decode(Crypt::decryptString((string) $rec->words), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($lines) ? array_values(array_filter($lines, fn ($l) => is_array($l) && is_string($l['who'] ?? null) && is_string($l['text'] ?? null))) : null;
    }

    private function listen(object $channel, object $call, string $say): string
    {
        return TwilioVoice::twiml(
            '<Gather input="speech"'.TwilioVoice::lang().' speechTimeout="auto" timeout="8" action="'.TwilioVoice::x(TwilioChannel::hook($channel, 'attendant', (string) $call->id)).'">'
            .'<Say'.TwilioVoice::lang().'>'.TwilioVoice::x($say).'</Say></Gather>'
            // Silence: the turn address gets no words and says goodbye.
            .'<Redirect method="POST">'.TwilioVoice::x(TwilioChannel::hook($channel, 'attendant', (string) $call->id)).'</Redirect>'
        );
    }

    public static function historyKey(object $rec): string
    {
        return 'pha:history:'.$rec->id;
    }

    public static function nextKey(object $rec): string
    {
        return 'pha:next:'.$rec->id;
    }

    /** The estimated cost of some seconds at the owner's price for a minute, or null with no price. */
    public static function cost(mixed $minutePrice, int $seconds): ?int
    {
        return $minutePrice === null ? null : (int) ceil($seconds / 60) * (int) $minutePrice;
    }

    /** A kept amount as the number the owner wrote ("0.02"), or null. */
    private static function money(mixed $units): ?string
    {
        return $units === null ? null : rtrim(rtrim(number_format((int) $units / self::MONEY_UNIT, 4, '.', ''), '0'), '.');
    }

    /** A written amount in kept units. Null for an empty field, false for a wrong one. */
    private static function units(mixed $written, int $max): int|false|null
    {
        $v = trim(is_scalar($written) ? str_replace(',', '.', (string) $written) : '');
        if ($v === '') {
            return null;
        }
        if (! preg_match('/^\d{1,6}(\.\d{1,4})?$/', $v) || (float) $v > $max) {
            return false;
        }

        return (int) round((float) $v * self::MONEY_UNIT);
    }

    /** @return list<string> a saved JSON list, cut to the allowed values, in the saved order */
    private static function list(mixed $json, array $allowed): array
    {
        $saved = is_string($json) ? json_decode($json, true) : null;
        $out = [];
        foreach (is_array($saved) ? $saved : [] as $v) {
            if (is_string($v) && in_array($v, $allowed, true) && ! in_array($v, $out, true)) {
                $out[] = $v;
            }
        }

        return $out;
    }

    private static function clock(mixed $minutes): ?string
    {
        return $minutes === null ? null : sprintf('%02d:%02d', intdiv((int) $minutes, 60), (int) $minutes % 60);
    }
}
