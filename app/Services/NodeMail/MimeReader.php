<?php

namespace App\Services\NodeMail;

/**
 * Lane node-mail (W-0501): reads one received mail message (RFC 5322 with MIME parts).
 *
 * The project holds no library that reads a whole message: symfony/mime writes messages and does
 * not read them. This reader uses the functions PHP already has (mb_decode_mimeheader,
 * quoted_printable_decode, base64_decode), so no package is added. It is bounded: it reads at most
 * MAX_PARTS parts and MAX_DEPTH levels of nested parts, and it never runs code from the message.
 *
 * The result holds the sender, the subject, the message id, the plain text (from the first text
 * part, or from the HTML part with the tags taken out) and the files.
 */
final class MimeReader
{
    private const MAX_PARTS = 64;

    private const MAX_DEPTH = 6;

    private const MAX_HEADER_BYTES = 65536;

    private int $parts = 0;

    /**
     * @return array{from_email: ?string, from_name: ?string, subject: string, message_id: ?string, in_reply_to: ?string, text: string, files: list<array{name: string, mime: string, content: string}>}
     */
    public function read(string $raw): array
    {
        $this->parts = 0;
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        [$headers, $body] = $this->split($raw);

        $text = null;
        $html = null;
        $files = [];
        $this->walk($headers, $body, 0, $text, $html, $files);
        if ($text === null && $html !== null) {
            $text = self::plain($html);
        }
        [$fromEmail, $fromName] = self::address($headers['from'] ?? '');
        // Text that names a wrong charset can hold bytes the database refuses. Those are replaced, so one bad mail never blocks the rest.
        $clean = fn (?string $v): ?string => $v === null ? null : str_replace("\0", '', mb_scrub($v, 'UTF-8'));
        $files = array_map(fn ($f) => ['name' => $clean($f['name']), 'mime' => $clean($f['mime'])] + $f, $files);

        return [
            'from_email' => $fromEmail,
            'from_name' => $clean($fromName),
            'subject' => mb_substr((string) $clean(self::decodeHeader($headers['subject'] ?? '')), 0, 400),
            'message_id' => $clean(self::messageId($headers['message-id'] ?? '')),
            'in_reply_to' => $clean(self::messageId($headers['in-reply-to'] ?? '')),
            'text' => trim((string) $clean($text)),
            'files' => $files,
        ];
    }

    /**
     * Splits a part into its headers (lower-case names, folded lines joined) and its body.
     *
     * @return array{0: array<string, string>, 1: string}
     */
    private function split(string $raw): array
    {
        $end = strpos($raw, "\n\n");
        $head = $end === false ? $raw : substr($raw, 0, $end);
        $body = $end === false ? '' : substr($raw, $end + 2);
        $head = substr($head, 0, self::MAX_HEADER_BYTES);
        $head = (string) preg_replace("/\n[ \t]+/", ' ', $head);
        $headers = [];
        foreach (explode("\n", $head) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            // The first header of a name counts. A later copy cannot replace the sender or the subject.
            if (! isset($headers[$name])) {
                $headers[$name] = trim(substr($line, $colon + 1));
            }
        }

        return [$headers, $body];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<array{name: string, mime: string, content: string}>  $files
     */
    private function walk(array $headers, string $body, int $depth, ?string &$text, ?string &$html, array &$files): void
    {
        if (++$this->parts > self::MAX_PARTS || $depth > self::MAX_DEPTH) {
            return;
        }
        [$type, $params] = self::contentType($headers['content-type'] ?? 'text/plain');
        if (str_starts_with($type, 'multipart/')) {
            $boundary = $params['boundary'] ?? '';
            if ($boundary === '') {
                return;
            }
            $chunks = explode("\n--".$boundary, "\n".$body);
            array_shift($chunks); // The text before the first boundary is not a part.
            foreach ($chunks as $chunk) {
                if (str_starts_with($chunk, '--')) {
                    break; // The closing boundary.
                }
                [$h, $b] = $this->split(ltrim($chunk, " \t\n"));
                $this->walk($h, $b, $depth + 1, $text, $html, $files);
            }

            return;
        }

        $content = self::decodeBody($body, strtolower(trim($headers['content-transfer-encoding'] ?? '7bit')));
        [$disposition, $dParams] = self::contentType($headers['content-disposition'] ?? '');
        $name = $dParams['filename'] ?? $params['name'] ?? null;
        if ($disposition === 'attachment' || ($name !== null && ! str_starts_with($type, 'text/'))) {
            $files[] = ['name' => self::decodeHeader((string) ($name ?? 'file')), 'mime' => mb_substr($type, 0, 120), 'content' => $content];

            return;
        }
        $charset = strtolower($params['charset'] ?? 'utf-8');
        if ($charset !== 'utf-8' && $charset !== 'us-ascii' && $charset !== '') {
            // An unknown charset name throws a ValueError in PHP 8. The text is then kept as it came.
            try {
                $converted = @mb_convert_encoding($content, 'UTF-8', $charset);
            } catch (\ValueError) {
                $converted = null;
            }
            $content = is_string($converted) ? $converted : $content;
        }
        if ($type === 'text/plain' && $text === null) {
            $text = $content;
        } elseif ($type === 'text/html' && $html === null) {
            $html = $content;
        }
    }

    /**
     * The type and the parameters of a Content-Type or Content-Disposition header.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function contentType(string $value): array
    {
        $pieces = explode(';', $value);
        $type = strtolower(trim((string) array_shift($pieces)));
        $params = [];
        foreach ($pieces as $piece) {
            $eq = strpos($piece, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($piece, 0, $eq)));
            $params[$key] = trim(trim(substr($piece, $eq + 1)), '"');
        }

        return [$type, self::joined($params)];
    }

    /**
     * RFC 2231: a long or a non-English value comes as filename*=UTF-8''na%C3%AFve.pdf or in parts
     * (filename*0*=..., filename*1=...). The parts are joined and the characters decoded. The value
     * written this way counts before the plain one, which older programs read.
     *
     * @param  array<string, string>  $params
     * @return array<string, string>
     */
    private static function joined(array $params): array
    {
        $plain = [];
        $parts = [];
        foreach ($params as $key => $value) {
            if (preg_match('/^([^*]+)\*(?:(\d{1,2})(\*)?)?$/D', $key, $m)) {
                $parts[$m[1]][(int) ($m[2] ?? 0)] = [$value, ($m[2] ?? '') === '' || ($m[3] ?? '') === '*'];
            } else {
                $plain[$key] = $value;
            }
        }
        foreach ($parts as $name => $pieces) {
            ksort($pieces);
            $charset = 'UTF-8';
            $out = '';
            $first = true;
            foreach ($pieces as [$value, $coded]) {
                if ($first && $coded && preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $m)) {
                    [$charset, $value] = [$m[1] !== '' ? $m[1] : 'UTF-8', $m[2]];
                }
                $first = false;
                $out .= $coded ? rawurldecode($value) : $value;
            }
            if (strcasecmp($charset, 'UTF-8') !== 0) {
                try {
                    $out = (string) (@mb_convert_encoding($out, 'UTF-8', $charset) ?: $out);
                } catch (\ValueError) {
                    // An unknown character set: the name stays as it came.
                }
            }
            $plain[$name] = $out;
        }

        return $plain;
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    public static function decodeHeader(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! str_contains($value, '=?')) {
            return $value;
        }
        $decoded = @mb_decode_mimeheader($value);

        return is_string($decoded) ? $decoded : $value;
    }

    /**
     * The address and the name of a From header.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function address(string $value): array
    {
        $value = self::decodeHeader($value);
        if (preg_match('/^(.*)<([^<>]+)>\s*$/', $value, $m)) {
            $email = strtolower(trim($m[2]));
            $name = trim(trim($m[1]), " \t\"");
        } else {
            $email = strtolower(trim($value, " \t<>"));
            $name = '';
        }
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 255 ? $email : null;

        return [$email, $name === '' ? null : mb_substr($name, 0, 160)];
    }

    private static function messageId(string $value): ?string
    {
        $value = trim($value, " \t<>");

        return $value === '' ? null : mb_substr($value, 0, 200);
    }

    /** HTML as plain text: the tags are taken out and the spaces made single. */
    public static function plain(string $html): string
    {
        $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
        $html = (string) preg_replace('#<(br|/p|/div|/li|/tr)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace("/[ \t]+/", ' ', $text));
    }
}
