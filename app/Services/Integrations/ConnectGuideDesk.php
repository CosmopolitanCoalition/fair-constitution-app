<?php

namespace App\Services\Integrations;

use App\Http\Controllers\Personal\PaymentsController;
use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\Organizations\OrgAccounts;
use App\Services\Outside\TwilioChannel;
use App\Services\Payments\Outside\OutsideMoney;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\MoneyRule;
use App\Services\Payments\Providers\PaymentProviders;
use App\Support\CredentialTypes;
use App\Support\ReaderLanguage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane guide-core (wave S). One guided setup for a service, the same for a person and for an
 * organization. This class joins the guide file of the service (ConnectGuides) with what the owner has
 * saved, and reads the lists a person chooses from. The page (Components/Connect/ConnectGuide.vue) draws it.
 *
 * No key and no token is in an answer of this class. The page learns only that a key is kept.
 */
final class ConnectGuideDesk
{
    /** What a page asks when a provider gives many things. */
    private const MOST = 200;

    /** The most names read one by one, for a provider whose list holds only numbers (LinkedIn). */
    private const NAMED = 20;

    public function __construct(private readonly Integrations $integrations, private readonly OrgAccounts $accounts) {}

    /**
     * The guide of a service for the person, or null when the service has no guide file. Then the page
     * shows the steps of setupRecipes.json.
     *
     * @param  array<string, mixed>  $p  the service (Integrations::provider)
     * @param  array<string, mixed>|null  $saved  what the setup page knows of the saved connection
     * @return array<string, mixed>|null
     */
    public function forPerson(User $by, string $key, array $p, ?array $saved): ?array
    {
        $g = ConnectGuides::find($key);
        if ($g === null) {
            return null;
        }
        $secretText = $p['secret'] ?? null;

        return $this->page($g, true, $key, $p, [
            'secret' => $secretText, 'secret_needed' => $secretText !== null && empty($p['secret_optional']),
            'config' => (array) ($saved['config'] ?? []), 'saved' => $saved !== null, 'secret_kept' => ! empty($saved['secret_id']),
            'signed_in' => (bool) ($saved['account_connected'] ?? false), 'copy_user' => (string) $by->id, 'refused' => $saved['refused'] ?? [],
        ]) + [
            'owner' => ['type' => 'user', 'id' => (string) $by->id, 'label' => (string) ($by->display_name ?: $by->name)],
            'account' => null, 'uses' => null, 'secret_id' => $saved['secret_id'] ?? null,
            'tested' => ($saved['last_status'] ?? null) === 'ok',
        ];
    }

    /**
     * The guide of a service for an organization, for an officer. A service with no guide file gets the
     * plain steps of its definition. Null when the person is no officer or the service is not offered.
     *
     * @return array<string, mixed>|null
     */
    public function forOrganization(User $by, string $organizationId, string $service, ?string $accountId): ?array
    {
        if (! $this->accounts->mayManage($by, $organizationId)) {
            return null;
        }
        $offer = collect(OrgAccounts::services())->firstWhere('id', $service);
        $account = $accountId === null ? null : $this->accounts->forGuide($by, $organizationId, $accountId);
        if ($offer === null || ($account !== null && $account['service_id'] !== $service)) {
            return null;
        }
        $g = ConnectGuides::find($service);
        $labels = collect(OrgAccounts::USES)->map(fn ($u) => ['key' => $u, 'label' => OrgAccounts::useLabel($u)]);
        $offered = $account['uses_offered'] ?? $offer['uses'];

        return $this->page($g ?? self::plain($offer), $g !== null, $service, $offer, [
            'secret' => $offer['secret'], 'secret_needed' => $offer['secret'] !== null && ! $offer['secret_optional'],
            'config' => (array) ($account['settings'] ?? []), 'saved' => $account !== null, 'secret_kept' => $account !== null && $offer['secret'] !== null,
            'signed_in' => (bool) ($account['connected'] ?? false), 'copy_user' => null, 'refused' => $account['refused'] ?? [],
        ]) + [
            'owner' => ['type' => 'organization', 'id' => $organizationId, 'label' => app(AssetOwners::class)->label('organization', $organizationId)],
            'account' => $account === null ? null : ['id' => $account['id'], 'name' => $account['name']],
            'uses' => ['offered' => $labels->whereIn('key', $offered)->values()->all(), 'on' => $account['uses'] ?? $offer['uses_on']],
            'secret_id' => null, 'tested' => false, 'testable' => $account['testable'] ?? ($offer['kind'] !== 'key' || ! in_array('stream', $offer['uses'], true)),
        ];
    }

    /**
     * The guide of an outside money connection for one holder: the person, a household, an organization or the community. The page
     * with the holder has checked that the person manages it. The address for the notices exists after the first save, so
     * the guide has two parts (the "save" of a provider step).
     *
     * @return array<string, mixed>|null
     */
    public function forPayments(string $ownerType, string $ownerId, string $provider): ?array
    {
        $g = ConnectGuides::find($provider);
        $form = PaymentProviders::form($provider);
        if ($g === null || $form === null || ! in_array($ownerType, $form['owners'], true)) {
            return null;
        }
        $a = collect(app(PaymentAccounts::class)->forOwner($ownerType, $ownerId, $form['kind']))->firstWhere('provider', $provider);
        $fields = array_map(fn ($key) => ['key' => $key, 'label' => $key, 'required' => true] + match ($key) {
            'server' => ['placeholder' => 'https://'],
            'mode' => ['options' => $form['modes']],
            'key' => ['secret' => true, 'file' => $form['key_file'], 'kept' => (bool) ($a['key_set'] ?? false)],
            'signing' => ['secret' => true, 'kept' => (bool) ($a['signing_set'] ?? false)],
            default => [],
        }, PaymentProviders::fields($provider));
        $page = $this->page($g, true, $provider, ['name' => $form['name'], 'does' => PaymentProviders::does($provider), 'fields' => $fields], [
            'secret' => null, 'secret_needed' => false, 'config' => ['server' => $a['server'] ?? '', 'client_id' => $a['client_id'] ?? '', 'mode' => $a['mode'] ?? ($form['modes'][0] ?? '')],
            'saved' => $a !== null, 'secret_kept' => false, 'signed_in' => false, 'copy_user' => null, 'webhook' => $form['kind'] === PaymentProviders::READ ? null : ($a['notice_url'] ?? null),
            'redirect' => $form['approval'] ? OutsideMoney::returnUrl() : null,
        ]);
        $home = PaymentsController::hrefFor($ownerType, $ownerId);
        // The links of the last step open the payments, or the outside money, of this holder.
        $page['done_links'] = array_map(fn ($l) => match ($l['href']) {
            '/connections/payments' => ['href' => $home] + $l,
            OutsideMoney::PAGE => ['href' => OutsideMoney::PAGE.strstr($home, '?')] + $l,
            default => $l,
        }, $page['done_links']);
        $page['note'] = $ownerType === 'organization' ? $g['organization']['note'] : null;

        return $page + [
            // W-1117: every guide of an outside money connection says what the box never does.
            'kind' => 'payments', 'rule' => MoneyRule::words(), 'owner' => ['type' => $ownerType, 'id' => $ownerId, 'label' => app(AssetOwners::class)->label($ownerType, $ownerId)],
            'account' => null, 'uses' => null, 'secret_id' => null, 'tested' => $form['kind'] === PaymentProviders::READ ? $a !== null && OutsideMoney::wasRead((string) $a['id']) : ($a['notice_at'] ?? null) !== null,
        ];
    }

    /**
     * The guide of a mailbox for reading (mail_imap) or for sending (mail_smtp). The values are a stored credential of the
     * person. $secretId names the one the person set up here; with none the guide starts new.
     *
     * @return array<string, mixed>|null
     */
    public function forMailbox(User $by, string $recipe, ?string $secretId = null): ?array
    {
        $g = ConnectGuides::find($recipe);
        $type = CredentialTypes::find((string) (self::MAILBOXES[$recipe] ?? ''));
        if ($g === null || $type === null) {
            return null;
        }
        $row = $secretId === null ? null : DB::table('user_secrets')->where('id', $secretId)->where('credential_type', $type['id'])->first();
        if ($row !== null && ! app(CredentialAccess::class)->mayUse((string) $by->id, $row, 'connect')) {
            $row = null;
        }
        $labels = array_column($type['fields'], null, 'key');
        $keys = array_diff((array) SetupRecipes::nodeFormFields($type['id']), ['secret']);

        return $this->page($g, true, $recipe, ['name' => __('your mail provider'), 'does' => '', 'fields' => array_map(fn ($k) => $labels[$k], array_values($keys))], [
            'secret' => $type['secret'], 'secret_needed' => true, 'config' => $row === null ? [] : (json_decode((string) ($row->details ?? ''), true) ?: []),
            'saved' => $row !== null, 'secret_kept' => $row !== null, 'signed_in' => false, 'copy_user' => null,
        ]) + [
            'kind' => 'mailbox', 'owner' => ['type' => 'user', 'id' => (string) $by->id, 'label' => (string) ($by->display_name ?: $by->name)],
            'account' => $row === null ? null : ['id' => (string) $row->id, 'name' => (string) $row->name],
            'uses' => null, 'secret_id' => $row === null ? null : (string) $row->id, 'tested' => false,
        ];
    }

    /** The guides of a mailbox and the kind of credential each one stores. */
    public const MAILBOXES = ['mail_imap' => 'imap', 'mail_smtp' => 'smtp'];

    /** What both owners share. */
    private function page(array $g, bool $file, string $service, array $p, array $have): array
    {
        $signIn = isset($p['oauth']) || ($p['kind'] ?? '') === 'oauth';
        $copy = [
            'redirect_uri' => $have['redirect'] ?? ($signIn ? OAuthAccounts::redirectUri($service) : null),
            'webhook_url' => $have['webhook'] ?? ($have['copy_user'] === null ? null : self::webhook($have['copy_user'], $service)),
            'scopes' => $p['oauth']['scopes'] ?? $p['scopes'] ?? null,
        ];
        $names = collect($p['fields'] ?? [])->keyBy('key');
        $fields = [];
        // The step where the person saves the first values. The steps and the fields after it are the second part.
        $split = ConnectGuides::splitAt($g);
        $first = $split === null ? null : (array) $g['provider_steps'][$split]['save'];
        $choose = $this->shownChoices($g, $names->keys()->all());
        $picked = array_merge(array_column($choose, 'field'), $g['ask'] === null ? [] : [$g['ask']['field']]);
        foreach ($names as $key => $f) {
            if (in_array($key, $picked, true) && empty($f['required'])) {
                continue; // the choose step asks for it, by name, or the first question asks for it
            }
            $fields[] = self::field((string) $key, $g['fields'][$key] ?? [], (string) ($f['label'] ?? $key), (bool) ($f['required'] ?? false))
                + ['value' => (string) ($have['config'][$key] ?? ''), 'placeholder' => $f['placeholder'] ?? null, 'secret' => (bool) ($f['secret'] ?? false), 'file' => (bool) ($f['file'] ?? false), 'kept' => (bool) ($f['kept'] ?? false),
                    'options' => $f['options'] ?? null, 'after' => $first !== null && ! in_array($key, $first, true)];
        }
        if ($have['secret'] !== null) {
            $fields[] = self::field('secret', $g['fields']['secret'] ?? [], (string) $have['secret'], $have['secret_needed'])
                + ['value' => '', 'placeholder' => null, 'secret' => true, 'kept' => $have['secret_kept'], 'options' => null, 'after' => false];
        }

        return [
            'service' => $service, 'name' => (string) $p['name'], 'does' => (string) ($p['does'] ?? ''), 'file' => $file,
            'note' => $have['copy_user'] === null ? ($g['organization']['note'] ?? OrgAccounts::noteOf($service)) : null,
            // The first question of a service that can be used in two ways. The page keeps the steps of the answer.
            'ask' => $g['ask'] === null ? null : $g['ask'] + ['value' => OAuthAccounts::mode($service, $have['config']) ?? (string) ($g['ask']['options'][0]['value'] ?? '')],
            'need' => $g['need'],
            // W-1120: the step "I have no account yet", with the sign-up link and who gets the credit for it.
            'signup' => self::signup($g, $service),
            'provider_steps' => array_map(fn ($s, $i) => [
                'text' => $s['text'], 'link' => $s['link'], 'link_label' => $s['link_label'], 'copies' => $s['copy'] !== null, 'for' => $s['for'] ?? null,
                'copy' => in_array($s['copy'], ConnectGuides::COPY, true) ? $copy[$s['copy']] : $s['copy'],
                'after' => $split !== null && $i > $split,
            ], $g['provider_steps'], array_keys($g['provider_steps'])),
            'fields' => $fields,
            'choose' => array_map(fn ($c) => $c + ['value' => (string) ($have['config'][$c['field']] ?? ''), 'saves' => $names->has($c['field']), 'refused' => in_array($c['field'], $have['refused'] ?? [], true)], $choose),
            'sign_in' => $signIn, 'signed_in' => $have['signed_in'], 'saved' => $have['saved'],
            'test_ok' => $g['test']['ok'], 'done' => $g['done'], 'done_links' => $g['done_links'], 'testable' => true,
        ];
    }

    /** The words of the step and the offer of SignupCredits for the person at the page, or null. */
    private static function signup(array $g, string $service): ?array
    {
        $by = auth()->user();
        $offer = $g['signup'] === null ? null : app(SignupCredits::class)->offer($by instanceof User ? $by : null, $service);

        return $offer === null ? null : ['text' => $g['signup']['text']] + $offer;
    }

    private static function field(string $key, array $words, string $label, bool $required): array
    {
        return ['key' => $key, 'label' => $words['label'] ?? $label, 'where' => $words['where'] ?? null, 'link' => $words['link'] ?? null, 'required' => $required];
    }

    /**
     * The choices of a guide this owner answers: the field is a setting of the service, or a later choice
     * reads its value (the server of a channel). The place in the file is kept, so choices() finds it again.
     *
     * @param  list<string>  $settings
     * @return list<array<string, mixed>>
     */
    private function shownChoices(array $g, array $settings): array
    {
        $out = [];
        $needed = [];
        foreach (array_reverse($g['choose'], true) as $i => $c) {
            if (! in_array($c['field'], $settings, true) && ! in_array($c['field'], $needed, true)) {
                continue;
            }
            $needs = array_map(fn ($p) => (string) $p['key'], ConnectGuides::listCall((string) $g['service'], (string) $c['action'])['params'] ?? []);
            array_push($needed, ...$needs);
            array_unshift($out, ['at' => $i, 'field' => $c['field'], 'prompt' => $c['prompt'], 'fallback_where' => $c['fallback_where'], 'fallback_link' => $c['fallback_link'], 'optional' => (bool) $c['optional'], 'for' => $c['for'], 'needs' => $needs]);
        }

        return $out;
    }

    /** The plain guide of a service that has no file: the console, the return address, the values, the test. */
    private static function plain(array $offer): array
    {
        $steps = [];
        $open = $offer['console'] ?? $offer['docs'] ?? null;
        if (is_string($open) && str_starts_with($open, 'https://')) {
            $steps[] = ['text' => $offer['kind'] === 'oauth' ? __('Open the console of the provider. Make an app, or open the app you have.') : __('Open the page of the provider. Find the key there.'),
                'link' => $open, 'link_label' => __('Open :name', ['name' => $offer['name']]), 'copy' => null];
        }
        if ($offer['kind'] === 'oauth') {
            $steps[] = ['text' => __('Put this return address in the sign-in settings of your app.'), 'link' => null, 'link_label' => null, 'copy' => 'redirect_uri'];
            if (! empty($offer['scopes'])) {
                $steps[] = ['text' => __('Give your app these permissions.'), 'link' => null, 'link_label' => null, 'copy' => 'scopes'];
            }
        }

        return ['service' => $offer['id'], 'ask' => null, 'need' => [], 'signup' => null, 'provider_steps' => $steps, 'fields' => [], 'choose' => [], 'test' => ['ok' => null, 'errors' => []],
            'done' => [], 'done_links' => [], 'organization' => ['offered' => true, 'note' => null]];
    }

    /** The address a provider sends messages to, when this box has one for the service. */
    private static function webhook(string $userId, string $service): ?string
    {
        if (Integrations::base($service) !== 'texts') {
            return null;
        }

        return rescue(function () use ($userId) {
            $channel = DB::table('outside_channels')->where('user_id', $userId)->where('kind', 'telephone')->limit(20)->get()->first(fn ($c) => TwilioChannel::is($c));

            return $channel === null ? null : TwilioChannel::hook($channel, 'sms');
        }, null, false);
    }

    // ── The words that open a guide, spoken or typed ─────────────────────────────────────────

    /**
     * "Connect my Stripe", "connect our Mastodon token for Riverside Choir". A service that only an organization has opens
     * for the organization the person is an officer of. With several the answer asks which one, and the next words name it.
     *
     * @return array{text: string, href: ?string}|null null when the words are for something else
     */
    public function spoken(string $userId, string $words): ?array
    {
        $key = 'connect:which:'.$userId;
        $asked = ConnectGuides::askedFor($words);
        $waits = $asked === null ? Cache::get($key) : null;
        if ($asked === null && ! is_string($waits)) {
            return null;
        }
        [$service, $owner] = $asked ?? [$waits, ConnectGuides::plain($words)];
        $owner = CommandWords::current()->is('connect_self', $owner) ? '' : $owner;
        $only = ConnectGuides::ofOrganization($service);
        if ($owner === '' && ! $only) {
            return ['text' => ConnectGuides::openLine($service), 'href' => ConnectGuides::href($service)];
        }
        $by = User::query()->find($userId);
        if ($by === null) {
            return null;
        }
        $name = ConnectGuides::nameOf($service);
        $owners = $this->ownersOf($by, $service);
        $found = $owner === '' ? $owners : self::named($owners, $owner);
        if (count($found) === 1) {
            Cache::forget($key);

            return ['text' => __('The guide to connect :name for :owner is on your screen.', ['name' => $name, 'owner' => $found[0]['label']]), 'href' => $found[0]['href']];
        }
        if ($found === [] && ($asked === null || ! $only)) {
            return null; // the words name no owner this person acts for, so they are for something else
        }
        if ($owners === []) {
            return ['text' => __('You can connect :name only for an organization where you are an officer.', ['name' => $name]), 'href' => null];
        }
        Cache::put($key, $service, 120);

        return ['text' => __('For which organization do you connect :name? You can say: :names.', ['name' => $name, 'names' => ReaderLanguage::list(array_column(array_slice($found ?: $owners, 0, 8), 'label'))]), 'href' => null];
    }

    /**
     * Who else than the person can own the service, of the ones this person acts for.
     *
     * @return list<array{label: string, href: string}>
     */
    private function ownersOf(User $by, string $service): array
    {
        if (PaymentProviders::has($service)) {
            $kinds = array_values(array_intersect(['household', 'organization', 'community'], PaymentProviders::form($service)['owners']));

            return $kinds === [] ? [] : array_map(fn ($h) => ['label' => $h['label'], 'href' => self::paymentsHref($service, $h['type'], $h['id'])],
                app(AssetOwners::class)->managed($by, $kinds, 'spending'));
        }
        if (! in_array($service, array_column(OrgAccounts::services(), 'id'), true)) {
            return [];
        }
        $ids = array_values(array_filter(array_slice(app(CredentialAccess::class)->organizationsOf((string) $by->id), 0, 50), fn ($id) => $this->accounts->mayManage($by, $id)));

        return array_map(fn ($id) => ['label' => app(AssetOwners::class)->label('organization', $id), 'href' => OrgAccounts::guideHref($service, $id)], $ids);
    }

    /** The owners with this name. A part of a name counts when no owner has the whole name. */
    private static function named(array $owners, string $words): array
    {
        $lex = CommandWords::current();
        $words = $lex->withoutTail('connect_tail', $lex->withoutLead('connect_owner_lead', $words, true));
        $same = array_values(array_filter($owners, fn ($o) => ConnectGuides::plain($o['label']) === $words));

        return $same !== [] || mb_strlen($words) < 3 ? $same
            : array_values(array_filter($owners, fn ($o) => \App\Services\Flows\Spoken\SpokenScript::holds(ConnectGuides::plain($o['label']), $words)));
    }

    /** The guide of a payment provider for one holder. */
    public static function paymentsHref(string $provider, string $ownerType, string $ownerId): string
    {
        return ConnectGuides::href($provider).'?'.http_build_query(['owner_type' => $ownerType, 'owner_id' => $ownerId]);
    }

    // ── The lists a person chooses from ──────────────────────────────────────────────────────

    /** @return array{ok: bool, items: list<array{id: string, name: string}>, message: ?string, said?: ?string, fix?: ?string} */
    public function personChoices(User $by, string $key, int $at, array $picks): array
    {
        $g = ConnectGuides::find($key);
        abort_if(! isset($g['choose'][$at]), 404);
        $c = $this->integrations->load((string) $by->id, $key);
        abort_if($c === null, 422, __('Save and connect this service first.'));

        return $this->read($g, $g['choose'][$at], $c['config'], $picks, [$c['secret']], fn () => $this->integrations->client((string) $by->id, $key));
    }

    /** @return array{ok: bool, items: list<array{id: string, name: string}>, message: ?string, said?: ?string, fix?: ?string} */
    public function organizationChoices(User $by, string $organizationId, string $accountId, int $at, array $picks): array
    {
        abort_unless($this->accounts->mayManage($by, $organizationId), 403, __('Only an officer of the organization does this.'));
        $account = $this->accounts->forGuide($by, $organizationId, $accountId);
        abort_if($account === null, 404, __('That account is not here.'));
        $g = ConnectGuides::find($account['service_id']);
        abort_if(! isset($g['choose'][$at]), 404);

        return $this->read($g, $g['choose'][$at], (array) $account['settings'], $picks, [], function (?string &$why) use ($by, $organizationId, $accountId) {
            $client = $this->accounts->setupClient($by, $organizationId, $accountId, $no);
            $why = $no['message'] ?? null;

            return $client;
        });
    }

    /**
     * Run the list call of one choice and read the ids and names out of the answer.
     *
     * @param  list<?string>  $hide
     * @param  \Closure(?string=): ?PendingRequest  $open
     */
    private function read(array $g, array $choice, array $config, array $picks, array $hide, \Closure $open): array
    {
        $action = ConnectGuides::listCall((string) $g['service'], (string) $choice['action']);
        abort_if($action === null, 404);
        $call = ConnectorTemplates::call(['actions' => [['id' => $choice['action']] + $action]], (string) $choice['action'], $config, array_filter($picks) + $config);
        if (is_string($call)) {
            return ['ok' => false, 'items' => [], 'message' => $call];
        }
        $why = null;
        $client = $open($why);
        if ($client === null) {
            return ['ok' => false, 'items' => [], 'message' => $why ?? __('The service is not connected, or it refused the credential.')];
        }
        try {
            $r = ConnectorTemplates::send($client, $call);
        } catch (\Throwable) {
            return ['ok' => false, 'items' => [], 'message' => __('The service did not answer.')];
        }
        $said = ProviderWords::of($r, $hide);
        if (! $r->successful()) {
            return ['ok' => false, 'items' => [], 'message' => __('The service answered with :status.', ['status' => $r->status()]), 'said' => $said, 'fix' => ConnectGuides::fix($g, $said, $r->status())];
        }

        $items = [];
        // A provider can write the same id under one of two names. "a|b" reads the first that is there.
        foreach (explode('|', (string) $choice['id']) as $path) {
            $items = $items !== [] ? $items : ConnectGuides::pick($r->json(), $path, (string) $choice['name'], (string) ($action['starts'] ?? ''), self::MOST, $choice['only']);
        }
        if ($choice['cut']) {
            // "urn:li:organization:123" is the number 123.
            $short = fn (string $v) => substr($v, (int) strrpos(':'.$v, ':'));
            $items = array_map(fn ($i) => ['id' => $short($i['id']), 'name' => $short($i['name'])], $items);
        }

        return ['ok' => true, 'items' => $choice['names'] === null ? $items : $this->withNames($g, $choice['names'], $items, $config, $client), 'message' => null];
    }

    /**
     * The names of things whose list holds only numbers, one call for each. It stops at the first refusal, and a
     * thing with no name keeps its number.
     *
     * @param  array{action: string, param: string, name: string}  $names
     * @param  list<array{id: string, name: string}>  $items
     * @return list<array{id: string, name: string}>
     */
    private function withNames(array $g, array $names, array $items, array $config, PendingRequest $client): array
    {
        $service = ['actions' => [['id' => $names['action']] + (array) ConnectGuides::listCall((string) $g['service'], $names['action'])]];
        foreach (array_slice($items, 0, self::NAMED, true) as $at => $item) {
            $call = ConnectorTemplates::call($service, $names['action'], $config, [$names['param'] => $item['id']]);
            $r = is_array($call) ? rescue(fn () => ConnectorTemplates::send($client, $call), null, false) : null;
            if ($r === null || ! $r->successful()) {
                break;
            }
            $name = $r->json($names['name']);
            $items[$at]['name'] = is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 200) : $item['name'];
        }

        return $items;
    }
}
