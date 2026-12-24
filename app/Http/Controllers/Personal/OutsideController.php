<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use App\Services\Outside\OutsideThreads;
use App\Services\Outside\TelephoneChannel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * People outside the mesh (W-0547): the page that lists a person's email and telephone threads
 * with people who have no node, the reply that waits for the person's yes, the channels, and the
 * webhook a telephone provider posts to. Everything but the webhook is the signed-in person's own.
 * The webhook has no session: its guard is the provider's signature.
 */
class OutsideController extends Controller
{
    public function __construct(private readonly OutsideThreads $threads) {}

    public function show(Request $request)
    {
        return Inertia::render('Personal/Outside', $this->view((string) $request->user()->id));
    }

    public function list(Request $request)
    {
        return response()->json($this->view((string) $request->user()->id));
    }

    public function thread(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        $thread = $this->threads->thread($uid, $id);
        abort_unless($thread, 404);

        return response()->json($this->threadView($uid, $id));
    }

    /** Begins a conversation with an address or a number. The first message waits for the person's yes. */
    public function begin(Request $request)
    {
        $d = $request->validate(['kind' => 'required|in:email,telephone', 'address' => 'required|string|max:255', 'body' => 'required|string|max:5000', 'from' => 'nullable|string|max:80']);
        $uid = (string) $request->user()->id;
        $held = $this->threads->begin($uid, $d['kind'], $d['address'], $d['body'], $d['from'] ?? null);
        abort_if(is_string($held), 422, is_string($held) ? $held : '');

        return response()->json($this->threadView($uid, (string) $held->thread_id));
    }

    /** W-0548: the ways this person can reach somebody outside: the accounts a mail goes out from, a text service, and a line that places calls. */
    public function ways(Request $request)
    {
        $uid = (string) $request->user()->id;

        return response()->json([
            'senders' => app(\App\Services\Mailboxes\Mailboxes::class)->senders($uid),
            'telephone' => $this->threads->has($uid, 'telephone'),
            'call' => app(\App\Services\Outside\PhoneLine::class)->ready($uid) || app(\App\Services\Outside\Softphone::class)->connected($uid),
        ]);
    }

    /** W-0548: the newest calls of the person, for the phone page. */
    public function calls(Request $request)
    {
        return response()->json(['calls' => $this->threads->recentCalls((string) $request->user()->id)]);
    }

    /** W-0547: calls a number the person typed. The call stands in the conversation with that number. */
    public function callNumber(Request $request)
    {
        $d = $request->validate(['number' => 'required|string|max:40']);
        $uid = (string) $request->user()->id;
        $asked = $this->threads->callNumber($uid, $d['number']);
        abort_if(is_string($asked), 422, is_string($asked) ? $asked : '');

        return response()->json($this->threadView($uid, (string) $asked->thread_id) + ['call' => $asked->status]);
    }

    /** Holds a reply. Nothing is sent until the person presses Send. */
    public function reply(Request $request, string $id)
    {
        $d = $request->validate(['body' => 'required|string|max:5000']);
        $uid = (string) $request->user()->id;
        abort_unless($this->threads->thread($uid, $id), 404);
        $held = $this->threads->reply($uid, $id, $d['body']);
        abort_if(is_string($held), 422, is_string($held) ? $held : '');

        return response()->json($this->threadView($uid, $id));
    }

    /** The person's yes for one held message. Only a signed-in session reaches here. */
    public function send(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        $own = DB::table('outside_messages')->where('id', $id)->where('user_id', $uid)->first(['thread_id']);
        abort_unless($own, 404);
        $sent = $this->threads->approve($uid, $id);
        abort_if(is_string($sent), 409, is_string($sent) ? $sent : '');

        return response()->json($this->threadView($uid, (string) $own->thread_id));
    }

    public function discard(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        $own = DB::table('outside_messages')->where('id', $id)->where('user_id', $uid)->first(['thread_id']);
        abort_unless($own, 404);
        abort_unless($this->threads->discard($uid, $id), 409, __('That message is not waiting for your yes.'));

        return response()->json($this->threadView($uid, (string) $own->thread_id));
    }

    /** Asks for a voice call. A Twilio number places it. Otherwise the answer says a telephone service is needed. */
    public function call(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        abort_unless($this->threads->thread($uid, $id), 404);
        $asked = $this->threads->askCall($uid, $id);
        abort_if(is_string($asked), 422, is_string($asked) ? $asked : '');

        return response()->json($this->threadView($uid, $id) + ['call' => $asked->status]);
    }

    public function saveChannel(Request $request)
    {
        $d = $request->validate([
            'id' => 'nullable|uuid', 'kind' => 'required|in:email,telephone', 'label' => 'nullable|string|max:80', 'account' => 'nullable|string|max:80',
            'secret_id' => 'nullable|uuid', 'signing_secret_id' => 'nullable|uuid', 'enabled' => 'nullable|boolean', 'config' => 'nullable|array|max:30',
        ]);
        $uid = (string) $request->user()->id;
        $saved = $this->threads->saveChannel($uid, $d);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return response()->json($this->view($uid));
    }

    public function removeChannel(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        abort_unless($this->threads->removeChannel($uid, $id), 404);

        return response()->json($this->view($uid));
    }

    /**
     * The address a telephone provider posts an inbound text to. The token names the channel.
     * A request with a wrong or missing signature is refused and nothing is stored.
     */
    public function hook(Request $request, string $token)
    {
        $channel = $this->threads->channelByToken($token);
        abort_unless($channel, 404);
        $adapter = $this->threads->adapter((string) $channel->kind, $channel);
        abort_unless($adapter->verify($request, $channel), 403, __('The signature is not valid.'));
        // Lane reader-language: what an incoming text makes (a notice, an automatic reply) is in the language of the owner of the channel.
        \App\Support\ReaderLanguage::useFor((string) ($channel->user_id ?? ''));

        return response()->json(['ok' => true, 'stored' => $this->threads->take($channel, $adapter->receive($channel, $request))]);
    }

    /** @return array<string, mixed> */
    private function threadView(string $uid, string $threadId): array
    {
        // The messages are read first: opening a thread marks it read and brings message states up to date.
        $messages = $this->threads->messages($uid, $threadId);
        $threads = $this->threads->threads($uid);

        $thread = $threads->firstWhere('id', $threadId);

        return ['thread' => $thread, 'messages' => $messages, 'threads' => $threads, 'can_reply' => $thread !== null && $this->threads->has($uid, $thread['kind'])];
    }

    /** @return array<string, mixed> everything the page shows. A credential is a name and an id, never its secret. */
    private function view(string $uid): array
    {
        $this->threads->collect($uid);
        $credentials = app(CredentialAccess::class)->usableBy($uid)
            ->map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'owner' => $c['owner_label']])->values();

        return [
            'threads' => $this->threads->threads($uid),
            'channels' => $this->threads->channels($uid),
            'credentials' => $credentials,
            'accounts' => $this->mailAccounts($uid),
            // The accounts a new mail can go out from. A Microsoft or Google account only reads, so it is not one.
            'senders' => app(\App\Services\Mailboxes\Mailboxes::class)->senders($uid),
            'choices' => ['auth' => TelephoneChannel::AUTH, 'formats' => TelephoneChannel::FORMATS, 'schemes' => TelephoneChannel::SCHEMES, 'defaults' => TelephoneChannel::DEFAULTS],
            // Lane twilio-calls (W-0622): the person's Twilio numbers, their call rules and recent calls.
            'phone' => app(\App\Services\Outside\TwilioNumbers::class)->view($uid),
        ];
    }

    /** @return list<string> the mail accounts this person has: connected accounts and the mailboxes their mail came from */
    private function mailAccounts(string $uid): array
    {
        $connected = Schema::hasTable('user_integrations')
            ? DB::table('user_integrations')->where('user_id', $uid)->where('enabled', true)->limit(50)->pluck('provider')
                ->filter(fn ($p) => in_array(Integrations::base((string) $p), ['microsoft', 'google'], true))
            : collect();
        $used = DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->distinct()->limit(20)->pluck('account');

        // W-0547: a connected mailbox can carry conversations before its first mail is copied.
        $connected = $connected->merge(array_column(app(\App\Services\Mailboxes\Mailboxes::class)->list($uid), 'account'));

        return $connected->merge($used)->map(fn ($a) => (string) $a)->unique()->values()->all();
    }
}
