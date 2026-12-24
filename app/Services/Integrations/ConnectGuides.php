<?php

namespace App\Services\Integrations;

use App\Services\Organizations\OrgKeyServices;
use App\Services\Payments\Providers\PaymentProviders;
use App\Support\Words;

/**
 * Lane guide-core (wave S). The guided setups of the outside services: one data file per service in
 * resources/guides/connect/<service>.json. The schema stands in resources/guides/connect/_schema.md.
 *
 * A file holds English source text and links. Nothing here calls a provider and nothing here holds a
 * key. find() gives the texts in the language of the reader. ConnectGuideDesk joins a guide with the
 * saved connection of a person or of an organization and gives the page what it draws.
 *
 * The service id is the id of a connector (Integrations::provider), or the id of a key service of an
 * organization (OrgKeyServices), for example "mastodon_token".
 */
final class ConnectGuides
{
    /** The values a provider step may copy by name. Any other text of "copy" is copied as it is written. */
    public const COPY = ['redirect_uri', 'webhook_url', 'scopes'];

    /**
     * The list calls of the services that have no connector file. A guide names one in "choose" like the
     * action of a connector file. "starts" keeps only the items whose id starts with it.
     */
    private const BUILT_IN = [
        'texts' => ['my_numbers' => ['method' => 'GET', 'path' => '/IncomingPhoneNumbers.json?PageSize=100', 'params' => []]],
        'cloudflare' => ['my_domains' => ['method' => 'GET', 'path' => '/zones?per_page=50', 'params' => []]],
        'home_assistant' => ['players' => ['method' => 'GET', 'path' => '/api/states', 'params' => [], 'starts' => 'media_player.']],
    ];

    /**
     * What a person says to open the guide of a service: "connect my <words>". The name of the service
     * always works too. ConnectGuidesTest holds that every service has words of its own.
     */
    private const SPOKEN = [
        'facebook' => ['facebook page', 'facebook pages', 'facebook'],
        'facebook_key' => ['facebook live', 'facebook live key', 'facebook stream key'],
        'instagram' => ['instagram', 'instagram account'],
        'threads' => ['threads', 'threads account'],
        'whatsapp' => ['whatsapp', 'whatsapp business', 'whatsapp number'],
        'youtube' => ['youtube', 'youtube account', 'youtube channel'],
        'youtube_key' => ['youtube live', 'youtube live key', 'youtube stream key'],
        'twitch' => ['twitch', 'twitch account', 'twitch channel'],
        'twitch_key' => ['twitch stream key', 'twitch key'],
        'tiktok' => ['tiktok', 'tik tok', 'tiktok account'],
        'rtmp' => ['stream target', 'stream server', 'tiktok live'],
        'restream' => ['restream', 'restream account'],
        'x' => ['x account', 'twitter', 'twitter account'],
        'linkedin' => ['linkedin', 'linked in', 'linkedin account', 'linkedin page'],
        'reddit' => ['reddit', 'reddit account'],
        'mastodon' => ['mastodon', 'mastodon account'],
        'bluesky' => ['bluesky', 'blue sky', 'bluesky account'],
        'pinterest' => ['pinterest', 'pinterest account'],
        'telegram' => ['telegram', 'telegram bot'],
        'discord' => ['discord', 'discord account'],
        'discord_bot' => ['discord bot', 'discord server'],
        'discord_hook' => ['discord webhook', 'discord channel'],
        'google' => ['google', 'google account', 'google calendar', 'gmail'],
        'microsoft' => ['microsoft', 'microsoft account', 'outlook', 'outlook account'],
        'microsoft_app' => ['microsoft app'],
        'search_console' => ['search console', 'google search console'],
        'site_analytics' => ['site analytics', 'google analytics'],
        'texts' => ['twilio', 'twilio number', 'twilio account', 'text messages'],
        'phone' => ['softphone', 'phone service'],
        'model' => ['assistant model', 'cloud model'],
        'local_model' => ['ollama', 'local model'],
        'speech_to_text' => ['speech to text', 'speech to text account'],
        'translation' => ['deepl', 'translation account'],
        'home_assistant' => ['home assistant'],
        'zabbix' => ['zabbix'],
        'unifi' => ['unifi', 'unifi network'],
        'snmp' => ['snmp', 'network device'],
        'cloudflare' => ['cloudflare'],
        'n8n' => ['n8n', 'n 8 n'],
        'geocoder' => ['address lookup'],
        'media' => ['media library', 'media folder'],
        'tmdb' => ['tmdb', 'film details'],
        'hue' => ['hue', 'philips hue', 'hue bridge'],
        'sonos' => ['sonos', 'sonos speaker'],
        'roku' => ['roku'],
        'kodi' => ['kodi'],
        'obs' => ['obs', 'obs studio'],
        'denon' => ['denon'],
        'lg_webos' => ['lg tv', 'lg television'],
        'musiccast' => ['musiccast', 'music cast'],
        'shelly' => ['shelly'],
        'tasmota' => ['tasmota'],
        'wled' => ['wled'],
        'upnp_renderer' => ['network speaker', 'upnp speaker'],
        'http_basic' => ['web service with a password'],
        'http_header' => ['web service with a key'],
        // The guides of a page of their own: payments and the mailboxes.
        'stripe' => ['stripe', 'stripe account'],
        'paypal' => ['paypal', 'pay pal', 'paypal account'],
        'mail_imap' => ['mailbox', 'email account', 'mail account', 'mailbox for reading'],
        'mail_smtp' => ['mailbox for sending', 'outgoing mail'],
        // Only an organization has this one (OrgKeyServices). ConnectGuideDesk::spoken finds the organization.
        'mastodon_token' => ['mastodon token', 'mastodon access token', 'mastodon key'],
    ];

    /** @var array<string, ?array<string, mixed>> the files as they are written, read once */
    private static array $read = [];

    public static function dir(): string
    {
        return resource_path('guides/connect');
    }

    /** @return list<string> the services that have a guide file */
    public static function ids(): array
    {
        $ids = array_map(fn ($f) => basename($f, '.json'), glob(self::dir().'/*.json') ?: []);
        sort($ids);

        return $ids;
    }

    /** The file of one service as it is written, or null. A second account ("facebook.work") uses the file of its service. */
    public static function raw(string $service): ?array
    {
        $id = Integrations::base($service);
        if (! preg_match('/^[a-z][a-z0-9_]{0,23}$/', $id)) {
            return null;
        }
        if (! array_key_exists($id, self::$read)) {
            $g = is_file(self::dir().'/'.$id.'.json') ? json_decode((string) file_get_contents(self::dir().'/'.$id.'.json'), true) : null;
            self::$read[$id] = is_array($g) && ($g['service'] ?? null) === $id ? $g : null;
        }

        return self::$read[$id];
    }

    /**
     * The guide of one service in the language of the reader, with every part present, or null when the
     * service has no file.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $service): ?array
    {
        $g = self::raw($service);

        return $g === null ? null : self::worded(self::whole($g));
    }

    /** Every part of a guide, with an empty value for a part the file leaves out. */
    private static function whole(array $g): array
    {
        $ask = is_array($g['ask'] ?? null) ? $g['ask'] + ['field' => '', 'prompt' => '', 'options' => []] : null;
        if ($ask !== null) {
            $ask['options'] = array_map(fn ($o) => (array) $o + ['value' => '', 'label' => '', 'text' => null, 'need' => [], 'done' => []], array_values((array) $ask['options']));
        }

        return [
            'service' => (string) $g['service'],
            'ask' => $ask,
            'need' => array_values((array) ($g['need'] ?? [])),
            'provider_steps' => array_map(fn ($s) => (array) $s + ['text' => '', 'link' => null, 'link_label' => null, 'copy' => null, 'save' => null, 'for' => null], array_values((array) ($g['provider_steps'] ?? []))),
            'fields' => array_map(fn ($f) => (array) $f + ['label' => null, 'where' => null, 'link' => null], (array) ($g['fields'] ?? [])),
            'choose' => array_map(fn ($c) => (array) $c + ['field' => '', 'action' => '', 'id' => '', 'name' => '', 'prompt' => '', 'fallback_where' => null, 'fallback_link' => null, 'optional' => false, 'only' => null, 'for' => null, 'cut' => false, 'names' => null], array_values((array) ($g['choose'] ?? []))),
            'test' => (array) ($g['test'] ?? []) + ['ok' => null, 'errors' => []],
            'done' => array_values((array) ($g['done'] ?? [])),
            'done_links' => array_values((array) ($g['done_links'] ?? [])),
            'organization' => (array) ($g['organization'] ?? []) + ['offered' => true, 'note' => null],
        ];
    }

    private static function worded(array $g): array
    {
        $say = fn (array $rows, array $keys) => array_map(function ($row) use ($keys) {
            foreach ($keys as $k) {
                $row[$k] = Words::of($row[$k] ?? null);
            }

            return $row;
        }, $rows);
        if ($g['ask'] !== null) {
            $g['ask']['prompt'] = Words::of($g['ask']['prompt']);
            $g['ask']['options'] = array_map(fn ($o) => ['need' => Words::of($o['need']), 'done' => Words::of($o['done'])] + $o, $say($g['ask']['options'], ['label', 'text']));
        }
        $g['need'] = Words::of($g['need']);
        $g['provider_steps'] = $say($g['provider_steps'], ['text', 'link_label']);
        $g['fields'] = $say($g['fields'], ['label', 'where']);
        $g['choose'] = $say($g['choose'], ['prompt', 'fallback_where']);
        $g['test']['ok'] = Words::of($g['test']['ok']);
        $g['test']['errors'] = $say((array) $g['test']['errors'], ['say']);
        $g['done'] = Words::of($g['done']);
        $g['done_links'] = $say($g['done_links'], ['text']);
        $g['organization']['note'] = Words::of($g['organization']['note']);

        return $g;
    }

    /**
     * Every text for a person in every guide file, as it is written. scripts/i18n/server_text.php puts
     * them in lang/en.json and ServerFixedTextTest holds them there.
     *
     * @return list<string>
     */
    public static function texts(?string $root = null): array
    {
        $out = [];
        foreach (glob(($root === null ? self::dir() : $root.'/resources/guides/connect').'/*.json') ?: [] as $file) {
            $g = json_decode((string) file_get_contents($file), true);
            if (! is_array($g) || ! isset($g['service'])) {
                continue;
            }
            $g = self::whole($g);
            array_push($out, ...$g['need'], ...$g['done']);
            foreach ($g['ask']['options'] ?? [] as $o) {
                array_push($out, $o['label'], $o['text'], ...$o['need'], ...$o['done']);
            }
            $out[] = $g['ask']['prompt'] ?? null;
            foreach ([[$g['provider_steps'], ['text', 'link_label']], [$g['fields'], ['label', 'where']], [$g['choose'], ['prompt', 'fallback_where']],
                [(array) $g['test']['errors'], ['say']], [$g['done_links'], ['text']], [[$g['test']], ['ok']], [[$g['organization']], ['note']]] as [$rows, $keys]) {
                foreach ($rows as $row) {
                    foreach ($keys as $k) {
                        $out[] = $row[$k] ?? null;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($out, fn ($t) => is_string($t) && trim($t) !== '')));
    }

    /** One list call of a service: an action of its connector file, or a call of this class. Null when there is none, or when it is no list a page may read. */
    public static function listCall(string $service, string $action): ?array
    {
        // An access token of a Mastodon server reads the same calls as the sign-in.
        $id = $service === 'mastodon_token' ? 'mastodon' : Integrations::base($service);
        $a = self::BUILT_IN[$id][$action] ?? collect(ConnectorTemplates::find($id)['actions'] ?? [])->firstWhere('id', $action);

        // A call that changes something, or that answers with a token, is never run to fill a list.
        return is_array($a) && strtoupper((string) ($a['method'] ?? '')) === 'GET' && empty($a['internal']) ? $a : null;
    }

    /**
     * The things in an answer: an id and a name each. A path is written with points. A list is walked
     * with "*" ("data.*.id"); a path that names a list and leaves the star out reads the same.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function pick(mixed $answer, string $idPath, string $namePath, string $starts = '', int $limit = 200, ?array $only = null): array
    {
        // "only" keeps the things that carry one of the named values at the same place: the text channels of a server.
        $kinds = $only === null ? null : self::walk($answer, self::segments((string) $only['path']));
        $names = $namePath === '' ? [] : self::walk($answer, self::segments($namePath));
        $out = [];
        foreach (self::walk($answer, self::segments($idPath)) as $at => $id) {
            if (! is_scalar($id) || (string) $id === '' || ($starts !== '' && ! str_starts_with((string) $id, $starts))
                || ($kinds !== null && ! in_array($kinds[$at] ?? null, (array) $only['is'], true))) {
                continue;
            }
            // The name stands at the same place of the list, or on the thing that holds it.
            $name = null;
            for ($key = (string) $at; $name === null; $key = substr($key, 0, (int) strrpos($key, '.'))) {
                $name = is_scalar($names[$key] ?? null) ? trim((string) $names[$key]) : null;
                if ($key === '') {
                    break;
                }
            }
            $out[(string) $id] = ['id' => mb_substr((string) $id, 0, 300), 'name' => mb_substr((string) $name !== '' ? (string) $name : (string) $id, 0, 200)];
            if (count($out) >= $limit) {
                break;
            }
        }

        return array_values($out);
    }

    /** @return list<string> */
    private static function segments(string $path): array
    {
        $path = str_replace(['[*]', '[]'], '.*', (string) preg_replace('/^\$\.?/', '', trim($path)));

        return array_values(array_filter(explode('.', $path), fn ($s) => $s !== ''));
    }

    /** @return array<string, mixed> the values at a path, by their place in the lists they were found in ("3", "3.1") */
    private static function walk(mixed $node, array $path, string $at = ''): array
    {
        if ($path === []) {
            return [$at => $node];
        }
        if (! is_array($node)) {
            return [];
        }
        $isList = array_is_list($node);
        if ($path[0] === '*' || ($isList && ! ctype_digit($path[0]))) {
            $rest = $path[0] === '*' ? array_slice($path, 1) : $path;
            $out = [];
            foreach (array_values($node) as $i => $item) {
                $out += self::walk($item, $rest, ltrim($at.'.'.$i, '.'));
            }

            return $out;
        }

        return array_key_exists($path[0], $node) ? self::walk($node[$path[0]], array_slice($path, 1), $at) : [];
    }

    /** The plain reason and fix for the answer of a provider, from the guide of the service, or null. */
    public static function fix(?array $guide, ?string $said, ?int $status = null): ?string
    {
        $said = $said === null ? null : $said.self::english($said);
        foreach ((array) ($guide['test']['errors'] ?? []) as $e) {
            $match = trim((string) ($e['match'] ?? ''));
            if ($match !== '' && ((string) $status === $match || ($said !== null && self::holds($said, $match)))) {
                return is_string($e['say'] ?? null) ? $e['say'] : null;
            }
        }

        return null;
    }

    /** The English source of the sentences of the box that stand in the words. A guide names them in English, and the reader may use another language. */
    private static function english(string $said): string
    {
        $locale = app()->getLocale();
        $lines = $locale === 'en' ? [] : app('translator')->getLoader()->load($locale, '*', '*');

        return implode('', array_map(fn ($k) => ' '.$k, array_keys(array_filter($lines, fn ($v) => is_string($v) && mb_strlen($v) >= 8 && self::spokenIn($v, $said)))));
    }

    /** Does the sentence stand in the words? A sentence with a value in it (":port") has another text at that place. */
    private static function spokenIn(string $line, string $said): bool
    {
        if (str_contains($said, $line)) {
            return true;
        }
        $parts = preg_split('/:[a-z_]+/', $line) ?: [];
        if (count($parts) < 2 || max(array_map(fn ($p) => mb_strlen(trim($p)), $parts)) < 8) {
            return false;
        }

        return preg_match('/'.implode('\S+', array_map(fn ($p) => preg_quote($p, '/'), $parts)).'/u', $said) === 1;
    }

    /** A code of digits must stand alone in the words, so "190" is not found in "1190". */
    private static function holds(string $said, string $match): bool
    {
        return ctype_digit($match) ? preg_match('/(?<!\d)'.$match.'(?!\d)/', $said) === 1 : mb_stripos($said, $match) !== false;
    }

    // ── The words that open a guide ──────────────────────────────────────────────────────────

    /** @return array<string, list<string>> the words of each service, without "connect my" */
    public static function spoken(): array
    {
        return self::SPOKEN;
    }

    /** The service a person asks to connect ("connect my facebook page"), or null when the words ask for something else. */
    public static function asked(string $words): ?string
    {
        $t = self::plain($words);
        if (! preg_match('/^(?:(?:please|can you|could you|would you|help me|help me to|i want to|i would like to) )*(?:connect|link|set up|hook up|sign in to|add) (?:me )?(?:to )?(?:(?:my|our|the|a|an) )?(.+?)(?: (?:please|for me|to statecraft|to this box))?$/', $t, $m)) {
            return null;
        }
        foreach (self::SPOKEN as $id => $names) {
            if (in_array($m[1], $names, true)) {
                return $id;
            }
        }
        foreach (array_keys(self::SPOKEN) as $id) {
            // The name as the page shows it, in the language of the person.
            if (self::plain(self::nameOf($id)) === $m[1]) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The service and the owner a person names: "connect Stripe for Riverside Choir". The owner is the plain text after the
     * last "for" or "of" that leaves the name of a service, or "" when the words name no owner.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function askedFor(string $words): ?array
    {
        if (($service = self::asked($words)) !== null) {
            return [$service, ''];
        }
        // The words and the word between them take turns in this list: words, " for ", words.
        $all = preg_split('/( (?:for|of) )/', (string) preg_replace('/ please$/', '', self::plain($words)), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = intdiv(count($all), 2); $i > 0; $i--) {
            if (($service = self::asked(implode('', array_slice($all, 0, 2 * $i - 1)))) !== null) {
                return [$service, implode('', array_slice($all, 2 * $i))];
            }
        }

        return null;
    }

    /** Does only an organization have this service? Then the guide needs the organization. */
    public static function ofOrganization(string $service): bool
    {
        return Integrations::provider($service) === null && OrgKeyServices::find($service) !== null;
    }

    /** The name of the service of a guide, in the language of the reader. */
    public static function nameOf(string $service): string
    {
        return match ($service) {
            'mail_imap' => __('your mailbox'),
            'mail_smtp' => __('your mailbox for sending'),
            default => (string) (Integrations::provider($service)['name'] ?? OrgKeyServices::find($service)['name'] ?? PaymentProviders::get($service)?->name() ?? $service),
        };
    }

    public static function plain(string $words): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N} ]+/u', ' ', mb_strtolower(str_replace("'", '', $words)))));
    }

    /** What the assistant says when it opens a guide. */
    public static function openLine(string $service): string
    {
        return __('The guide to connect :name is on your screen.', ['name' => self::nameOf($service)]);
    }

    public static function href(string $service): string
    {
        return match (true) {
            in_array($service, PaymentProviders::IDS, true) => '/connections/payments/'.$service.'/setup',
            in_array($service, ['mail_imap', 'mail_smtp'], true) => '/connections/setup/'.$service,
            default => '/connections/services/'.$service.'/setup',
        };
    }

    // ── The check of a file ──────────────────────────────────────────────────────────────────

    /**
     * What is wrong with a guide file, in short lines for the person who wrote it. Empty when it is right.
     *
     * @param  array<string, mixed>  $g  the file as it is written
     * @param  list<string>  $fields  the settings the service takes ("secret" for its key)
     * @return list<string>
     */
    public static function problems(string $id, array $g, array $fields, bool $signIn): array
    {
        $bad = [];
        if (($g['service'] ?? null) !== $id) {
            $bad[] = 'service must be '.$id;
        }
        foreach (array_diff(array_keys($g), ['service', 'ask', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization']) as $k) {
            $bad[] = 'unknown part '.$k;
        }
        $text = fn ($v) => is_string($v) && trim($v) !== '' && ! str_contains($v, "\u{2014}");
        $link = fn ($v) => $v === null || (is_string($v) && str_starts_with($v, 'https://') && filter_var($v, FILTER_VALIDATE_URL) !== false);
        foreach (['need', 'done'] as $part) {
            if (! is_array($g[$part] ?? null) || $g[$part] === [] || array_filter($g[$part], fn ($v) => ! $text($v)) !== []) {
                $bad[] = $part.' needs at least one text, with no long dash';
            }
        }
        $ways = array_column((array) ($g['ask']['options'] ?? []), 'value');
        if (isset($g['ask'])) {
            if (! in_array($g['ask']['field'] ?? null, $fields, true) || ! $text($g['ask']['prompt'] ?? null) || count($ways) < 2 || count(array_unique($ways)) !== count($ways)) {
                $bad[] = 'ask needs a setting of the service, a question and two or more different options';
            }
            foreach ((array) ($g['ask']['options'] ?? []) as $i => $o) {
                if (! $text($o['label'] ?? null) || array_filter(array_merge([$o['text'] ?? 'x'], $o['need'] ?? [], $o['done'] ?? []), fn ($v) => ! $text($v)) !== []) {
                    $bad[] = "option $i of ask needs a name, and texts with no long dash";
                }
            }
        }
        foreach (['provider_steps', 'choose'] as $part) {
            foreach ((array) ($g[$part] ?? []) as $i => $s) {
                if (isset($s['for']) && ! in_array($s['for'], $ways, true)) {
                    $bad[] = "$part $i is for an option that ask does not have";
                }
            }
        }
        $copies = [];
        foreach ((array) ($g['provider_steps'] ?? []) as $i => $s) {
            if (! $text($s['text'] ?? null)) {
                $bad[] = "provider step $i has no text";
            }
            if (! $link($s['link'] ?? null)) {
                $bad[] = "provider step $i has a link that is no https address";
            }
            if (isset($s['link']) && ! $text($s['link_label'] ?? null)) {
                $bad[] = "provider step $i has a link with no words for its button";
            }
            $copies[] = $s['copy'] ?? null;
        }
        array_push($bad, ...self::splitProblems($g));
        if (($g['provider_steps'] ?? []) === []) {
            $bad[] = 'provider_steps is empty';
        }
        if ($signIn && ! in_array('redirect_uri', $copies, true)) {
            $bad[] = 'a service with a sign-in needs a provider step that copies redirect_uri';
        }
        $chosen = array_merge(array_column((array) ($g['choose'] ?? []), 'field'), isset($g['ask']['field']) ? [$g['ask']['field']] : []);
        foreach ((array) ($g['fields'] ?? []) as $key => $f) {
            if (! in_array($key, $fields, true)) {
                $bad[] = "the service has no field $key";
            }
            if (! $text($f['label'] ?? null) || ! $text($f['where'] ?? null) || ! $link($f['link'] ?? null)) {
                $bad[] = "field $key needs a label, a place and an https link or null";
            }
        }
        foreach (array_diff($fields, array_keys((array) ($g['fields'] ?? [])), $chosen) as $key) {
            $bad[] = "field $key has no name and place";
        }
        foreach ((array) ($g['choose'] ?? []) as $i => $c) {
            if (! $text($c['prompt'] ?? null) || ! $text($c['fallback_where'] ?? null) || ! $link($c['fallback_link'] ?? null)) {
                $bad[] = "choice $i needs a question, a place and an https link or null";
            }
            if (($c['id'] ?? '') === '' || ($c['name'] ?? '') === '') {
                $bad[] = "choice $i needs the paths of the id and the name";
            }
            if (isset($c['names']) && self::listCall($id, (string) ($c['names']['action'] ?? '')) === null) {
                $bad[] = "choice $i names no call for the names: ".($c['names']['action'] ?? '');
            }
            if (self::listCall($id, (string) ($c['action'] ?? '')) === null) {
                $bad[] = "choice $i names no list call of the service: ".($c['action'] ?? '');
            }
        }
        if (! $text($g['test']['ok'] ?? null)) {
            $bad[] = 'test.ok is empty';
        }
        foreach ((array) ($g['test']['errors'] ?? []) as $i => $e) {
            if (! is_string($e['match'] ?? null) || trim($e['match']) === '' || ! $text($e['say'] ?? null)) {
                $bad[] = "test error $i needs a match and a text";
            }
        }
        foreach ((array) ($g['done_links'] ?? []) as $i => $l) {
            if (! $text($l['text'] ?? null) || ! str_starts_with((string) ($l['href'] ?? ''), '/')) {
                $bad[] = "done link $i needs a text and an address of this app";
            }
        }
        if (! is_bool($g['organization']['offered'] ?? null)) {
            $bad[] = 'organization.offered must be true or false';
        }

        return $bad;
    }

    /** The place of the step where the person saves the first values, or null when all values are saved at one time. */
    public static function splitAt(array $g): ?int
    {
        foreach (array_values((array) ($g['provider_steps'] ?? [])) as $i => $s) {
            if (($s['save'] ?? null) !== null) {
                return $i;
            }
        }

        return null;
    }

    /** @return list<string> what is wrong with the split of a guide in two parts */
    private static function splitProblems(array $g): array
    {
        $steps = array_values((array) ($g['provider_steps'] ?? []));
        $at = self::splitAt($g);
        if ($at === null) {
            return [];
        }
        $bad = [];
        $save = $steps[$at]['save'];
        $fields = array_keys((array) ($g['fields'] ?? []));
        if (count(array_filter($steps, fn ($s) => ($s['save'] ?? null) !== null)) > 1) {
            $bad[] = 'only one provider step can have save';
        }
        if (! is_array($save) || $save === [] || array_diff($save, $fields) !== []) {
            $bad[] = "provider step $at: save must name fields of the guide";
        } elseif (array_diff($fields, $save) === []) {
            $bad[] = "provider step $at: no field is left for the second part";
        }
        if ($at === count($steps) - 1) {
            $bad[] = "provider step $at: steps must come after the one with save";
        }
        if (in_array('webhook_url', array_column(array_slice($steps, 0, $at + 1), 'copy'), true)) {
            $bad[] = 'webhook_url must come after the step with save';
        }

        return $bad;
    }
}
