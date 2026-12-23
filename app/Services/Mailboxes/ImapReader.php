<?php

namespace App\Services\Mailboxes;

use App\Services\Integrations\MailDataLine;
use App\Services\Integrations\MailServerCheck;
use Carbon\CarbonImmutable;

/**
 * W-0568: reads the newest messages of an IMAP inbox.
 *
 * The inbox is opened read only (EXAMINE) and each message is read with PEEK, so nothing changes at
 * the mail provider: no message is marked read, moved or deleted. The work is bounded: a fixed count
 * of the newest messages in one run, and a fixed count of bytes of each message.
 *
 * A message is named by the UID of the server. The caller gives the place it reached before. When the
 * server changed its numbering (UIDVALIDITY), that place means nothing and the newest are read again.
 */
class ImapReader
{
    /** How many of the newest messages the first run and each later run read at most. */
    public const FIRST = 50;

    public const LATER = 200;

    /** How much of one message is read. A longer one is cut, so its last files can be missing. */
    public const MAX_BYTES = 2097152;

    private const MAX_LINES = 5000;

    private const PATIENCE = 30;

    public function __construct(private readonly MailServerCheck $servers) {}

    /**
     * @param  callable(array{uid: int, raw: string, is_read: bool, is_flagged: bool, received_at: CarbonImmutable}, int): bool  $take
     *                                                                                                                                 gets each message, oldest first, with the UIDVALIDITY. False stops the run.
     * @return array{ok: bool, reason: string, message: string, uid_validity?: int}
     */
    public function read(string $host, int $port, string $user, string $password, ?int $knownValidity, ?int $lastUid, callable $take): array
    {
        [$line, $answer] = $this->servers->imapLine($host, $port, $user, $password);
        if ($line === null) {
            return $answer;
        }
        if (! $line instanceof MailDataLine) {
            $line->close();

            return self::failed();
        }
        try {
            $line->patience(self::PATIENCE);
            $line->send('b1 EXAMINE INBOX');
            [$ok, $lines] = $this->answer($line, 'b1');
            if (! $ok) {
                return ['ok' => false, 'reason' => 'other', 'message' => __('The mail server did not open the inbox.')];
            }
            $count = 0;
            $validity = 0;
            foreach ($lines as $l) {
                $count = preg_match('/^\* (\d+) EXISTS/i', $l['text'], $m) ? (int) $m[1] : $count;
                $validity = preg_match('/\[UIDVALIDITY (\d+)\]/i', $l['text'], $m) ? (int) $m[1] : $validity;
            }
            $same = $knownValidity !== null && $knownValidity === $validity && $lastUid !== null;
            $done = ['ok' => true, 'reason' => 'ok', 'message' => '', 'uid_validity' => $validity];
            if ($count === 0) {
                return $done;
            }

            // One short row for each of the newest messages. The range is by place, so the answer is bounded.
            $first = max(1, $count - ($same ? self::LATER : self::FIRST) + 1);
            $line->send('b2 FETCH '.$first.':'.$count.' (UID FLAGS INTERNALDATE)');
            [$ok, $lines] = $this->answer($line, 'b2');
            if (! $ok) {
                return self::failed();
            }
            $rows = [];
            foreach ($lines as $l) {
                if (preg_match('/^\* \d+ FETCH \(/i', $l['text']) && preg_match('/\bUID (\d+)/i', $l['text'], $m) && (! $same || (int) $m[1] > $lastUid)) {
                    $rows[(int) $m[1]] = $l['text'];
                }
            }
            ksort($rows);

            $n = 0;
            foreach ($rows as $uid => $text) {
                $tag = 'c'.(++$n);
                $line->send($tag.' UID FETCH '.$uid.' (BODY.PEEK[]<0.'.self::MAX_BYTES.'>)');
                [$ok, $lines] = $this->answer($line, $tag);
                if (! $ok) {
                    return self::failed();
                }
                $raw = null;
                foreach ($lines as $l) {
                    if (preg_match('/^\* \d+ FETCH .*BODY\[\]/i', $l['text'])) {
                        $raw = $l['data'] ?? $raw;
                    }
                }
                if ($raw === null) {
                    continue; // The message was removed at the provider since the list was read.
                }
                $go = $take([
                    'uid' => $uid, 'raw' => $raw, 'is_read' => stripos($text, '\\Seen') !== false, 'is_flagged' => stripos($text, '\\Flagged') !== false,
                    'received_at' => self::date($text),
                ], $validity);
                if ($go === false) {
                    break;
                }
            }
            $line->send('z1 LOGOUT');

            return $done;
        } finally {
            $line->close();
        }
    }

    /**
     * Reads one whole answer. A line that ends with a byte count is followed by that many bytes, which
     * belong to the message ("data"). The text after them continues the same line.
     *
     * @return array{0: bool, 1: list<array{text: string, data: ?string}>}
     */
    private function answer(MailDataLine $line, string $tag): array
    {
        $out = [];
        for ($i = 0; $i < self::MAX_LINES; $i++) {
            $text = $line->read();
            if ($text === null) {
                return [false, $out];
            }
            if (str_starts_with($text, $tag.' ')) {
                return [(bool) preg_match('/^\S+ OK\b/i', $text), $out];
            }
            $data = null;
            while (preg_match('/\{(\d{1,10})\}$/', $text, $m)) {
                if ((int) $m[1] > self::MAX_BYTES) {
                    return [false, $out];
                }
                $bytes = (int) $m[1] === 0 ? '' : $line->readBytes((int) $m[1]);
                $more = $bytes === null ? null : $line->read();
                if ($more === null) {
                    return [false, $out];
                }
                $data ??= $bytes;
                $text = substr($text, 0, -strlen($m[0])).' '.$more;
            }
            // A short message may come in quotes in place of a byte count.
            if ($data === null && preg_match('/BODY\[\](?:<0>)? "((?:[^"\\\\]|\\\\.)*)"/i', $text, $m)) {
                $data = stripslashes($m[1]);
            }
            $out[] = ['text' => $text, 'data' => $data];
        }

        return [false, $out];
    }

    private static function date(string $text): CarbonImmutable
    {
        if (preg_match('/INTERNALDATE "([^"]+)"/i', $text, $m)) {
            try {
                return CarbonImmutable::parse(trim($m[1]))->utc();
            } catch (\Throwable) {
                // A date that cannot be read is replaced by the present time.
            }
        }

        return CarbonImmutable::now('UTC');
    }

    /** @return array{ok: bool, reason: string, message: string} */
    private static function failed(): array
    {
        return ['ok' => false, 'reason' => 'unreachable', 'message' => __('The mail server stopped answering while the mail was read.')];
    }
}
