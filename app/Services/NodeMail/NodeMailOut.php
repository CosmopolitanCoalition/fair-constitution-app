<?php

namespace App\Services\NodeMail;

use App\Models\User;
use App\Services\Messages\DirectMessages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;

/**
 * Lane node-mail (W-0501, W-0683): mail that leaves a person of this node, and the account mails.
 *
 * A person's mail waits in the existing approval list (mail_drafts): a draft is "pending" until its
 * owner says yes in a signed-in session, and only then "approved". sweep() takes the approved
 * drafts of the account NodeMailInbox::ACCOUNT, a bounded batch at a time, and sends each one the
 * way MailRoute names for each address: into the inbox here, over the mesh link, or out through the
 * node's mail server, signed with the key of the sender's domain (NodeMailKeys). Nothing is sent
 * that its owner did not approve.
 *
 * The account mails (a password link, an address confirmation) go through line(): the node's own
 * server when it is on, else the mailer the node is set up with when that is a real mail line.
 */
class NodeMailOut
{
    /** A mailer that only writes to a log or drops the mail is not a mail line. */
    private const NOT_A_LINE = ['log', 'null'];

    /** How many times a draft is tried before it is left for the person to look at. */
    private const MAX_TRIES = 5;

    public function __construct(
        private readonly NodeMailSettings $settings,
        private readonly NodeMailDomains $domains,
        private readonly NodeMailKeys $keys,
        private readonly NodeMailInbox $inbox,
        private readonly MailRoute $routes,
    ) {}

    /** Is the node's own mail server on, with a domain and a mailer to reach it? */
    public function ownServer(): bool
    {
        $mailer = (string) config('nodemail.mailer', 'node');

        return $this->settings->enabled() && $this->domains->mailHost() !== null && is_array(config('mail.mailers.'.$mailer));
    }

    /** The mailer the node sends with, or null when it cannot send mail. */
    public function line(): ?string
    {
        if ($this->ownServer()) {
            return (string) config('nodemail.mailer', 'node');
        }
        $mailer = config('mail.default');
        if (! is_string($mailer) || $mailer === '' || in_array($mailer, self::NOT_A_LINE, true) || ! is_array(config('mail.mailers.'.$mailer))) {
            return null;
        }

        return filter_var((string) config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false ? $mailer : null;
    }

    public function canSend(): bool
    {
        return $this->line() !== null;
    }

    /**
     * Sends one account mail. Returns true when the mail line took it.
     */
    public function system(string $to, string $subject, string $text): bool
    {
        $line = $this->line();
        if ($line === null) {
            return false;
        }
        try {
            if ($this->ownServer()) {
                $host = (string) $this->domains->mailHost();
                $domain = (string) $this->domains->origin() ?: substr($host, 5);
                $email = (new Email)->from(new Address('no-reply@'.$domain, (string) config('app.name', 'Statecraft')))
                    ->to($to)->subject($subject)->text($text);
                $this->transmit($line, $this->keys->sign($email, $domain));
            } else {
                Mail::mailer($line)->raw($text, fn ($m) => $m->to($to)->subject($subject));
            }

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Sends the approved drafts of this node's mail account. Returns how many were sent.
     */
    public function sweep(?int $batch = null): int
    {
        if (! Schema::hasTable('mail_drafts') || ! Schema::hasTable('node_mail_log')) {
            return 0;
        }
        $batch = max(1, min(500, $batch ?? (int) config('nodemail.send_batch', 50)));
        $drafts = DB::table('mail_drafts')->where('account', NodeMailInbox::ACCOUNT)->where('status', 'approved')
            ->orderBy('approved_at')->limit($batch)->get();
        $sent = 0;
        foreach ($drafts as $draft) {
            $sent += $this->sendDraft($draft) === 'sent' ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Sends one approved draft. The answer is sent, waiting (try again later) or failed.
     */
    public function sendDraft(object $draft): string
    {
        $uid = (string) $draft->user_id;
        // The draft is claimed by its state. Only an approved draft is sent.
        if (DB::table('mail_drafts')->where('id', $draft->id)->value('status') !== 'approved') {
            return 'failed';
        }
        $user = User::query()->find($uid);
        $from = $user ? $this->domains->addressOf($uid) : null;
        if ($user === null || $from === null) {
            return $this->fail($draft, __('You have no address on this box to send from.'));
        }
        // Tries are counted since the owner's last yes. After the last try the draft goes back to the
        // approval list, so it does not hold its place at the head of every later batch.
        $tries = DB::table('node_mail_log')->where('draft_id', $draft->id)->where('outcome', 'failed')
            ->when(! empty($draft->approved_at), fn ($q) => $q->where('created_at', '>=', $draft->approved_at))->count();
        if ($tries >= self::MAX_TRIES) {
            return $this->fail($draft, __('The message could not be sent after several tries.'));
        }
        if (DB::table('node_mail_log')->where('user_id', $uid)->where('direction', 'out')->where('outcome', 'sent')->where('created_at', '>', now()->subHour())->count()
            >= $this->settings->limit('outbound_per_person_hour')) {
            return 'waiting';
        }

        $to = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) json_decode((string) $draft->to_addresses, true))));
        $outside = [];
        $routes = [];
        foreach ($to as $address) {
            $route = $this->routes->route($user, $address);
            $routes[] = $route;
            if ($route['way'] === 'none') {
                return $this->fail($draft, __('This address cannot be reached: :address', ['address' => mb_substr($address, 0, 120)]));
            }
            if ($route['way'] === 'mail') {
                $outside[] = $route['address'];
            }
        }
        if ($outside !== [] && ! $this->ownServer()) {
            return $this->fail($draft, __('The mail server of this box is off.'));
        }

        // The mail is built once. The copies for this node and for the mail server are the same text.
        $email = self::build($draft, $from, $to);
        // A retry after a partial failure skips the addresses that were reached already.
        $done = DB::table('node_mail_log')->where('draft_id', $draft->id)->where('outcome', 'sent')->pluck('peer')->all();
        try {
            foreach ($routes as $route) {
                if (in_array(mb_substr($route['address'], 0, 255), $done, true)) {
                    continue;
                }
                if (! empty($route['hosted'])) {
                    $state = $this->inbox->takeHosted($email->toString(), $from, $route['address'], $route);
                    if ($state !== 'kept') {
                        throw new \RuntimeException(__('The hosted inbox did not take the message: :state.', ['state' => $state]));
                    }
                    $this->log($uid, $from, $route['address'], 'here', 'sent', (string) $draft->id);
                } elseif ($route['way'] === 'here') {
                    $this->inbox->store($email->toString(), $from, $route['address'], $route['users'] ?? []);
                    $this->log($uid, $from, $route['address'], 'here', 'sent', (string) $draft->id);
                } elseif ($route['way'] === 'mesh') {
                    if (! $this->toHosted($route, $from, $email->toString())) {
                        $this->overMesh($user, $route['address'], $draft);
                    }
                    $this->log($uid, $from, $route['address'], 'mesh', 'sent', (string) $draft->id);
                }
            }
            $outside = array_values(array_filter($outside, fn ($a) => ! in_array(mb_substr($a, 0, 255), $done, true)));
            if ($outside !== []) {
                $signed = $this->keys->sign($email, NodeMailDomains::domainOf($from), $uid);
                $this->transmit((string) config('nodemail.mailer', 'node'), $signed, $from, $outside);
                foreach ($outside as $address) {
                    $this->log($uid, $from, $address, 'mail', 'sent', (string) $draft->id);
                }
            }
        } catch (\Throwable $e) {
            report($e);

            return $this->fail($draft, __('The message could not be sent. It is tried again.'), false);
        }
        DB::table('mail_drafts')->where('id', $draft->id)->where('status', 'approved')->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);

        return 'sent';
    }

    /** @param list<string> $to */
    public static function build(object $draft, string $from, array $to): Email
    {
        $email = (new Email)->from(new Address($from))->to(...$to)
            ->subject((string) $draft->subject)->text((string) $draft->body);
        $domain = NodeMailDomains::domainOf($from);
        // The id comes from the draft, so a retry carries the same id and an inbox here stores it once.
        $email->getHeaders()->addIdHeader('Message-ID', strtolower((string) $draft->id).'@'.$domain);
        if (! empty($draft->in_reply_to)) {
            $reply = trim((string) $draft->in_reply_to, " <>");
            // Only a message id of the usual shape is copied. Anything else is left out.
            if (preg_match('/^[^\s<>@]{1,150}@[A-Za-z0-9.-]{1,100}$/', $reply) === 1) {
                $email->getHeaders()->addIdHeader('In-Reply-To', $reply);
            }
        }

        return $email;
    }

    /**
     * Hands a message to a mailer's transport. A signed message is sent as it is, so the signature stays good.
     *
     * @param  list<string>|null  $recipients
     */
    private function transmit(string $mailer, Message $message, ?string $from = null, ?array $recipients = null): void
    {
        $envelope = $from !== null && $recipients !== null
            ? new Envelope(new Address($from), array_map(fn ($a) => new Address($a), $recipients))
            : Envelope::create($message);
        Mail::mailer($mailer)->getSymfonyTransport()->send($message, $envelope);
    }

    /**
     * W-0508: an address with a plus chain may be an inbox that the other box hosts. That box is asked
     * first. False when it hosts no such inbox, so the message goes to the conversation.
     */
    private function toHosted(array $route, string $from, string $raw): bool
    {
        if (! str_contains((string) strstr($route['address'], '@', true), '+') || empty($route['server_id'])) {
            return false;
        }
        $answer = app(Hosted\HostedWire::class)->tell((string) $route['server_id'], ['type' => 'mail', 'from' => $from, 'to' => $route['address'], 'raw' => base64_encode($raw)]);
        $state = $answer[1]['state'] ?? null;
        if (in_array($state, ['slow_down', 'too_big'], true)) {
            throw new \RuntimeException(__('The hosted inbox did not take the message: :state.', ['state' => $state]));
        }

        return $state === 'kept';
    }

    /** Sends the text over the mesh link, through the conversation with that person. */
    private function overMesh(User $user, string $address, object $draft): void
    {
        $messages = app(DirectMessages::class);
        $started = $messages->start($user, $address);
        if (($started['state'] ?? '') !== 'ready' || empty($started['id'])) {
            throw new \RuntimeException((string) ($started['problem'] ?? __('The conversation could not be started.')));
        }
        $subject = trim((string) $draft->subject);
        $answer = $messages->send($user, (string) $started['id'], ($subject === '' ? '' : $subject."\n\n").(string) $draft->body);
        if (isset($answer['problem']) || isset($answer['missing'])) {
            throw new \RuntimeException((string) ($answer['problem'] ?? __('The conversation is gone.')));
        }
    }

    private function fail(object $draft, string $note, bool $final = true): string
    {
        DB::table('node_mail_log')->insert([
            'id' => (string) Str::uuid(), 'direction' => 'out', 'user_id' => (string) $draft->user_id, 'outcome' => 'failed',
            'draft_id' => (string) $draft->id, 'note' => mb_substr($note, 0, 200), 'bytes' => 0, 'created_at' => now(),
        ]);
        if ($final) {
            // The draft goes back to the approval list with the reason, so the person sees it and decides again.
            DB::table('mail_drafts')->where('id', $draft->id)->where('status', 'approved')->update(['status' => 'pending', 'updated_at' => now()]);
            \App\Services\Outside\OutsideThreads::mailFailed((string) $draft->id, $note);
        }

        return $final ? 'failed' : 'waiting';
    }

    private function log(string $uid, string $from, string $to, string $way, string $outcome, string $draftId): void
    {
        DB::table('node_mail_log')->insert([
            'id' => (string) Str::uuid(), 'direction' => 'out', 'peer' => mb_substr($to, 0, 255), 'local' => mb_substr($from, 0, 255),
            'user_id' => $uid, 'way' => $way, 'outcome' => $outcome, 'draft_id' => $draftId, 'bytes' => 0, 'created_at' => now(),
        ]);
    }
}
