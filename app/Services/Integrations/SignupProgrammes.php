<?php

namespace App\Services\Integrations;

use App\Support\Words;

/**
 * W-1120: the outside services a person can sign up at, and the credit some of them pay for a new
 * user. Two repository files: resources/referrals/programmes.json (the services) and
 * resources/referrals/codes.json (the default receiver and its public codes). A fork replaces only
 * the second file. The parts stand in resources/referrals/_schema.md.
 *
 * This class makes the address and checks its host. Who the receivers are is the work of SignupCredits.
 */
final class SignupProgrammes
{
    public const STATES = ['open', 'needs_approval', 'listed_domains', 'none'];

    /** The states whose link may carry a code. The two others always give the plain link. */
    private const PAYS = ['open', 'needs_approval'];

    private const PARTS = ['name', 'signup', 'hosts', 'link', 'code', 'code_where', 'new_user', 'receiver', 'price_same', 'terms', 'checked', 'state'];

    /** Whatever the pattern of a programme says, a code holds only these characters. */
    private const PLAIN_CODE = '/\A[A-Za-z0-9_-]{1,64}\z/';

    private static ?string $dir = null;

    /** @var array<string, array<string, mixed>> */
    private static array $read = [];

    /** For tests, and null for the files of the repository. */
    public static function useDir(?string $dir): void
    {
        self::$dir = $dir;
        self::$read = [];
    }

    /** @return array<string, mixed> */
    private static function file(string $name, ?string $dir = null): array
    {
        $path = ($dir ?? self::$dir ?? resource_path('referrals')).'/'.$name;

        return self::$read[$path] ??= (is_file($path) ? json_decode((string) file_get_contents($path), true) : null) ?: [];
    }

    /** @return array<string, array<string, mixed>> every service, as the file has it */
    public static function all(): array
    {
        return array_filter(self::file('programmes.json'), 'is_array');
    }

    /** @return array<string, mixed>|null */
    public static function find(string $service): ?array
    {
        return self::all()[Integrations::base($service)] ?? null;
    }

    /** Can a sign-up link of this service carry a code? */
    public static function pays(string $service): bool
    {
        $p = self::find($service);

        return $p !== null && in_array($p['state'] ?? null, self::PAYS, true) && is_string($p['link'] ?? null) && is_string($p['code'] ?? null);
    }

    /** @return list<string> the services a receiver can have a code for */
    public static function paying(): array
    {
        return array_values(array_filter(array_map('strval', array_keys(self::all())), self::pays(...)));
    }

    public static function codeOk(string $service, string $code): bool
    {
        return self::pays($service) && preg_match(self::PLAIN_CODE, $code) === 1
            && preg_match('~\A(?:'.self::find($service)['code'].')\z~', $code) === 1;
    }

    /** The plain sign-up address, which pays nobody, or null when the service or its host is not known. */
    public static function plain(string $service): ?string
    {
        $p = self::find($service);

        return $p === null ? null : self::onHost($p, (string) ($p['signup'] ?? ''));
    }

    /** The address with a credit, or null when the code or the host is not right. */
    public static function withCode(string $service, string $code): ?string
    {
        if (! self::codeOk($service, $code)) {
            return null;
        }
        $p = self::find($service);

        return self::onHost($p, str_replace('{code}', $code, (string) $p['link']));
    }

    /** The address, when it is https at a host of the programme with no port and no sign-in in it. */
    private static function onHost(array $p, string $url): ?string
    {
        $u = filter_var($url, FILTER_VALIDATE_URL) === false ? false : parse_url($url);

        return is_array($u) && ($u['scheme'] ?? '') === 'https' && in_array($u['host'] ?? '', (array) ($p['hosts'] ?? []), true)
            && ! isset($u['user']) && ! isset($u['pass']) && ! isset($u['port']) ? $url : null;
    }

    /** The receiver this copy of the software names when nobody chose. */
    public static function defaultReceiver(): string
    {
        $name = self::file('codes.json')['receiver'] ?? null;

        return is_string($name) ? trim($name) : '';
    }

    /** The public code of the default receiver, or null when it has none or it is not right. */
    public static function defaultCode(string $service): ?string
    {
        $code = self::file('codes.json')['codes'][Integrations::base($service)] ?? null;

        return is_string($code) && self::defaultReceiver() !== '' && self::codeOk($service, $code) ? $code : null;
    }

    /** @return list<string> every text of programmes.json a person reads, in English */
    public static function texts(?string $root = null): array
    {
        $out = [];
        foreach (self::file('programmes.json', $root === null ? null : $root.'/resources/referrals') as $p) {
            array_push($out, $p['code_where'] ?? null, $p['new_user'] ?? null, $p['receiver'] ?? null);
        }

        return array_values(array_unique(array_filter($out, fn ($t) => is_string($t) && trim($t) !== '')));
    }

    /** A text of a programme in the language of the reader, or null. */
    public static function said(string $service, string $part): ?string
    {
        $text = self::find($service)[$part] ?? null;

        return is_string($text) && $text !== '' ? Words::of($text) : null;
    }

    /**
     * What is wrong with the two files, for the person who wrote them. Empty when they are right.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $bad = [];
        $https = fn ($v) => is_string($v) && str_starts_with($v, 'https://') && filter_var($v, FILTER_VALIDATE_URL) !== false;
        foreach (self::all() as $id => $p) {
            foreach (array_merge(array_diff(self::PARTS, array_keys($p)), array_diff(array_keys($p), self::PARTS)) as $k) {
                $bad[] = "$id: the part $k is missing or unknown";
            }
            if (! is_string($p['name'] ?? null) || trim($p['name']) === '') {
                $bad[] = "$id: no name";
            }
            if (! in_array($p['state'] ?? null, self::STATES, true)) {
                $bad[] = "$id: unknown state";
            }
            if (self::plain((string) $id) === null) {
                $bad[] = "$id: signup is no https address at one of the hosts";
            }
            if (($p['state'] ?? null) !== 'none' && ! $https($p['terms'] ?? null)) {
                $bad[] = "$id: a programme needs the address of its terms";
            }
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['checked'] ?? ''))) {
                $bad[] = "$id: checked is no day";
            }
            if (! is_bool($p['price_same'] ?? null)) {
                $bad[] = "$id: price_same must be true or false";
            }
            $link = $p['link'] ?? null;
            if (($link === null) !== (($p['code'] ?? null) === null)) {
                $bad[] = "$id: link and code belong together";
            }
            if (($p['state'] ?? null) === 'open' && $link === null) {
                $bad[] = "$id: an open programme needs a link";
            }
            if ($link !== null) {
                if (substr_count((string) $link, '{code}') !== 1 || self::onHost($p, str_replace('{code}', 'abc', (string) $link)) === null) {
                    $bad[] = "$id: link needs one {code} and one of the hosts";
                }
                if (@preg_match('~\A(?:'.$p['code'].')\z~', '') === false) {
                    $bad[] = "$id: code is no pattern";
                }
                if (! is_string($p['code_where'] ?? null)) {
                    $bad[] = "$id: code_where is empty";
                }
            }
        }
        if (self::defaultReceiver() === '') {
            $bad[] = 'codes.json: no receiver';
        }
        foreach ((array) (self::file('codes.json')['codes'] ?? []) as $id => $code) {
            if (self::find((string) $id) === null) {
                $bad[] = "codes.json: unknown service $id";
            } elseif ($code !== '' && (! is_string($code) || ! self::codeOk((string) $id, $code))) {
                $bad[] = "codes.json: the code of $id does not have the right form";
            }
        }

        return $bad;
    }
}
