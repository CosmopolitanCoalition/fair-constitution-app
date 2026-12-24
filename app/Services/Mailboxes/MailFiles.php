<?php

namespace App\Services\Mailboxes;

use App\Services\Household\HouseholdFiles;
use App\Services\NodeMail\MimeReader;
use App\Services\NodeMail\NodeMailInbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0568: the files of one mail, for its owner.
 *
 * Mail of this node keeps its files here (NodeMailInbox). Mail of a connected mailbox keeps them in the
 * mailbox: this class asks the mailbox for the message again, read only, and gives one file on. Nothing
 * of it is stored on this box. A Microsoft or Google account gives no files.
 */
class MailFiles
{
    public function __construct(
        private readonly Mailboxes $boxes,
        private readonly ImapReader $imap,
        private readonly MimeReader $mime,
        private readonly NodeMailInbox $inbox,
    ) {}

    /** Can the files of a mail of this account be opened here? */
    public static function opens(string $account): bool
    {
        return $account === NodeMailInbox::ACCOUNT || str_starts_with($account, Mailboxes::PREFIX);
    }

    /**
     * The files of one mail. "known" is false when the mailbox was not asked yet.
     *
     * @return array{known: bool, files: list<array{name: string, bytes: int, url: string}>}
     */
    public function known(string $userId, object $mail): array
    {
        if ($mail->account === NodeMailInbox::ACCOUNT) {
            return ['known' => true, 'files' => array_map(fn ($f) => ['name' => $f['name'], 'bytes' => $f['bytes'], 'url' => '/settings/mail/files/'.$f['id']],
                $this->inbox->files($userId, (string) $mail->id))];
        }
        if (! self::opens((string) $mail->account)) {
            return ['known' => true, 'files' => []];
        }
        $kept = is_string($mail->files ?? null) ? json_decode($mail->files, true) : null;

        return is_array($kept) ? ['known' => true, 'files' => self::links((string) $mail->id, $kept)] : ['known' => false, 'files' => []];
    }

    /**
     * Asks the mailbox for the files of one mail and keeps their names.
     *
     * @return array{known: bool, files: list<array{name: string, bytes: int, url: string}>}|string a plain sentence when the mailbox did not give them
     */
    public function ask(string $userId, object $mail): array|string
    {
        $files = $this->fetch($userId, $mail);
        if (is_string($files)) {
            return $files;
        }
        $list = self::shape($files);
        if (Schema::hasColumn('mail_messages', 'files')) {
            DB::table('mail_messages')->where('id', $mail->id)->where('user_id', $userId)->update(['files' => json_encode($list)]);
        }

        return ['known' => true, 'files' => self::links((string) $mail->id, $list)];
    }

    /** @return array{name: string, content: string}|string|null one file, a plain sentence, or null when there is no such file */
    public function open(string $userId, object $mail, int $place): array|string|null
    {
        $files = $this->fetch($userId, $mail);
        if (is_string($files)) {
            return $files;
        }

        return isset($files[$place]) ? ['name' => HouseholdFiles::safeName((string) $files[$place]['name']), 'content' => $files[$place]['content']] : null;
    }

    /**
     * What is kept of the files of a mail: names, kinds and sizes.
     *
     * @param  list<array{name: string, mime: string, content: string}>  $files
     * @return list<array{name: string, mime: string, bytes: int}>
     */
    public static function shape(array $files): array
    {
        return array_map(fn ($f) => ['name' => mb_substr(HouseholdFiles::safeName((string) $f['name']), 0, 180), 'mime' => mb_substr((string) $f['mime'], 0, 120), 'bytes' => strlen($f['content'])],
            array_slice(array_values($files), 0, 64));
    }

    private static function links(string $mailId, array $files): array
    {
        return array_values(array_map(fn ($f, $i) => ['name' => (string) ($f['name'] ?? ''), 'bytes' => (int) ($f['bytes'] ?? 0), 'url' => '/connections/mail/'.$mailId.'/files/'.$i],
            array_values($files), array_keys(array_values($files))));
    }

    /** @return list<array{name: string, mime: string, content: string}>|string */
    private function fetch(string $userId, object $mail): array|string
    {
        $box = $this->boxes->byAccount($userId, (string) $mail->account);
        if ($box === null) {
            return __('This mailbox is not connected any more, so its files cannot be opened here.');
        }
        $open = $this->boxes->open($userId, (string) $box->imap_secret_id, 'imap');
        if ($open === null) {
            return __('The password of this mailbox could not be opened. Connect the mailbox again.');
        }
        $r = $this->imap->one($open['host'], $open['port'], $open['user'], $open['password'], (string) $mail->external_id);

        if (! $r['ok']) {
            return $r['message'];
        }
        $read = $this->mime->read($r['raw']);

        // The id of a mail is the sender's text, and a search also finds an id that only contains it. The files of
        // another mail are never given under the name of this one.
        return ($read['message_id'] ?? (string) $mail->external_id) === (string) $mail->external_id ? $read['files'] : __('The mailbox does not hold this mail any more.');
    }
}
