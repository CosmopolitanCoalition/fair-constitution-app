<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\Flows\Spoken\SpokenScript;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeAccounts;
use App\Services\Matrix\Bridges\BridgeCalls;
use App\Services\Matrix\Bridges\BridgeCatalog;
use App\Services\Matrix\Bridges\BridgeChats;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1118: the bridges to outside chats (WhatsApp, Signal, Telegram, Discord), by the assistant and by voice.
 *
 *   brg_status  says which bridge runs and what one lacks. Everyone on the box may ask.
 *   brg_start   asks the box to start one bridge
 *   brg_stop    asks the box to stop one bridge. Its chats stay.
 *   brg_accounts  says how the person's own links stand
 *   brg_unlink    unlinks one own account. Its chats stay.
 *   brg_forget    deletes the chats that stayed after the account was unlinked
 *   brg_call      posts the link of a call in one own chat
 *
 * Only the owner of the box starts and stops a bridge, each time after an approval card. A person unlinks an own
 * account only, after a card too. No key is ever an argument.
 */
class BridgeTools
{
    public const TOOLS = ['brg_status', 'brg_start', 'brg_stop', 'brg_accounts', 'brg_unlink', 'brg_call', 'brg_forget'];

    public function __construct(private readonly BoxBridges $bridges, private readonly BridgeAccounts $accounts, private readonly BridgeChats $chats) {}

    /** The service in the words of the person, for example "start the WhatsApp bridge". */
    public static function words(string $message): array
    {
        $id = BridgeCatalog::named($message);

        return $id === null ? [] : ['service' => $id];
    }

    /** The full name of the one chat the words are about, for example "Sam (WhatsApp)". Without one, no name. */
    public function chatWords(string $userId, string $message): array
    {
        $hits = $this->named($userId, $message);

        return count($hits) === 1 ? ['to' => self::label($hits[0])] : [];
    }

    private static function label(array $chat): string
    {
        return $chat['title'].' ('.$chat['service_name'].')';
    }

    /** The own chats whose name stands in the words. The longest name wins. @return list<array<string, mixed>> */
    private function named(string $userId, string $words): array
    {
        $plain = fn (string $s) => trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($s)));
        $said = $plain($words);
        $service = BridgeCatalog::named($words);
        $hits = array_values(array_filter($this->chats->list($userId, 200, $service), fn ($c) => ! $c['left'] && SpokenScript::holds($said, $plain((string) $c['title']))));
        $longest = max([0, ...array_map(fn ($c) => mb_strlen((string) $c['title']), $hits)]);

        return array_values(array_filter($hits, fn ($c) => mb_strlen((string) $c['title']) === $longest));
    }

    /** What is missing before the card, or null. A request that cannot be done files no card. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if ($toolId === 'brg_status' || $toolId === 'brg_accounts') {
            return null;
        }
        if ($toolId === 'brg_unlink') {
            $s = BridgeCatalog::find((string) ($args['service'] ?? ''));
            if ($s === null) {
                return __('Which account: WhatsApp, Signal, Telegram or Discord?');
            }

            return match ($this->accounts->count($userId, $s['id'])) {
                0 => __('You have no :name account linked.', ['name' => $s['name']]),
                1 => null,
                default => __('You have more than one :name account linked. Open Outside chats and choose one there.', ['name' => $s['name']]),
            };
        }
        if ($toolId === 'brg_forget') {
            $s = BridgeCatalog::find((string) ($args['service'] ?? ''));

            return match (true) {
                $s === null => __('Which chats: WhatsApp, Signal, Telegram or Discord?'),
                $this->accounts->count($userId, $s['id']) > 0 => __('Your :name account is still linked. Unlink it first.', ['name' => $s['name']]),
                $this->accounts->left($userId, $s['id']) === 0 => __('There are no :name chats of yours on this box.', ['name' => $s['name']]),
                default => null,
            };
        }
        if ($toolId === 'brg_call') {
            $hits = $this->named($userId, (string) ($args['to'] ?? ''));

            return match (count($hits)) {
                0 => __('Which outside chat? Say its name and its service. For example: send a call link to Sam on WhatsApp.'),
                1 => null,
                default => __('More than one of your outside chats has that name: :names. Open the chat on Messages and press Call this chat there.', ['names' => ReaderLanguage::list(array_map(self::label(...), array_slice($hits, 0, 5)))]),
            };
        }
        if (! User::query()->whereKey($userId)->where('is_operator', true)->exists()) {
            return __('Only the owner of this box does that.');
        }
        $id = (string) ($args['service'] ?? '');
        if (BridgeCatalog::find($id) === null) {
            return __('Which bridge: WhatsApp, Signal, Telegram or Discord?');
        }

        return $toolId === 'brg_start' ? $this->bridges->missing($id) : null;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $id = (string) ($args['service'] ?? '');
        if ($toolId === 'brg_status') {
            return ['text' => implode(' ', $this->bridges->words(BridgeCatalog::find($id) === null ? null : $id)), 'data' => []];
        }
        if ($toolId === 'brg_accounts') {
            $user = User::query()->find($userId);

            return ['text' => $user === null ? '' : implode(' ', $this->accounts->words($user, BridgeCatalog::find($id) === null ? null : $id)), 'data' => []];
        }
        if ($toolId === 'brg_call') {
            $user = User::query()->find($userId);
            $chat = $this->named($userId, (string) $args['to'])[0];

            $key = (string) Str::uuid();
            $no = $user === null ? null : app(BridgeCalls::class)->open($user, (string) $chat['id'], null, $key);
            if ($no === null && DB::table('bridge_messages')->where('id', $key)->value('status') === 'failed') {
                $no = __('The message with the link did not go out. Open the chat :name on Messages and try again there.', ['name' => self::label($chat)]);
            }

            return ['text' => $no ?? __('The link of the call is in the chat :name. Open the chat on Messages and press Go to the call. You let each person in.', ['name' => self::label($chat)]), 'data' => []];
        }
        $name = BridgeCatalog::SERVICES[$id]['name'];
        if ($toolId === 'brg_forget') {
            $user = User::query()->find($userId);

            return ['text' => ($user === null ? null : $this->accounts->forget($user, $id)) ?? __('The box deletes your :name chats now.', ['name' => $name]), 'data' => []];
        }
        if ($toolId === 'brg_unlink') {
            $user = User::query()->find($userId);

            return ['text' => ($user === null ? null : $this->accounts->unlink($user, (string) $this->accounts->only($userId, $id)))
                ?? __('Your :name account is unlinked. The chats that are on this box stay.', ['name' => $name]), 'data' => []];
        }
        $said = $toolId === 'brg_start' ? $this->bridges->start($userId, $id, 'assistant') : $this->bridges->stop($userId, $id, 'assistant');

        return ['text' => $said ?? ($toolId === 'brg_start'
            ? __('The box starts the :name bridge now. The first start can take some minutes.', ['name' => $name])
            : __('The box stops the :name bridge now. Its chats stay on this box.', ['name' => $name])), 'data' => []];
    }
}
