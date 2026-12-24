<?php

namespace Tests\Support;

use App\Services\Integrations\MailDataLine;
use App\Services\Integrations\MailServerCheck;

/**
 * A mail provider inside a test: an IMAP inbox and an SMTP sender that speak the real line protocol
 * with the node, over a line that is no socket. It keeps what the node sent.
 */
class FakeMailServer
{
    public string $user = 'ann@mail.example.test';

    public string $password = 'app-password-1';

    public int $validity = 7;

    /** @var array<int, array{raw: string, flags: string, at: string}> uid => message */
    public array $inbox = [];

    /** @var list<array{from: string, to: list<string>, raw: string}> */
    public array $sent = [];

    /** @var list<string> every command the node sent, without the sign-in */
    public array $commands = [];

    /** down: no answer on the port. busy: 451 at RCPT. no: 550 at RCPT. silent: nothing after the mail. */
    public string $smtp = 'ok';

    public bool $imapDown = false;

    /** Called after each message the node read. */
    public ?\Closure $afterRead = null;

    public function put(int $uid, string $raw, string $flags = '', string $at = '01-Jan-2027 10:00:00 +0200'): void
    {
        $this->inbox[$uid] = ['raw' => $raw, 'flags' => $flags, 'at' => $at];
    }

    public function check(): MailServerCheck
    {
        return new MailServerCheck(function (string $host, int $port, bool $tls): ?MailDataLine {
            if ($host === 'imap.example.test' && $port === 993 && $tls && ! $this->imapDown) {
                return $this->line("* OK ready\r\n", fn (string $c) => $this->imap($c));
            }
            if ($host === 'smtp.example.test' && $port === 465 && $tls && $this->smtp !== 'down') {
                return $this->line("220 ready\r\n", $this->smtpTalk());
            }

            return null;
        });
    }

    private function imap(string $line): string
    {
        [$tag, $command] = explode(' ', $line, 2);
        if (str_starts_with($command, 'LOGIN ')) {
            return $command === 'LOGIN "'.$this->user.'" "'.$this->password.'"' ? "{$tag} OK in\r\n" : "{$tag} NO wrong\r\n";
        }
        $this->commands[] = $command;
        ksort($this->inbox);
        $uids = array_keys($this->inbox);
        if ($command === 'EXAMINE INBOX') {
            return "* FLAGS (\\Seen \\Flagged)\r\n* ".count($uids)." EXISTS\r\n* OK [UIDVALIDITY {$this->validity}] ok\r\n{$tag} OK [READ-ONLY] done\r\n";
        }
        if (preg_match('/^FETCH (\d+):(\d+) \(UID FLAGS INTERNALDATE\)$/', $command, $m)) {
            $out = '';
            for ($i = (int) $m[1]; $i <= (int) $m[2]; $i++) {
                $u = $uids[$i - 1];
                $out .= "* {$i} FETCH (UID {$u} FLAGS ({$this->inbox[$u]['flags']}) INTERNALDATE \"{$this->inbox[$u]['at']}\")\r\n";
            }

            return $out."{$tag} OK done\r\n";
        }
        if (preg_match('/^UID SEARCH HEADER Message-ID "([^"\\\\]+)"$/', $command, $m)) {
            $found = array_keys(array_filter($this->inbox, fn ($mail) => preg_match('/^Message-ID:.*'.preg_quote($m[1], '/').'/mi', $mail['raw']) === 1));

            return '* SEARCH'.($found === [] ? '' : ' '.implode(' ', $found))."\r\n{$tag} OK done\r\n";
        }
        if (preg_match('/^UID FETCH (\d+) \(BODY\.PEEK\[\]<0\.(\d+)>\)$/', $command, $m)) {
            $raw = substr($this->inbox[(int) $m[1]]['raw'], 0, (int) $m[2]);
            $place = array_search((int) $m[1], $uids, true) + 1;
            if ($this->afterRead) {
                ($this->afterRead)((int) $m[1]);
            }

            return "* {$place} FETCH (UID {$m[1]} BODY[]<0> {".strlen($raw)."}\r\n{$raw} FLAGS ())\r\n{$tag} OK done\r\n";
        }

        return $command === 'LOGOUT' ? "* BYE\r\n{$tag} OK bye\r\n" : "{$tag} BAD unknown\r\n";
    }

    private function smtpTalk(): \Closure
    {
        $mail = ['from' => '', 'to' => [], 'raw' => ''];
        $data = false;

        return function (string $line) use (&$mail, &$data): string {
            if ($data) {
                if ($line === '.') {
                    $data = false;
                    $this->sent[] = $mail;

                    return $this->smtp === 'silent' ? '' : "250 taken\r\n";
                }
                $mail['raw'] .= (str_starts_with($line, '.') ? substr($line, 1) : $line)."\r\n";

                return '';
            }
            if (str_starts_with($line, 'AUTH PLAIN ')) {
                return base64_decode(substr($line, 11)) === "\0{$this->user}\0{$this->password}" ? "235 in\r\n" : "535 wrong\r\n";
            }
            $this->commands[] = $line;
            if (str_starts_with($line, 'EHLO')) {
                return "250-smtp.example.test\r\n250 AUTH PLAIN\r\n";
            }
            if (preg_match('/^MAIL FROM:<(.+)>$/', $line, $m)) {
                $mail['from'] = $m[1];
            }
            if (preg_match('/^RCPT TO:<(.+)>$/', $line, $m)) {
                if ($this->smtp === 'busy' || $this->smtp === 'no') {
                    return $this->smtp === 'busy' ? "451 try later\r\n" : "550-this box\r\n550 no such person\r\n";
                }
                $mail['to'][] = $m[1];
            }
            if ($line === 'DATA') {
                $data = true;

                return "354 go\r\n";
            }

            return "250 ok\r\n";
        };
    }

    private function line(string $hello, \Closure $answer): MailDataLine
    {
        return new class($hello, $answer) implements MailDataLine
        {
            public function __construct(private string $buffer, private \Closure $answer) {}

            public function send(string $line): void
            {
                $this->buffer .= ($this->answer)($line);
            }

            public function read(): ?string
            {
                $end = strpos($this->buffer, "\r\n");
                if ($end === false) {
                    return null;
                }
                $line = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 2);

                return $line;
            }

            public function readBytes(int $count): ?string
            {
                if (strlen($this->buffer) < $count) {
                    return null;
                }
                $out = substr($this->buffer, 0, $count);
                $this->buffer = substr($this->buffer, $count);

                return $out;
            }

            public function patience(int $seconds): void {}

            public function startTls(): bool
            {
                return false;
            }

            public function close(): void {}
        };
    }
}
