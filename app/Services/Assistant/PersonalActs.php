<?php

namespace App\Services\Assistant;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Services\Feed\Posts;
use App\Services\Flows\Spoken\SpokenScript;
use App\Services\Household\Households;
use App\Services\Integrations\DeviceActions;
use App\Services\Media\SoundChoices;
use App\Services\Matrix\Bridges\BridgeCatalog;
use App\Services\Matrix\Bridges\BridgeChats;
use App\Services\Matrix\Bridges\BridgeSender;
use App\Services\Messages\DirectMessages;
use App\Services\Node\NodeKits;
use App\Services\Notifications\NotificationSettings;
use App\Support\ReaderLanguage;
use App\Support\ThemeChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0600 - five assistant tools that act for the person on their own things:
 *
 *   pac_invite    invite a person to a household the person heads
 *   pac_message   send a message to one of the person's own conversations or contacts, also in a chat of
 *                 WhatsApp, Signal, Telegram or Discord that a bridge brings in (W-1118)
 *   pac_post      write a post for a named audience
 *   pac_setting   change one setting from a fixed list of safe settings
 *   pac_device    switch one of the person's own devices on or off, or set its level
 *
 * Every tool is of the class that asks first. The assistant files an approval request, the
 * card shows every value, and the act happens only after the person approves it.
 *
 * Each act calls the same service the page calls: Households::invite, DirectMessages::send,
 * Posts::post, ThemeChoice, NotificationSettings, SoundChoices, form F-IND-002 through the
 * engine, and DeviceActions::control. So every rule of the page holds here too.
 *
 * A name is looked up only among the person's own rows: the households they head, their own
 * conversations and contacts, the audiences they may post to, the devices they connected.
 * A name must be given in full before a request is filed, so the card names the exact receiver.
 * A name that fits more than one row gets the question "which one".
 */
class PersonalActs
{
    /** The start of a pattern whose words may stand after other words. */
    private const START = '/(?<!_)'.\App\Services\Assistant\Voice\CommandWords::BEFORE;

    /** The tools this class answers for. */
    public const TOOLS = ['pac_invite', 'pac_message', 'pac_post', 'pac_setting', 'pac_device'];

    /** The longest text of a message or a post. The approval card shows a value up to this length in full. */
    public const MAX_TEXT = 300;

    /**
     * The settings the assistant may change, by the name the card shows. Nothing else is changed here:
     * no password, no second factor, no key, no sharing setting and no security setting.
     * "kind" says what a value looks like. "field" is the field of the service that keeps it.
     */
    public const SETTINGS = [
        'theme' => ['kind' => 'theme', 'field' => 'theme'],
        'language' => ['kind' => 'language', 'field' => 'locale'],
        'time zone' => ['kind' => 'time_zone', 'field' => 'timezone'],
        'message notifications' => ['kind' => 'switch', 'field' => 'messages'],
        'call notifications' => ['kind' => 'switch', 'field' => 'calls'],
        'reminder notifications' => ['kind' => 'switch', 'field' => 'reminders'],
        'quiet hours' => ['kind' => 'switch', 'field' => 'quiet_on'],
        'quiet hours start' => ['kind' => 'clock', 'field' => 'quiet_from'],
        'quiet hours end' => ['kind' => 'clock', 'field' => 'quiet_until'],
        'captions' => ['kind' => 'captions', 'field' => 'captionsOn'],
    ];

    /** The roles a head can invite a person with. */
    private const INVITE_ROLES = ['adult', 'child', 'guest'];

    /** How many rows of one kind a name is looked up in. */
    private const ROWS = 100;

    // ── From the words of the person ─────────────────────────────────────────────────────────

    /**
     * Reads the values of one tool from what the person typed or said. The phrase router calls this.
     * A name that fits exactly one of the person's own rows is replaced by the full name of that row,
     * so the approval card shows the full name.
     *
     * @return array<string, mixed>
     */
    public function words(string $userId, string $toolId, string $message): array
    {
        $message = trim($message);
        try {
            return match ($toolId) {
                'pac_invite' => $this->inviteWords($userId, $message),
                'pac_message' => $this->messageWords($userId, $message),
                'pac_post' => $this->postWords($userId, $message),
                'pac_setting' => $this->settingWords($message),
                'pac_device' => $this->deviceWords($userId, $message),
                default => [],
            };
        } catch (\Throwable) {
            // A box that lacks a table cannot look a name up. The check before the request then says what is missing.
            return [];
        }
    }

    /** @return array{email: string, role: string, household: string} */
    private function inviteWords(string $userId, string $message): array
    {
        $email = preg_match('/[^\s<>,;:]+@[^\s<>,;:]+\.[^\s<>,;:]+/u', $message, $m) ? rtrim($m[0], '.') : '';
        $role = \App\Services\Assistant\Voice\CommandWords::current()->heldValue('personal_roles', \App\Services\Assistant\Voice\CommandWords::norm($message)) ?? 'adult';
        $mine = $this->headed($userId);
        $household = count($mine) === 1 ? (string) $mine[0]['label'] : '';
        if ($household === '') {
            // The person heads more than one household. The one whose name is in the words is meant.
            $plain = self::plain($message);
            $named = array_values(array_filter($mine, fn ($h) => str_contains($plain, self::plain((string) $h['label']))));
            $household = count($named) === 1 ? (string) $named[0]['label'] : '';
        }

        return ['email' => $email, 'role' => $role, 'household' => $household];
    }

    /** @return array{to: string, text: string} */
    private function messageWords(string $userId, string $message): array
    {
        $to = '';
        $text = '';
        $gap = \App\Services\Assistant\Voice\CommandWords::TYPED_SPACE;
        $lead = self::START.self::part('personal_message').$gap;
        // The whole sentence of a language with another order of words: "{name}に{text}とメッセージを送って".
        $whole = \App\Services\Assistant\Voice\CommandWords::current()->whole('personal_message_whole', $message);
        if ($whole !== null) {
            [$to, $text] = [trim($whole['name'] ?? ''), trim($whole['text'] ?? '')];
        } elseif (preg_match($lead.'(.+?)\s*(?:[:：]|[,،，、]?'.$gap.self::part('personal_message_says').$gap.')\s*(.+)$/isu', $message, $m)) {
            [$to, $text] = [trim($m[1]), trim($m[2])];
        } elseif (preg_match($lead.'(.+)$/isu', $message, $m)) {
            $to = trim($m[1], " \t\n\r.");
        }
        $me = $to !== '' ? User::query()->find($userId) : null;
        if ($me !== null) {
            $rows = $this->receivers($me, $to);
            $one = self::bridged($rows, $to) ?? self::pick($rows, $to)['one'];
            $to = $one !== null ? (string) $one['label'] : $to;
        }

        return ['to' => $to, 'text' => $text];
    }

    /** @return array{audience: string, text: string} */
    private function postWords(string $userId, string $message): array
    {
        $audience = '';
        $text = '';
        $gap = \App\Services\Assistant\Voice\CommandWords::TYPED_SPACE;
        $whole = \App\Services\Assistant\Voice\CommandWords::current()->whole('personal_post_whole', $message);
        if ($whole !== null) {
            [$audience, $text] = [trim($whole['name'] ?? ''), trim($whole['text'] ?? '')];
        } elseif (preg_match(self::START.self::part('personal_post').\App\Services\Assistant\Voice\CommandWords::AFTER.'\s*(?:'.self::part('personal_post_to').$gap.')?(.*?)\s*(?:[:：]|'.$gap.self::part('personal_post_says').$gap.')\s*(.+)$/isu', $message, $m)) {
            [$audience, $text] = [trim($m[1]), trim($m[2])];
        }
        if ($audience !== '' && Schema::hasTable('feed_posts')) {
            $audience = $this->audienceLabel($userId, $audience);
        }

        return ['audience' => $audience, 'text' => $text];
    }

    /** @return array{setting: string, value: string} */
    private function settingWords(string $message): array
    {
        $m = \App\Services\Assistant\Voice\CommandWords::current()->match('personal_setting', $message, raw: true, anywhere: true);
        if ($m === null) {
            return ['setting' => '', 'value' => ''];
        }
        $raw = $m['name'];
        $value = trim($m['value'], " \t\n\r.");
        $key = self::settingKey($raw);
        if ($key === null) {
            return ['setting' => $raw, 'value' => $value];
        }

        return ['setting' => $key, 'value' => self::settingValue($key, $value) ?? $value];
    }

    /** @return array<string, mixed> device, action, and level when a level is set */
    private function deviceWords(string $userId, string $message): array
    {
        $plain = self::plain((string) preg_replace('/(?<=\d)[,;:]/', ' ', trim($message, " \t\n\r.!?,:;")));
        $out = ['device' => '', 'action' => ''];
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        if (($m = $lex->match('personal_level', $plain, ['level' => [null, '\d{1,6}(?![\p{L}\p{N}_])']], anywhere: true)) !== null) {
            $out = ['device' => $m['name'], 'action' => 'level', 'level' => (int) $m['level']];
        } elseif (($m = $lex->match('personal_switch', $plain, ['way' => 'personal_ways'], anywhere: true)) !== null) {
            $out = ['device' => $m['name'], 'action' => (string) $lex->value('personal_ways', $m['way'])];
        }
        if ($out['device'] !== '') {
            $one = self::pick($this->deviceRows($userId), (string) $out['device'])['one'];
            $out['device'] = $one !== null ? (string) $one['label'] : $out['device'];
        }

        return $out;
    }

    // ── Before a request is filed ────────────────────────────────────────────────────────────

    /**
     * What is missing or wrong before the tool can act, as a sentence to say, or null when every
     * value is complete. It is asked before an approval request is filed, and again before the act.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        try {
            return $this->plan($userId, $toolId, $args)['problem'];
        } catch (\Throwable $e) {
            // A box that lacks a table cannot check the values. Nothing is filed.
            report($e);

            return __('That is not available on this box yet.');
        }
    }

    /** The values each tool takes, in the order the approval card shows them. */
    private const VALUES = [
        'pac_invite' => ['email', 'role', 'household'],
        'pac_message' => ['to', 'text'],
        'pac_post' => ['audience', 'text'],
        'pac_setting' => ['setting', 'value'],
        'pac_device' => ['device', 'action'],
    ];

    /**
     * The values of one tool call that go on to the check and to the approval card: only the values
     * the tool knows, in a fixed order, each as plain text. A value the tool does not know is dropped,
     * so the card shows no line that the act does not use. A name is one line. The text of a message
     * or a post comes last and keeps its own lines.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function shown(string $toolId, array $args): array
    {
        $out = [];
        foreach (self::VALUES[$toolId] ?? [] as $key) {
            $value = trim(self::str($args, $key));
            $out[$key] = $key === 'text' ? $value : trim((string) preg_replace('/\s+/u', ' ', $value));
        }
        if ($toolId === 'pac_device' && is_numeric($args['level'] ?? null)) {
            $out['level'] = (int) $args['level'];
        }

        return $out;
    }

    /**
     * The checked values of one tool call: the rows the names stand for, or the sentence that says
     * what is missing. Nothing is changed here.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>  always has "problem": a sentence, or null when the act can go on
     */
    private function plan(string $userId, string $toolId, array $args): array
    {
        return match ($toolId) {
            'pac_invite' => $this->invitePlan($userId, $args),
            'pac_message' => $this->messagePlan($userId, $args),
            'pac_post' => $this->postPlan($userId, $args),
            'pac_setting' => $this->settingPlan($args),
            'pac_device' => $this->devicePlan($userId, $args),
            default => ['problem' => __('That tool is not built yet.')],
        };
    }

    /** @return array<string, mixed> */
    private function invitePlan(string $userId, array $args): array
    {
        if (! app(NodeKits::class)->on('household')) {
            return ['problem' => AssistantAccess::sentence('kit-off')];
        }
        if (! Schema::hasTable('household_members')) {
            return ['problem' => __('This box is not ready for households yet.')];
        }
        $email = trim(self::str($args, 'email'));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
            return ['problem' => __('Give the email address of the person. For example: invite sam@example.org to my household.')];
        }
        $role = strtolower(trim(self::str($args, 'role')));
        if (! in_array($role, self::INVITE_ROLES, true)) {
            return ['problem' => __('Say the role of the person: adult, child or guest.')];
        }
        $mine = $this->headed($userId);
        if ($mine === []) {
            return ['problem' => __('Only the head of a household invites people. You are not the head of a household.')];
        }
        $names = self::listed($mine);
        [$household, $problem] = self::exactly($mine, self::str($args, 'household'),
            __('Say which household. You are the head of: :names.', ['names' => $names]),
            __('You are not the head of a household with that name. You are the head of: :names.', ['names' => $names]));

        return ['problem' => $problem, 'household' => $household, 'email' => $email, 'role' => $role];
    }

    /** @return array<string, mixed> */
    private function messagePlan(string $userId, array $args): array
    {
        $messages = app(DirectMessages::class);
        if (! $messages->ready()) {
            return ['problem' => __('This box is not ready for messages yet.')];
        }
        $to = trim(self::str($args, 'to'));
        if ($to === '') {
            return ['problem' => __('Who is the message for? For example: send a message to Sam: I am on my way.')];
        }
        $text = trim(self::str($args, 'text'));
        if (($problem = self::textProblem($text, __('What should the message say?'),
            trans_choice('{1} That message is too long for me. Keep it under :max_text character, or write it on the Messages page.|[2,*] That message is too long for me. Keep it under :max_text characters, or write it on the Messages page.', self::MAX_TEXT, ['max_text' => self::MAX_TEXT]))) !== null) {
            return ['problem' => $problem];
        }
        $me = User::query()->find($userId);
        if ($me === null) {
            return ['problem' => __('That is not available yet.')];
        }
        $rows = $this->receivers($me, $to);
        [$receiver, $problem] = self::exactly($rows, $to, '',
            __('I do not find ":to" among your conversations and contacts.', ['to' => mb_substr($to, 0, 80)]));
        if ($receiver === null && ($hit = self::bridged($rows, $to)) !== null) {
            $problem = __('I found :label. Say that full name and I will ask for your approval.', ['label' => $hit['label']]);
        }

        return ['problem' => $problem, 'me' => $me, 'receiver' => $receiver, 'text' => $text];
    }

    /** @return array<string, mixed> */
    private function postPlan(string $userId, array $args): array
    {
        if (! Schema::hasTable('feed_posts')) {
            return ['problem' => __('This box is not ready for posts yet.')];
        }
        $text = trim(self::str($args, 'text'));
        if (($problem = self::textProblem($text, __('What should the post say? For example: write a post for my household: dinner is at seven.'),
            trans_choice('{1} That post is too long for me. Keep it under :max_text character, or write it on the Posts page.|[2,*] That post is too long for me. Keep it under :max_text characters, or write it on the Posts page.', self::MAX_TEXT, ['max_text' => self::MAX_TEXT]))) !== null) {
            return ['problem' => $problem];
        }
        $rows = $this->audienceRows($userId);
        $names = self::listed($rows);
        [$audience, $problem] = self::exactly($rows, self::str($args, 'audience'),
            __('Who reads this post? Say one of: :names.', ['names' => $names]),
            __('You cannot post to that audience. Say one of: :names.', ['names' => $names]));

        return ['problem' => $problem, 'audience' => $audience, 'text' => $text];
    }

    /** @return array<string, mixed> */
    private function settingPlan(array $args): array
    {
        $given = trim(self::str($args, 'setting'));
        $only = __('I can change only these settings: :settings.', ['settings' => ReaderLanguage::list(array_map(fn ($name) => __($name), array_keys(self::SETTINGS)))]);
        if ($given === '') {
            return ['problem' => __('Which setting?').' '.$only];
        }
        $key = self::settingKey($given);
        if ($key === null) {
            // A password, a second factor, a key, a sharing or a security setting is never in the list.
            return ['problem' => __('I do not change that setting. :only Change anything else on the Settings page.', ['only' => $only])];
        }
        $value = self::settingValue($key, self::str($args, 'value'));
        if ($value === null) {
            return ['problem' => self::valueHelp($key)];
        }

        return ['problem' => null, 'setting' => $key, 'value' => $value];
    }

    /** @return array<string, mixed> */
    private function devicePlan(string $userId, array $args): array
    {
        $rows = $this->deviceRows($userId);
        if ($rows === []) {
            return ['problem' => __('You have no connected device. Add one under Settings, Connected services.')];
        }
        $names = self::listed($rows);
        [$device, $problem] = self::exactly($rows, self::str($args, 'device'),
            __('Which device? Your devices: :names.', ['names' => $names]),
            __('You have no device with that name. Your devices: :names.', ['names' => $names]));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        $action = strtolower(trim(self::str($args, 'action')));
        if (! in_array($action, ['on', 'off', 'level'], true)) {
            return ['problem' => __('Say what to do with the :label: switch it on, switch it off or set a level.', ['label' => $device['label']])];
        }
        $level = null;
        if ($action === 'level') {
            if (! is_numeric($args['level'] ?? null)) {
                return ['problem' => __('Say the level as a number. For example: set the level of the :label to 40.', ['label' => $device['label']])];
            }
            // The level stays inside the range the template of the device gives, the same as on the control panel.
            $level = max($device['min'], min($device['max'], (int) $args['level']));
        }
        if (! $device[$action]) {
            return ['problem' => __('The :label cannot do that.', ['label' => $device['label']])];
        }

        return ['problem' => null, 'device' => $device, 'action' => $action, 'level' => $level];
    }

    // ── The act, after the person approved it ────────────────────────────────────────────────

    /**
     * Does the act for the person. AssistantTools calls this with the person of the permit, after
     * the person approved the request. Every value is checked again at this moment.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        try {
            $plan = $this->plan($userId, $toolId, $args);
            if ($plan['problem'] !== null) {
                return ['text' => (string) $plan['problem'], 'data' => []];
            }

            return ['text' => match ($toolId) {
                'pac_invite' => $this->invite($userId, $plan),
                'pac_message' => $this->send($plan),
                'pac_post' => $this->post($userId, $plan),
                'pac_setting' => $this->change($userId, (string) $plan['setting'], (string) $plan['value']),
                'pac_device' => $this->operate($userId, $plan),
                default => __('That tool is not built yet.'),
            }, 'data' => []];
        } catch (\Throwable $e) {
            // The approved request is answered with a sentence, so it does not stay open with no result.
            report($e);

            return ['text' => __('That did not work. Open the page and check what was done.'), 'data' => []];
        }
    }

    /** The household service decides. It checks again that the person is the head. */
    private function invite(string $userId, array $plan): string
    {
        $problem = app(Households::class)->invite($userId, (string) $plan['household']['id'], (string) $plan['email'], (string) $plan['role'], null, false);

        return $problem ?? __('Invited :email to :label as :role. The person sees the invitation on their household page.', ['email' => $plan['email'], 'label' => $plan['household']['label'], 'role' => $plan['role']]);
    }

    /** The message service sends. A contact with no conversation yet gets one by their address first, as on the Messages page. */
    private function send(array $plan): string
    {
        $messages = app(DirectMessages::class);
        $receiver = $plan['receiver'];
        $id = $receiver['id'];
        if ($receiver['bridge'] ?? false) {
            // W-1118: the bridge takes it to the outside service under the person's own name.
            $key = (string) Str::uuid();
            $problem = app(BridgeSender::class)->send((string) $plan['me']->id, (string) $id, (string) $plan['text'], key: $key);
            $left = DB::table('bridge_messages')->where('id', $key)->where('status', '!=', 'failed')->exists();

            return $problem ?? ($left ? __('Sent to :label.', ['label' => $receiver['label']]) : __('The message did not leave this box. Try again.'));
        }
        if ($id === null) {
            $started = $messages->start($plan['me'], (string) $receiver['email']);
            if (($started['state'] ?? '') !== 'ready' || ! isset($started['id'])) {
                return (string) ($started['problem'] ?? __('That person is not reachable yet.'));
            }
            $id = (string) $started['id'];
        }
        $result = $messages->send($plan['me'], (string) $id, (string) $plan['text']);
        if (! empty($result['missing'])) {
            return __('That conversation is no longer there.');
        }

        return isset($result['problem']) ? (string) $result['problem'] : __('Sent to :label.', ['label' => $receiver['label']]);
    }

    /** The post service writes. A post for a community goes through the community door, which may refuse. */
    private function post(string $userId, array $plan): string
    {
        $me = User::query()->find($userId);
        if ($me === null) {
            return __('That is not available yet.');
        }
        try {
            $result = app(Posts::class)->post($me, (string) $plan['audience']['scope'], $plan['audience']['ref'], (string) $plan['text']);
        } catch (ConstitutionalViolation $refused) {
            return $refused->getMessage();
        }

        return isset($result['problem']) ? (string) $result['problem'] : __('Posted. Audience: :label.', ['label' => $plan['audience']['label']]);
    }

    /** Saves one setting through the service its settings page uses. */
    private function change(string $userId, string $key, string $value): string
    {
        $kind = self::SETTINGS[$key]['kind'];
        $field = self::SETTINGS[$key]['field'];
        $said = in_array($kind, ['theme', 'switch', 'captions'], true) ? __($value) : $value;   // light, dark, device, on, off
        $done = __('Changed :key to :value.', ['key' => __($key), 'value' => $said]);

        if ($kind === 'theme') {
            ThemeChoice::save($userId, $value);

            return $done;
        }
        if ($kind === 'language' || $kind === 'time_zone') {
            // The language and the time zone are on the person's record. The record page files form F-IND-002, and so does this.
            $me = User::query()->find($userId);
            if ($me === null) {
                return __('That is not available yet.');
            }
            $stored = $kind === 'language' ? (string) array_search($value, self::languages(), true) : $value;
            if ((string) $me->{$field} === $stored) {
                return __('Your :key is already :value.', ['key' => __($key), 'value' => $said]);
            }
            try {
                app(ConstitutionalEngine::class)->file('F-IND-002', $me, [$field => $stored]);
            } catch (ConstitutionalViolation $refused) {
                return $refused->getMessage();
            }

            return $done;
        }
        if ($kind === 'captions') {
            $on = $value === 'on';

            return app(SoundChoices::class)->put($userId, [$field => $on])[$field] === $on ? $done : __('This box cannot save that yet.');
        }

        // The rest are the notification choices.
        $settings = app(NotificationSettings::class);
        $wanted = $kind === 'switch' ? $value === 'on' : $value;
        $next = array_merge($settings->of($userId), [$field => $wanted]);
        if ($next['quiet_on'] && NotificationSettings::clock((string) $next['quiet_from']) === NotificationSettings::clock((string) $next['quiet_until'])) {
            return __('Quiet hours need a start time and a different end time.');
        }

        return $settings->save($userId, [$field => $wanted])[$field] === $wanted ? $done : __('This box cannot save that yet.');
    }

    /** The device service acts. It finds the device among the person's own connected devices only. */
    private function operate(string $userId, array $plan): string
    {
        $device = $plan['device'];
        $result = app(DeviceActions::class)->control($userId, (string) $device['key'], (string) $plan['action'], $plan['level']);
        if ($result === null) {
            return __('You have no such device.');
        }
        if ($result !== '') {
            return $result;
        }

        return match ($plan['action']) {
            'on' => __('The :label is on.', ['label' => $device['label']]),
            'off' => __('The :label is off.', ['label' => $device['label']]),
            default => __('The :label is set to :level.', ['label' => $device['label'], 'level' => $plan['level']]),
        };
    }

    // ── The person's own rows a name is looked up in ─────────────────────────────────────────

    /**
     * The households the person is the head of now.
     *
     * @return list<array{label: string, id: string}>
     */
    private function headed(string $userId): array
    {
        if (! Schema::hasTable('household_members')) {
            return [];
        }

        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->where('m.status', 'active')->where('m.role', 'head')
            ->orderBy('h.created_at')->limit(20)->get(['h.id', 'h.name'])
            ->map(fn ($h) => ['label' => (string) $h->name, 'id' => (string) $h->id])->all();
    }

    /**
     * Who the person can write to: their own conversations, then their own contacts that have an
     * email address. A contact is read only while the assistant may read the contact store.
     *
     * @return list<array{label: string, id: ?string, email: ?string}>
     */
    private function receivers(User $me, string $given): array
    {
        $out = [];
        $seen = [];
        foreach (app(DirectMessages::class)->list($me, null, self::ROWS)['data'] as $c) {
            $label = trim((string) ($c['title'] ?? ''));
            if ($label !== '') {
                $out[] = ['label' => $label, 'id' => (string) $c['id'], 'email' => null];
                $seen[self::plain($label)] = true;
            }
        }
        // W-1118: the chats of WhatsApp, Signal, Telegram and Discord. The name of the service stands in the label, so the card shows where the message goes.
        foreach (app(BridgeChats::class)->list((string) $me->id, self::ROWS) as $c) {
            if (! $c['left']) {
                $out[] = ['label' => $c['title'].' ('.$c['service_name'].')', 'id' => $c['id'], 'email' => null, 'bridge' => true, 'title' => $c['title'], 'service' => $c['service']];
            }
        }
        $want = self::plain($given);
        if ($want === '' || ! Schema::hasTable('crm_contacts') || ! app(AssistantAccess::class)->reads((string) $me->id, 'contacts')) {
            return $out;
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $want).'%';
        $contacts = DB::table('crm_contacts')->where('user_id', (string) $me->id)->whereNull('deleted_at')->whereNotNull('email')
            ->where('contact_class', '!=', 'blocked')->whereRaw('lower(name) like ?', [$like])
            // Lane locked-assistant (W-0608): a locked contact is not found for a message while the locked area is closed.
            ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, (string) $me->id, 'contact'))->orderBy('name')->limit(8)->get(['name', 'email']);
        foreach ($contacts as $contact) {
            $label = trim((string) $contact->name);
            // A contact the person already has a conversation with is that conversation.
            if ($label !== '' && trim((string) $contact->email) !== '' && ! isset($seen[self::plain($label)])) {
                $out[] = ['label' => $label, 'id' => null, 'email' => trim((string) $contact->email)];
            }
        }

        return $out;
    }

    /**
     * W-1118: "Sam on WhatsApp" is the chat of that service whose name stands in the words. Null when no
     * service is named, or when no chat or more than one fits.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private static function bridged(array $rows, string $given): ?array
    {
        $service = BridgeCatalog::named($given);
        $said = self::plain((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $given));
        $hits = $service === null ? [] : array_values(array_filter($rows, fn ($r) => ($r['service'] ?? null) === $service
            && SpokenScript::holds($said, self::plain((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', (string) $r['title'])))));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * The audiences the person may post to, each with the name the card shows.
     *
     * @return list<array{label: string, scope: string, ref: ?string}>
     */
    private function audienceRows(string $userId): array
    {
        $rows = [['label' => __('Only me'), 'scope' => 'me', 'ref' => null], ['label' => __('Public'), 'scope' => 'public', 'ref' => null]];
        $mine = app(Posts::class)->audiences($userId);
        foreach (['households' => [__('Household'), 'household'], 'circles' => [__('Circle'), 'circle'], 'organizations' => [__('Organization'), 'organization'], 'communities' => [__('Community'), 'community']] as $list => [$word, $scope]) {
            foreach (array_slice($mine[$list] ?? [], 0, 20) as $one) {
                $rows[] = ['label' => $word.': '.$one['name'], 'scope' => $scope, 'ref' => (string) $one['id']];
            }
        }

        return $rows;
    }

    /** The full name of the audience the words mean, or the words as given when they fit no audience or more than one. */
    private function audienceLabel(string $userId, string $raw): string
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $want = $lex->withoutLead('setting_article', self::plain($raw));
        if ($lex->isEither('personal_only_me', $want)) {
            return __('Only me');
        }
        if ($lex->isEither('personal_everyone', $want)) {
            return __('Public');
        }
        $rows = $this->audienceRows($userId);
        $one = self::pick($rows, $want)['one'];
        if ($one !== null) {
            return (string) $one['label'];
        }
        // "my household" means the household when the person has exactly one to post to.
        $ofKind = array_values(array_filter($rows, fn ($r) => $r['scope'] === $want));

        return count($ofKind) === 1 ? (string) $ofKind[0]['label'] : trim($raw);
    }

    /**
     * The devices the person connected, with what each can do. Another person's device is never in this list.
     *
     * @return list<array{label: string, key: string, on: bool, off: bool, level: bool, min: int, max: int}>
     */
    private function deviceRows(string $userId): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }
        $out = [];
        foreach (array_slice(app(DeviceActions::class)->devices($userId), 0, self::ROWS) as $d) {
            $c = DeviceActions::controls($d['template']);
            // The range comes from the label of the level, for example "Volume, 0 to 100", as on the control panel.
            $range = preg_match('/(\d+)\s+to\s+(\d+)/', (string) $c['level_label'], $m) ? [(int) $m[1], (int) $m[2]] : [0, 100];
            $out[] = ['label' => (string) $d['name'], 'key' => (string) $d['key'], 'on' => $c['on'] !== null, 'off' => $c['off'] !== null,
                'level' => $c['level'] !== null, 'min' => $range[0], 'max' => max($range[0] + 1, $range[1])];
        }

        return $out;
    }

    // ── Settings: names and values ───────────────────────────────────────────────────────────

    /** The name in the list that the given words mean, or null when the setting is not in the list. */
    public static function settingKey(string $given): ?string
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $want = str_replace('_', ' ', $lex->withoutLead('setting_article', self::plain($given)));
        // The names of the settings are words of the box: a model gives them in English in every language.
        $key = $lex->value('setting_names', $want) ?? \App\Services\Assistant\Voice\CommandWords::for('en')->value('setting_names', $want);

        return isset(self::SETTINGS[$key ?? '']) ? $key : null;
    }

    /** The value in the form the card shows and the service takes, or null when the value does not fit the setting. */
    public static function settingValue(string $key, string $given): ?string
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $want = self::plain(trim($given, " \t\n\r."));
        if ($want === '') {
            return null;
        }
        switch (self::SETTINGS[$key]['kind']) {
            case 'theme':
                $want = $lex->value('setting_themes', $want) ?? \App\Services\Assistant\Voice\CommandWords::for('en')->value('setting_themes', $want) ?? $want;

                return in_array($want, ThemeChoice::OPTIONS, true) ? $want : null;
            case 'switch':
            case 'captions':
                return match (true) {
                    $lex->isEither('setting_on', $want) => 'on',
                    $lex->isEither('setting_off', $want) => 'off',
                    default => null,
                };
            case 'clock':
                return preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/D', $want) ? NotificationSettings::clock($want) : null;
            case 'language':
                foreach (self::languages() as $code => $name) {
                    if ($want === strtolower((string) $code) || $want === self::plain($name)) {
                        return $name;
                    }
                }

                return null;
            case 'time_zone':
                $want = str_replace(' ', '_', $want);
                foreach (timezone_identifiers_list() as $zone) {
                    if (strtolower($zone) === $want) {
                        return $zone;
                    }
                }

                return null;
        }

        return null;
    }

    /** What to say when a value does not fit its setting. */
    private static function valueHelp(string $key): string
    {
        return match (self::SETTINGS[$key]['kind']) {
            'theme' => __('Say the theme: light, dark or device. Device follows the device you use.'),
            'switch', 'captions' => __('Say on or off for :key.', ['key' => __($key)]),
            'clock' => __('Say the time as hours and minutes. For example: 22:00.'),
            'language' => __('I do not know that language on this box. Say the name of a language in English, for example French.'),
            default => __('I do not know that time zone. Say it as a region and a city. For example: Europe/Paris.'),
        };
    }

    /**
     * The languages this box offers, by code. The name is the English name of the language.
     *
     * @return array<string, string>
     */
    private static function languages(): array
    {
        $all = (array) config('locales.locales', []);
        $out = [];
        foreach (SetLocale::supported() as $code) {
            $out[(string) $code] = (string) ($all[$code]['name'] ?? $code);
        }

        return $out;
    }

    // ── Names ────────────────────────────────────────────────────────────────────────────────

    /** Lower case, one space between words. Two names are the same name when this gives the same text. */
    /** The words of a list for a pattern over typed words, where any space may stand between two words. */
    private static function part(string $list): string
    {
        return \App\Services\Assistant\Voice\CommandWords::current()->rawPart($list);
    }

    private static function plain(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($s)));
    }

    /** One value of a tool call as text. A value that is not text or a number reads as empty. */
    private static function str(array $args, string $key): string
    {
        return is_scalar($args[$key] ?? null) ? (string) $args[$key] : '';
    }

    /**
     * The rows a given name fits. A full name wins over a name that is only a part of one.
     *
     * @param  list<array<string, mixed>>  $rows  each has "label"
     * @return array{one: ?array<string, mixed>, many: list<string>}
     */
    private static function pick(array $rows, string $given): array
    {
        $want = self::plain($given);
        if ($want === '') {
            return ['one' => null, 'many' => []];
        }
        $hits = array_values(array_filter($rows, fn ($r) => self::plain((string) $r['label']) === $want));
        if ($hits === []) {
            $hits = array_values(array_filter($rows, fn ($r) => str_contains(self::plain((string) $r['label']), $want)));
        }
        if (count($hits) === 1) {
            return ['one' => $hits[0], 'many' => []];
        }

        return ['one' => null, 'many' => array_map(fn ($r) => (string) $r['label'], array_slice($hits, 0, 6))];
    }

    /**
     * The one row a name stands for, or the sentence to say. The name must be the full name of the
     * row, so the approval card shows exactly who or what the act is for.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: ?array<string, mixed>, 1: ?string}  the row and null, or null and the sentence
     */
    private static function exactly(array $rows, string $given, string $empty, string $none): array
    {
        if (self::plain($given) === '') {
            return [null, $empty !== '' ? $empty : $none];
        }
        $found = self::pick($rows, $given);
        if ($found['one'] !== null) {
            return self::plain((string) $found['one']['label']) === self::plain($given)
                ? [$found['one'], null]
                : [null, __('I found :label. Say that full name and I will ask for your approval.', ['label' => $found['one']['label']])];
        }
        if ($found['many'] === []) {
            return [null, $none];
        }
        $names = array_values(array_unique($found['many']));

        return [null, count($names) < 2
            ? __('More than one has the name :names. Open the page and choose the right one there.', ['names' => $names[0]])
            : __('Which one do you mean: :list?', ['list' => ReaderLanguage::listOr($names)])];
    }

    /** The first names of a list, for a sentence. */
    private static function listed(array $rows): string
    {
        $names = array_map(fn ($r) => (string) $r['label'], array_slice($rows, 0, 8));

        $list = ReaderLanguage::list($names);

        return count($rows) > 8 ? __(':list and more', ['list' => $list]) : $list;
    }

    /** The reason a text cannot be sent as it is, or null. The card shows a text of this length in full. */
    private static function textProblem(string $text, string $empty, string $long): ?string
    {
        if ($text === '') {
            return $empty;
        }

        return mb_strlen($text) > self::MAX_TEXT ? $long : null;
    }
}
