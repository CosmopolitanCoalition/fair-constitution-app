<?php

namespace App\Services\Outside;

use App\Services\Integrations\Integrations;

/**
 * Work row W-0677. The tool "Send on a messaging channel" (chn_send): one text through the person's
 * own Telegram bot or WhatsApp Business number.
 *
 * This is the outgoing part of the channel flows of the earlier assistant. The box needs no outside
 * workflow program for it: the call goes straight from this box to the service, with the key the
 * person connected under Connected services (recipes "telegram" and "whatsapp").
 *
 * The tool is of the asking class. Every send shows a card with the channel, the receiver and the
 * full words, and goes out only after the person says yes. A routine step of this tool is never
 * approved in advance.
 *
 *   telegram   "to" is a chat id (numbers, a minus sign may lead) or a public name that starts with @.
 *              A bot writes only to a chat that wrote to the bot first, or to a channel where it is an admin.
 *   whatsapp   "to" is a telephone number with its country code.
 *
 * UNVERIFIED against the real services until an account is connected.
 */
class ChannelSend
{
    public const TOOL = 'chn_send';

    public const CHANNELS = ['telegram', 'whatsapp'];

    /** The longest text one send takes. Telegram takes 4096 letters, WhatsApp the same. */
    public const MAX_TEXT = 4000;

    public function __construct(private readonly Integrations $integrations) {}

    /**
     * The values as they are kept on the card.
     *
     * @param  array<string, mixed>  $args
     * @return array{channel: string, to: string, text: string}
     */
    public static function prepared(array $args): array
    {
        return [
            'channel' => strtolower(trim((string) ($args['channel'] ?? ''))),
            'to' => trim((string) ($args['to'] ?? '')),
            'text' => mb_substr(trim((string) ($args['text'] ?? '')), 0, self::MAX_TEXT),
        ];
    }

    /** The receiver in the form the service takes, or null when it cannot be one. */
    public static function receiver(string $channel, string $to): ?string
    {
        if ($channel === 'telegram') {
            return preg_match('/^(?:-?\d{4,20}|@[A-Za-z][A-Za-z0-9_]{3,31})$/', $to) ? $to : null;
        }
        $digits = (string) preg_replace('/[\s().-]/', '', $to);

        return preg_match('/^\+?[1-9]\d{6,14}$/', $digits) ? ltrim($digits, '+') : null;
    }

    /**
     * What is missing before the card, or null. A request that cannot be done files no card.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, array $args): ?string
    {
        $a = self::prepared($args);
        if (! in_array($a['channel'], self::CHANNELS, true)) {
            return __('Say which channel: Telegram or WhatsApp.');
        }
        if ($a['to'] === '') {
            return $a['channel'] === 'telegram' ? __('Which Telegram chat? Give the chat number, or the public name that starts with @.')
                : __('Which WhatsApp number? Give the number with its country code.');
        }
        if (self::receiver($a['channel'], $a['to']) === null) {
            return $a['channel'] === 'telegram' ? __('That is not a Telegram chat number or a public name that starts with @.')
                : __('Say the number with its country code.');
        }
        if ($a['text'] === '') {
            return __('What should the message say?');
        }
        if (! $this->connected($userId, $a['channel'])) {
            return $a['channel'] === 'telegram' ? __('Telegram is not connected. Connect your Telegram bot under Connected services.')
                : __('WhatsApp is not connected. Connect your WhatsApp Business number under Connected services.');
        }

        return null;
    }

    /**
     * Sends one approved message. Reached only from AssistantTools::run, after the approval card.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, array $args): array
    {
        if (($no = $this->missing($userId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $a = self::prepared($args);
        $to = (string) self::receiver($a['channel'], $a['to']);
        $cfg = $this->integrations->load($userId, $a['channel']);
        $client = $this->integrations->client($userId, $a['channel']);
        if ($cfg === null || $client === null) {
            return ['text' => __('The messaging service is not set up. Nothing was sent.'), 'data' => []];
        }
        try {
            if ($a['channel'] === 'telegram') {
                $ok = $client->asJson()->post('/sendMessage', ['chat_id' => $to, 'text' => $a['text']])->successful();
            } else {
                $number = (string) preg_replace('/[^0-9]/', '', (string) ($cfg['config']['phone_number_id'] ?? ''));
                $ok = $number !== '' && $client->asJson()->post('/'.$number.'/messages', [
                    'messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => $a['text']],
                ])->successful();
            }
        } catch (\Throwable) {
            // The address of a Telegram call holds the key of the bot, so the fault is never passed on or logged.
            return ['text' => __('The messaging service did not answer. Nothing was sent.'), 'data' => []];
        }

        return $ok ? ['text' => $a['channel'] === 'telegram' ? __('Sent on Telegram.') : __('Sent on WhatsApp.'), 'data' => ['sent' => true, 'channel' => $a['channel']]]
            : ['text' => __('The messaging service refused the message. Nothing was sent.'), 'data' => []];
    }

    private function connected(string $userId, string $channel): bool
    {
        return \App\Services\Credentials\ServiceUses::within(\App\Services\Credentials\ServiceUses::ASSISTANT_TOOLS, fn () => $this->integrations->load($userId, $channel) !== null, $no) && $no === null;
    }
}
