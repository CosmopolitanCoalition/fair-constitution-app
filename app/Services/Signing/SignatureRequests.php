<?php

namespace App\Services\Signing;

use App\Jobs\CheckSignatureRequest;
use App\Models\User;
use App\Services\Node\SelfAddress;
use App\Services\Notifier\Notifier;
use App\Services\Signing\Paper\Papers;
use App\Services\Signing\Paper\SignatureSheet;
use App\Support\DemoMode;
use App\Support\ReaderLanguage;
use App\Support\RealPeople;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Row W-1115: documents sent to a signing program for signature. The one owner of the tables signature_requests
 * and signature_request_signers, and of the files under signatures/ on the private disk.
 *
 *   send      makes the PDF of the exact text, keeps it with its SHA-256, and sends it. The free DocuSeal signs a
 *             sheet that names the SHA-256 of the PDF. A paid key signs the whole PDF.
 *   check     asks DocuSeal how the request stands. The webhook and the clock both end here, so a second call
 *             changes nothing. When everybody has signed, the signed PDF and the audit trail are kept here.
 *   confirm   the signer confirms in the app, and the form that exists for that signature is filed. A signed
 *             file alone never makes an agreement or a contract active.
 *   cancel    a party ends the request. A changed text ends it by itself: a signature is on one exact text.
 *
 * Who reads: the people who sign, and the parties of the document. Everybody else gets a refusal. A person with
 * no account (a guest) signs with a link. When the mail address of a guest is the confirmed address of a person
 * here, the signature belongs to that person. The sender is not told, because it says who has an account.
 *
 * With no signing program nothing here runs, and signing inside the app stays as it is.
 */
class SignatureRequests
{
    public const LIVE = ['preparing', 'open'];

    public const FILES = ['document', 'signed', 'audit'];

    /** The page with the documents of one person. A guest reads a document there: the page of an agreement is for its parties only. */
    public const PAGE = '/signatures';

    /** The most guests on one document, and the most open requests of one person. */
    public const GUESTS = 5;

    public const OPEN_PER_PERSON = 30;

    /** A request that nobody finishes ends after this many days. */
    public const DAYS = 90;

    private const DISK = 'local';

    private const DIR = 'signatures';

    public function __construct(private readonly SigningProgram $program, private readonly SignatureSubjects $subjects, private readonly Papers $papers) {}

    public static function ready(): bool
    {
        return Schema::hasTable('signature_requests') && Schema::hasTable('signature_request_signers');
    }

    // ─── Send ────────────────────────────────────────────────

    /**
     * Sends a subject for signature. An agreement or a contract goes to its parties. For a document of an organization
     * the sender names the members who sign ($memberIds). $guests are people with no account: a name and, if known,
     * a mail address.
     *
     * @param  list<string>  $memberIds
     * @param  list<array{name?: ?string, email?: ?string}>  $guests
     * @return array{ok: bool, words: string, id?: string}
     */
    public function send(User $by, string $type, string $id, array $memberIds = [], array $guests = []): array
    {
        $no = fn (string $words) => ['ok' => false, 'words' => $words];
        $subject = $this->subjects->find($type, $id);
        if ($subject === null || ! $this->subjects->maySend($subject, $by)) {
            return $no(__('Only a party sends this document for signature.'));
        }
        if (($words = $this->notNow($by, $subject)) !== null) {
            return $no($words);
        }
        $people = $this->people($by, $subject, $memberIds, $guests);
        if (is_string($people)) {
            return $no($people);
        }
        $org = $subject['organization_id'];
        $uid = (string) $by->id;
        $connection = $this->program->connectionFor($uid, $org);
        $client = $this->program->clientFor($uid, $org);
        $api = (string) ($connection['config']['base_url'] ?? '');
        if ($connection === null || $client === null || $api === '') {
            return $no(self::problemWords('no_connection'));
        }
        $sheet = $this->program->sheetFor($uid, $org);
        // The paid service reads its marks out of the text. A text that holds the same signs goes with the sheet.
        $marked = str_contains((string) json_encode([$subject['title'], $subject['sections'], array_column($people, 'name')], JSON_UNESCAPED_UNICODE), Papers::MARK);
        $whole = $this->program->paidFor($uid, $org) && ! $marked;
        if (! $whole && $sheet === null) {
            return $no(self::problemWords('no_sheet'));
        }

        $requestId = (string) Str::uuid();
        $print = SignatureSubjects::fingerprint($subject);
        try {
            $paper = $this->paper($subject, $people, $print, $requestId);
            $pdf = $this->papers->write($paper);
            $toSend = $whole ? $this->papers->write($paper, array_column($people, 'name')) : null;
        } catch (RuntimeException $e) {
            return $no($e->getMessage());
        }
        $kept = $this->keepFile($requestId, 'document', $pdf);
        $signerIds = array_map(fn () => (string) Str::uuid(), $people);
        try {
            DB::transaction(function () use ($signerIds, $requestId, $subject, $print, $whole, $connection, $api, $uid, $kept, $people) {
                DB::table('signature_requests')->insert(['id' => $requestId, 'subject_type' => $subject['type'], 'subject_id' => $subject['id'], 'organization_id' => $subject['organization_id'],
                    'title' => mb_substr($subject['title'], 0, 255), 'text_sha256' => $print, 'way' => $whole ? 'whole' : 'sheet', 'connection' => json_encode($connection['ref']), 'api_base' => mb_substr($api, 0, 255),
                    'status' => 'preparing', 'requested_by_user_id' => $uid, 'next_check_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()] + $kept);
                foreach ($people as $i => $p) {
                    DB::table('signature_request_signers')->insert(['id' => $signerIds[$i], 'request_id' => $requestId, 'position' => $i + 1, 'user_id' => $p['user_id'], 'party' => $p['party'],
                        'name' => mb_substr($p['name'], 0, 255), 'email' => $p['email'] ?? null, 'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            $this->dropFiles($requestId);

            return $no(__('This document is out for signature already.'));
        }

        $to = [];
        foreach ($people as $i => $p) {
            // An account sends its name only. A guest sends the address the sender gave, and DocuSeal mails the link when it can.
            $mail = $p['party'] === 'guest' && ($p['email'] ?? null) !== null;
            $to[] = ['role' => SignatureSheet::role($i + 1), 'name' => mb_substr($p['name'], 0, 120), 'send_email' => $mail]
                + ($mail ? ['email' => $p['email'], 'message' => $this->mail($by, $subject['title'], $signerIds[$i])] : [])
                + ($whole ? [] : ['values' => SignatureSheet::values($i + 1, $p['name'], $subject['title'], $kept['document_sha256'], $requestId)]);
        }
        $seal = new DocuSeal($client, $api);
        $sent = $whole ? $seal->sendWhole($subject['title'], (string) $toSend, $to) : $seal->sendSheet((int) $sheet, $to);
        if ($sent === null) {
            $this->close($requestId, 'failed', (string) $seal->problem, false);
            $this->dropFiles($requestId);

            return $no(self::problemWords((string) $seal->problem));
        }
        $open = DB::transaction(function () use ($requestId, $sent) {
            foreach ($sent['people'] as $position => $row) {
                DB::table('signature_request_signers')->where('request_id', $requestId)->where('position', $position)->update(['provider_id' => (string) $row['id'],
                    'link_sealed' => Crypt::encryptString((string) json_encode(['slug' => $row['slug'], 'given' => $row['embed_src'] ?? null])), 'updated_at' => now()]);
            }
            $this->write($requestId, ['provider_id' => $sent['id'], 'provider_open' => true, 'sent_at' => now(), 'next_check_at' => now()->addMinutes(5)]);

            return DB::table('signature_requests')->where('id', $requestId)->where('status', 'preparing')->update(['status' => 'open']) === 1;
        });
        if (! $open) {
            // The text changed while the document went out. DocuSeal is told, and nobody gets a link.
            $this->check($requestId);

            return $no(self::closedWords('text_changed'));
        }
        $this->bindGuests($requestId);
        $this->tell($requestId, $uid, $subject);

        return ['ok' => true, 'words' => __('The document is out for signature. Each signer opens it in the app and signs on the phone.'), 'id' => $requestId];
    }

    /** What stands in the way now, for a person who may send. */
    private function notNow(User $by, array $subject): ?string
    {
        return match (true) {
            ! self::ready() => __('This box needs its database update first.'),
            ! $subject['open'] => __('This document is closed. It cannot be signed any more.'),
            $this->program->connectionFor((string) $by->id, $subject['organization_id']) === null => self::problemWords('no_connection'),
            DB::table('signature_requests')->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])->whereIn('status', self::LIVE)->exists() => __('This document is out for signature already.'),
            DB::table('signature_requests')->where('requested_by_user_id', $by->id)->whereIn('status', self::LIVE)->count() >= self::OPEN_PER_PERSON => trans_choice('{1} You have :count document out for signature. Finish or cancel it first.|[2,*] You have :count documents out for signature. Finish or cancel some first.', self::OPEN_PER_PERSON, ['count' => self::OPEN_PER_PERSON]),
            default => null,
        };
    }

    /**
     * The people who sign, in order, or a sentence when the list is not good.
     *
     * @return list<array{user_id: ?string, name: string, party: string, email?: ?string}>|string
     */
    private function people(User $by, array $subject, array $memberIds, array $guests): array|string
    {
        $out = [];
        foreach ($subject['parties'] as $p) {
            // A staff member who may sign the contracts of the organization signs for it, as in the app.
            if ($p['party'] === 'org' && $p['user_id'] !== (string) $by->id && ! $this->subjects->isParty($subject, (string) $by->id)) {
                $p = ['user_id' => (string) $by->id, 'name' => __(':name for :organization', ['name' => $by->name, 'organization' => (string) DB::table('organizations')->where('id', $subject['organization_id'])->value('name')])] + $p;
            }
            if ($p['user_id'] === null) {
                return __(':name has no person here who can sign.', ['name' => $p['name']]);
            }
            $out[] = ['user_id' => $p['user_id'], 'name' => $p['name'], 'party' => $p['party']];
        }
        if ($subject['type'] === SignatureSubjects::DOCUMENT && $memberIds !== []) {
            $ids = array_values(array_unique(array_map('strval', $memberIds)));
            $members = count($ids) > SignatureSheet::PEOPLE || array_filter($ids, fn ($v) => ! Str::isUuid($v)) !== [] ? collect() : $this->members((string) $subject['organization_id'])->whereIn('u.id', $ids)->pluck('u.name', 'u.id');
            if (count($members) !== count($ids)) {
                return __('Pick members of the organization, ten people at the most. A person who is no member signs as a guest.');
            }
            foreach ($ids as $id) {
                $out[] = ['user_id' => $id, 'name' => (string) $members[$id], 'party' => 'member'];
            }
        }
        if (count($guests) > self::GUESTS) {
            return trans_choice('{1} A document takes :count guest at the most.|[2,*] A document takes :count guests at the most.', self::GUESTS, ['count' => self::GUESTS]);
        }
        $seen = [];
        foreach ($guests as $g) {
            $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($g['name'] ?? '')));
            $email = mb_strtolower(trim((string) ($g['email'] ?? '')));
            if ($name === '' || mb_strlen($name) > 120) {
                return __('Write the name of each guest.');
            }
            if ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! RealPeople::isReal($email))) {
                return __('The mail address of :name is not written right.', ['name' => $name]);
            }
            if ($email !== '' && DemoMode::active()) {
                return __('On a demo box nobody outside gets a mail. Leave the mail address empty and give the guest the link.');
            }
            if ($email !== '' && isset($seen[$email])) {
                return __('Two guests have the same mail address.');
            }
            $seen[$email] = true;
            $out[] = ['user_id' => null, 'name' => $name, 'party' => 'guest', 'email' => $email === '' ? null : $email];
        }
        $ids = array_filter(array_column($out, 'user_id'));

        return match (true) {
            $out === [] => __('Say who signs this document.'),
            count($out) > SignatureSheet::PEOPLE => trans_choice('{1} A document takes :count signer at the most.|[2,*] A document takes :count signers at the most.', SignatureSheet::PEOPLE, ['count' => SignatureSheet::PEOPLE]),
            count($ids) !== count(array_unique($ids)) => __('One person stands on both sides. Two different people have to sign.'),
            default => $out,
        };
    }

    /** @return array{title: string, facts: list<array{0: string, 1: string}>, sections: list<array{heading: ?string, body: string}>} */
    private function paper(array $subject, array $people, string $print, string $requestId): array
    {
        return ['title' => $subject['title'], 'sections' => $subject['sections'], 'facts' => [
            [__('What it is'), $subject['kind']],
            [__('Who signs'), ReaderLanguage::list(array_column($people, 'name'))],
            [__('Made on'), now()->utc()->format('Y-m-d H:i').' UTC'],
            [__('Number of the request'), $requestId],
            [__('SHA-256 of the text'), $print],
        ]];
    }

    // ─── Check ───────────────────────────────────────────────

    /** Asks DocuSeal how this request stands and writes it down. Two calls at one time do the work one time. */
    public function check(string $requestId): void
    {
        $lock = Cache::lock('signature-request:'.$requestId, 400);
        if (! $lock->get()) {
            return;
        }
        try {
            $row = DB::table('signature_requests')->where('id', $requestId)->first();
            if ($row !== null) {
                $this->checkOpen($row);
            }
        } finally {
            $lock->release();
        }
    }

    private function checkOpen(object $row): void
    {
        $id = (string) $row->id;
        if ($row->status === 'preparing') {
            // The send stopped before DocuSeal answered. Nobody got a link, so the document is free again.
            if (Carbon::parse($row->created_at)->lt(now()->subMinutes(9))) {
                $this->close($id, 'failed', 'no_answer', false);
                $this->dropFiles($id);
            }

            return;
        }
        $client = $row->provider_open ? rescue(fn () => $this->program->clientOf((array) json_decode((string) $row->connection, true)), null, false) : null;
        $seal = $client === null ? null : new DocuSeal($client, (string) $row->api_base);
        if ($row->status !== 'open') {
            // The request ended here. DocuSeal is told, so nobody signs an old text there.
            if ($row->provider_open && $seal !== null && $row->provider_id !== null && $seal->end((string) $row->provider_id)) {
                $this->write($id, ['provider_open' => false, 'last_problem' => null, 'next_check_at' => null]);
            } elseif ($row->provider_open) {
                $given = Carbon::parse($row->closed_at)->lt(now()->subDays(7));
                $this->write($id, ['last_problem' => $seal?->problem ?? 'no_connection', 'next_check_at' => $given ? null : now()->addHours(2)]);
            }

            return;
        }
        $subject = $this->subjects->find((string) $row->subject_type, (string) $row->subject_id);
        $ended = match (true) {
            $subject === null || ! $subject['open'] => 'subject_closed',
            SignatureSubjects::fingerprint($subject) !== $row->text_sha256 => 'text_changed',
            Carbon::parse($row->created_at)->lt(now()->subDays(self::DAYS)) => 'too_old',
            default => null,
        };
        if ($ended !== null) {
            $this->close($id, 'cancelled', $ended, true);
            if ($seal !== null) {
                $this->checkOpen(DB::table('signature_requests')->where('id', $id)->first());
            }

            return;
        }
        $this->bindGuests($id);
        $next = ['checked_at' => now(), 'next_check_at' => self::later($row)];
        $now = $seal?->read((string) $row->provider_id);
        if ($now === null) {
            $problem = $seal?->problem ?? 'no_connection';
            $problem === 'not_there' ? $this->close($id, 'cancelled', 'not_there', false) : $this->writeOpen($id, $next + ['last_problem' => $problem]);

            return;
        }
        $this->readPeople($id, (array) ($now['submitters'] ?? []));
        if (($now['status'] ?? '') === 'declined') {
            $this->close($id, 'declined', 'declined', true);

            return;
        }
        if (($now['status'] ?? '') === 'expired' || ($now['archived_at'] ?? null) !== null) {
            $this->close($id, 'cancelled', 'not_there', false);

            return;
        }
        $waiting = DB::table('signature_request_signers')->where('request_id', $id)->where('status', '!=', 'signed')->exists();
        if (($now['status'] ?? '') !== 'completed' || $waiting) {
            $this->writeOpen($id, $next + ['last_problem' => null]);

            return;
        }
        $files = [];
        foreach (['signed' => $seal->signedUrl((string) $row->provider_id, $now), 'audit' => $now['audit_log_url'] ?? null] as $which => $url) {
            $bytes = $seal->file(is_string($url) ? $url : null);
            if ($bytes === null) {
                // Everybody has signed and a file is not there yet. The next check takes it.
                $this->writeOpen($id, $next + ['last_problem' => 'bad_file']);

                return;
            }
            $files += $this->keepFile($id, $which, $bytes);
        }
        if (! $this->writeOpen($id, $files + ['status' => 'completed', 'completed_at' => now(), 'checked_at' => now(), 'next_check_at' => null, 'last_problem' => null])) {
            // The request ended while the files came: a party cancelled it, or the text changed. The files belong to nothing.
            Storage::disk(self::DISK)->delete([$files['signed_path'], $files['audit_path']]);
        }
    }

    /** What DocuSeal says about each signer. A state only goes forward. */
    private function readPeople(string $requestId, array $submitters): void
    {
        $told = DB::table('signature_requests')->where('id', $requestId)->first(['subject_type', 'subject_id', 'title']);
        foreach ($submitters as $s) {
            $row = is_array($s) && isset($s['id']) ? DB::table('signature_request_signers')->where('request_id', $requestId)->where('provider_id', (string) $s['id'])->first() : null;
            if ($row === null || in_array($row->status, ['signed', 'declined'], true)) {
                continue;
            }
            $at = fn (string $key) => empty($s[$key]) ? null : rescue(fn () => Carbon::parse((string) $s[$key]), now(), false);
            $new = match (true) {
                $at('completed_at') !== null => ['status' => 'signed', 'signed_at' => $at('completed_at')],
                $at('declined_at') !== null => ['status' => 'declined', 'declined_at' => $at('declined_at')],
                $at('opened_at') !== null && $row->status === 'waiting' => ['status' => 'opened', 'opened_at' => $at('opened_at')],
                default => null,
            };
            if ($new === null) {
                continue;
            }
            DB::table('signature_request_signers')->where('id', $row->id)->update($new + ['updated_at' => now()]);
            $subject = $new['status'] === 'signed' && $row->user_id !== null ? $this->subjects->find($told->subject_type, $told->subject_id) : null;
            if ($subject !== null && $this->subjects->awaits($subject, (string) $row->user_id, (string) $row->party)) {
                $title = (string) $told->title;
                rescue(fn () => app(Notifier::class)->toPerson((string) $row->user_id, 'signature', 2, fn () => __('Confirm your signature'),
                    fn () => __('You signed ":title". It counts when you confirm it in the app.', ['title' => $title]), 'signature-confirm:'.$requestId, ['open' => self::PAGE]), null, false);
            }
        }
    }

    /** The requests the clock looks at now, oldest first. A bounded batch: each one is one step. */
    public function checkDue(int $limit = 25): int
    {
        if (! self::ready()) {
            return 0;
        }
        $ids = DB::table('signature_requests')->whereNotNull('next_check_at')->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit(max(1, $limit))->pluck('id');
        foreach ($ids as $id) {
            rescue(fn () => $this->check((string) $id));
            // A check that fell over does not come back each minute.
            DB::table('signature_requests')->where('id', $id)->where('next_check_at', '<=', now())->update(['next_check_at' => now()->addMinutes(30)]);
        }

        return $ids->count();
    }

    /** The webhook of DocuSeal: only the number of the request is taken from it. The rest is read from DocuSeal again. */
    public function called(string $providerId): int
    {
        if (! self::ready() || $providerId === '' || strlen($providerId) > 64) {
            return 0;
        }
        // Two DocuSeals can give the same number, so each one is asked at its own DocuSeal.
        $ids = DB::table('signature_requests')->where('provider_id', $providerId)->where('status', 'open')->orderBy('created_at')->limit(20)->pluck('id');
        foreach ($ids as $id) {
            CheckSignatureRequest::dispatch((string) $id);
        }

        return $ids->count();
    }

    /** Less often as a request gets older: 5 minutes, 15 minutes, 2 hours, one day. */
    private static function later(object $row): Carbon
    {
        $hours = Carbon::parse($row->created_at)->diffInHours(now());

        return now()->addMinutes(match (true) {
            $hours < 1 => 5, $hours < 24 => 15, $hours < 24 * 14 => 120, default => 1440
        });
    }

    // ─── Confirm, cancel, change ─────────────────────────────

    /**
     * The signer confirms in the app. The form that exists for the signature is filed, with all its own rules. This is
     * the act that counts.
     *
     * @return array{ok: bool, words: string}
     */
    public function confirm(User $by, string $requestId): array
    {
        $no = fn (string $words) => ['ok' => false, 'words' => $words];
        [$row, $signer] = $this->mine($by, $requestId);
        if ($signer === null) {
            return $no(__('Only a person who signs this document confirms it.'));
        }
        if ($signer->status !== 'signed' || ! in_array($row->status, ['open', 'completed'], true)) {
            return $no($signer->status === 'signed' ? self::closedWords((string) $row->closed_reason) : __('Sign the document first. Then confirm it here.'));
        }
        // The document is held while the form is filed, so the text that is signed is the text that was sent. A refusal
        // of the form is thrown after the step is saved: the form keeps its own record of a refusal.
        $done = DB::transaction(function () use ($row, $signer, $by) {
            $this->subjects->hold((string) $row->subject_type, (string) $row->subject_id);
            $subject = $this->subjects->find((string) $row->subject_type, (string) $row->subject_id);
            if ($subject === null || SignatureSubjects::fingerprint($subject) !== $row->text_sha256) {
                return 'changed';
            }
            if ($signer->confirmed_at !== null && ! $this->subjects->awaits($subject, (string) $by->id, (string) $signer->party)) {
                return 'before';
            }
            try {
                $filed = $this->subjects->record($subject, $by, (string) $signer->party);
            } catch (\Throwable $e) {
                return $e;
            }
            DB::table('signature_request_signers')->where('id', $signer->id)->update(['confirmed_at' => now(), 'updated_at' => now()]);

            return $filed;
        });
        if ($done instanceof \Throwable) {
            throw $done;
        }
        if ($done === 'changed') {
            self::textChanged((string) $row->subject_type, (string) $row->subject_id);

            return $no(self::closedWords('text_changed'));
        }

        return ['ok' => true, 'words' => $done === 'before' ? __('You confirmed this signature already.') : ($done ? __('Your signature is recorded in the app. It counts now.') : __('Your signature stood in the app already. Nothing more is needed.'))];
    }

    /** @return array{ok: bool, words: string} */
    public function cancel(User $by, string $requestId): array
    {
        $row = $this->row($requestId);
        if ($row === null || ! $this->mayCancel($row, $by)) {
            return ['ok' => false, 'words' => __('Only the sender or a party cancels this request.')];
        }
        if ($row->status !== 'open') {
            return ['ok' => false, 'words' => __('This request is closed already.')];
        }
        $this->close($requestId, 'cancelled', 'by_person', true);
        CheckSignatureRequest::dispatch($requestId);

        return ['ok' => true, 'words' => __('The request is cancelled. The links do not work any more.')];
    }

    /**
     * The text of a subject changed (a clause change was accepted). Its open request ends in the same step. DocuSeal is
     * told after the change is saved, so a slow DocuSeal never holds the change.
     *
     * Static, and with rows and a queued check only: a practice run holds everything that a clause change does.
     */
    public static function textChanged(string $type, string $subjectId): void
    {
        if (! Schema::hasTable('signature_requests')) {
            return;
        }
        $live = DB::table('signature_requests')->where('subject_type', $type)->where('subject_id', $subjectId)->whereIn('status', ['preparing', 'open'])->pluck('id');
        foreach ($live as $id) {
            DB::table('signature_requests')->where('id', $id)->update(['status' => 'cancelled', 'closed_reason' => 'text_changed', 'closed_at' => now(), 'next_check_at' => now(), 'updated_at' => now()]);
            CheckSignatureRequest::dispatch((string) $id)->afterCommit();
        }
    }

    /** Joins a guest to the person here whose confirmed mail address is the same. */
    private function bindGuests(string $requestId): void
    {
        foreach (DB::table('signature_request_signers')->where('request_id', $requestId)->whereNull('user_id')->whereNotNull('email')->get(['id', 'email']) as $g) {
            $person = RealPeople::byEmail((string) $g->email);
            if ($person !== null && ! empty($person->email_verified_at) && ! in_array((string) ($person->status ?? 'registered'), ['closed', 'deceased'], true)
                && ! DB::table('signature_request_signers')->where('request_id', $requestId)->where('user_id', $person->id)->exists()) {
                DB::table('signature_request_signers')->where('id', $g->id)->whereNull('user_id')->update(['user_id' => (string) $person->id, 'updated_at' => now()]);
            }
        }
    }

    // ─── Read ────────────────────────────────────────────────

    /** The request as this person sees it, or null when it is not for this person. */
    public function view(User $by, string $requestId): ?array
    {
        $row = $this->row($requestId);

        return $row === null || ! $this->mayRead($row, $by) ? null : $this->present($row, $by);
    }

    /**
     * What a page of the subject needs: may this person send it, and its requests, newest first.
     *
     * @return array{can_send: bool, why_not: ?string, connected: bool, requests: list<array<string, mixed>>}|null null when the subject is not for this person
     */
    public function forSubject(User $by, string $type, string $id): ?array
    {
        $subject = $this->subjects->find($type, $id);
        if ($subject === null || ! self::ready()) {
            return null;
        }
        $rows = DB::table('signature_requests')->where('subject_type', $type)->where('subject_id', $id)->where('status', '!=', 'failed')->orderByDesc('created_at')->limit(10)->get()
            ->filter(fn ($r) => $this->mayRead($r, $by, $subject))->map(fn ($r) => $this->present($r, $by, $subject))->values()->all();
        $may = $this->subjects->maySend($subject, $by);
        if (! $may && $rows === []) {
            return null;
        }
        $why = $may ? $this->notNow($by, $subject) : null;

        return ['can_send' => $may && $why === null, 'why_not' => $why, 'connected' => $this->program->connectionFor((string) $by->id, $subject['organization_id']) !== null, 'requests' => $rows];
    }

    /** True when the page of an organization shows signatures by phone: a signing program serves this person there, or a document went out before. */
    public function offered(User $by, string $organizationId): bool
    {
        return self::ready() && ($this->program->connectionFor((string) $by->id, $organizationId) !== null
            || DB::table('signature_requests')->where('organization_id', $organizationId)->where('requested_by_user_id', $by->id)->exists());
    }

    /** The documents that wait for this person: to sign, or to confirm. @return list<array<string, mixed>> */
    public function waiting(User $by): array
    {
        if (! self::ready()) {
            return [];
        }
        $this->findMine($by);

        return DB::table('signature_requests as r')->join('signature_request_signers as s', 's.request_id', '=', 'r.id')->where('s.user_id', $by->id)->whereIn('r.status', ['open', 'completed'])->whereNull('s.confirmed_at')
            ->orderByDesc('r.created_at')->limit(50)->get(['r.*'])->map(fn ($r) => $this->present($r, $by))->filter(fn ($r) => $r['my']['link'] !== null || $r['my']['needs_confirm'])->values()->all();
    }

    /**
     * The documents of this person, newest first: the ones to sign, the signed ones, and the ones this person sent.
     *
     * @return list<array<string, mixed>>
     */
    public function listed(User $by): array
    {
        if (! self::ready()) {
            return [];
        }
        $this->findMine($by);

        return DB::table('signature_requests as r')->where('r.status', '!=', 'failed')
            ->where(fn ($q) => $q->where('r.requested_by_user_id', $by->id)->orWhereIn('r.id', DB::table('signature_request_signers')->where('user_id', $by->id)->select('request_id')))
            ->orderByDesc('r.created_at')->orderBy('r.id')->limit(40)->get()->filter(fn ($r) => $this->mayRead($r, $by))->map(fn ($r) => $this->present($r, $by))->values()->all();
    }

    /**
     * The members a sender can pick for a document of an organization, by a part of the name. Null when this person may not send it.
     *
     * @return list<array{id: string, name: string}>|null
     */
    public function memberChoices(User $by, string $versionId, string $words): ?array
    {
        $subject = $this->subjects->find(SignatureSubjects::DOCUMENT, $versionId);
        if ($subject === null || ! $this->subjects->maySend($subject, $by)) {
            return null;
        }
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($words))).'%';

        return $this->members((string) $subject['organization_id'])->whereRaw("lower(u.name) LIKE ? ESCAPE '!'", [$like])->orderBy('u.name')->orderBy('u.id')->limit(20)->get(['u.id', 'u.name'])
            ->map(fn ($u) => ['id' => (string) $u->id, 'name' => (string) $u->name])->all();
    }

    /** The active members of an organization, and its agent. */
    private function members(string $organizationId): \Illuminate\Database\Query\Builder
    {
        return DB::table('users as u')->whereNull('u.deleted_at')
            ->where(fn ($q) => $q->whereIn('u.id', DB::table('org_memberships')->where('organization_id', $organizationId)->where('status', 'active')->whereNull('deleted_at')->select('user_id'))
                ->orWhereIn('u.id', DB::table('organizations')->where('id', $organizationId)->whereNotNull('agent_user_id')->select('agent_user_id')));
    }

    /** A guest who made an account later finds the own documents: the confirmed mail address joins them. */
    private function findMine(User $by): void
    {
        if (empty($by->email_verified_at)) {
            return;
        }
        foreach (DB::table('signature_request_signers')->where('email', mb_strtolower((string) $by->email))->whereNull('user_id')->limit(50)->pluck('request_id') as $id) {
            $this->bindGuests((string) $id);
        }
    }

    /**
     * One file of the request, for a person who may read it. The file is read again before it goes out: when its
     * SHA-256 is not the one that was kept, nobody gets it.
     */
    public function file(User $by, string $requestId, string $which): StreamedResponse
    {
        $row = $this->row($requestId);
        abort_if($row === null || ! in_array($which, self::FILES, true), 404);
        abort_unless($this->mayRead($row, $by), 403, __('Only the people who sign this document read its files.'));

        return $this->give($row, $which);
    }

    private function give(object $row, string $which): StreamedResponse
    {
        $path = $row->{$which.'_path'};
        abort_if($path === null || ! Storage::disk(self::DISK)->exists($path), 404);
        $real = Storage::disk(self::DISK)->path($path);
        abort_unless(hash_file('sha256', $real) === $row->{$which.'_sha256'}, 409, __('This file is not the one that was kept. Tell the owner of the box.'));

        return Storage::disk(self::DISK)->response($path, self::fileName((string) $row->title, $which), ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'X-Document-SHA256' => (string) $row->{$which.'_sha256'}], $which === 'document' ? 'inline' : 'attachment');
    }

    // ─── The page of a guest ─────────────────────────────────

    /**
     * The address of the page of one guest: read the document, sign it, and get the signed copy. The address is the
     * secret of the guest, as the signing link is. It is signed by this box, so nobody can guess one.
     */
    public static function guestPage(string $signerId): string
    {
        return rtrim(SelfAddress::url() ?? url('/'), '/').URL::signedRoute('signatures.guest', ['signer' => $signerId], absolute: false);
    }

    /**
     * What a guest sees, or null when the address leads to nothing. The files are the document while it can be signed,
     * and the signed PDF with its audit trail when everybody has signed.
     *
     * @return array{title: string, name: string, words: string, signed: bool, whole: bool, link: ?string, files: list<string>}|null
     */
    public function guest(string $signerId): ?array
    {
        [$row, $signer] = $this->guestRows($signerId);
        if ($row === null) {
            return null;
        }
        $toSign = $row->status === 'open' && in_array($signer->status, ['waiting', 'opened'], true) && $this->sameText($row);

        return ['title' => (string) $row->title, 'name' => (string) $signer->name, 'words' => self::statusWords($row), 'signed' => $signer->status === 'signed', 'whole' => $row->way === 'whole',
            'link' => $toSign ? $this->link($row, $signer) : null, 'files' => self::guestFiles($row)];
    }

    /** One file for a guest, with the same check of its SHA-256. */
    public function guestFile(string $signerId, string $which): StreamedResponse
    {
        [$row] = $this->guestRows($signerId);
        abort_if($row === null || ! in_array($which, self::guestFiles($row), true), 404);

        return $this->give($row, $which);
    }

    /** @return list<string> */
    private static function guestFiles(object $row): array
    {
        $may = match ($row->status) {
            'open' => ['document'], 'completed' => self::FILES, default => []
        };

        return array_values(array_filter($may, fn ($which) => $row->{$which.'_path'} !== null));
    }

    /** @return array{0: ?object, 1: ?object} */
    private function guestRows(string $signerId): array
    {
        $signer = Str::isUuid($signerId) && self::ready() ? DB::table('signature_request_signers')->where('id', $signerId)->where('party', 'guest')->first() : null;
        $row = $signer === null ? null : DB::table('signature_requests')->where('id', $signer->request_id)->whereNotIn('status', ['preparing', 'failed'])->first();

        return [$row, $row === null ? null : $signer];
    }

    private function sameText(object $row): bool
    {
        $subject = $this->subjects->find((string) $row->subject_type, (string) $row->subject_id);

        return $subject !== null && SignatureSubjects::fingerprint($subject) === $row->text_sha256;
    }

    /** The mail DocuSeal sends to a guest. It leads to the document first: the sheet of the free edition does not show the text. */
    private function mail(User $by, string $title, string $signerId): array
    {
        // DocuSeal fills in words between braces, so a name or a title holds none.
        $plain = fn (string $s) => trim((string) preg_replace('/[{}\[\]<>\x00-\x1F]+/u', ' ', $s));

        return ['subject' => __('A document waits for your signature'),
            'body' => __(':name asks you to sign ":title".', ['name' => $plain((string) $by->name), 'title' => $plain($title)])."\n\n".__('Read the document and sign it on this page:')."\n".self::guestPage($signerId)
                ."\n\n".__('This link opens the signing page itself:')."\n{{submitter.link}}"];
    }

    /** What the data export of a person holds about signatures: the person's own signature on each document, and the files. */
    public function export(string $userId): array
    {
        if (! self::ready()) {
            return ['rows' => [], 'files' => []];
        }
        $rows = $files = [];
        foreach (DB::table('signature_requests as r')->join('signature_request_signers as s', 's.request_id', '=', 'r.id')->where('s.user_id', $userId)->where('r.status', '!=', 'failed')->orderBy('r.created_at')
            ->get(['r.*', 's.name as my_name', 's.status as my_status', 's.signed_at as my_signed_at', 's.confirmed_at as my_confirmed_at']) as $r) {
            $rows[] = ['id' => $r->id, 'document' => $r->title, 'status' => $r->status, 'sent_at' => $r->sent_at, 'completed_at' => $r->completed_at, 'text_sha256' => $r->text_sha256,
                'document_sha256' => $r->document_sha256, 'signed_sha256' => $r->signed_sha256, 'audit_sha256' => $r->audit_sha256,
                'signed_as' => $r->my_name, 'my_status' => $r->my_status, 'my_signed_at' => $r->my_signed_at, 'my_confirmed_at' => $r->my_confirmed_at];
            foreach (self::FILES as $which) {
                if ($r->{$which.'_path'} !== null) {
                    $files[] = ['disk' => self::DISK, 'path' => $r->{$which.'_path'}, 'name' => $r->id.'/'.$which.'.pdf', 'bytes' => (int) $r->{$which.'_bytes'}];
                }
            }
        }

        return ['rows' => $rows, 'files' => $files];
    }

    private function present(object $row, User $by, ?array $subject = null): array
    {
        $uid = (string) $by->id;
        $subject ??= $this->subjects->find((string) $row->subject_type, (string) $row->subject_id);
        $same = $subject !== null && SignatureSubjects::fingerprint($subject) === $row->text_sha256;
        $sender = $uid === (string) $row->requested_by_user_id;
        // The page of an agreement or a contract opens for its parties only. The page of an organization opens for everybody.
        $opens = $subject !== null && ($subject['type'] === SignatureSubjects::DOCUMENT || $this->subjects->isParty($subject, $uid));
        $mine = null;
        $people = [];
        foreach (DB::table('signature_request_signers')->where('request_id', $row->id)->orderBy('position')->get() as $s) {
            $me = (string) $s->user_id === $uid;
            $toSign = $row->status === 'open' && $same && in_array($s->status, ['waiting', 'opened'], true);
            $confirm = $s->status === 'signed' && $same && $subject !== null && $s->user_id !== null && in_array($row->status, ['open', 'completed'], true) && $this->subjects->awaits($subject, (string) $s->user_id, (string) $s->party);
            // The link is the secret of the signer. The sender gets the link of a guest, to hand it over.
            $link = $toSign && ($me || ($sender && $s->party === 'guest')) ? $this->link($row, $s) : null;
            $one = ['name' => (string) $s->name, 'guest' => $s->party === 'guest', 'me' => $me, 'status' => (string) $s->status, 'words' => self::signerWords((string) $s->status, $confirm),
                'signed_at' => self::iso($s->signed_at), 'confirmed_at' => self::iso($s->confirmed_at), 'needs_confirm' => $confirm, 'link' => $link,
                // The page of a guest, for the sender to hand over: the document, the signature and the signed copy.
                'page' => $sender && ! $me && $s->party === 'guest' && ($link !== null || $row->status === 'completed') ? self::guestPage((string) $s->id) : null];
            $people[] = $one;
            $mine = $me ? $one : $mine;
        }
        $files = [];
        foreach (self::FILES as $which) {
            $files[$which] = $row->{$which.'_path'} === null ? null : ['href' => '/signatures/'.$row->id.'/files/'.$which, 'bytes' => (int) $row->{$which.'_bytes'}, 'sha256' => (string) $row->{$which.'_sha256'}];
        }

        return ['id' => (string) $row->id, 'title' => (string) $row->title, 'subject' => ['type' => (string) $row->subject_type, 'id' => (string) $row->subject_id, 'href' => $opens ? $subject['href'] : null],
            'status' => (string) $row->status, 'words' => self::statusWords($row), 'whole' => $row->way === 'whole', 'same_text' => $same, 'sent_by_me' => $sender,
            'sent_at' => self::iso($row->sent_at), 'completed_at' => self::iso($row->completed_at), 'checked_at' => self::iso($row->checked_at),
            'problem' => $row->status === 'open' && $row->last_problem !== null ? self::problemWords((string) $row->last_problem) : null,
            'signers' => $people, 'files' => $files, 'my' => ['signer' => $mine !== null, 'link' => $mine['link'] ?? null, 'needs_confirm' => $mine['needs_confirm'] ?? false],
            'can_cancel' => $row->status === 'open' && $this->mayCancel($row, $by)];
    }

    private function link(object $row, object $signer): ?string
    {
        $d = $signer->link_sealed === null ? null : rescue(fn () => json_decode(Crypt::decryptString((string) $signer->link_sealed), true), null, false);

        return is_array($d) ? $this->program->linkAt((string) $row->api_base, (string) ($d['slug'] ?? ''), is_string($d['given'] ?? null) ? $d['given'] : null) : null;
    }

    private function row(string $id): ?object
    {
        return Str::isUuid($id) && self::ready() ? DB::table('signature_requests')->where('id', $id)->first() : null;
    }

    /** @return array{0: ?object, 1: ?object} */
    private function mine(User $by, string $requestId): array
    {
        $row = $this->row($requestId);

        return [$row, $row === null ? null : DB::table('signature_request_signers')->where('request_id', $requestId)->where('user_id', $by->id)->first()];
    }

    /** The people who sign it, the parties of the document, and the people who keep the papers of the organization. */
    private function mayRead(object $row, User $by, ?array $subject = null): bool
    {
        if ($row->status !== 'failed' && DB::table('signature_request_signers')->where('request_id', $row->id)->where('user_id', $by->id)->exists()) {
            return true;
        }
        $subject ??= $this->subjects->find((string) $row->subject_type, (string) $row->subject_id);

        return $subject !== null && ($this->subjects->isParty($subject, (string) $by->id) || $this->subjects->maySend($subject, $by));
    }

    private function mayCancel(object $row, User $by): bool
    {
        $subject = $this->subjects->find((string) $row->subject_type, (string) $row->subject_id);

        return (string) $row->requested_by_user_id === (string) $by->id || ($subject !== null && $this->subjects->maySend($subject, $by));
    }

    private function tell(string $requestId, string $senderId, array $subject): void
    {
        foreach (DB::table('signature_request_signers')->where('request_id', $requestId)->whereNotNull('user_id')->where('user_id', '!=', $senderId)->pluck('user_id') as $userId) {
            rescue(fn () => app(Notifier::class)->toPerson((string) $userId, 'signature', 2, fn () => __('A document waits for your signature'), fn () => $subject['title'], 'signature:'.$requestId, ['open' => self::PAGE]), null, false);
        }
    }

    // ─── Rows and files ──────────────────────────────────────

    private function close(string $id, string $status, string $reason, bool $tellProvider): void
    {
        DB::table('signature_requests')->where('id', $id)->whereIn('status', self::LIVE)->update(['status' => $status, 'closed_reason' => $reason, 'closed_at' => now(),
            'next_check_at' => $tellProvider ? now() : null, 'updated_at' => now()] + ($tellProvider ? [] : ['provider_open' => false]));
    }

    /** Writes only while the request is open. A cancel or a changed text that came during a check stays as it is. */
    private function writeOpen(string $id, array $values): bool
    {
        return DB::table('signature_requests')->where('id', $id)->where('status', 'open')->update($values + ['updated_at' => now()]) === 1;
    }

    private function write(string $id, array $values): void
    {
        DB::table('signature_requests')->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    /** Keeps one file on the private disk of the box. The backup of the files of the box takes this folder with it. */
    private function keepFile(string $requestId, string $which, string $bytes): array
    {
        $path = self::DIR.'/'.$requestId.'/'.$which.'.pdf';
        $disk = Storage::disk(self::DISK);
        if (! $disk->put($path, $bytes) || hash_file('sha256', $disk->path($path)) !== hash('sha256', $bytes)) {
            throw new RuntimeException(__('The box could not keep the file. Look at the free space of the disk.'));
        }

        return [$which.'_path' => $path, $which.'_sha256' => hash('sha256', $bytes), $which.'_bytes' => strlen($bytes)];
    }

    /** The files of a request that never went out. */
    private function dropFiles(string $requestId): void
    {
        Storage::disk(self::DISK)->deleteDirectory(self::DIR.'/'.$requestId);
        DB::table('signature_requests')->where('id', $requestId)->update(['document_path' => null]);
    }

    private static function fileName(string $title, string $which): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ._-]+/u', ' ', $title), ' .');

        return mb_substr($name === '' ? 'document' : $name, 0, 80).match ($which) {
            'signed' => ' - '.__('Signed'), 'audit' => ' - '.__('Audit trail'), default => ''
        }.'.pdf';
    }

    private static function iso(mixed $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->toIso8601String();
    }

    // ─── Words ───────────────────────────────────────────────

    public static function problemWords(string $problem): string
    {
        return match ($problem) {
            'no_connection' => __('No signing program is connected. Sign inside the app, or ask the owner of the box to connect DocuSeal.'),
            'no_answer' => __('The signing program does not answer. Try again in some minutes.'),
            'refused_key' => __('The signing program refused the key of the connection. The person who connected it tests it again.'),
            'no_sheet' => __('DocuSeal has no signature sheet yet. The person who connected it adds the sheet one time.'),
            'wrong_sheet' => __('The chosen template is not the signature sheet of this app. Upload the sheet to DocuSeal and choose it.'),
            'no_places' => __('The signing program found no place to sign for each person. Nothing was sent.'),
            'bad_file' => __('Everybody has signed. The signed file is not here yet. The box asks again by itself.'),
            default => __('The signing program did not take the document.'),
        };
    }

    private static function closedWords(string $reason): string
    {
        return match ($reason) {
            'text_changed' => __('The text changed after it was sent, so this request ended. Send the new text for signature.'),
            'by_person' => __('A party cancelled this request.'),
            'declined' => __('A signer declined to sign.'),
            'too_old' => trans_choice('{1} Nobody finished this request in :days day, so it ended.|[2,*] Nobody finished this request in :days days, so it ended.', self::DAYS, ['days' => self::DAYS]),
            'subject_closed' => __('The document was closed, so this request ended.'),
            default => __('The signing program does not have this request any more.'),
        };
    }

    private static function statusWords(object $row): string
    {
        return match ((string) $row->status) {
            'preparing' => __('The document goes out now.'),
            'open' => __('Waiting for signatures.'),
            'completed' => __('Everybody has signed.'),
            'failed' => self::problemWords((string) $row->closed_reason),
            default => self::closedWords((string) $row->closed_reason),
        };
    }

    private static function signerWords(string $status, bool $needsConfirm): string
    {
        return match ($status) {
            'signed' => $needsConfirm ? __('Signed. Not confirmed in the app yet.') : __('Signed'),
            'declined' => __('Declined'),
            'opened' => __('Opened, not signed yet'),
            default => __('Not signed yet'),
        };
    }
}
