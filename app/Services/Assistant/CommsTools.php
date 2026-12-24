<?php

namespace App\Services\Assistant;

use App\Services\Integrations\Integrations;
use App\Services\Mailboxes\Mailboxes;
use App\Services\NodeMail\NodeMailInbox;
use App\Services\Outside\PhoneLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work row W-0915: the assistant tools that reach another person: mail (draft_mail), a text
 * (texts) and a phone call (phone).
 *
 * THE APPROVAL COMES FIRST. Each tool is of class A in the catalog (ToolCatalog). The permission
 * check (AssistantAccess) answers "needs approval", so AssistantService::runTool makes the approval
 * card with the values below, and run() is reached only from AssistantService::runApproved after the
 * person approved that card. The card names the person and the address or number, and the words.
 *
 * WHAT EACH TOOL DOES AFTER THE YES
 *   draft_mail  puts the mail in the person's outgoing mail as approved (mail_drafts, status
 *               "approved"). The approved card is the owner's yes, the same yes the approval list
 *               records (ConnectionsController::approveDraft). NodeMailOut or MailboxOut sends it.
 *   texts       sends the text through the person's text service, the same request as the texts
 *               page (ServicesApiController::sendText).
 *   phone       dials through the person's softphone, the same request as the phone page
 *               (ServicesApiController::dial).
 *
 * A name is looked up in the person's own contacts. The contacts store must be open to the
 * assistant, and a locked contact is not found. An address or a number may also be said as it is.
 * Nothing here keeps the words outside the approval card and the outgoing mail itself.
 */
class CommsTools
{
    public const TOOLS = ['draft_mail', 'texts', 'phone'];

    /** A number a text service and a softphone take: a plus, the country code and the number. */
    private const NUMBER = '/^\+[1-9][0-9]{6,14}$/';

    public function __construct(private readonly Integrations $integrations) {}

    /**
     * The values in the person's words, or null when the words are not a request of this tool.
     * The words keep their capital letters. The router reads them with this one grammar.
     *
     * @return array<string, string>|null
     */
    public static function words(string $toolId, string $message): ?array
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $said = trim($message);
        $said = $lex->match('comms_lead', $said, raw: true)['rest'] ?? $said;
        if ($toolId === 'draft_mail') {
            // The first word that ends the name counts: "about" for a subject, or "saying" for the text.
            $m = $lex->match('comms_mail_about', $said, raw: true);
            $plain = $lex->match('comms_mail', $said, raw: true);
            if ($m === null || ($plain !== null && mb_strlen($plain['name']) < mb_strlen($m['name']))) {
                $m = $plain;
            }

            return $m === null ? null : ['to' => $m['name'], 'subject' => $m['subject'] ?? '', 'body' => $m['value']];
        }
        if ($toolId === 'texts') {
            $m = $lex->match('comms_text', $said, raw: true);

            return $m === null ? null : ['to' => $m['name'], 'body' => $m['value']];
        }
        if ($toolId === 'phone') {
            $m = $lex->match('comms_call', (string) preg_replace('/[.!]$/', '', $said), ['name' => [null, '.{2,60}?']], raw: true);

            return $m === null || $lex->starts('comms_call_not', \App\Services\Assistant\Voice\CommandWords::norm($m['name'])) ? null : ['to' => $m['name']];
        }

        return null;
    }

    /**
     * The values the approval card shows, in a fixed order. A name is resolved to the contact and
     * its address or number, so the card says exactly where the mail, the text or the call goes.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    public function prepared(string $userId, string $toolId, array $args): array
    {
        $to = trim((string) ($args['to'] ?? ''));
        $out = ['to' => $to];
        if ($to !== '') {
            $found = $this->reach($userId, $toolId, $to);
            if (isset($found['name'])) {
                $out = ['to' => $found['name'], ($toolId === 'draft_mail' ? 'address' : 'number') => $found['at']];
            }
        }

        return match ($toolId) {
            'draft_mail' => $out + ['subject' => self::subject((string) ($args['subject'] ?? ''), (string) ($args['body'] ?? '')), 'body' => mb_substr(trim((string) ($args['body'] ?? '')), 0, 20000)],
            'texts' => $out + ['body' => mb_substr(trim((string) ($args['body'] ?? '')), 0, 1600)],
            default => $out,
        };
    }

    /**
     * What is missing before the card, or null. A request that cannot be done files no card.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        $to = trim((string) ($args['to'] ?? ''));
        if ($to === '') {
            return match ($toolId) {
                'draft_mail' => __('Who is the mail for? For example: send an email to Sam saying I will be late.'),
                'texts' => __('Who is the text for? For example: text Sam saying I am on my way.'),
                default => __('Who should I call? For example: call Sam.'),
            };
        }
        if (in_array($toolId, ['draft_mail', 'texts'], true) && trim((string) ($args['body'] ?? '')) === '') {
            return __('What should it say? Say the words after the word saying.');
        }
        $found = $this->reach($userId, $toolId, $to);
        if (isset($found['no'])) {
            return $found['no'];
        }
        if ($toolId === 'texts' && ! $this->connected($userId, 'texts') && ! $this->line($userId)) {
            return __('Texts are not set up. Connect a text service under Connected services.');
        }
        if ($toolId === 'phone' && ! ($this->line($userId) && ! $this->connected($userId, 'phone'))) {
            if (! $this->connected($userId, 'phone')) {
                return __('The phone is not connected.');
            }
            if ($this->sipDomain($userId) === '') {
                return __('The phone is not fully set up. Set the SIP domain under Connected services.');
            }
        }

        return null;
    }

    /**
     * Runs one approved request. Reached only from AssistantTools::run, after the approval card.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        $args = $this->prepared($userId, $toolId, $args);
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $found = $this->reach($userId, $toolId, (string) $args['to']);
        [$name, $at] = [(string) $found['name'], (string) $found['at']];

        return match ($toolId) {
            'draft_mail' => $this->mail($userId, $name, $at, (string) $args['subject'], (string) $args['body']),
            'texts' => $this->text($userId, $name, $at, (string) $args['body']),
            default => $this->dial($userId, $name, $at),
        };
    }

    // ------------------------------------------------------------------ the acts

    /** @return array{text: string, data: array<string, mixed>} */
    private function mail(string $userId, string $name, string $address, string $subject, string $body): array
    {
        $id = (string) Str::uuid();
        DB::table('mail_drafts')->insert([
            'id' => $id, 'user_id' => $userId, // W-0547: the address on this box when the person has one, else their connected mailbox.
            'account' => app(Mailboxes::class)->senders($userId)[0]['account'] ?? NodeMailInbox::ACCOUNT, 'to_addresses' => json_encode([$address]),
            'subject' => mb_substr($subject, 0, 400), 'body' => $body, 'in_reply_to' => null,
            'status' => 'approved', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['text' => __('Your mail to :name is approved. It goes out from your outgoing mail.', ['name' => $name]), 'data' => ['draft' => $id]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function text(string $userId, string $name, string $number, string $body): array
    {
        // W-0547: the person's own number sends the text, so it stands in the one list of conversations.
        if ($this->line($userId)) {
            [$sent, $say] = app(PhoneLine::class)->text($userId, $name, $number, $body);

            return ['text' => $say, 'data' => $sent ? ['sent' => true] : []];
        }
        $cfg = $this->integrations->load($userId, 'texts');
        $client = $this->integrations->client($userId, 'texts');
        if ($cfg === null || $client === null) {
            return ['text' => __('Texts are not set up. Connect a text service under Connected services.'), 'data' => []];
        }
        try {
            $ok = $client->asForm()->post('/Messages.json', ['To' => $number, 'From' => (string) ($cfg['config']['from_number'] ?? ''), 'Body' => $body])->successful();
        } catch (\Throwable) {
            return ['text' => __('The text service did not answer. Nothing was sent.'), 'data' => []];
        }

        return $ok ? ['text' => __('Text sent to :name.', ['name' => $name]), 'data' => ['sent' => true]] : ['text' => __('The text service refused the message.'), 'data' => []];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function dial(string $userId, string $name, string $number): array
    {
        // W-0622: with no softphone the person's own number places the call.
        if (! $this->connected($userId, 'phone') && $this->line($userId)) {
            [$placed, $say] = app(PhoneLine::class)->call($userId, $name, $number);

            return ['text' => $say, 'data' => $placed ? ['dialled' => true] : []];
        }
        $domain = $this->sipDomain($userId);
        $client = $this->integrations->client($userId, 'phone');
        if ($client === null || $domain === '') {
            return ['text' => __('The phone is not fully set up.'), 'data' => []];
        }
        try {
            $ok = $client->post('/dial', ['uri' => 'sip:'.ltrim($number, '+').'@'.$domain])->successful();
        } catch (\Throwable) {
            return ['text' => __('The phone service did not answer.'), 'data' => []];
        }

        return $ok ? ['text' => __('Calling :name.', ['name' => $name]), 'data' => ['dialled' => true]] : ['text' => __('The phone service refused the call.'), 'data' => []];
    }

    // ------------------------------------------------------------------ the person and the line

    /**
     * Where a request goes: a name and an address or number, or the sentence that says why not.
     * An address or a number said as it is goes there. A name is one of the person's own contacts.
     *
     * @return array{name: string, at: string}|array{no: string}
     */
    private function reach(string $userId, string $toolId, string $to): array
    {
        $mail = $toolId === 'draft_mail';
        if ($mail && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['name' => $to, 'at' => $to];
        }
        $digits = (string) preg_replace('/[^0-9+]/', '', $to);
        if (! $mail && preg_match('/^[0-9+\s().-]+$/', $to) && strlen(ltrim($digits, '+')) >= 7) {
            $number = str_starts_with($digits, '+') ? $digits : '+'.$digits;

            return preg_match(self::NUMBER, $number) ? ['name' => $number, 'at' => $number] : ['no' => __('Say the number with its country code.')];
        }
        if (($no = app(AssistantAccess::class)->refusal($userId, 'contacts')) !== null) {
            return ['no' => $no];
        }
        $column = $mail ? 'email' : 'phone';
        $name = mb_strtolower($to);
        $found = DB::table('crm_contacts')->where('user_id', $userId)->whereNull('deleted_at')->whereNotNull($column)->where('contact_class', '!=', 'blocked')
            ->whereRaw('lower(name) like ?', ['%'.addcslashes($name, '%_\\').'%'])
            // Lane locked-assistant (W-0608): a locked contact is not found by the assistant.
            ->tap(fn ($q) => app(Locked\LockedAnswers::class)->filter($q, $userId, 'contact'))->orderBy('name')->limit(5)->get(['name', $column]);
        $exact = $found->filter(fn ($c) => mb_strtolower((string) $c->name) === $name)->values();
        if ($found->isEmpty()) {
            return ['no' => $mail ? __('I do not have an email address for :to.', ['to' => $to]) : __('I do not have a number for :to.', ['to' => $to])];
        }
        if ($found->count() > 1 && $exact->count() !== 1) {
            return ['no' => __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->implode(', ')])];
        }
        $c = $exact->count() === 1 ? $exact[0] : $found[0];
        $at = trim((string) $c->{$column});
        if ($mail) {
            return filter_var($at, FILTER_VALIDATE_EMAIL) ? ['name' => (string) $c->name, 'at' => $at] : ['no' => __('The email address of :name is not valid.', ['name' => $c->name])];
        }
        $number = (string) preg_replace('/[^0-9+]/', '', $at);

        return preg_match(self::NUMBER, $number) ? ['name' => (string) $c->name, 'at' => $number]
            : ['no' => __('The number of :name has no country code. Add it with a plus on the contact first.', ['name' => $c->name])];
    }

    private function connected(string $userId, string $provider): bool
    {
        return \App\Services\Credentials\ServiceUses::within(\App\Services\Credentials\ServiceUses::ASSISTANT_TOOLS, fn () => $this->integrations->load($userId, $provider) !== null, $no) && $no === null;
    }

    /** Does the person have a phone number of their own on this box that the assistant may use? */
    private function line(string $userId): bool
    {
        $line = app(PhoneLine::class);

        return $line->ready($userId) && $line->refusal($userId) === null;
    }

    private function sipDomain(string $userId): string
    {
        $cfg = \App\Services\Credentials\ServiceUses::within(\App\Services\Credentials\ServiceUses::ASSISTANT_TOOLS, fn () => $this->integrations->load($userId, 'phone'), $no);

        return (string) preg_replace('/[^A-Za-z0-9.\-]/', '', (string) (is_array($cfg) ? ($cfg['config']['sip_domain'] ?? '') : ''));
    }

    /** The subject the person gave, or the first words of the mail. */
    private static function subject(string $subject, string $body): string
    {
        $subject = trim($subject);
        if ($subject !== '') {
            return mb_substr($subject, 0, 400);
        }
        $words = preg_split('/\s+/u', trim($body)) ?: [];
        $first = implode(' ', array_slice($words, 0, 8));

        return $first === '' ? __('A message') : mb_substr(rtrim($first, '.,;:!?').(count($words) > 8 ? '...' : ''), 0, 400);
    }
}
