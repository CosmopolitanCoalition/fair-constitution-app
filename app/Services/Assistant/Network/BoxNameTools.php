<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\Node\LocalNames;
use App\Services\Node\PublicAccess;
use App\Services\Node\TunnelMaker;
use App\Services\NodeMail\MailPortTest;
use App\Services\NodeMail\MailPublish;
use App\Services\NodeMail\MailWay;

/**
 * W-0501, W-0539, W-0673: the names and the mail line of this box, by the assistant and by voice.
 *
 *   nbx_status      says how the mail line and the names at home stood at the last test. It asks nothing.
 *   nbx_mail_test   tests port 25 out and in
 *   nbx_records     writes the DNS records of the mail names, where this box may
 *   nbx_names_test  asks for each name at home one time
 *   nbx_tunnel      makes the tunnel for one name with the DNS key this box keeps
 *
 * Only the owner of the box uses them. Each act runs after its approval card. No key is ever an argument:
 * a key is typed on a page only.
 */
class BoxNameTools
{
    public const TOOLS = ['nbx_status', 'nbx_mail_test', 'nbx_records', 'nbx_names_test', 'nbx_tunnel'];

    /** The name in the words of the person, for example "make a tunnel for home.example.org". */
    public static function words(string $toolId, string $message): array
    {
        return $toolId === 'nbx_tunnel' && preg_match('/(?<![@\w.-])((?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63})(?![\w-])/i', $message, $m) === 1 ? ['host' => strtolower($m[1])] : [];
    }

    /** What is missing before the card, or null. A request that cannot be done files no card. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if (! User::query()->whereKey($userId)->where('is_operator', true)->exists()) {
            return __('Only the owner of this box does that.');
        }
        if ($toolId === 'nbx_tunnel') {
            $host = PublicAccess::host((string) ($args['host'] ?? ''));

            return match (true) {
                $host === null => __('Which name? For example: make a tunnel for home.example.org.'),
                app(TunnelMaker::class)->keyFor($host) === null => __('This box keeps no key for the domain of that name. Paste a key, or store one in the guide Certificates of this box.'),
                default => null,
            };
        }

        return $toolId !== 'nbx_names_test' && ! app(MailWay::class)->ready() ? __('This box needs its database update first.') : null;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $names = app(LocalNames::class);

        return ['text' => match ($toolId) {
            'nbx_status' => implode(' ', [...MailPortTest::words(app(MailPortTest::class)->last()), $names->words($names->last())]),
            'nbx_mail_test' => implode(' ', MailPortTest::words(app(MailPortTest::class)->run($userId))),
            'nbx_records' => app(MailPublish::class)->all()['message'],
            'nbx_names_test' => $names->words($names->check()),
            'nbx_tunnel' => app(TunnelMaker::class)->make($userId, (string) ($args['host'] ?? ''))['words'],
        }, 'data' => []];
    }
}
