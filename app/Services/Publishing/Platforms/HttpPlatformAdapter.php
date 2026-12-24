<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Publishing\PlatformRules;
use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostFiles;
use App\Services\Publishing\PostResult;
use App\Services\Publishing\RuleCheckedAdapter;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane platform-posts (W-0643). The base of a sender that reaches a platform over the web.
 *
 * A sender reaches its platform only through the owner's connected account, opened by PostAccounts
 * on the credential rail, and only through Laravel's Http client. This class gives each sender:
 *   - the token of the account, renewed through OAuthAccounts (the one renewal path of the node);
 *   - one renewal and one new try when the platform says the token is no longer good;
 *   - the settings of the account (for example a server address or a Page ID);
 *   - the real path of each file, read in bounded pieces;
 *   - one plain sentence for each kind of error answer, with every secret taken out.
 *
 * No sender writes a key, a token or an account name to a log line, to a failure sentence or to a
 * logged address. A token goes in a header. Telegram and Discord webhooks are the two exceptions the
 * platforms themselves set: their secret is part of the address they give. The node never logs those.
 *
 * EACH SENDER IS UNVERIFIED AGAINST THE REAL SERVICE UNTIL A TEST ACCOUNT IS USED. The addresses and
 * field names of each platform are in one constant at the top of its class.
 */
abstract class HttpPlatformAdapter extends RuleCheckedAdapter
{
    /** The most connections of one person read to find the settings of an organization's account. */
    private const CONNECTIONS = 80;

    /** File endings and the type of content each one is sent as. */
    private const MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'heic' => 'image/heic',
        'heif' => 'image/heif', 'avif' => 'image/avif', 'bmp' => 'image/bmp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'm4v' => 'video/x-m4v', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska',
        'avi' => 'video/x-msvideo', 'wmv' => 'video/x-ms-wmv', 'flv' => 'video/x-flv', 'mpeg' => 'video/mpeg', 'mpg' => 'video/mpeg', '3gp' => 'video/3gpp',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/opus',
        'flac' => 'audio/flac', 'aac' => 'audio/aac',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'zip' => 'application/zip', 'csv' => 'text/csv',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /** @var list<string> the secrets of the send in progress, taken out of every sentence */
    private array $secrets = [];

    /** True when the token was renewed once in the send in progress. */
    private bool $renewed = false;

    /** @var array<string, mixed> the settings of the account of the send in progress */
    protected array $settings = [];

    public function __construct(PlatformRules $platformRules, protected readonly PostFiles $files, protected readonly OAuthAccounts $oauth)
    {
        parent::__construct($platformRules);
    }

    // ── The start of a send ──────────────────────────────────────────────────────────────────

    /**
     * Opens the token of the account for one send. Returns the token, or a failure when the account
     * gives none. Reads the settings of the account into $this->settings.
     */
    protected function begin(PostCredential $c): string|PostResult
    {
        $this->renewed = false;
        $this->secrets = array_values(array_filter([$c->secret], fn ($s) => is_string($s) && $s !== ''));
        $this->settings = $this->settingsOf($c);
        $token = $this->token($c);
        if (! is_string($token) || $token === '') {
            return PostResult::failed(__('The account gives no valid sign-in. Sign in to :named again on the connections page.', ['named' => $this->named()]), false);
        }
        $this->secrets[] = $token;

        return $token;
    }

    /**
     * Runs one call with the token. When the platform answers that the token is no longer good, the
     * token is renewed once in this send and the call runs again with the new token.
     *
     * @param  callable(string): Response  $call
     */
    protected function authed(PostCredential $c, string &$token, callable $call): Response
    {
        $r = $call($token);
        if ($r->status() === 401 && ! $this->renewed) {
            $this->renewed = true;
            $fresh = $this->token($c, $token);
            if (is_string($fresh) && $fresh !== '' && ! hash_equals($token, $fresh)) {
                $token = $fresh;
                $this->secrets[] = $fresh;
                $r = $call($token);
            }
        }

        return $r;
    }

    /** Adds a secret the platform gave during the send (for example a Page's own token), so no sentence shows it. */
    protected function hide(string $secret): void
    {
        if ($secret !== '') {
            $this->secrets[] = $secret;
        }
    }

    /**
     * The token of the account. For an account signed in at the platform the token comes from
     * OAuthAccounts, which renews it before it runs out. With $refused (the token the platform just
     * refused) it is renewed now, once. Any other account gives its stored secret.
     */
    protected function token(PostCredential $c, ?string $refused = null): ?string
    {
        if ($c->key !== null) { // lane post-org-join: an organization account renews through its own key
            return $c->key->token($refused);
        }
        $source = $this->oauthSource($c);
        if ($source !== null) {
            return $this->oauth->accessToken($source['user'], $source['provider'], $source['config'], $source['secret'], ServiceUses::CONNECT, $refused);
        }

        return $refused === null ? $c->accessToken() : null;
    }

    /**
     * Where the sign-in of an account is renewed: the person and the connection that hold it.
     * A person's connection holds its own. An organization's stored sign-in (kind "oauth") is renewed
     * through the connection of the person who approved the post, when that connection holds it.
     *
     * @return array{user: string, provider: string, config: array<string, mixed>, secret: ?string}|null
     */
    private function oauthSource(PostCredential $c): ?array
    {
        if ($c->accountKind === 'connection') {
            return OAuthAccounts::spec($c->accountRef, $c->config) !== null
                ? ['user' => $c->ownerId, 'provider' => $c->accountRef, 'config' => $c->config, 'secret' => $c->secret] : null;
        }
        if ($c->credentialKind !== 'oauth' || ! Str::isUuid($c->actorId) || ! Schema::hasTable('user_integrations')) {
            return null;
        }
        $rows = DB::table('user_integrations')->where('user_id', $c->actorId)->where('enabled', true)->limit(self::CONNECTIONS)->get(['provider', 'config']);
        foreach ($rows as $row) {
            $config = json_decode((string) $row->config, true);
            if (! is_array($config) || (string) ($config['_token_id'] ?? '') !== $c->accountRef || OAuthAccounts::spec((string) $row->provider, $config) === null) {
                continue;
            }
            $loaded = app(Integrations::class)->load($c->actorId, (string) $row->provider, ServiceUses::CONNECT);
            if ($loaded !== null) {
                return ['user' => $c->actorId, 'provider' => (string) $row->provider, 'config' => (array) $loaded['config'], 'secret' => $loaded['secret']];
            }
        }

        return null;
    }

    /**
     * The settings of the account that are not secret: the saved settings of a connection, or the
     * details of an organization's credential with the settings of the connection that renews it.
     *
     * @return array<string, mixed>
     */
    private function settingsOf(PostCredential $c): array
    {
        if ($c->key !== null) { // lane post-org-join: the plain settings of an organization account
            return $c->key->settings();
        }
        if ($c->accountKind === 'connection') {
            return $c->config;
        }
        $out = [];
        if (Schema::hasTable('user_secrets') && Schema::hasColumn('user_secrets', 'details') && Str::isUuid($c->accountRef)) {
            $details = json_decode((string) DB::table('user_secrets')->where('id', $c->accountRef)->value('details'), true);
            $out = is_array($details) ? $details : [];
        }
        $source = $this->oauthSource($c);

        return $source !== null ? $source['config'] + $out : $out;
    }

    // ── Calls ────────────────────────────────────────────────────────────────────────────────

    /** A client for one call: JSON answers, the node's name, a bounded wait. */
    protected function client(): PendingRequest
    {
        return Http::timeout(max(10, (int) config('outside_platforms.timeout', 60)))->connectTimeout(15)->acceptJson()
            ->withUserAgent((string) config('app.name', 'Statecraft').' node');
    }

    /** A client for one upload piece: a longer wait, and no following of a redirect. */
    protected function uploader(): PendingRequest
    {
        return Http::timeout(max(30, (int) config('outside_platforms.upload_timeout', 300)))->connectTimeout(15)->acceptJson()
            ->withUserAgent((string) config('app.name', 'Statecraft').' node')->withOptions(['allow_redirects' => false]);
    }

    /** Waits between two looks at a file the platform still works on. */
    protected function pause(): void
    {
        $seconds = (int) config('outside_platforms.poll_seconds', 5);
        if ($seconds > 0) {
            sleep(min(60, $seconds));
        }
    }

    /** The most looks at one file the platform still works on. */
    protected static function pollTimes(): int
    {
        return max(1, (int) config('outside_platforms.poll_times', 60));
    }

    // ── Files ────────────────────────────────────────────────────────────────────────────────

    /** The real path of one file of the post, or null when it is gone. */
    protected function path(PostDraft $d, array $file): ?string
    {
        return $this->files->fullPath($d->ownerType, $d->ownerId, $file);
    }

    /** The failure for a file that is gone. */
    protected function gone(array $file): PostResult
    {
        return PostResult::failed(__('The file :name is no longer in the media folder of the owner, so nothing was sent.', ['name' => mb_substr((string) ($file['name'] ?? ''), 0, 120)]), false);
    }

    /** The type of content of a file, from its ending. */
    protected static function mime(array $file): string
    {
        return self::MIME[strtolower((string) ($file['ext'] ?? ''))] ?? 'application/octet-stream';
    }

    /**
     * The size of one upload piece in bytes: the node's setting, kept inside the platform's limits.
     * $step makes the size a whole number of steps (YouTube asks for steps of 256 KiB).
     */
    protected static function chunkBytes(int $min, int $max, int $step = 1): int
    {
        $want = max(1, (int) config('outside_platforms.chunk_mb', 8)) * 1048576;
        $size = max($min, min($max, $want));

        return $step > 1 ? max($step, intdiv($size, $step) * $step) : $size;
    }

    /** One piece of a file: $length bytes from $offset. Only this piece is held in memory. */
    protected static function piece(string $path, int $offset, int $length): string
    {
        $h = fopen($path, 'rb');
        if ($h === false) {
            return '';
        }
        fseek($h, $offset);
        $out = '';
        while (strlen($out) < $length && ! feof($h)) {
            $read = fread($h, $length - strlen($out));
            if ($read === false || $read === '') {
                break;
            }
            $out .= $read;
        }
        fclose($h);

        return $out;
    }

    /** A whole file as a stream, read while it is sent, for a platform that takes a file in one call. */
    protected static function stream(string $path): \Psr\Http\Message\StreamInterface
    {
        return \GuzzleHttp\Psr7\Utils::streamFor(fopen($path, 'rb'));
    }

    /** The size of a file on the disk. */
    protected static function size(string $path): int
    {
        clearstatcache(true, $path);

        return max(0, (int) @filesize($path));
    }

    // ── Answers ──────────────────────────────────────────────────────────────────────────────

    /** The platform's name as people know it. */
    protected function named(): string
    {
        return $this->ruleBook()->name($this->name());
    }

    /**
     * The message the platform gave with an error, as it wrote it. Each sender reads its own shape.
     */
    protected function message(Response $r): ?string
    {
        $said = $r->json('message') ?? $r->json('error.message') ?? $r->json('error_description') ?? $r->json('detail') ?? $r->json('description');

        return is_string($said) ? $said : null;
    }

    /**
     * A plain sentence for an error the sender knows by its code, and whether a later try can help.
     * Null when the code is not one the sender knows.
     *
     * @return array{0: string, 1: bool}|null
     */
    protected function known(Response $r): ?array
    {
        return null;
    }

    /** One error answer of the platform as one plain sentence, with every secret taken out. */
    protected function failure(Response $r): PostResult
    {
        $known = $this->known($r);
        if ($known !== null) {
            return PostResult::failed($this->scrub($known[0]), $known[1]);
        }
        $name = $this->named();
        $said = $this->message($r);
        $said = $said !== null && trim($said) !== '' ? ' '.__(':name said: ":text"', ['name' => $name, 'text' => $this->scrub($said)]) : '';
        $status = $r->status();

        return match (true) {
            $status === 401 => PostResult::failed(__(':name no longer accepts the sign-in of this account. Sign in again on the connections page.', ['name' => $name]), false),
            $status === 403 => PostResult::failed(__(':name refused the post. The account may lack the permission to post, or the app may need approval from :name.:said', ['name' => $name, 'said' => $said]), false),
            $status === 404 => PostResult::failed(__(':name did not find the page, channel or account this post goes to.:said', ['name' => $name, 'said' => $said]), false),
            $status === 413 => PostResult::failed(__('The file is too large for :name.', ['name' => $name]), false),
            $status === 408 || $status === 429 => PostResult::failed(__(':name asked the box to wait. The box tries again later.', ['name' => $name]), true),
            $status >= 500 => PostResult::failed(__(':name did not answer correctly. The box tries again later.', ['name' => $name]), true),
            $status >= 400 => PostResult::failed(__(':name refused the post.', ['name' => $name]).$said, false),
            default => PostResult::failed(__(':name gave an answer the box did not understand.', ['name' => $name]), false),
        };
    }

    /** A failure for an answer that has no id of the post. */
    protected function noId(): PostResult
    {
        return PostResult::failed(__(':named did not give the id of the post. Look on :named before you approve it again.', ['named' => $this->named()]), false);
    }

    /** A text from a platform, cut short, with every secret and every web address taken out. */
    protected function scrub(string $text): string
    {
        foreach ($this->secrets as $secret) {
            if (strlen($secret) >= 4) {
                $text = str_replace($secret, '(hidden)', $text);
            }
        }
        $text = (string) preg_replace('#[a-z][a-z0-9+.-]*://\S+#i', '(address)', strip_tags($text));
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return \App\Services\Integrations\ProviderWords::cut($text);
    }
}
