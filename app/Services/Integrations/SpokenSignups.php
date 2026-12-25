<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\Flows\Spoken\SpokenScript;
use App\Services\Identity\NodeOperators;
use App\Support\ReaderLanguage;

/**
 * W-1120: "Where do I sign up for Restream?" The assistant says the sentences that stand beside the link
 * in the guide and opens the step "I have no account yet". It never opens a paid link by itself.
 *
 * "Give my sign-up credit to nobody", "Save the sign-up code river-2 for Restream": the acts of the page
 * Sign-up credits and of the section of an organization. The words become plain values first (prepared),
 * so the approval card names the receiver, and nothing changes before the person approves it. Who may do
 * an act is decided by SignupCredits.
 */
class SpokenSignups
{
    public const WHERE = 'suc_where';

    public const SET = 'suc_set';

    /** The acts of the second tool. */
    public const ACTS = ['choose', 'default', 'show', 'hide', 'code', 'on', 'off', 'remove'];

    public const PAGE = '/settings/sign-up-credits';

    /** Each act with the list of words that asks for it. */
    private const WORDS = ['choose' => 'credit_choose', 'default' => 'credit_default', 'show' => 'credit_show', 'hide' => 'credit_hide',
        'code' => 'credit_code', 'on' => 'credit_on', 'off' => 'credit_off', 'remove' => 'credit_remove'];

    private const OF_A_CODE = ['code', 'on', 'off', 'remove'];

    public function __construct(private readonly SignupCredits $credits, private readonly CredentialAccess $access, private readonly AssetOwners $owners) {}

    /** The step of the guide, or the page of the settings when the service has no guide with this step. */
    public static function step(string $service): string
    {
        return (ConnectGuides::raw($service)['signup'] ?? null) === null ? self::PAGE : ConnectGuides::href($service).'?at=signup';
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function where(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $service = self::serviceIn((string) ($args['text'] ?? ''));
        $offer = $service === null ? null : $this->credits->offer($by, $service);
        if ($offer === null) {
            $names = ReaderLanguage::list(array_map(fn ($p) => (string) $p['name'], SignupProgrammes::all()));
            $now = $by === null ? [] : $this->credits->settings($by);
            $key = $now['choice'] ?? null;
            $label = collect($now['receivers'] ?? [])->firstWhere('key', $key)['label'] ?? ($now['default_label'] ?? __('Nobody'));

            return self::said(__('Your sign-up credit goes to: :receiver.', ['receiver' => $label]).' '.__('I know the sign-up page of: :names.', ['names' => $names]), self::PAGE, __('Sign-up credits'));
        }
        $text = ConnectGuides::find($offer['service'])['signup']['text'] ?? null;

        return self::said(implode(' ', array_filter([$text, ...$offer['says'], __('The sign-up page opens from this step of the guide.')])), self::step($offer['service']), $offer['name']);
    }

    private static function said(string $text, string $href, string $title): array
    {
        return ['text' => $text."\n".__('Page: :page', ['page' => $href]), 'data' => ['page' => ['title' => $title, 'link' => $href]]];
    }

    /** The service of the programmes the words name. */
    private static function serviceIn(string $words): ?string
    {
        $words = CommandWords::norm($words);
        $names = [];
        foreach (SignupProgrammes::all() as $id => $p) {
            $names[CommandWords::norm((string) $p['name'])] = (string) $id;
            $names[CommandWords::norm((string) $id)] ??= (string) $id;
        }
        foreach ([CommandWords::for('en'), CommandWords::current()] as $lex) {
            foreach ($lex->table('connect_services') as $said => $id) {
                if (SignupProgrammes::find((string) $id) !== null) {
                    $names[(string) $said] ??= (string) $id;
                }
            }
        }
        uksort($names, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a)); // "n8n cloud" before "n8n"
        foreach ($names as $name => $id) {
            if (SpokenScript::holds($words, (string) $name)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The values of the card. The words of a person are read in their language (c_spoken); a model gives the values itself.
     * A key that comes back from the card gets its name again from this box, so the card never names one receiver and keeps another.
     *
     * @return array<string, string>
     */
    public function prepared(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $v = fn (string $k) => trim(is_scalar($args[$k] ?? null) ? (string) $args[$k] : '');
        [$act, $receiver, $service, $code, $place] = [$v('action'), $v('receiver'), $v('service'), $v('code'), $v('organization') !== '' ? $v('organization') : $v('organization_unknown')];
        if (($said = $v('text')) !== '') {
            $lex = CommandWords::current();
            $act = '';
            foreach (self::WORDS as $kind => $list) {
                if (($m = $lex->match($list, CommandWords::norm($said))) !== null) {
                    $act = $kind;
                    [$receiver, $service, $place] = [$m['name'] ?? '', $m['name'] ?? '', in_array($kind, ['show', 'hide'], true) ? ($m['name'] ?? '') : ($m['place'] ?? '')];
                    $code = self::codeIn($said, $m['value'] ?? '');
                    break;
                }
            }
        }
        $out = ['action' => $act];
        if ($by === null || ! in_array($act, self::ACTS, true)) {
            return $out;
        }
        if (in_array($act, ['choose', 'default'], true)) {
            $list = $act === 'choose' ? $this->credits->seen($by) : (NodeOperators::holds($by) ? $this->credits->defaults($by) : []);
            $key = $v('receiver_key') !== '' ? $v('receiver_key') : self::named($list, $receiver);

            return $out + ($key === null || ! isset($list[$key]) ? [] : ['receiver' => $list[$key], 'receiver_key' => $key]);
        }
        $orgs = in_array($act, self::OF_A_CODE, true) ? $this->managed($by) : array_column($this->credits->organizationsForOwner($by) ?? [], 'name', 'id');
        $org = $v('organization_id') !== '' ? $v('organization_id') : ($place === '' ? '' : self::named($orgs, $place));
        if ($org !== null && isset($orgs[$org])) {
            $out += ['organization' => $orgs[$org], 'organization_id' => (string) $org];
        } elseif ($org !== '') {
            // Named, and not one the person manages. It stays on the values, so the act never falls back to the code of the box.
            $out['organization_unknown'] = $place !== '' ? $place : (string) $org;
        }
        if (in_array($act, self::OF_A_CODE, true)) {
            $id = self::serviceIn($service);
            $out += $id === null ? [] : ['service' => (string) SignupProgrammes::find($id)['name']];
            $out += $act === 'code' ? ['code' => $code] : [];
        }

        return $out;
    }

    /** The code as the person typed it. The plain words have no capital letters and no marks. */
    private static function codeIn(string $said, string $plain): string
    {
        foreach (preg_split('/\s+/u', $said) ?: [] as $w) {
            $w = trim($w, ".,;!?\"'");
            if ($plain !== '' && CommandWords::norm($w) === $plain) {
                return $w;
            }
        }

        return str_replace(' ', '', $plain);
    }

    /**
     * The one key whose name the words are, or the only name that holds them ("the foundation").
     *
     * @param  array<string, string>  $list
     */
    private static function named(array $list, string $words): ?string
    {
        $words = CommandWords::norm($words);
        foreach (['credit_nobody' => SignupCredits::NOBODY, 'credit_box' => SignupCredits::NODE] as $entry => $key) {
            if (isset($list[$key]) && CommandWords::current()->isEither($entry, $words)) {
                return $key;
            }
        }
        $words = CommandWords::current()->withoutLead('credit_lead', $words); // "the foundation" is "foundation"
        $same = array_keys(array_filter($list, fn ($n) => CommandWords::norm($n) === $words));
        $part = mb_strlen($words) < 3 ? [] : array_keys(array_filter($list, fn ($n) => SpokenScript::holds(CommandWords::norm($n), $words)));

        return count($same) === 1 ? (string) $same[0] : ($same === [] && count($part) === 1 ? (string) $part[0] : null);
    }

    /** The organizations whose codes the person writes: id => name. @return array<string, string> */
    private function managed(User $by): array
    {
        $out = [];
        foreach (array_slice($this->access->organizationsOf((string) $by->id), 0, 50) as $id) {
            if ($this->credits->mayManage($by, (string) $id)) {
                $out[(string) $id] = $this->owners->label('organization', (string) $id);
            }
        }

        return $out;
    }

    /** What is missing before the card, in words, or null. */
    public function missing(string $userId, array $args): ?string
    {
        $by = User::query()->find($userId);
        $a = $this->prepared($userId, $args);
        $act = $a['action'];
        if ($by === null || ! in_array($act, self::ACTS, true)) {
            return __('Say it in one sentence. For example: give my sign-up credit to nobody.');
        }
        if (in_array($act, ['default', 'show', 'hide'], true) && ! NodeOperators::holds($by)) {
            return __('Only the owner of this box does this.');
        }
        if (in_array($act, ['choose', 'default'], true)) {
            $names = $act === 'choose' ? $this->credits->seen($by) : $this->credits->defaults($by);

            return isset($a['receiver_key']) ? null : __('Say one of these receivers: :names.', ['names' => ReaderLanguage::list(array_slice(array_values($names), 0, 12))]);
        }
        if (in_array($act, ['show', 'hide'], true)) {
            return isset($a['organization_id']) ? null : __('Say the name of an organization that has a sign-up code here.');
        }
        if (isset($a['organization_unknown'])) {
            return __('Say the name of an organization where you are an officer.');
        }
        if (! $this->credits->mayManage($by, $a['organization_id'] ?? null)) {
            return __('Say for which organization the code is. Only the owner of this box writes the code of the box.');
        }
        $service = isset($a['service']) ? self::serviceIn($a['service']) : null;
        if ($service === null || ! SignupProgrammes::pays($service)) {
            return __('Say one of these services: :names.', ['names' => ReaderLanguage::list(array_map(fn ($s) => (string) SignupProgrammes::find($s)['name'], SignupProgrammes::paying()))]);
        }
        if ($act === 'code') {
            return SignupProgrammes::codeOk($service, $a['code']) ? null : __('This code does not have the form :service uses.', ['service' => $a['service']]).' '.__('Write only the code. Do not write the whole address.');
        }

        return $this->line($by, $a['organization_id'] ?? null, $service)['code'] === '' ? __('No sign-up code is saved for :service there.', ['service' => $a['service']]) : null;
    }

    /** One approved act. @return array{text: string, data: array<string, mixed>} */
    public function write(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $a = $this->prepared($userId, $args);
        if ($by === null || ($no = $this->missing($userId, $a)) !== null) {
            return ['text' => $no ?? '', 'data' => []];
        }
        $org = $a['organization_id'] ?? null;
        $service = isset($a['service']) ? (string) self::serviceIn($a['service']) : '';
        $no = match ($a['action']) {
            'choose' => $this->credits->choose($by, $a['receiver_key']),
            'default' => $this->credits->setNodeDefault($by, $a['receiver_key']),
            'show', 'hide' => $this->credits->showToEverybody($by, (string) $org, $a['action'] === 'show'),
            'remove' => $this->credits->saveCode($by, $org, $service, ''),
            'code' => $this->credits->saveCode($by, $org, $service, $a['code']),
            'on', 'off' => $this->credits->saveCode($by, $org, $service, $this->line($by, $org, $service)['code'], $a['action'] === 'on'),
        };
        $text = $no ?? match ($a['action']) {
            'choose' => __('Your sign-up credit goes to: :receiver.', ['receiver' => $a['receiver']]),
            'default' => __('The sign-up credit of this box goes to: :receiver. A person can choose another one.', ['receiver' => $a['receiver']]),
            'show' => __('Everybody on this box can choose :organization now.', ['organization' => $a['organization']]),
            'hide' => __('Only the members of :organization can choose it now.', ['organization' => $a['organization']]),
            'remove' => __('The sign-up code for :service is taken away.', ['service' => $a['service']]),
            'code' => __('The sign-up code for :service is saved.', ['service' => $a['service']]),
            'on' => __('The sign-up code for :service is on.', ['service' => $a['service']]),
            'off' => __('The sign-up code for :service is off.', ['service' => $a['service']]),
        };

        return self::said($text, $org !== null && in_array($a['action'], self::OF_A_CODE, true) ? '/organizations/'.$org.'?section=accounts' : self::PAGE, __('Sign-up credits'));
    }

    /** The saved code of the box (null) or of an organization at a service. @return array{code: string} */
    private function line(User $by, ?string $org, string $service): array
    {
        return collect($this->credits->codes($by, $org) ?? [])->firstWhere('service', $service) ?? ['code' => ''];
    }
}
