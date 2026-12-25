<?php

namespace App\Services\Mailboxes;

use App\Services\NodeMail\MimeReader;
use App\Services\Outside\OutsideThreads;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0568: copies the newest inbox messages of a connected mailbox into the person's own mail.
 *
 * Each message is saved on its own with the place reached, so a run that stops costs at most one
 * message. A message that is here already is left as it is: read and flagged are the person's own marks
 * once it is stored. The files of a message stay in the mailbox. They are named in the text and in the list
 * of the mail (MailFiles opens them).
 */
class MailboxCopy
{
    /** The answer of a copy that the person stopped while it ran. */
    public const STOPPED = 'Stopped. Nothing more was saved.';

    public function __construct(
        private readonly Mailboxes $boxes,
        private readonly ImapReader $imap,
        private readonly MimeReader $mime,
        private readonly OutsideThreads $threads,
    ) {}

    /** @return array{ok: bool, reason: string, message: string, mail: int} */
    public function run(object $box): array
    {
        // One copy of a mailbox at a time. The mark ends by itself when a run is killed.
        $lock = Cache::lock('mailbox-copy:'.$box->id, 900);
        if (! $lock->get()) {
            return ['ok' => true, 'reason' => 'ok', 'message' => __('A copy of this mailbox is running now.'), 'mail' => 0];
        }
        try {
            $r = $this->copy((string) $box->id);
            DB::table('connected_mailboxes')->where('id', $box->id)->update([
                'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(), 'updated_at' => now(),
            ]);

            return $r;
        } finally {
            $lock->release();
        }
    }

    /** @return array{ok: bool, reason: string, message: string, mail: int} */
    private function copy(string $id): array
    {
        $no = fn (string $reason, string $message, int $n = 0) => ['ok' => false, 'reason' => $reason, 'message' => $message, 'mail' => $n];
        $box = DB::table('connected_mailboxes')->where('id', $id)->first();
        if ($box === null || ! (bool) $box->enabled) {
            return $no('other', self::STOPPED);
        }
        $uid = (string) $box->user_id;
        $open = $this->boxes->open($uid, (string) $box->imap_secret_id, 'imap');
        if ($open === null) {
            return $no('no_credential', __('The password of this mailbox could not be opened. Connect the mailbox again.'));
        }
        $new = 0;
        $stopped = false;
        $take = function (array $m, int $validity) use ($box, $uid, &$new, &$stopped): bool {
            if (! (bool) DB::table('connected_mailboxes')->where('id', $box->id)->value('enabled')) {
                $stopped = true;

                return false;
            }
            $new += $this->store($uid, (string) $box->account, $m, $validity);
            DB::table('connected_mailboxes')->where('id', $box->id)->update(['uid_validity' => $validity, 'last_uid' => $m['uid']]);

            return true;
        };
        $r = $this->imap->read($open['host'], $open['port'], $open['user'], $open['password'],
            $box->uid_validity === null ? null : (int) $box->uid_validity, $box->last_uid === null ? null : (int) $box->last_uid, $take);
        if ($new > 0 && Schema::hasTable('outside_channels')) {
            // Mail of people the person knows goes to the one list of conversations at once.
            rescue(fn () => $this->threads->collect($uid));
        }
        if ($stopped) {
            return $no('other', self::STOPPED, $new);
        }

        return $r['ok'] ? ['ok' => true, 'reason' => 'ok', 'message' => trans_choice('{1} :new new message copied.|[2,*] :new new messages copied.', (int) $new, ['new' => $new]), 'mail' => $new] : $no($r['reason'], $r['message'], $new);
    }

    /** @param array{uid: int, raw: string, is_read: bool, is_flagged: bool, received_at: \Carbon\CarbonImmutable} $m */
    private function store(string $uid, string $account, array $m, int $validity): int
    {
        $mail = $this->mime->read($m['raw']);
        $text = $mail['text'];
        if ($mail['files'] !== []) {
            $text .= "\n\n".__('Files in the mailbox: :value.', ['value' => ReaderLanguage::list(array_map(fn ($f) => mb_substr($f['name'], 0, 120), array_slice($mail['files'], 0, 20)))]);
        }

        // The files are named for the mail page. A message that was cut can have more files, so its list is left open and the page asks the mailbox.
        $files = Schema::hasColumn('mail_messages', 'files')
            ? ['files' => strlen($m['raw']) < ImapReader::MAX_BYTES ? json_encode(MailFiles::shape($mail['files'])) : null] : [];

        return DB::table('mail_messages')->insertOrIgnore([
            // The id the sender gave names the message, so a reply can answer it and a new numbering at the provider makes no second copy.
            'id' => (string) Str::uuid(), 'user_id' => $uid, 'account' => $account, 'external_id' => $mail['message_id'] ?? 'uid:'.$validity.':'.$m['uid'],
            'from_name' => $mail['from_name'], 'from_email' => $mail['from_email'], 'subject' => $mail['subject'] === '' ? null : $mail['subject'],
            'preview' => mb_substr((string) preg_replace('/\s+/u', ' ', $mail['text']), 0, 280), 'body' => mb_substr($text, 0, 200000),
            'received_at' => $m['received_at'],
        ] + $files + ['is_read' => $m['is_read'], 'is_flagged' => $m['is_flagged'], 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
