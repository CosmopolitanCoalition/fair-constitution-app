<?php

namespace App\Services\Integrations;

/**
 * Lane setup-recipes (W-0561). The check of a stored mailbox credential: it signs in to the mail
 * server one time and signs out. Reading mail (IMAP) and sending mail (SMTP) each have a check.
 *
 * The password is sent only on a protected line: the protected port from the start, or a plain port
 * after the server agreed to STARTTLS. When neither is possible the check stops before the password.
 * The check reads no mail and sends no mail.
 *
 * imapLine() and smtpLine() do the same sign-in and hand the open line to the caller: ImapReader
 * reads the inbox on it (W-0568) and SmtpSender sends one approved mail on it (W-0547).
 */
final class MailServerCheck
{
    /** The port that is protected from the start, for each kind. */
    public const TLS_PORTS = ['imap' => 993, 'smtp' => 465];

    /** How many answer lines the check reads for one command at most. */
    private const MAX_LINES = 60;

    /** @var \Closure(string, int, bool): ?MailLine */
    private \Closure $dial;

    /** @param  (\Closure(string, int, bool): ?MailLine)|null  $dial  opens a line; a test passes a scripted one */
    public function __construct(?\Closure $dial = null)
    {
        $this->dial = $dial ?? fn (string $host, int $port, bool $tls): ?MailLine => SocketMailLine::open($host, $port, $tls, 10.0);
    }

    /** @return array{ok: bool, reason: string, message: string} */
    public function imap(string $host, int $port, string $user, string $password): array
    {
        [$line, $answer] = $this->imapLine($host, $port, $user, $password);
        if ($line !== null) {
            $line->send('a2 LOGOUT');
            $line->close();
        }

        return $answer;
    }

    /**
     * Signs in for reading. The line is open only when the sign-in worked. The caller closes it.
     *
     * @return array{0: ?MailLine, 1: array{ok: bool, reason: string, message: string}}
     */
    public function imapLine(string $host, int $port, string $user, string $password): array
    {
        $port = $port > 0 ? $port : self::TLS_PORTS['imap'];
        if ($bad = self::refuse($host, $port, $user, $password)) {
            return [null, $bad];
        }
        $tls = $port === self::TLS_PORTS['imap'];
        $line = ($this->dial)($host, $port, $tls);
        if (! $line instanceof MailLine) {
            return [null, self::out(false, 'unreachable', __('The mail server did not answer on port :port.', ['port' => $port]))];
        }
        $signedIn = false;
        try {
            $hello = $line->read();
            if ($hello === null || ! str_starts_with($hello, '* OK')) {
                return [null, self::out(false, 'other', __('Something answered, but not like a mail server for reading mail. Check the host name and the port.'))];
            }
            if (! $tls) {
                $line->send('a0 STARTTLS');
                $agreed = $this->tagged($line, 'a0');
                if ($agreed === null || ! str_starts_with($agreed, 'a0 OK') || ! $line->startTls()) {
                    return [null, self::out(false, 'no_tls', __('The server offers no protected connection on port :port. The password was not sent.', ['port' => $port]))];
                }
            }
            $line->send('a1 LOGIN '.self::quote($user).' '.self::quote($password));
            $answer = $this->tagged($line, 'a1');
            if ($answer !== null && str_starts_with($answer, 'a1 OK')) {
                $signedIn = true;

                return [$line, self::out(true, 'ok', __('The mail server accepted the user name and the password.'))];
            }

            return [null, $answer === null
                ? self::out(false, 'unreachable', __('The mail server stopped answering during the sign-in.'))
                : self::out(false, 'refused', __('The mail server refused the user name or the password.'))];
        } finally {
            if (! $signedIn) {
                $line->close();
            }
        }
    }

    /** @return array{ok: bool, reason: string, message: string} */
    public function smtp(string $host, int $port, string $user, string $password): array
    {
        [$line, $answer] = $this->smtpLine($host, $port, $user, $password);
        if ($line !== null) {
            $line->send('QUIT');
            $line->close();
        }

        return $answer;
    }

    /**
     * Signs in for sending. The line is open only when the sign-in worked. The caller closes it.
     *
     * @return array{0: ?MailLine, 1: array{ok: bool, reason: string, message: string}}
     */
    public function smtpLine(string $host, int $port, string $user, string $password): array
    {
        $port = $port > 0 ? $port : self::TLS_PORTS['smtp'];
        if ($bad = self::refuse($host, $port, $user, $password)) {
            return [null, $bad];
        }
        $tls = $port === self::TLS_PORTS['smtp'];
        $line = ($this->dial)($host, $port, $tls);
        if (! $line instanceof MailLine) {
            return [null, self::out(false, 'unreachable', __('The mail server did not answer on port :port.', ['port' => $port]))];
        }
        $signedIn = false;
        try {
            if ($this->reply($line)[0] !== 220) {
                return [null, self::out(false, 'other', __('Something answered, but not like a mail server for sending mail. Check the host name and the port.'))];
            }
            $line->send('EHLO '.self::helloName());
            [$code, $lines] = $this->reply($line);
            if ($code !== 250) {
                return [null, self::out(false, 'other', __('The mail server did not accept the greeting of this box.'))];
            }
            if (! $tls) {
                $offers = (bool) preg_grep('/^250[ -]STARTTLS\b/i', $lines);
                if (! $offers) {
                    return [null, self::out(false, 'no_tls', __('The server offers no protected connection on port :port. The password was not sent.', ['port' => $port]))];
                }
                $line->send('STARTTLS');
                if ($this->reply($line)[0] !== 220 || ! $line->startTls()) {
                    return [null, self::out(false, 'no_tls', __('The protected connection could not be started. The password was not sent.'))];
                }
                $line->send('EHLO '.self::helloName());
                if ($this->reply($line)[0] !== 250) {
                    return [null, self::out(false, 'other', __('The mail server did not accept the greeting of this box.'))];
                }
            }
            $line->send('AUTH PLAIN '.base64_encode("\0".$user."\0".$password));
            $code = $this->reply($line)[0];
            if ($code === 235) {
                $signedIn = true;

                return [$line, self::out(true, 'ok', __('The mail server accepted the user name and the password.'))];
            }

            return [null, match (true) {
                $code === 0 => self::out(false, 'unreachable', __('The mail server stopped answering during the sign-in.')),
                in_array($code, [530, 534, 535], true) => self::out(false, 'refused', __('The mail server refused the user name or the password.')),
                default => self::out(false, 'other', __('The mail server answered the sign-in with code :code.', ['code' => $code])),
            }];
        } finally {
            if (! $signedIn) {
                $line->close();
            }
        }
    }

    /** Reads lines until the line that carries the tag. Null when the server closed first. */
    public function tagged(MailLine $line, string $tag): ?string
    {
        for ($i = 0; $i < self::MAX_LINES; $i++) {
            $text = $line->read();
            if ($text === null) {
                return null;
            }
            if (str_starts_with($text, $tag.' ')) {
                return $text;
            }
        }

        return null;
    }

    /**
     * Reads one SMTP answer. A line with a dash after the code continues the answer.
     *
     * @return array{0: int, 1: list<string>} the code (0 when the server closed) and the lines
     */
    public function reply(MailLine $line): array
    {
        $lines = [];
        for ($i = 0; $i < self::MAX_LINES; $i++) {
            $text = $line->read();
            if ($text === null) {
                return [0, $lines];
            }
            $lines[] = $text;
            if (strlen($text) < 4 || $text[3] !== '-') {
                return [(int) substr($text, 0, 3), $lines];
            }
        }

        return [0, $lines];
    }

    /** @return array{ok: bool, reason: string, message: string}|null a refusal before any line opens */
    private static function refuse(string $host, int $port, string $user, string $password): ?array
    {
        if (! preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) || ! Integrations::safeUrl('https://'.$host)) {
            return self::out(false, 'address', __('The host name is not written right or is not allowed.'));
        }
        if ($port < 1 || $port > 65535) {
            return self::out(false, 'address', __('The port must be a number from 1 to 65535.'));
        }
        if ($user === '' || $password === '' || preg_match('/[\r\n\0]/', $user.$password)) {
            return self::out(false, 'no_credential', __('The user name or the password is empty or holds a line break.'));
        }

        return null;
    }

    /** An IMAP quoted string. */
    private static function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /** The name this node gives in its greeting: the host of the app address. */
    private static function helloName(): string
    {
        $host = parse_url((string) config('app.url', ''), PHP_URL_HOST);

        return is_string($host) && preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) ? $host : 'localhost';
    }

    /** @return array{ok: bool, reason: string, message: string} */
    private static function out(bool $ok, string $reason, string $message): array
    {
        return ['ok' => $ok, 'reason' => $reason, 'message' => $message];
    }
}
