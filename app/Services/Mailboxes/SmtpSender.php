<?php

namespace App\Services\Mailboxes;

use App\Services\Integrations\MailDataLine;
use App\Services\Integrations\MailLine;
use App\Services\Integrations\MailServerCheck;

/**
 * W-0547: hands one mail to the sending server of a mailbox (SMTP), on the protected line that
 * MailServerCheck opened and signed in on.
 *
 * The answer is one of four:
 *   sent       the server took the mail for every address;
 *   refused    the server said no for good (a 5xx answer). The mail did not leave;
 *   later      the server could not be reached or said "later". The mail did not leave;
 *   uncertain  the whole mail was handed over and no answer came. It may have left.
 */
class SmtpSender
{
    private const PATIENCE = 60;

    public function __construct(private readonly MailServerCheck $servers) {}

    /**
     * @param  list<string>  $to
     * @return array{state: string, message: string}
     */
    public function send(string $host, int $port, string $user, string $password, string $from, array $to, string $raw): array
    {
        foreach ([$from, ...$to] as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                return ['state' => 'refused', 'message' => __('An address of this mail is not written right.')];
            }
        }
        [$line, $answer] = $this->servers->smtpLine($host, $port, $user, $password);
        if ($line === null) {
            // A wrong password or address does not mend itself. A server that is away may come back.
            return ['state' => $answer['reason'] === 'unreachable' ? 'later' : 'refused', 'message' => $answer['message']];
        }
        try {
            if ($line instanceof MailDataLine) {
                $line->patience(self::PATIENCE);
            }
            foreach (['MAIL FROM:<'.$from.'>', ...array_map(fn ($a) => 'RCPT TO:<'.$a.'>', $to), 'DATA'] as $command) {
                $line->send($command);
                [$code, $lines] = $this->servers->reply($line);
                if ($code !== ($command === 'DATA' ? 354 : 250) && $code !== 251) {
                    $line->send('RSET');

                    return $this->no($code, $lines);
                }
            }
            foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", rtrim($raw, "\r\n"))) as $text) {
                // A line that starts with a dot gets one more, or the server would read it as the end.
                $line->send(str_starts_with($text, '.') ? '.'.$text : $text);
            }
            $line->send('.');
            [$code, $lines] = $this->servers->reply($line);
            if ($code === 250) {
                $line->send('QUIT');

                return ['state' => 'sent', 'message' => ''];
            }

            return $code === 0
                ? ['state' => 'uncertain', 'message' => __('The mail server gave no answer at the end. The mail may have gone out. Look in the sent mail of the mailbox before you send it again.')]
                : $this->no($code, $lines);
        } finally {
            $line->close();
        }
    }

    /**
     * @param  list<string>  $lines
     * @return array{state: string, message: string}
     */
    private function no(int $code, array $lines): array
    {
        if ($code === 0) {
            return ['state' => 'later', 'message' => __('The mail server stopped answering.')];
        }
        $why = trim((string) preg_replace('/^\d{3}[ -]?/', '', (string) end($lines)));

        return ['state' => $code >= 500 ? 'refused' : 'later', 'message' => mb_substr(__('The mail server did not take the mail: :why', ['why' => mb_scrub($why)]), 0, 200)];
    }
}
